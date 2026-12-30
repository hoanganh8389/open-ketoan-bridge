<?php
/**
 * Nhiều kho — phiếu chuyển kho KHO01 NỘI BỘ chi nhánh (kế toán lập: hộp "Chuyển sang kho quà" của máy bán, thủ kho) về sổ WP đúng kho cho shop
 * nguồn local (TGS_Acc_Kho_Chuyen_Local, chốt anh Hoàng 26/12/2026). Chạy trên WordPress multisite TẠM có tgs_pos (bản có tồn nhiều kho + móc
 * tgs_pos_local_pull_stock_docs) + cầu nối bật, site 2 = shop thử, và MÁY KẾ TOÁN GIẢ (tests/g6b-stub-ke-toan.php, đường GET /api/v1/kho/transfers):
 *
 *   G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> php -S 127.0.0.1:<cổng> wp-content/plugins/open-ketoan-bridge/tests/g6b-stub-ke-toan.php &
 *   POS_SECURITY_DISPOSABLE=1 G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> G6B_STUB_URL=http://localhost:<cổng> \
 *     php wp-content/plugins/open-ketoan-bridge/tests/kho-chuyen-noi-bo-wp-test.php
 *
 * Shop 4 kho KBX (bán) / KKMX (quà) / KTLX (lỗi) / KPHU (phụ). Sổ: nhập G5T-SP1 30 không kho (g5_seed_shop) + phiếu nhập mua 20 vào KBX.
 * Kiểm: đọc tồn ở máy bán kéo phiếu nội bộ (phiên thu ngân đúng kho:transfer-read, không khoá website) → đầu xuất / đầu nhận đúng kho; quà bán
 * được từ KKM; kho phụ không bán; phiếu giữa hai chi nhánh chỉ đầu của shop (26/12); nháp / huỷ không chép; sửa → ghi đè tại chỗ; huỷ → xoá mềm; chạy lại không trùng;
 * kế toán lỗi / chậm → màn bán không chậm (chờ ≤ 3 giây, nghỉ 2 phút); shop một kho / ketoan không đổi; chạy thử (chép bù) chỉ đếm.
 */
// [2026-12-26 Võ Hoàng] Nhiều kho — kiểm chép chuyển kho nội bộ chi nhánh về sổ WP đúng kho (đóng góp)
if (PHP_SAPI !== 'cli') exit;
$lib = dirname(__DIR__, 2) . '/tgs_pos/tests/g5-test-lib.php';
if (!is_file($lib)) { fwrite(STDERR, "Cần tgs_pos có tests/g5-test-lib.php.\n"); exit(2); }
require $lib;
$STUB = rtrim((string) getenv('G6B_STUB_URL'), '/');
$DIR = (string) getenv('G6B_STUB_DIR');
$SECRET = (string) getenv('G6B_SSO_SECRET');
if ($STUB === '' || $DIR === '' || !is_dir($DIR) || strlen($SECRET) < 16) { fwrite(STDERR, "Đặt G6B_STUB_URL + G6B_STUB_DIR + G6B_SSO_SECRET (máy kế toán giả).\n"); exit(2); }
if ((defined('TGS_KETOAN_SSO_SECRET') && TGS_KETOAN_SSO_SECRET !== '') || (defined('TGS_POS_SSO_SECRET') && TGS_POS_SSO_SECRET !== '')) { fwrite(STDERR, "Máy thử có hằng khoá SSO — cần đặt khoá thử qua option.\n"); exit(2); }
if (!defined('TGS_POS_API_BASE')) define('TGS_POS_API_BASE', $STUB . '/api/v1/m');
$SITE = (int) (getenv('POS_SITE') ?: 2);
if (!class_exists('TGS_Acc_Kho_Chuyen_Local') || !class_exists('TGS_Acc_Ketoan_Session') || !TGS_Acc_Ketoan_Session::available() || !method_exists('TGS_POS_Doc_Lap_Rest', 'transfer_net') || !get_site($SITE)) {
    fwrite(STDERR, "Cần cầu nối có TGS_Acc_Kho_Chuyen_Local + tgs_pos có tồn chuyển kho theo kho + site $SITE.\n");
    exit(2);
}
// [2026-12-26 Võ Hoàng] Máy kế toán giả không chạy → mọi lượt kéo lỗi, ra 24 đạt / 16 sai giả: dừng sớm, báo rõ (đóng góp)
$ping = wp_remote_get($STUB . '/api/v1/kho/transfers', ['timeout' => 3]);
if (is_wp_error($ping)) { fwrite(STDERR, "Máy kế toán giả không trả lời ở $STUB — chạy tests/g6b-stub-ke-toan.php trước (xem đầu tệp).\n"); exit(2); }
$K = 'TGS_Acc_Kho_Chuyen_Local';
global $wpdb;

$ctl = [];
$put = static function () use (&$ctl, $DIR) { file_put_contents($DIR . '/control.json', json_encode($ctl, JSON_UNESCAPED_UNICODE)); return true; };
$calls = static function () use ($DIR) {
    return array_values(array_filter(array_map(static function ($l) { return json_decode($l, true); }, file($DIR . '/calls.jsonl', FILE_IGNORE_NEW_LINES) ?: [])));
};
$kcalls = static function () use ($calls) { return array_values(array_filter($calls(), static function ($c) { return $c['path'] === '/api/v1/kho/transfers'; })); };
$ssos = static function () use ($calls) { return array_values(array_filter($calls(), static function ($c) { return $c['path'] === '/api/v1/auth/wp-sso'; })); };
foreach (['calls.jsonl', 'used.json', 'tokens.json'] as $f) @unlink($DIR . '/' . $f);
touch($DIR . '/calls.jsonl');
$put();

/* ---------------- hàm thuần ---------------- */
check('khoá bản sao: pg 0c01-<id 12 số> (khuôn chữ hex của bản sao)', $K::pg_id('123') === '0c01-000000000123' && preg_match('/^[0-9a-f-]{8,64}$/i', $K::pg_id('123')) && preg_match('/^[0-9a-f-]{8,64}$/i', $K::pg_id('abc')));
$Z = ['KBX' => 'KBX', 'KKMX' => 'KKMX', 'KTLX' => 'KTLX', 'KPHU' => 'KPHU'];
$tv = static function ($id, $status, $from, $to, array $lines, $fb = null, $tb = null, $day = null) {
    return ['id' => (string) $id, 'docNo' => 'G5T-KC' . $id, 'docDate' => $day ?: current_time('Y-m-d'), 'fromBranchCode' => $fb, 'toBranchCode' => $tb, 'fromWarehouse' => $from, 'toWarehouse' => $to,
        'status' => $status, 'lines' => $lines, 'receivedDate' => $status === 'received' ? ($day ?: current_time('Y-m-d')) : null];
};
$ln = static function ($key, $qty, $got = null) { return ['lineKey' => (string) $key, 'sku' => 'G5T-SP1', 'name' => 'Sữa thử', 'unit' => 'Hộp', 'qty' => $qty] + ($got !== null ? ['receivedQty' => $got] : []); };
foreach (['draft', 'cancelled', 'rejected'] as $s) check("to_mirror: phiếu $s → null (không trừ kho)", $K::to_mirror($SITE, $tv(1, $s, 'KBX', 'KKMX', [$ln(1, 2)], 'B', 'B'), $Z) === null);
$m = $K::to_mirror($SITE, $tv(1, 'received', 'KBX', 'KKMX', [$ln(1, 5, 5)], 'B', 'B'), $Z);
$it = $m ? $m['rows']['items'] : [];
check('to_mirror đã nhận: đầu xuất (dòng loại 2, KBX) + đầu nhận (dòng loại 1, KKMX), phiếu loại 4 đã duyệt, entity ketoan_transfer', $m && $m['entity'] === 'ketoan_transfer'
    && array_column($m['rows']['ledger'], 'role') === ['out', 'in'] && $m['rows']['ledger'][0]['local_ledger_type'] === 4 && $m['rows']['ledger'][0]['local_ledger_approver_status'] === 1
    && $it[0]['local_ledger_item_type'] === '2' && $it[0]['local_ledger_item_warehouse_zone'] === 'KBX' && $it[1]['local_ledger_item_type'] === '1' && $it[1]['local_ledger_item_warehouse_zone'] === 'KKMX'
    && $it[0]['quantity'] == 5 && $it[1]['quantity'] == 5, $m);
$m = $K::to_mirror($SITE, $tv(1, 'shipped', 'KBX', 'KKMX', [$ln(1, 5)], 'B', 'B'), $Z);
check('to_mirror đã xuất chưa nhận: chỉ đầu xuất', $m && array_column($m['rows']['ledger'], 'role') === ['out'], $m);
$m = $K::to_mirror($SITE, $tv(1, 'receiving', 'KBX', 'KKMX', [$ln(1, 5, 3)], 'B', 'B'), $Z);
check('to_mirror đang nhận dở: đầu nhận = SL thực nhận 3', $m && $m['rows']['items'][1]['quantity'] == 3, $m);
$m = $K::to_mirror($SITE, $tv(1, 'received', '', 'KLA', [$ln(1, 2, 2)], 'B', 'B'), $Z);
check('kho trống (= kho mặc định kế toán) / mã lạ → dòng không ghi kho (như #62)', $m && $m['rows']['items'][0]['local_ledger_item_warehouse_zone'] === null && $m['rows']['items'][1]['local_ledger_item_warehouse_zone'] === null, $m);

/* ---------------- dữ liệu ---------------- */
$staff = g5_user('khochuyen_b2', [$SITE => 'tmd_pos_user']);
switch_to_blog($SITE);
$CFG = TGS_Acc_Config::OPTION;
$orig_cfg = TGS_Acc_Site::opt($SITE, $CFG, null);
$orig_net = get_site_option($CFG, null);
$orig_mode = TGS_POS_Site::opt($SITE, 'tgs_pos_source_mode', null);
$orig_state = TGS_Acc_Site::opt($SITE, $K::STATE, null);
$orig_branch = TGS_Acc_Site::opt($SITE, 'tgs_acc_branch_code', null);
$orig_warn = get_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION, null);
$orig_bt = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'tgs_pos_sale_seq_bt'));
$sst = $wpdb->base_prefix . 'tgs_acc_md_sale_setting';
$zt = $wpdb->prefix . 'local_warehouse_zone';
$had_sst = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $sst));
$had_zt = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $zt));
if ($had_sst) $wpdb->query("RENAME TABLE `{$sst}` TO `{$sst}_kcbbak`");
if ($had_zt) $wpdb->query("RENAME TABLE `{$zt}` TO `{$zt}_kcbbak`");
$wpdb->query("CREATE TABLE `{$sst}` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, source VARCHAR(16) NOT NULL DEFAULT 'ketoan', source_code VARCHAR(191) NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1, content_hash CHAR(64) NOT NULL DEFAULT '', tenant_ref VARCHAR(64) NOT NULL DEFAULT '', scope_type VARCHAR(8) NOT NULL DEFAULT '',
    branch_code VARCHAR(32) NOT NULL DEFAULT '', setting_group VARCHAR(32) NOT NULL DEFAULT '', return_days INT NULL, return_cross_shop TINYINT(1) NULL, features TEXT NULL,
    sale_warehouse VARCHAR(32) NULL, gift_warehouse VARCHAR(32) NULL, gift_issue VARCHAR(255) NULL, payload LONGTEXT NULL, is_deleted TINYINT(1) NOT NULL DEFAULT 0,
    deleted_at DATETIME NULL, created_at DATETIME NULL, updated_at DATETIME NULL, pulled_at DATETIME NULL, PRIMARY KEY (id), UNIQUE KEY source_code (source, source_code)) " . $wpdb->get_charset_collate());
$wpdb->query("CREATE TABLE `{$zt}` (id BIGINT NOT NULL AUTO_INCREMENT, zone_code VARCHAR(50) NOT NULL, zone_name VARCHAR(255) NULL, sort_order INT DEFAULT 0,
    is_deleted TINYINT DEFAULT 0, created_at DATETIME NULL, updated_at DATETIME NULL, deleted_at DATETIME NULL, user_id BIGINT NULL, PRIMARY KEY (id), UNIQUE KEY uq_zone_code (zone_code)) " . $wpdb->get_charset_collate());
$connect = static function ($on) use ($SITE, $CFG, $STUB, $orig_cfg) {
    $v = is_array($orig_cfg) ? $orig_cfg : [];
    if ($on) { $v['url'] = $STUB; $v['key'] = 'kt_kho_stub_khong_that'; } else { unset($v['url'], $v['key']); }
    TGS_Acc_Site::set($SITE, $CFG, $v);
};
$sso = static function ($on) use ($CFG, $SECRET, $orig_net) {
    $v = is_array($orig_net) ? $orig_net : [];
    if ($on) $v['sso_secret'] = $SECRET; else unset($v['sso_secret']);
    update_site_option($CFG, $v);
};
$flush = static function () use ($wpdb) {
    foreach ((array) $wpdb->get_col("SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE '_site_transient_tgs_acc_ss_%'") as $k) delete_site_transient(substr($k, strlen('_site_transient_')));
};
if ((string) TGS_Acc_Source::shop_code($SITE) === '') TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', (string) (TGS_POS_React_Shell::branch_code($SITE) ?: 'KCBTEST'));
$BR = strtoupper((string) TGS_Acc_Source::shop_code($SITE));
wp_clear_scheduled_hook(TGS_POS_Local_Outbox::HOOK);
g5_cleanup_shop();
check('có bảng giá mặc định', g5_seed_shop($SITE) > 0);
check('site thử có mã chi nhánh, cầu nối và vé tgs_pos cùng mã', $BR !== '' && strtoupper((string) TGS_POS_React_Shell::branch_code($SITE)) === $BR, $BR);
$now = current_time('mysql');
$wpdb->insert("{$wpdb->prefix}local_ledger", ['local_ledger_code' => 'G5T-NKBX', 'local_ledger_type' => 1, 'local_ledger_approver_status' => 1, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
$wpdb->insert("{$wpdb->prefix}local_ledger_item", ['local_ledger_id' => (int) $wpdb->insert_id, 'local_product_sku' => 'G5T-SP1', 'local_ledger_item_type' => 1, 'quantity' => 20,
    'local_ledger_item_warehouse_zone' => 'KBX', 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
$settings = static function ($sale, $gift, $bad) use ($wpdb, $sst, $BR) {
    $wpdb->query("DELETE FROM `{$sst}`");
    $values = ['returnDays' => 3] + ($bad !== null ? ['returnBadWarehouses' => [$BR . '=' . $bad]] : []);
    $wpdb->insert($sst, ['source_code' => 'KCB|pos', 'tenant_ref' => 'KCB', 'scope_type' => 'tenant', 'setting_group' => 'pos', 'return_days' => 3, 'return_cross_shop' => 1,
        'features' => wp_json_encode(['manualPromoAll' => true]), 'payload' => wp_json_encode(['values' => $values])]);
    if ($sale !== null) {
        $wpdb->insert($sst, ['source_code' => 'KCB|gift:' . $BR, 'tenant_ref' => 'KCB', 'scope_type' => 'branch', 'branch_code' => $BR, 'setting_group' => 'gift_warehouse',
            'sale_warehouse' => $sale, 'gift_warehouse' => $gift]);
    }
};
$zones = static function (array $codes) use ($wpdb, $zt) {
    $wpdb->query("DELETE FROM `{$zt}`");
    foreach ($codes as $c) $wpdb->insert($zt, ['zone_code' => $c, 'zone_name' => 'Kho ' . $c, 'is_deleted' => 0]);
};
$stock = static function ($scope = 'sale') use ($SITE) { foreach (TGS_POS_Doc_Lap_Rest::stock_rows(['G5T-SP1'], $SITE, $scope) as $s) return (float) $s['available']; return null; };
$read = static function ($scope = 'sale') {
    $t = microtime(true);
    [$st, $d] = g5_rest('GET', '/pos/stock', ['skus' => 'G5T-SP1', 'scope' => $scope]);
    return [$st, $st === 200 ? (float) ($d['data'][0]['available'] ?? -999) : null, microtime(true) - $t];
};
$unthrottle = static function () use ($SITE, $K) { TGS_Acc_Site::set($SITE, $K::STATE, array_diff_key((array) TGS_Acc_Site::opt($SITE, $K::STATE, []), ['try_at' => 1, 'fail_until' => 1])); };
$rows_of = static function ($id) use ($wpdb, $K) {
    return (array) $wpdb->get_results($wpdb->prepare("SELECT s.role, s.version, l.local_ledger_id AS lid, l.is_deleted AS ldel, l.local_ledger_type AS ltype, l.local_ledger_source_id AS src,
        li.local_ledger_item_id AS iid, li.local_ledger_item_type AS itype, li.local_ledger_item_warehouse_zone AS zone, li.quantity
        FROM {$wpdb->prefix}tgs_pos_mirror s JOIN {$wpdb->prefix}local_ledger l ON l.local_ledger_id = s.ledger_id
        LEFT JOIN {$wpdb->prefix}local_ledger_item li ON li.local_ledger_id = l.local_ledger_id WHERE s.pg_id = %s ORDER BY s.role DESC, li.local_ledger_item_id", $K::pg_id($id)), ARRAY_A);
};
$sell = static function ($n, array $lines, $total) {
    $d = g5_draft($n, ['lines' => $lines, 'clientTotal' => $total, 'payment' => ['mode' => 'cash', 'cashGiven' => $total]]);
    return g5_rest('POST', '/pos/orders', $d, ['X-Device-Id' => 'MAY-1', 'Idempotency-Key' => 'kcb-' . $n]);
};
$sale_line = static function ($qty) { return ['lineId' => 'l1', 'productId' => 'G5T-SP1', 'sku' => 'G5T-SP1', 'unitName' => 'Hộp', 'unitQty' => $qty, 'clientUnitPrice' => 108000]; };
$gift_line = static function ($qty) { return ['lineId' => 'q1', 'productId' => 'G5T-SP1', 'sku' => 'G5T-SP1', 'unitName' => 'Hộp', 'unitQty' => $qty, 'clientUnitPrice' => 0,
    'isGift' => true, 'giftKey' => 'tay:1', 'manualReason' => 'quà khách quen']; };
$IDS = [101, 102, 103, 104, 105, 106, 107];
$left = -1;

try {
    $flush();
    $connect(true);
    $sso(true);
    g5_mode($SITE, 'local');
    $settings('KBX', 'KKMX', 'KTLX');
    $zones(['KBX', 'KKMX', 'KTLX', 'KPHU']);
    TGS_Acc_Site::del($SITE, $K::STATE);
    wp_set_current_user($staff);
    $GT = class_exists('TGS_Global_Transfer') && TGS_Global_Transfer::ready() ? (float) (TGS_POS_Doc_Lap_Rest::transfer_net($SITE, ['G5T-SP1'], ['sale' => 'KBX', 'gift' => 'KKMX', 'bad' => 'KTLX'])['G5T-SP1'] ?? 0) : 0.0;
    $S0 = 50 + $GT;
    check("trước khi chép: tồn bán $S0 (30 không kho + 20 nhập KBX), quà 0 (KKM chưa có hàng)", $stock() === $S0 && $stock('gift') === 0.0, [$stock(), $stock('gift')]);
    [$st, $d] = $sell(7401, [$sale_line(1), $gift_line(1)], 108000);
    check('trước khi chép: bán 1 + quà 1 → 409 (KKM 0) — lỗi thấy ở shop nhiều kho', $st === 409 && ($d['error']['details']['items'][0]['have'] ?? null) == 0, "$st " . wp_json_encode($d));

    $ctl['transfers'] = [
        $tv(101, 'received', 'KBX', 'KKMX', [$ln(1, 6, 6)], $BR, $BR),        // hộp "Chuyển sang kho quà": kho bán → KKM
        $tv(102, 'shipped', 'KBX', 'KX9', [$ln(1, 3)], $BR, 'CNKHAC'),          // sang chi nhánh khác: chỉ đầu xuất KBX 3 (26/12 — giữa hai chi nhánh)
        $tv(103, 'received', 'KBX', 'KPHU', [$ln(1, 4, 4)], $BR, $BR),        // kho bán → kho phụ
        $tv(104, 'cancelled', '', 'KKMX', [$ln(1, 2)], $BR, $BR),               // đã huỷ: không chép
        $tv(105, 'draft', 'KBX', 'KKMX', [$ln(1, 9)], $BR, $BR),                // nháp: không chép
        $tv(106, 'received', 'X1', 'KBX', [$ln(1, 5, 5)], 'CNKHAC', $BR),       // từ chi nhánh khác vào: chỉ đầu nhận KBX 5 (26/12)
    ];
    $put();
    $n0 = count($kcalls());
    [$st, $g, $dt] = $read('gift');
    $kc = array_slice($kcalls(), $n0);
    // [2026-12-30 Võ Hoàng] NT-BH-150: cùng lượt đọc, bộ kéo chứng từ kho (TGS_Acc_Kho_Phieu_Local) đổi phiên riêng (mua-hang:stock-ledger-read) — bỏ phiên đó, xét phiên của KHO01 (đóng góp)
    $ss = array_values(array_filter($ssos(), static function ($c) { return ($c['sso']['perms'] ?? null) !== ['mua-hang:stock-ledger-read']; }));
    $sess = $ss ? end($ss) : null;
    check('máy bán đọc tồn quà → cầu nối kéo KHO01 của chi nhánh một lần, bằng PHIÊN (Bearer, không khoá website), branchCodes = chi nhánh shop', $st === 200 && count($kc) === 1
        && $kc[0]['auth'] === 'bearer' && strtoupper((string) ($kc[0]['q']['branchCodes'] ?? '')) === $BR && !empty($kc[0]['q']['from']) && !empty($kc[0]['q']['to']), [$st, $kc]);
    check('vé đổi phiên thu hẹp về ĐÚNG kho:transfer-read (quyền vé thu ngân đã có), gắn chi nhánh, người = thu ngân đang đọc', $sess && $sess['sso']['perms'] === ['kho:transfer-read']
        && strtoupper((string) $sess['sso']['branch_code']) === $BR && (int) $sess['sso']['wp_user_id'] === $staff, $sess);
    check('tồn quà ngay trong lượt đọc đó = 6 (KKM nhận từ phiếu 101)', $g === 6.0, $g);
    $S1 = $S0 - 6 - 4 - 3 + 5;
    check("tồn bán = $S0 − 6 (sang KKM) − 4 (sang kho phụ) − 3 (xuất sang chi nhánh khác) + 5 (nhận từ chi nhánh khác) = $S1", $stock() === $S1, $stock());
    $r101 = $rows_of(101);
    check('phiếu 101: đầu xuất loại 2 KBX 6 + đầu nhận loại 1 KKMX 6, phiếu loại 4, nguồn pg: (cầu nối không gửi ngược)', count($r101) === 2
        && $r101[0]['role'] === 'out' && $r101[0]['itype'] == 2 && $r101[0]['zone'] === 'KBX' && $r101[0]['quantity'] == 6
        && $r101[1]['role'] === 'in' && $r101[1]['itype'] == 1 && $r101[1]['zone'] === 'KKMX' && (int) $r101[0]['ltype'] === 4 && strpos((string) $r101[0]['src'], 'pg:0c01-') === 0, $r101);
    $r102 = $rows_of(102);
    $r106 = $rows_of(106);
    check('phiếu giữa hai chi nhánh: 102 (shop xuất) chỉ đầu xuất loại 2 KBX 3; 106 (shop nhận) chỉ đầu nhận loại 1 KBX 5', count($r102) === 1 && $r102[0]['role'] === 'out'
        && $r102[0]['itype'] == 2 && $r102[0]['zone'] === 'KBX' && $r102[0]['quantity'] == 3 && count($r106) === 1 && $r106[0]['role'] === 'in' && $r106[0]['itype'] == 1
        && $r106[0]['zone'] === 'KBX' && $r106[0]['quantity'] == 5, [$r102, $r106]);
    check('huỷ (104) / nháp (105) → không chép', !$rows_of(104) && !$rows_of(105));
    $last = TGS_Acc_Site::opt($SITE, $K::STATE, [])['last'] ?? [];
    check('tóm tắt lượt kéo: 6 phiếu, 4 nội bộ, 2 giữa hai chi nhánh (1 xuất, 1 nhận), 4 ghi, 2 không đổi (huỷ / nháp chưa có bản sao)', ($last['fetched'] ?? 0) === 6 && $last['internal'] === 4
        && $last['cross'] === 2 && $last['cross_out'] === 1 && $last['cross_in'] === 1 && $last['applied'] === 4 && $last['unchanged'] === 2 && $last['ok'] === true, $last);
    check('bản sao chép về KHÔNG vào hàng gửi kế toán (TGS_Acc_Source::not_mirror_sql loại pg:)', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}local_ledger l WHERE l.local_ledger_source_id LIKE 'pg:0c01-%'"
        . TGS_Acc_Source::not_mirror_sql($wpdb->prefix . 'local_ledger', 'l')) === 0);

    $n1 = count($kcalls());
    $read('gift');
    $read();
    check('đọc lại trong 15 giây → không gọi kế toán thêm (giãn cách)', count($kcalls()) === $n1);

    [$st, $d] = $sell(7402, [$sale_line(1), $gift_line(6)], 108000);
    check('bán 1 + quà 6 (KKM có 6) → 201 — quà bán được từ KKM', $st === 201, "$st " . wp_json_encode($d));
    $S1 -= 1;
    check("sau đơn: bán $S1, quà 0", $stock() === $S1 && $stock('gift') === 0.0, [$stock(), $stock('gift')]);
    [$st, $d] = $sell(7403, [$sale_line($S1 + 1)], ($S1 + 1) * 108000);
    check('bán ' . ($S1 + 1) . " (kho bán $S1, kho phụ KPHU có 4) → 409 have $S1 — kho phụ không bán", $st === 409 && ($d['error']['details']['items'][0]['have'] ?? null) == $S1, "$st " . wp_json_encode($d));

    // Chạy lại: không đổi → không ghi; sửa phiếu → ghi đè tại chỗ (giữ id phiếu, id dòng); huỷ → xoá mềm.
    $p = $K::pull($SITE, ['user' => $staff]);
    check('kéo lại không đổi → 0 ghi, 2 không đổi (bản số giữ nguyên, không thêm dòng)', $p['ok'] && $p['applied'] === 0 && $p['internal'] === 4 && $rows_of(101) === $r101, $p);
    $ctl['transfers'][2] = $tv(103, 'received', 'KBX', 'KPHU', [$ln(1, 5, 5)], $BR, $BR); // điều chỉnh phiếu 103: 4 → 5
    $put();
    $r103 = $rows_of(103);
    $p = $K::pull($SITE, ['user' => $staff]);
    $r103b = $rows_of(103);
    check('sửa phiếu 103 (4 → 5) → ghi đè TẠI CHỖ: cùng id phiếu / id dòng, bản số +1, SL 5', $p['applied'] === 1 && array_column($r103b, 'lid') === array_column($r103, 'lid')
        && array_column($r103b, 'iid') === array_column($r103, 'iid') && (int) $r103b[0]['version'] === (int) $r103[0]['version'] + 1 && $r103b[0]['quantity'] == 5, [$r103, $r103b]);
    check('tồn bán giảm thêm 1', $stock() === $S1 - 1.0, $stock());
    $ctl['transfers'][2]['status'] = 'cancelled';
    $put();
    $p = $K::pull($SITE, ['user' => $staff]);
    $r103c = $rows_of(103);
    check('huỷ phiếu 103 → xoá mềm bản sao (1 removed), tồn bán trả lại', $p['removed'] === 1 && $r103c && (int) $r103c[0]['ldel'] === 1 && $stock() === $S1 + 4.0, [$p, $r103c, $stock()]);
    $p = $K::pull($SITE, ['user' => $staff]);
    check('kéo lại sau huỷ → không đổi (không xoá lặp)', $p['removed'] === 0 && $p['applied'] === 0, $p);

    // Kế toán lỗi / chậm: màn bán không chậm.
    $ctl['transfers_mode'] = 'e500';
    $put();
    $unthrottle();
    [$st, $g] = $read('gift');
    $st8 = TGS_Acc_Site::opt($SITE, $K::STATE, []);
    check('kế toán 500 → đọc tồn vẫn 200 (số đang có), cầu nối nghỉ 2 phút', $st === 200 && $g === 0.0 && (int) ($st8['fail_until'] ?? 0) > time() + 60, [$st, $g, $st8]);
    $n2 = count($kcalls());
    TGS_Acc_Site::set($SITE, $K::STATE, ['try_at' => 0] + $st8);
    $read('gift');
    check('trong lúc nghỉ → không gọi kế toán', count($kcalls()) === $n2);
    $ctl['transfers_mode'] = 'slow';
    $ctl['slow'] = 8;
    $put();
    $unthrottle();
    [$st, , $dt] = $read();
    check('kế toán treo 8 giây → đọc tồn trả trong ≤ 5 giây (chờ tối đa 3 giây), 200', $st === 200 && $dt < 5.0, [$st, round($dt, 2)]);
    $ctl['transfers_mode'] = 'ok';
    $put();
    $unthrottle();

    // [2026-12-26 Võ Hoàng] Shop một kho: tgs_pos có is_local_shop (đề xuất 26/12) → máy bán cũng mời kéo — phiếu giữa hai chi nhánh thấy ngay lần đọc
    // tồn, kế toán lỗi / treo vẫn không chậm; tgs_pos cũ → không mời (như trước). ketoan: không kéo (đóng góp)
    $settings('KBX', null, null);
    $zones(['KBX']);
    $ONE = method_exists('TGS_POS_Doc_Lap_Rest', 'is_local_shop');
    // Máy kế toán giả chạy một luồng: chờ nó ngủ xong ca "treo 8 giây" ở trên rồi mới đo (không phải chờ của máy bán).
    $idle = static function () use ($STUB) { wp_remote_get($STUB . '/rang-khong', ['timeout' => 15]); };
    $idle();
    $unthrottle();
    $before = $stock();
    $ctl['transfers'][] = $tv(107, 'received', 'X2', '', [$ln(1, 7, 7)], 'CNKHAC', $BR);
    $put();
    $n3 = count($kcalls());
    [$st, $v] = $read('gift');
    if ($ONE) {
        check('shop local một kho: đọc tồn mời kéo đúng một lần; phiếu 107 từ chi nhánh khác (nhận 7) vào ngay lượt đọc đó: ' . $before . ' + 7', $st === 200
            && count($kcalls()) === $n3 + 1 && $v === $before + 7.0 && $v === $stock(), [$st, $v, $before, TGS_Acc_Site::opt($SITE, $K::STATE, [])['last'] ?? null]);
        $ctl['transfers_mode'] = 'e500';
        $put();
        $unthrottle();
        [$st, $v2, $dt] = $read();
        check('shop một kho, kế toán 500 → đọc tồn vẫn 200, số đang có, ≤ 5 giây, nghỉ 2 phút', $st === 200 && $v2 === $v && $dt < 5.0
            && (int) (TGS_Acc_Site::opt($SITE, $K::STATE, [])['fail_until'] ?? 0) > time() + 60, [$st, $v2, round($dt, 2)]);
        $ctl['transfers_mode'] = 'slow';
        $ctl['slow'] = 8;
        $put();
        $unthrottle();
        [$st, , $dt] = $read();
        check('shop một kho, kế toán treo 8 giây → đọc tồn ≤ 5 giây (chờ tối đa 3 giây), 200', $st === 200 && $dt < 5.0, [$st, round($dt, 2)]);
        $ctl['transfers_mode'] = 'ok';
        $idle();
    } else {
        check('shop local một kho (tgs_pos cũ): đọc tồn không gọi kế toán; tồn cộng cả shop', $st === 200 && count($kcalls()) === $n3 && $v === $stock(), [$st, $v]);
    }
    array_pop($ctl['transfers']);
    $put();
    $unthrottle();
    $n3 = count($kcalls());
    $settings('KBX', 'KKMX', 'KTLX');
    $zones(['KBX', 'KKMX', 'KTLX', 'KPHU']);
    g5_mode($SITE, 'ketoan');
    $p = $K::pull($SITE, ['user' => $staff]);
    check('shop ketoan → bỏ qua (not_local), không gọi kế toán', ($p['skipped_reason'] ?? '') === 'not_local' && count($kcalls()) === $n3, $p);
    g5_mode($SITE, 'local');
    $connect(false);
    $p = $K::pull($SITE, ['user' => $staff]);
    check('chưa nối kế toán → bỏ qua (not_connected)', !TGS_Acc_Config::ready_for($SITE) ? ($p['skipped_reason'] ?? '') === 'not_connected' : true, $p);
    $connect(true);

    // Chép bù (lệnh wp tgs-acc kho-transfer-pull): mặc định chạy thử chỉ đếm; --apply ghi; chạy lại không trùng.
    foreach ($IDS as $i) {
        foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT ledger_id FROM {$wpdb->prefix}tgs_pos_mirror WHERE pg_id = %s", $K::pg_id($i))) as $lid) {
            $wpdb->delete("{$wpdb->prefix}local_ledger_item", ['local_ledger_id' => (int) $lid]);
            $wpdb->delete("{$wpdb->prefix}local_ledger", ['local_ledger_id' => (int) $lid]);
        }
        $wpdb->delete("{$wpdb->prefix}tgs_pos_mirror", ['pg_id' => $K::pg_id($i)]);
    }
    $ctl['transfers'][2] = $tv(103, 'received', 'KBX', 'KPHU', [$ln(1, 4, 4)], $BR, $BR);
    $put();
    $cnt = static function () use ($wpdb) { return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}local_ledger WHERE local_ledger_source_id LIKE 'pg:0c01-%'"); };
    $p = $K::pull($SITE, ['user' => $staff, 'dry' => true, 'from' => gmdate('Y-m-d', strtotime('-30 days'))]);
    check('chạy thử: đếm 4 phiếu sẽ ghi, KHÔNG ghi gì', $p['dry'] && $p['applied'] === 4 && $cnt() === 0, $p);
    $p = $K::pull($SITE, ['user' => $staff, 'from' => gmdate('Y-m-d', strtotime('-30 days'))]);
    check('--apply: ghi 4 phiếu (6 phiếu sổ: 101 / 103 xuất + nhận, 102 xuất, 106 nhận)', $p['applied'] === 4 && $cnt() === 6, $p);
    $p = $K::pull($SITE, ['user' => $staff, 'from' => gmdate('Y-m-d', strtotime('-30 days'))]);
    check('chạy lại: 0 ghi, vẫn 6 phiếu sổ (idempotent)', $p['applied'] === 0 && $cnt() === 6, $p);
    check('lịch mỗi giờ + móc đối soát hằng đêm đã gắn', (bool) has_action('tgs_pos_local_reconcile_bh10_sweep', [$K, 'nightly']) && (bool) has_action($K::CRON, [$K, 'hourly']));
} finally {
    $flush();
    foreach ($IDS as $i) {
        foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT ledger_id FROM {$wpdb->prefix}tgs_pos_mirror WHERE pg_id = %s", $K::pg_id($i))) as $lid) {
            $mid = (int) $wpdb->get_var($wpdb->prepare("SELECT local_ledger_meta_id FROM {$wpdb->prefix}local_ledger WHERE local_ledger_id = %d", (int) $lid));
            if ($mid) $wpdb->delete("{$wpdb->prefix}local_ledger_meta", ['local_ledger_meta_id' => $mid]);
            $wpdb->delete("{$wpdb->prefix}local_ledger_item", ['local_ledger_id' => (int) $lid]);
            $wpdb->delete("{$wpdb->prefix}local_ledger", ['local_ledger_id' => (int) $lid]);
        }
        $wpdb->delete("{$wpdb->prefix}tgs_pos_mirror", ['pg_id' => $K::pg_id($i)]);
    }
    g5_cleanup_shop();
    $wpdb->query("DROP TABLE IF EXISTS `{$sst}`");
    $wpdb->query("DROP TABLE IF EXISTS `{$zt}`");
    if ($had_sst) $wpdb->query("RENAME TABLE `{$sst}_kcbbak` TO `{$sst}`");
    if ($had_zt) $wpdb->query("RENAME TABLE `{$zt}_kcbbak` TO `{$zt}`");
    if ($orig_bt === null) $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", 'tgs_pos_sale_seq_bt'));
    else { $wpdb->update($wpdb->options, ['option_value' => $orig_bt], ['option_name' => 'tgs_pos_sale_seq_bt']); wp_cache_delete('tgs_pos_sale_seq_bt', 'options'); }
    wp_clear_scheduled_hook(TGS_POS_Local_Outbox::HOOK);
    $orig_state === null ? TGS_Acc_Site::del($SITE, $K::STATE) : TGS_Acc_Site::set($SITE, $K::STATE, $orig_state);
    $orig_branch === null ? TGS_Acc_Site::del($SITE, 'tgs_acc_branch_code') : TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', $orig_branch);
    $orig_cfg === null ? TGS_Acc_Site::del($SITE, $CFG) : TGS_Acc_Site::set($SITE, $CFG, $orig_cfg);
    $orig_net === null ? delete_site_option($CFG) : update_site_option($CFG, $orig_net);
    $orig_warn === null ? delete_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION) : update_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION, $orig_warn);
    g5_mode($SITE, $orig_mode);
    $left = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}local_ledger WHERE local_ledger_code LIKE 'G5T%' OR local_ledger_source_id LIKE 'pg:0c01-%'");
    restore_current_blog();
    require_once ABSPATH . 'wp-admin/includes/ms.php';
    wpmu_delete_user($staff);
}
check('dọn: không còn phiếu thử / bản sao chuyển kho, trả lại cấu hình kết nối', $left === 0 && TGS_Acc_Site::opt($SITE, $CFG, null) === $orig_cfg && get_site_option($CFG, null) === $orig_net, "left=$left");
g5_done();
