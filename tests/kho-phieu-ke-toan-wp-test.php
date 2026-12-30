<?php
/**
 * NT-BH-150 — chứng từ kho kế toán lập (phiếu nhập / xuất kho, kiểm kê, xuất điều chỉnh, mua hàng) về sổ WP đúng kho cho shop nguồn local
 * (TGS_Acc_Kho_Phieu_Local). Chạy trên WordPress multisite TẠM có tgs_pos (tồn nhiều kho + móc tgs_pos_local_pull_stock_docs) + cầu nối bật,
 * site 2 = shop thử, và MÁY KẾ TOÁN GIẢ (tests/g6b-stub-ke-toan.php, đường GET /api/v1/purchase/stock-ledger/docs):
 *
 *   G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> php -S 127.0.0.1:<cổng> wp-content/plugins/open-ketoan-bridge/tests/g6b-stub-ke-toan.php &
 *   POS_SECURITY_DISPOSABLE=1 G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> G6B_STUB_URL=http://localhost:<cổng> \
 *     php wp-content/plugins/open-ketoan-bridge/tests/kho-phieu-ke-toan-wp-test.php
 *
 * Shop 4 kho KBX (bán) / KKMX (quà) / KTLX (lỗi) / KPHU (phụ). Sổ: G5T-SP1 30 không kho (g5_seed_shop) + 20 vào KBX.
 * Kiểm: đọc tồn ở máy bán kéo sổ kho theo chứng từ (phiên thu ngân đúng mua-hang:stock-ledger-read, không khoá website) → nhập vào kho bán,
 * xuất từ kho phụ, kiểm kê điều chỉnh ở KKM, mua hàng kho mặc định đúng kho; btsoft: / erp:ck: không chép (không đếm hai lần, KHO01 vẫn
 * đi đường TGS_Acc_Kho_Chuyen_Local); huỷ / nháp không chép; sửa → ghi đè tại chỗ; huỷ → xoá mềm; chạy lại không trùng; kế toán lỗi / chậm
 * → màn bán không chậm (cả hai bộ kéo cùng treo vẫn ≤ 5 giây); shop ketoan không kéo; chép bù chạy thử chỉ đếm.
 */
// [2026-12-30 Võ Hoàng] NT-BH-150 — kiểm chép chứng từ kho kế toán lập về sổ WP đúng kho (đóng góp)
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
if (!class_exists('TGS_Acc_Kho_Phieu_Local') || !class_exists('TGS_Acc_Kho_Chuyen_Local') || !class_exists('TGS_Acc_Ketoan_Session') || !TGS_Acc_Ketoan_Session::available()
    || !method_exists('TGS_POS_Doc_Lap_Rest', 'stock_rows') || !get_site($SITE)) {
    fwrite(STDERR, "Cần cầu nối có TGS_Acc_Kho_Phieu_Local + tgs_pos có tồn theo kho + site $SITE.\n");
    exit(2);
}
$ping = wp_remote_get($STUB . '/rang-khong', ['timeout' => 3]);
if (is_wp_error($ping)) { fwrite(STDERR, "Máy kế toán giả không trả lời ở $STUB — chạy tests/g6b-stub-ke-toan.php trước (xem đầu tệp).\n"); exit(2); }
$K = 'TGS_Acc_Kho_Phieu_Local';
$C = 'TGS_Acc_Kho_Chuyen_Local';
global $wpdb;

$ctl = [];
$put = static function () use (&$ctl, $DIR) { file_put_contents($DIR . '/control.json', json_encode($ctl, JSON_UNESCAPED_UNICODE)); return true; };
$calls = static function () use ($DIR) {
    return array_values(array_filter(array_map(static function ($l) { return json_decode($l, true); }, file($DIR . '/calls.jsonl', FILE_IGNORE_NEW_LINES) ?: [])));
};
$pcalls = static function () use ($calls) { return array_values(array_filter($calls(), static function ($c) { return $c['path'] === '/api/v1/purchase/stock-ledger/docs'; })); };
$ssos = static function () use ($calls) { return array_values(array_filter($calls(), static function ($c) { return $c['path'] === '/api/v1/auth/wp-sso'; })); };
foreach (['calls.jsonl', 'used.json', 'tokens.json'] as $f) @unlink($DIR . '/' . $f);
touch($DIR . '/calls.jsonl');
$put();

/* ---------------- hàm thuần ---------------- */
$BRX = 'KPBTEST';
$doc = static function ($key, $type, $status, array $lines, $ver = 1, $day = null, $src = 'kho', $br = null) use (&$BRX) {
    return ['docKey' => $key, 'docType' => $type, 'docNo' => 'G5T-' . strtoupper(substr(md5($key), 0, 6)), 'docDate' => $day ?: current_time('Y-m-d'),
        'branchCode' => $br ?: $BRX, 'source' => $src, 'status' => $status, 'version' => $ver, 'lines' => $lines];
};
$ln = static function ($n, $qty, $wh, $br = null) use (&$BRX) {
    return ['lineNo' => $n, 'lineKey' => 'L' . $n, 'sku' => 'G5T-SP1', 'name' => 'Sữa thử', 'unit' => 'Hộp', 'branchCode' => $br ?: $BRX, 'warehouseCode' => $wh, 'qty' => $qty, 'kind' => 'x'];
};
$Z = ['KBX' => 'KBX', 'KKMX' => 'KKMX', 'KTLX' => 'KTLX', 'KPHU' => 'KPHU'];
check('khoá bản sao: pg 0c0d-<md5 docKey> (khuôn chữ hex của bản sao), khác khoá KHO01 0c01-', preg_match('/^0c0d-[0-9a-f]{32}$/', $K::pg_id('kho:nk:1')) === 1
    && preg_match('/^[0-9a-f-]{8,64}$/i', $K::pg_id('erp:kk:abc:dc')) === 1 && $K::pg_id('kho:nk:1') !== $K::pg_id('kho:nk:2'));
check('tiền tố chép: kho:nk: kho:xk: erp:kk: xuat-dieu-chinh: mh:; KHÔNG btsoft: erp:ck: phieu-ban: pos:',
    $K::allowed('kho:nk:1') && $K::allowed('kho:xk:1') && $K::allowed('erp:kk:1:dc') && $K::allowed('xuat-dieu-chinh:1') && $K::allowed('mh:1')
    && !$K::allowed('btsoft:2:1') && !$K::allowed('erp:ck:1') && !$K::allowed('phieu-ban:dh:1') && !$K::allowed('pos:1'));
$m = $K::to_mirror($SITE, $doc('kho:nk:1', 'purchase', 'posted', [$ln(1, 10, 'KBX')]), $Z, $BRX);
$it = $m ? $m['rows']['items'] : [];
check('to_mirror nhập vào kho bán: một phiếu vai in loại 1 đã duyệt, dòng loại 1 KBX 10, entity ketoan_stock_doc', $m && $m['entity'] === 'ketoan_stock_doc'
    && array_column($m['rows']['ledger'], 'role') === ['in'] && $m['rows']['ledger'][0]['local_ledger_type'] === 1 && $m['rows']['ledger'][0]['local_ledger_approver_status'] === 1
    && count($it) === 1 && $it[0]['local_ledger_item_type'] === '1' && $it[0]['local_ledger_item_warehouse_zone'] === 'KBX' && $it[0]['quantity'] == 10, $m);
$m = $K::to_mirror($SITE, $doc('kho:xk:2', 'stock_adjustment', 'posted', [$ln(1, -3, 'KPHU')]), $Z, $BRX);
check('to_mirror xuất kho phụ: vai out loại 2, dòng loại 2 KPHU SL 3 (trị tuyệt đối)', $m && array_column($m['rows']['ledger'], 'role') === ['out'] && $m['rows']['ledger'][0]['local_ledger_type'] === 2
    && $m['rows']['items'][0]['local_ledger_item_type'] === '2' && $m['rows']['items'][0]['local_ledger_item_warehouse_zone'] === 'KPHU' && $m['rows']['items'][0]['quantity'] == 3, $m);
$m = $K::to_mirror($SITE, $doc('erp:kk:3:dc', 'stock_adjustment', 'posted', [$ln(1, 2, 'KKMX'), $ln(2, -1, 'KBX')], 1, null, 'kiem-ke'), $Z, $BRX);
check('to_mirror kiểm kê điều chỉnh hai chiều: vai out (KBX 1) + vai in (KKMX 2)', $m && array_column($m['rows']['ledger'], 'role') === ['out', 'in']
    && count($m['rows']['items']) === 2, $m);
$m = $K::to_mirror($SITE, $doc('erp:kk:3:cl', 'transfer', 'posted', [$ln(1, -1, 'KBX'), $ln(2, 1, 'KTLX')], 1, null, 'kiem-ke'), $Z, $BRX);
check('to_mirror kiểm kê chuyển hàng lỗi sang cách ly: phiếu loại 4 (chuyển kho)', $m && $m['rows']['ledger'][0]['local_ledger_type'] === 4 && $m['rows']['ledger'][1]['local_ledger_type'] === 4, $m);
$m = $K::to_mirror($SITE, $doc('mh:5', 'purchase', 'posted', [$ln(1, 4, ''), $ln(2, 1, 'KLA')], 1, null, 'mua-hang'), $Z, $BRX);
check('kho trống (= kho mặc định kế toán) / mã lạ → dòng không ghi kho (như #62)', $m && $m['rows']['items'][0]['local_ledger_item_warehouse_zone'] === null
    && $m['rows']['items'][1]['local_ledger_item_warehouse_zone'] === null, $m);
foreach (['cancelled', 'reversed', 'draft'] as $s) check("to_mirror chứng từ $s → null", $K::to_mirror($SITE, $doc('kho:nk:9', 'purchase', $s, [$ln(1, 1, 'KBX')]), $Z, $BRX) === null);
check('to_mirror btsoft: / erp:ck: → null (đã có đường khác, không đếm hai lần)', $K::to_mirror($SITE, $doc('btsoft:2:x', 'purchase', 'posted', [$ln(1, 1, 'KBX')]), $Z, $BRX) === null
    && $K::to_mirror($SITE, $doc('erp:ck:7', 'transfer', 'posted', [$ln(1, 1, 'KBX')]), $Z, $BRX) === null);
check('to_mirror dòng chi nhánh khác → bỏ (chỉ dòng của shop)', $K::to_mirror($SITE, $doc('kho:nk:8', 'purchase', 'posted', [$ln(1, 5, 'KBX', 'CNKHAC')]), $Z, $BRX) === null);

/* ---------------- dữ liệu ---------------- */
$staff = g5_user('khophieu_b2', [$SITE => 'tmd_pos_user']);
switch_to_blog($SITE);
$CFG = TGS_Acc_Config::OPTION;
$orig_cfg = TGS_Acc_Site::opt($SITE, $CFG, null);
$orig_net = get_site_option($CFG, null);
$orig_mode = TGS_POS_Site::opt($SITE, 'tgs_pos_source_mode', null);
$orig_state = TGS_Acc_Site::opt($SITE, $K::STATE, null);
$orig_cstate = TGS_Acc_Site::opt($SITE, $C::STATE, null);
$orig_branch = TGS_Acc_Site::opt($SITE, 'tgs_acc_branch_code', null);
$orig_warn = get_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION, null);
$sst = $wpdb->base_prefix . 'tgs_acc_md_sale_setting';
$zt = $wpdb->prefix . 'local_warehouse_zone';
$had_sst = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $sst));
$had_zt = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $zt));
if ($had_sst) $wpdb->query("RENAME TABLE `{$sst}` TO `{$sst}_kpbbak`");
if ($had_zt) $wpdb->query("RENAME TABLE `{$zt}` TO `{$zt}_kpbbak`");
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
if ((string) TGS_Acc_Source::shop_code($SITE) === '') TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', (string) (TGS_POS_React_Shell::branch_code($SITE) ?: 'KPBTEST'));
$BR = strtoupper((string) TGS_Acc_Source::shop_code($SITE));
$BRX = $BR;
wp_clear_scheduled_hook(TGS_POS_Local_Outbox::HOOK);
g5_cleanup_shop();
check('có bảng giá mặc định', g5_seed_shop($SITE) > 0);
check('site thử có mã chi nhánh, cầu nối và vé tgs_pos cùng mã', $BR !== '' && strtoupper((string) TGS_POS_React_Shell::branch_code($SITE)) === $BR, $BR);
$now = current_time('mysql');
$wpdb->insert("{$wpdb->prefix}local_ledger", ['local_ledger_code' => 'G5T-NKBX', 'local_ledger_type' => 1, 'local_ledger_approver_status' => 1, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
$wpdb->insert("{$wpdb->prefix}local_ledger_item", ['local_ledger_id' => (int) $wpdb->insert_id, 'local_product_sku' => 'G5T-SP1', 'local_ledger_item_type' => 1, 'quantity' => 20,
    'local_ledger_item_warehouse_zone' => 'KBX', 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
$wpdb->insert($sst, ['source_code' => 'KPB|pos', 'tenant_ref' => 'KPB', 'scope_type' => 'tenant', 'setting_group' => 'pos', 'return_days' => 3, 'return_cross_shop' => 1,
    'features' => wp_json_encode(['manualPromoAll' => true]), 'payload' => wp_json_encode(['values' => ['returnDays' => 3, 'returnBadWarehouses' => [$BR . '=KTLX']]])]);
$wpdb->insert($sst, ['source_code' => 'KPB|gift:' . $BR, 'tenant_ref' => 'KPB', 'scope_type' => 'branch', 'branch_code' => $BR, 'setting_group' => 'gift_warehouse',
    'sale_warehouse' => 'KBX', 'gift_warehouse' => 'KKMX']);
foreach (['KBX', 'KKMX', 'KTLX', 'KPHU'] as $c) $wpdb->insert($zt, ['zone_code' => $c, 'zone_name' => 'Kho ' . $c, 'is_deleted' => 0]);

$stock = static function ($scope = 'sale') use ($SITE) { foreach (TGS_POS_Doc_Lap_Rest::stock_rows(['G5T-SP1'], $SITE, $scope) as $s) return (float) $s['available']; return null; };
/** Tồn sổ WP theo kho (dòng 1/3 cộng, 2 trừ; phiếu đã duyệt, chưa xoá) — đủ cả kho phụ / cách ly mà màn bán không đọc. */
$byzone = static function () use ($wpdb) {
    $out = [];
    foreach ((array) $wpdb->get_results("SELECT COALESCE(li.local_ledger_item_warehouse_zone, '') AS z, SUM(CASE WHEN li.local_ledger_item_type IN (1,3) THEN li.quantity
        WHEN li.local_ledger_item_type = 2 THEN -li.quantity ELSE 0 END) AS q FROM {$wpdb->prefix}local_ledger_item li JOIN {$wpdb->prefix}local_ledger l ON l.local_ledger_id = li.local_ledger_id
        WHERE li.local_product_sku = 'G5T-SP1' AND li.is_deleted = 0 AND l.is_deleted = 0 AND l.local_ledger_approver_status = 1 GROUP BY z") as $r) {
        $out[(string) $r->z] = (float) $r->q;
    }
    return $out;
};
$read = static function ($scope = 'sale') {
    $t = microtime(true);
    [$st, $d] = g5_rest('GET', '/pos/stock', ['skus' => 'G5T-SP1', 'scope' => $scope]);
    return [$st, $st === 200 ? (float) ($d['data'][0]['available'] ?? -999) : null, microtime(true) - $t];
};
$unthrottle = static function () use ($SITE, $K, $C) {
    foreach ([$K, $C] as $X) TGS_Acc_Site::set($SITE, $X::STATE, array_diff_key((array) TGS_Acc_Site::opt($SITE, $X::STATE, []), ['try_at' => 1, 'fail_until' => 1, 'open' => 1]));
};
$rows_of = static function ($key) use ($wpdb, $K) {
    return (array) $wpdb->get_results($wpdb->prepare("SELECT s.role, s.version, l.local_ledger_id AS lid, l.is_deleted AS ldel, l.local_ledger_type AS ltype, l.local_ledger_source_id AS src,
        li.local_ledger_item_id AS iid, li.local_ledger_item_type AS itype, li.local_ledger_item_warehouse_zone AS zone, li.quantity
        FROM {$wpdb->prefix}tgs_pos_mirror s JOIN {$wpdb->prefix}local_ledger l ON l.local_ledger_id = s.ledger_id
        LEFT JOIN {$wpdb->prefix}local_ledger_item li ON li.local_ledger_id = l.local_ledger_id WHERE s.pg_id = %s ORDER BY s.role DESC, li.local_ledger_item_id", $K::pg_id($key)), ARRAY_A);
};
$cnt = static function () use ($wpdb) { return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}local_ledger WHERE local_ledger_source_id LIKE 'pg:0c0d-%' AND is_deleted = 0"); };
$drop = static function ($prefix) use ($wpdb) {
    foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT pg_id, ledger_id FROM {$wpdb->prefix}tgs_pos_mirror WHERE pg_id LIKE %s", $prefix . '%')) as $r) {
        $mid = (int) $wpdb->get_var($wpdb->prepare("SELECT local_ledger_meta_id FROM {$wpdb->prefix}local_ledger WHERE local_ledger_id = %d", (int) $r->ledger_id));
        if ($mid) $wpdb->delete("{$wpdb->prefix}local_ledger_meta", ['local_ledger_meta_id' => $mid]);
        $wpdb->delete("{$wpdb->prefix}local_ledger_item", ['local_ledger_id' => (int) $r->ledger_id]);
        $wpdb->delete("{$wpdb->prefix}local_ledger", ['local_ledger_id' => (int) $r->ledger_id]);
        $wpdb->delete("{$wpdb->prefix}tgs_pos_mirror", ['pg_id' => (string) $r->pg_id]);
    }
};
$left = -1;

try {
    $flush();
    $connect(true);
    $sso(true);
    g5_mode($SITE, 'local');
    TGS_Acc_Site::del($SITE, $K::STATE);
    TGS_Acc_Site::del($SITE, $C::STATE);
    wp_set_current_user($staff);
    $Z0 = $byzone();
    $S0 = $stock();
    $G0 = $stock('gift');
    check('trước khi chép: sổ WP có 30 không kho + 20 KBX, KKM 0', ($Z0[''] ?? 0) == 30 && ($Z0['KBX'] ?? 0) == 20 && $G0 === 0.0, [$Z0, $S0, $G0]);

    $ctl['stock_docs'] = [
        $doc('kho:nk:1', 'purchase', 'posted', [$ln(1, 10, 'KBX')]),                                                   // phiếu nhập vào kho bán
        $doc('kho:xk:2', 'stock_adjustment', 'posted', [$ln(1, -3, 'KPHU')]),                                          // phiếu xuất từ kho phụ
        $doc('erp:kk:3:dc', 'stock_adjustment', 'posted', [$ln(1, 2, 'KKMX'), $ln(2, -1, 'KBX')], 1, null, 'kiem-ke'), // kiểm kê: KKM thừa 2, KBX thiếu 1
        $doc('mh:5', 'purchase', 'posted', [$ln(1, 4, '')], 1, null, 'mua-hang'),                                      // mua hàng, kho mặc định
        $doc('kho:nk:4', 'purchase', 'cancelled', [$ln(1, 7, 'KBX')]),                                                 // đã huỷ: không chép
        $doc('btsoft:' . $SITE . ':nk:9', 'purchase', 'posted', [$ln(1, 100, 'KBX')]),                                 // chứng từ WP gửi lên (máy kế toán thật không trả; phòng xa)
        $doc('erp:ck:77', 'transfer', 'posted', [$ln(1, -6, 'KBX'), $ln(2, 6, 'KKMX')]),                               // KHO01 (đi đường TGS_Acc_Kho_Chuyen_Local)
        $doc('kho:nk:6', 'purchase', 'posted', [$ln(1, 50, 'KBX', 'CNKHAC')], 1, null, 'kho', 'CNKHAC'),               // chi nhánh khác: máy kế toán không trả
    ];
    // KHO01 thật của chi nhánh cùng lúc: phiếu 77 kho bán → KKM 6 (đường chuyển kho, không phải lớp này).
    $ctl['transfers'] = [['id' => '77', 'docNo' => 'G5T-KC77', 'docDate' => current_time('Y-m-d'), 'fromBranchCode' => $BR, 'toBranchCode' => $BR, 'fromWarehouse' => 'KBX', 'toWarehouse' => 'KKMX',
        'status' => 'received', 'receivedDate' => current_time('Y-m-d'), 'lines' => [['lineKey' => '1', 'sku' => 'G5T-SP1', 'name' => 'Sữa thử', 'unit' => 'Hộp', 'qty' => 6, 'receivedQty' => 6]]]];
    $put();
    $n0 = count($pcalls());
    [$st, $g] = $read('gift');
    $pc = array_slice($pcalls(), $n0);
    $ss = array_values(array_filter($ssos(), static function ($c) { return ($c['sso']['perms'] ?? null) === ['mua-hang:stock-ledger-read']; }));
    $sess = $ss ? end($ss) : null;
    check('máy bán đọc tồn → cầu nối kéo sổ kho theo chứng từ một lần, bằng PHIÊN (Bearer, không khoá website), branchCodes = chi nhánh shop, đủ 4 nguồn', $st === 200 && count($pc) === 1
        && $pc[0]['auth'] === 'bearer' && strtoupper((string) ($pc[0]['q']['branchCodes'] ?? '')) === $BR && ($pc[0]['q']['sources'] ?? '') === 'kho,kiem-ke,xuat-dieu-chinh,mua-hang'
        && !empty($pc[0]['q']['from']) && !empty($pc[0]['q']['to']), [$st, $pc]);
    check('vé đổi phiên thu hẹp về ĐÚNG mua-hang:stock-ledger-read (quyền vé thu ngân đã có), gắn chi nhánh, người = thu ngân đang đọc', $sess
        && strtoupper((string) $sess['sso']['branch_code']) === $BR && (int) $sess['sso']['wp_user_id'] === $staff, $sess);
    $Z1 = $byzone();
    check('tồn theo kho sau chép: KBX 20 + 10 (nhập) − 1 (kiểm kê) − 6 (KHO01) = 23; KKMX 2 (kiểm kê) + 6 (KHO01) = 8; KPHU −3; không kho 30 + 4 (mua hàng) = 34',
        ($Z1['KBX'] ?? 0) == 23 && ($Z1['KKMX'] ?? 0) == 8 && ($Z1['KPHU'] ?? 0) == -3 && ($Z1[''] ?? 0) == 34, $Z1);
    check('tồn quà ngay trong lượt đọc đó = 8 (KKM: kiểm kê 2 + KHO01 6)', $g === 8.0, $g);
    check('tồn bán = ' . $S0 . ' + 10 − 1 − 6 + 4 (kho phụ không vào tồn bán)', $stock() === $S0 + 7.0, [$S0, $stock()]);
    $r1 = $rows_of('kho:nk:1');
    check('kho:nk:1: phiếu nhập loại 1, dòng loại 1 KBX 10, nguồn pg:0c0d- (cầu nối không gửi ngược)', count($r1) === 1 && $r1[0]['role'] === 'in' && (int) $r1[0]['ltype'] === 1
        && $r1[0]['itype'] == 1 && $r1[0]['zone'] === 'KBX' && $r1[0]['quantity'] == 10 && strpos((string) $r1[0]['src'], 'pg:0c0d-') === 0, $r1);
    $r2 = $rows_of('kho:xk:2');
    check('kho:xk:2: phiếu xuất loại 2, dòng loại 2 KPHU 3', count($r2) === 1 && $r2[0]['role'] === 'out' && (int) $r2[0]['ltype'] === 2 && $r2[0]['itype'] == 2 && $r2[0]['zone'] === 'KPHU' && $r2[0]['quantity'] == 3, $r2);
    $r3 = $rows_of('erp:kk:3:dc');
    check('erp:kk:3:dc: vai out (KBX 1, loại 2) + vai in (KKMX 2, loại 1)', count($r3) === 2 && $r3[0]['role'] === 'out' && $r3[0]['zone'] === 'KBX' && $r3[0]['quantity'] == 1
        && $r3[1]['role'] === 'in' && $r3[1]['zone'] === 'KKMX' && $r3[1]['quantity'] == 2, $r3);
    check('huỷ (kho:nk:4) / btsoft: / erp:ck: / chi nhánh khác → không chép bằng lớp này', !$rows_of('kho:nk:4') && !$rows_of('btsoft:' . $SITE . ':nk:9') && !$rows_of('erp:ck:77') && !$rows_of('kho:nk:6'));
    check('KHO01 77 chỉ một bản sao (đường chuyển kho pg:0c01-, không trùng)', (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT pg_id) FROM {$wpdb->prefix}tgs_pos_mirror WHERE pg_id = %s", $C::pg_id('77'))) === 1);
    $last = TGS_Acc_Site::opt($SITE, $K::STATE, [])['last'] ?? [];
    check('tóm tắt lượt kéo: 7 chứng từ (chi nhánh khác không về), 2 ngoài lớp (btsoft:, erp:ck:), 4 ghi, 1 không đổi (huỷ chưa có bản sao)', ($last['fetched'] ?? 0) === 7 && $last['foreign'] === 2
        && $last['applied'] === 4 && $last['unchanged'] === 1 && $last['ok'] === true, $last);
    check('bản sao chép về KHÔNG vào hàng gửi kế toán (TGS_Acc_Source::not_mirror_sql loại pg:)', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}local_ledger l WHERE l.local_ledger_source_id LIKE 'pg:0c0d-%'"
        . TGS_Acc_Source::not_mirror_sql($wpdb->prefix . 'local_ledger', 'l')) === 0);
    $n1 = count($pcalls());
    $read('gift');
    $read();
    check('đọc lại trong 15 giây → không gọi kế toán thêm (giãn cách)', count($pcalls()) === $n1);

    // Chạy lại / sửa / huỷ.
    $p = $K::pull($SITE, ['user' => $staff]);
    check('kéo lại không đổi → 0 ghi, bản sao giữ nguyên', $p['ok'] && $p['applied'] === 0 && $p['unchanged'] === 5 && $rows_of('kho:nk:1') === $r1, $p);
    $ctl['stock_docs'][0] = $doc('kho:nk:1', 'purchase', 'posted', [$ln(1, 12, 'KBX')], 2);
    $put();
    $p = $K::pull($SITE, ['user' => $staff]);
    $r1b = $rows_of('kho:nk:1');
    check('sửa kho:nk:1 (10 → 12, bản số 2) → ghi đè TẠI CHỖ: cùng id phiếu / id dòng, bản sao +1, SL 12', $p['applied'] === 1 && array_column($r1b, 'lid') === array_column($r1, 'lid')
        && array_column($r1b, 'iid') === array_column($r1, 'iid') && (int) $r1b[0]['version'] === (int) $r1[0]['version'] + 1 && $r1b[0]['quantity'] == 12, [$r1, $r1b]);
    check('KBX +2', ($byzone()['KBX'] ?? 0) == 25, $byzone());
    $ctl['stock_docs'][2] = $doc('erp:kk:3:dc', 'stock_adjustment', 'posted', [$ln(1, 2, 'KKMX')], 2, null, 'kiem-ke');
    $put();
    $p = $K::pull($SITE, ['user' => $staff]);
    $r3b = $rows_of('erp:kk:3:dc');
    check('sửa kiểm kê bỏ dòng KBX → vai out thôi trừ (xoá mềm), vai in giữ; KBX trả lại 1', $p['applied'] === 1 && count($r3b) === 1 && $r3b[0]['role'] === 'in' && ($byzone()['KBX'] ?? 0) == 26, [$r3b, $byzone()]);
    $ctl['stock_docs'][0]['status'] = 'cancelled';
    $ctl['stock_docs'][0]['lines'] = [];
    $put();
    $p = $K::pull($SITE, ['user' => $staff]);
    $r1c = $rows_of('kho:nk:1');
    check('huỷ kho:nk:1 → xoá mềm bản sao (1 removed), KBX trừ lại 12', $p['removed'] === 1 && $r1c && (int) $r1c[0]['ldel'] === 1 && ($byzone()['KBX'] ?? 0) == 14, [$p, $r1c, $byzone()]);
    $p = $K::pull($SITE, ['user' => $staff]);
    check('kéo lại sau huỷ → không đổi (không xoá lặp)', $p['removed'] === 0 && $p['applied'] === 0, $p);
    $ctl['stock_docs'][0] = $doc('kho:nk:1', 'purchase', 'posted', [$ln(1, 12, 'KBX')], 3);
    $put();
    $p = $K::pull($SITE, ['user' => $staff]);
    $r1d = $rows_of('kho:nk:1');
    check('ghi sổ lại sau huỷ (bản số 3) → bản sao sống lại tại chỗ, KBX 26', $p['applied'] === 1 && (int) $r1d[0]['ldel'] === 0 && $r1d[0]['lid'] === $r1[0]['lid'] && ($byzone()['KBX'] ?? 0) == 26, [$r1d, $byzone()]);

    // Kế toán lỗi / chậm: màn bán không chậm.
    $ctl['stock_docs_mode'] = 'e500';
    $put();
    $unthrottle();
    [$st, $g] = $read('gift');
    $st8 = TGS_Acc_Site::opt($SITE, $K::STATE, []);
    check('kế toán 500 → đọc tồn vẫn 200 (số đang có), cầu nối nghỉ 2 phút', $st === 200 && $g === 8.0 && (int) ($st8['fail_until'] ?? 0) > time() + 60, [$st, $g, $st8]);
    $n2 = count($pcalls());
    TGS_Acc_Site::set($SITE, $K::STATE, ['try_at' => 0] + $st8);
    $read('gift');
    check('trong lúc nghỉ → không gọi kế toán', count($pcalls()) === $n2);
    $idle = static function () use ($STUB) { wp_remote_get($STUB . '/rang-khong', ['timeout' => 15]); };
    $ctl['stock_docs_mode'] = 'slow';
    $ctl['slow'] = 8;
    $put();
    $unthrottle();
    [$st, , $dt] = $read();
    check('kế toán treo 8 giây → đọc tồn trả trong ≤ 5 giây (chờ tối đa 3 giây), 200', $st === 200 && $dt < 5.0, [$st, round($dt, 2)]);
    $idle();
    $ctl['transfers_mode'] = 'slow';
    $put();
    $unthrottle();
    $n3 = count($pcalls());
    [$st, , $dt] = $read();
    check('cả KHO01 và sổ kho cùng treo → đọc tồn vẫn ≤ 5 giây (KHO01 vừa lỗi thì không gọi sổ kho trong lượt đó)', $st === 200 && $dt < 5.0 && count($pcalls()) === $n3, [$st, round($dt, 2)]);
    $idle();
    $ctl['transfers_mode'] = 'ok';
    $ctl['stock_docs_mode'] = 'ok';
    $put();
    $unthrottle();

    g5_mode($SITE, 'ketoan');
    $n4 = count($pcalls());
    $p = $K::pull($SITE, ['user' => $staff]);
    check('shop ketoan → bỏ qua (not_local), không gọi kế toán', ($p['skipped_reason'] ?? '') === 'not_local' && count($pcalls()) === $n4, $p);
    g5_mode($SITE, 'local');
    $connect(false);
    $p = $K::pull($SITE, ['user' => $staff]);
    check('chưa nối kế toán → bỏ qua (not_connected)', !TGS_Acc_Config::ready_for($SITE) ? ($p['skipped_reason'] ?? '') === 'not_connected' : true, $p);
    $connect(true);

    // Chép bù (wp tgs-acc kho-phieu-pull): mặc định chạy thử chỉ đếm; --apply ghi; chạy lại không trùng.
    $drop('0c0d-');
    $ctl['stock_docs'][] = $doc('xuat-dieu-chinh:8', 'stock_adjustment', 'posted', [$ln(1, -2, 'KBX')], 1, gmdate('Y-m-d', strtotime(current_time('Y-m-d') . ' -20 days')), 'xuat-dieu-chinh');
    $put();
    $p = $K::pull($SITE, ['user' => $staff, 'dry' => true, 'from' => gmdate('Y-m-d', strtotime('-30 days'))]);
    check('chạy thử: đếm 5 chứng từ sẽ ghi (có XĐC 20 ngày trước), KHÔNG ghi gì', $p['dry'] && $p['applied'] === 5 && $cnt() === 0, $p);
    $p = $K::pull($SITE, ['user' => $staff, 'from' => gmdate('Y-m-d', strtotime('-30 days'))]);
    check('--apply: ghi 5 chứng từ (5 phiếu sổ)', $p['applied'] === 5 && $cnt() === 5, $p);
    $p = $K::pull($SITE, ['user' => $staff, 'from' => gmdate('Y-m-d', strtotime('-30 days'))]);
    check('chạy lại: 0 ghi, vẫn 5 phiếu sổ (idempotent)', $p['applied'] === 0 && $cnt() === 5, $p);
    check('lịch mỗi giờ + móc đọc tồn + móc đối soát hằng đêm đã gắn', (bool) has_action('tgs_pos_local_pull_stock_docs', [$K, 'on_stock_read'])
        && (bool) has_action('tgs_pos_local_reconcile_bh10_sweep', [$K, 'nightly']) && (bool) has_action($K::CRON, [$K, 'hourly']));
} finally {
    $flush();
    $drop('0c0d-');
    $drop($C::pg_id('77'));
    g5_cleanup_shop();
    $wpdb->query("DROP TABLE IF EXISTS `{$sst}`");
    $wpdb->query("DROP TABLE IF EXISTS `{$zt}`");
    if ($had_sst) $wpdb->query("RENAME TABLE `{$sst}_kpbbak` TO `{$sst}`");
    if ($had_zt) $wpdb->query("RENAME TABLE `{$zt}_kpbbak` TO `{$zt}`");
    wp_clear_scheduled_hook(TGS_POS_Local_Outbox::HOOK);
    $orig_state === null ? TGS_Acc_Site::del($SITE, $K::STATE) : TGS_Acc_Site::set($SITE, $K::STATE, $orig_state);
    $orig_cstate === null ? TGS_Acc_Site::del($SITE, $C::STATE) : TGS_Acc_Site::set($SITE, $C::STATE, $orig_cstate);
    $orig_branch === null ? TGS_Acc_Site::del($SITE, 'tgs_acc_branch_code') : TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', $orig_branch);
    $orig_cfg === null ? TGS_Acc_Site::del($SITE, $CFG) : TGS_Acc_Site::set($SITE, $CFG, $orig_cfg);
    $orig_net === null ? delete_site_option($CFG) : update_site_option($CFG, $orig_net);
    $orig_warn === null ? delete_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION) : update_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION, $orig_warn);
    g5_mode($SITE, $orig_mode);
    $left = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}local_ledger WHERE local_ledger_code LIKE 'G5T%' OR local_ledger_source_id LIKE 'pg:0c0d-%' OR local_ledger_source_id LIKE 'pg:0c01-%'");
    restore_current_blog();
    require_once ABSPATH . 'wp-admin/includes/ms.php';
    wpmu_delete_user($staff);
    $ctl = [];
    $put();
}
check('dọn: không còn phiếu thử / bản sao, trả lại cấu hình kết nối', $left === 0 && TGS_Acc_Site::opt($SITE, $CFG, null) === $orig_cfg && get_site_option($CFG, null) === $orig_net, "left=$left");
g5_done();
