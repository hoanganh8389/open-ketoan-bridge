<?php
/**
 * Nhiều kho — phiếu chuyển kho KHO01 GIỮA HAI CHI NHÁNH (kế toán lập) về sổ WP của shop local (TGS_Acc_Kho_Chuyen_Local, chốt anh Hoàng
 * 26/12/2026). Mỗi shop chỉ ghi đầu của mình: shop xuất ghi đầu xuất (kho xuất) khi đã duyệt xuất; shop nhận ghi đầu nhận (kho nhập) theo SL
 * thực nhận. Chạy trên WordPress multisite TẠM có tgs_pos (tồn nhiều kho) + cầu nối, site A = POS_SITE (2, nhiều kho), site B = POS_OTHER_SITE
 * (3, một kho). Danh sách phiếu truyền thẳng (o.rows) thay cho lượt gọi kế toán — đường đọc bằng phiên thu ngân đã kiểm ở
 * kho-chuyen-noi-bo-wp-test.php (phiếu 102 / 106).
 *
 *   POS_SECURITY_DISPOSABLE=1 php wp-content/plugins/open-ketoan-bridge/tests/kho-chuyen-lien-cn-wp-test.php
 *
 * Kiểm: A(local) → B(local); A(local) → B(ketoan); nhận dở / nhận nhiều lần; huỷ sau khi xuất; từ chối; bỏ nhận; sửa SL (điều chỉnh: giữ bản
 * sao tới khi duyệt); biên bản giao thiếu giảm đầu xuất, biên bản mất ở kho nhận ròng 0; phiếu chờ nhận cũ vẫn được kéo lại; phiếu trả kiểu cũ
 * (NT-KHO-014) không trừ hai lần; không trùng chuyển kho mạng tsm; phiếu nội bộ chi nhánh như cũ; shop ketoan không đổi.
 */
// [2026-12-26 Võ Hoàng] Nhiều kho — kiểm chép KHO01 giữa hai chi nhánh về sổ WP đúng đầu (đóng góp)
if (PHP_SAPI !== 'cli') exit;
$lib = dirname(__DIR__, 2) . '/tgs_pos/tests/g5-test-lib.php';
if (!is_file($lib)) { fwrite(STDERR, "Cần tgs_pos có tests/g5-test-lib.php.\n"); exit(2); }
require $lib;
$A = (int) (getenv('POS_SITE') ?: 2);
$B = (int) (getenv('POS_OTHER_SITE') ?: 3);
if (!class_exists('TGS_Acc_Kho_Chuyen_Local') || !class_exists('TGS_Acc_Ketoan_Session') || !method_exists('TGS_POS_Doc_Lap_Rest', 'transfer_net') || !get_site($A) || !get_site($B)) {
    fwrite(STDERR, "Cần cầu nối có TGS_Acc_Kho_Chuyen_Local + tgs_pos có tồn chuyển kho theo kho + site $A, $B.\n");
    exit(2);
}
$K = 'TGS_Acc_Kho_Chuyen_Local';
global $wpdb;
$CFG = TGS_Acc_Config::OPTION;
// A nhiều kho: cài đặt kho đọc theo mã chi nhánh của vé máy bán → mã chi nhánh cầu nối của A đặt trùng mã đó.
$BRA = strtoupper((string) (class_exists('TGS_POS_React_Shell') ? TGS_POS_React_Shell::branch_code($A) : '')) ?: 'LCNA';
$BRB = $BRA === 'LCNB' ? 'LCNC' : 'LCNB';
$orig = [];
foreach ([$A, $B] as $s) {
    $orig[$s] = ['cfg' => TGS_Acc_Site::opt($s, $CFG, null), 'mode' => TGS_POS_Site::opt($s, 'tgs_pos_source_mode', null), 'state' => TGS_Acc_Site::opt($s, $K::STATE, null),
        'branch' => TGS_Acc_Site::opt($s, 'tgs_acc_branch_code', null)];
}
$orig_net = get_site_option($CFG, null);
$IDS = [];
$GTS = [];
$now = current_time('mysql');
$today = current_time('Y-m-d');

$tv = static function ($id, $status, $fb, $fw, $tb, $tw, array $lines, array $extra = []) use ($today, &$IDS) {
    $IDS[(string) $id] = true;
    return $extra + ['id' => (string) $id, 'docNo' => 'G5T-LC' . $id, 'docDate' => $today, 'fromBranchCode' => $fb, 'fromWarehouse' => $fw, 'toBranchCode' => $tb, 'toWarehouse' => $tw,
        'status' => $status, 'lines' => $lines, 'receivedDate' => in_array($status, ['received', 'receiving'], true) ? $today : null, 'receipts' => []];
};
$ln = static function ($key, $qty, $got = null) { return ['lineKey' => (string) $key, 'sku' => 'G5T-SP1', 'name' => 'Sữa thử', 'unit' => 'Hộp', 'qty' => $qty] + ($got !== null ? ['receivedQty' => $got] : []); };
$in_blog = static function ($s, callable $f) { switch_to_blog($s); try { return $f(); } finally { restore_current_blog(); } };
$stock = static function ($s, $scope = 'sale') use ($in_blog) {
    return $in_blog($s, static function () use ($s, $scope) { foreach (TGS_POS_Doc_Lap_Rest::stock_rows(['G5T-SP1'], $s, $scope) as $r) return (float) $r['available']; return null; });
};
$pull = static function ($s, array $rows, array $o = []) use ($K, $in_blog) { return $in_blog($s, static function () use ($K, $s, $rows, $o) { return $K::pull($s, ['rows' => $rows] + $o); }); };
$rows_of = static function ($s, $id) use ($wpdb, $K) {
    $p = $wpdb->get_blog_prefix($s);
    return (array) $wpdb->get_results($wpdb->prepare("SELECT s.role, s.version, l.local_ledger_id AS lid, l.is_deleted AS ldel, l.local_ledger_type AS ltype,
        li.local_ledger_item_type AS itype, li.local_ledger_item_warehouse_zone AS zone, li.quantity
        FROM {$p}tgs_pos_mirror s JOIN {$p}local_ledger l ON l.local_ledger_id = s.ledger_id
        LEFT JOIN {$p}local_ledger_item li ON li.local_ledger_id = l.local_ledger_id WHERE s.pg_id = %s ORDER BY s.role DESC, li.local_ledger_item_id", $K::pg_id($id)), ARRAY_A);
};
$live = static function ($s, $id) use ($rows_of) { return array_values(array_filter($rows_of($s, $id), static function ($r) { return (int) $r['ldel'] === 0; })); };
$cleanup = static function () use ($wpdb, $K, $A, $B, &$IDS, &$GTS) {
    foreach ([$A, $B] as $s) {
        $p = $wpdb->get_blog_prefix($s);
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $p . 'tgs_pos_mirror')) !== $p . 'tgs_pos_mirror') continue;
        foreach (array_keys($IDS) as $i) {
            foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT ledger_id FROM {$p}tgs_pos_mirror WHERE pg_id = %s", $K::pg_id($i))) as $lid) {
                $mid = (int) $wpdb->get_var($wpdb->prepare("SELECT local_ledger_meta_id FROM {$p}local_ledger WHERE local_ledger_id = %d", (int) $lid));
                if ($mid) $wpdb->delete("{$p}local_ledger_meta", ['local_ledger_meta_id' => $mid]);
                $wpdb->delete("{$p}local_ledger_item", ['local_ledger_id' => (int) $lid]);
                $wpdb->delete("{$p}local_ledger", ['local_ledger_id' => (int) $lid]);
            }
            $wpdb->delete("{$p}tgs_pos_mirror", ['pg_id' => $K::pg_id($i)]);
        }
    }
    if ($GTS && class_exists('TGS_Global_Transfer')) {
        $in = implode(',', array_map('intval', $GTS));
        $wpdb->query('DELETE FROM ' . TGS_Global_Transfer::item_table() . " WHERE transfer_id IN ({$in})");
        $wpdb->query('DELETE FROM ' . TGS_Global_Transfer::table() . " WHERE transfer_id IN ({$in})");
    }
};

/* ---------------- hàm thuần ---------------- */
$Z = ['KBA' => 'KBA', 'KKMA' => 'KKMA'];
$m = $K::to_mirror($A, $tv(1, 'received', $BRA, 'KBA', $BRB, '', [$ln(1, 5, 5)]), $Z, ['out']);
check('to_mirror shop xuất (giữa hai chi nhánh): chỉ đầu xuất loại 2 kho xuất, ghi chú hai chi nhánh', $m && array_column($m['rows']['ledger'], 'role') === ['out']
    && count($m['rows']['items']) === 1 && $m['rows']['items'][0]['local_ledger_item_type'] === '2' && $m['rows']['items'][0]['local_ledger_item_warehouse_zone'] === 'KBA'
    && strpos($m['rows']['ledger'][0]['local_ledger_note'], $BRA) !== false && strpos($m['rows']['ledger'][0]['local_ledger_note'], $BRB) !== false, $m);
$m = $K::to_mirror($B, $tv(1, 'shipped', $BRA, 'KBA', $BRB, '', [$ln(1, 5)]), $Z, ['in']);
check('to_mirror shop nhận, phiếu mới duyệt xuất (đang đi đường) → null (chưa vào kho nhận)', $m === null, $m);
$m = $K::to_mirror($B, $tv(1, 'receiving', $BRA, 'KBA', $BRB, '', [$ln(1, 5, 2)]), $Z, ['in']);
check('to_mirror shop nhận, nhận dở 2/5 → chỉ đầu nhận loại 1 SL 2, ngày nhận', $m && array_column($m['rows']['ledger'], 'role') === ['in'] && $m['rows']['items'][0]['quantity'] == 2
    && $m['rows']['items'][0]['local_ledger_item_type'] === '1', $m);
$st = $tv(1, 'received', $BRA, 'KBA', $BRB, '', [$ln(1, 10, 6)], ['receipts' => [
    ['n' => 1, 'kind' => 'receipt', 'lines' => [['lineKey' => '1', 'qty' => 6]]],
    ['n' => 2, 'kind' => 'settle', 'lines' => [['lineKey' => '1', 'qty' => 3, 'cause' => 'sender_short'], ['lineKey' => '1', 'qty' => 1, 'cause' => 'lost', 'purposeCode' => 'MAT']]],
]]);
$mo = $K::to_mirror($A, $st, $Z, ['out']);
$mi = $K::to_mirror($B, $st, $Z, ['in']);
check('biên bản: giao thiếu 3 → đầu xuất 10 − 3 = 7; mất 1 ở kho nhận (nhận rồi giảm cùng ngày, ròng 0) → đầu nhận 6', $mo && $mo['rows']['items'][0]['quantity'] == 7
    && $mi && $mi['rows']['items'][0]['quantity'] == 6, [$mo, $mi]);
$m = $K::to_mirror($B, $tv(1, 'received', $BRA, 'KBA', $BRB, '', [$ln(1, 10, 7)]), $Z, ['in'], ['1' => 3]);
check('phiếu nhận một lần kiểu cũ (NT-KHO-014) có phiếu trả 3: sổ kế toán nhận đủ 10 → đầu nhận 7 + 3 = 10 (phiếu trả chép riêng)', $m && $m['rows']['items'][0]['quantity'] == 10, $m);

/* ---------------- dữ liệu ---------------- */
$staff = g5_user('khochuyen_lcn', [$A => 'tmd_pos_user', $B => 'tmd_pos_user']);
$sst = $wpdb->base_prefix . 'tgs_acc_md_sale_setting';
$zt = $wpdb->get_blog_prefix($A) . 'local_warehouse_zone';
$had_sst = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $sst));
$had_zt = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $zt));
if ($had_sst) $wpdb->query("RENAME TABLE `{$sst}` TO `{$sst}_lcnbak`");
if ($had_zt) $wpdb->query("RENAME TABLE `{$zt}` TO `{$zt}_lcnbak`");
$wpdb->query("CREATE TABLE `{$sst}` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, source VARCHAR(16) NOT NULL DEFAULT 'ketoan', source_code VARCHAR(191) NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1, content_hash CHAR(64) NOT NULL DEFAULT '', tenant_ref VARCHAR(64) NOT NULL DEFAULT '', scope_type VARCHAR(8) NOT NULL DEFAULT '',
    branch_code VARCHAR(32) NOT NULL DEFAULT '', setting_group VARCHAR(32) NOT NULL DEFAULT '', return_days INT NULL, return_cross_shop TINYINT(1) NULL, features TEXT NULL,
    sale_warehouse VARCHAR(32) NULL, gift_warehouse VARCHAR(32) NULL, gift_issue VARCHAR(255) NULL, payload LONGTEXT NULL, is_deleted TINYINT(1) NOT NULL DEFAULT 0,
    deleted_at DATETIME NULL, created_at DATETIME NULL, updated_at DATETIME NULL, pulled_at DATETIME NULL, PRIMARY KEY (id), UNIQUE KEY source_code (source, source_code)) " . $wpdb->get_charset_collate());
$wpdb->query("CREATE TABLE `{$zt}` (id BIGINT NOT NULL AUTO_INCREMENT, zone_code VARCHAR(50) NOT NULL, zone_name VARCHAR(255) NULL, sort_order INT DEFAULT 0,
    is_deleted TINYINT DEFAULT 0, created_at DATETIME NULL, updated_at DATETIME NULL, deleted_at DATETIME NULL, user_id BIGINT NULL, PRIMARY KEY (id), UNIQUE KEY uq_zone_code (zone_code)) " . $wpdb->get_charset_collate());
$wpdb->insert($sst, ['source_code' => 'LCN|pos', 'tenant_ref' => 'LCN', 'scope_type' => 'tenant', 'setting_group' => 'pos', 'return_days' => 3, 'return_cross_shop' => 1,
    'features' => wp_json_encode(['manualPromoAll' => true]), 'payload' => wp_json_encode(['values' => ['returnDays' => 3]])]);
$wpdb->insert($sst, ['source_code' => 'LCN|gift:' . $BRA, 'tenant_ref' => 'LCN', 'scope_type' => 'branch', 'branch_code' => $BRA, 'setting_group' => 'gift_warehouse',
    'sale_warehouse' => 'KBA', 'gift_warehouse' => 'KKMA']);
foreach (['KBA', 'KKMA'] as $c) $wpdb->insert($zt, ['zone_code' => $c, 'zone_name' => 'Kho ' . $c, 'is_deleted' => 0]);

$left = -1;
try {
    update_site_option($CFG, (is_array($orig_net) ? $orig_net : []) + ['sso_secret' => 'khoa-thu-lcn-0123456789abcdef']);
    foreach ([$A => $BRA, $B => $BRB] as $s => $br) {
        TGS_Acc_Site::set($s, $CFG, (is_array($orig[$s]['cfg']) ? $orig[$s]['cfg'] : []) + ['url' => 'http://127.0.0.1:9', 'key' => 'kt_lcn_khong_that']);
        TGS_Acc_Site::set($s, 'tgs_acc_branch_code', $br);
        TGS_Acc_Site::del($s, $K::STATE);
        g5_mode($s, 'local');
        $in_blog($s, static function () { g5_cleanup_shop(); });
    }
    $in_blog($A, static function () use ($A) { g5_seed_shop($A); });
    check('hai shop local đã nối, đúng mã chi nhánh của cầu nối', strtoupper((string) TGS_Acc_Source::shop_code($A)) === $BRA && strtoupper((string) TGS_Acc_Source::shop_code($B)) === $BRB
        && TGS_Acc_Config::ready_for($A) && TGS_Acc_Config::ready_for($B) && TGS_Acc_Ketoan_Session::available());
    $seed = static function ($s, $qty, $zone) use ($wpdb, $now, $in_blog) {
        $in_blog($s, static function () use ($wpdb, $now, $qty, $zone) {
            $wpdb->insert("{$wpdb->prefix}local_ledger", ['local_ledger_code' => 'G5T-NLCN', 'local_ledger_type' => 1, 'local_ledger_approver_status' => 1, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
            $wpdb->insert("{$wpdb->prefix}local_ledger_item", ['local_ledger_id' => (int) $wpdb->insert_id, 'local_product_sku' => 'G5T-SP1', 'local_ledger_item_type' => 1, 'quantity' => $qty,
                'local_ledger_item_warehouse_zone' => $zone, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
        });
    };
    $seed($A, 40, 'KBA');
    $seed($B, 10, null);
    $GA = $in_blog($A, static function () use ($A) { return (float) (TGS_POS_Doc_Lap_Rest::transfer_net($A, ['G5T-SP1'], TGS_POS_Doc_Lap_Rest::warehouse_scope($A))['G5T-SP1'] ?? 0); });
    $GB = $in_blog($B, static function () use ($B) { return (float) (TGS_POS_Doc_Lap_Rest::transfer_net($B, ['G5T-SP1'], null)['G5T-SP1'] ?? 0); });
    $A0 = 30 + 40 + $GA; // g5_seed_shop: 30 không ghi kho (= kho bán) + 40 nhập KBA
    $B0 = 10 + $GB;
    check("trước: A (nhiều kho) bán $A0, B (một kho) $B0", $stock($A) === $A0 && $stock($B) === $B0, [$stock($A), $stock($B)]);

    // 1. A(local) → B(local): duyệt xuất → A trừ; B chưa đổi (đang đi đường).
    $docs = [$tv(201, 'shipped', $BRA, 'KBA', $BRB, '', [$ln(1, 8)])];
    $pa = $pull($A, $docs);
    $pb = $pull($B, $docs);
    check('A→B duyệt xuất: A ghi đầu xuất (1 phiếu giữa hai chi nhánh, chiều xuất); B chưa ghi (đang đi đường)', $pa['ok'] && $pa['cross_out'] === 1 && $pa['applied'] === 1
        && $pb['ok'] && $pb['cross_in'] === 1 && $pb['applied'] === 0 && $pb['unchanged'] === 1, [$pa, $pb]);
    $r = $live($A, 201);
    check('A: chỉ đầu xuất loại 2, kho KBA, SL 8, phiếu loại 4', count($r) === 1 && $r[0]['role'] === 'out' && $r[0]['itype'] == 2 && $r[0]['zone'] === 'KBA' && $r[0]['quantity'] == 8
        && (int) $r[0]['ltype'] === 4, $r);
    check('tồn: A ' . ($A0 - 8) . " (giảm 8), B $B0 (chưa nhận)", $stock($A) === $A0 - 8.0 && $stock($B) === $B0 && !$rows_of($B, 201), [$stock($A), $stock($B)]);
    check('phiếu chờ nhận được nhớ để kéo lại (state.open) ở cả hai shop', isset(TGS_Acc_Site::opt($A, $K::STATE, [])['open']['201']) && isset(TGS_Acc_Site::opt($B, $K::STATE, [])['open']['201']));

    // 2. Nhận dở 3/8 → B +3; A không đổi. Ngày chứng từ đã cũ 10 ngày: cửa sổ 3 ngày vẫn phủ nhờ state.open.
    $old = gmdate('Y-m-d', strtotime($today . ' -10 days'));
    TGS_Acc_Site::set($B, $K::STATE, ['open' => ['201' => $old]] + (array) TGS_Acc_Site::opt($B, $K::STATE, []));
    $docs = [$tv(201, 'receiving', $BRA, 'KBA', $BRB, '', [$ln(1, 8, 3)], ['docDate' => $old])];
    $pb = $pull($B, $docs, ['from' => gmdate('Y-m-d', strtotime($today . ' -3 days')), 'to' => $today]);
    check('phiếu chờ nhận ngày cũ (−10 ngày): lượt kéo 3 ngày tự mở cửa sổ về ngày phiếu', $pb['from'] === $old && $pb['applied'] === 1, $pb);
    $pa = $pull($A, $docs);
    $r = $live($B, 201);
    check('nhận dở 3/8: B chỉ đầu nhận loại 1 SL 3 (kho không ghi — shop một kho); A không đổi (băm trùng hoặc ghi lại cùng số)', count($r) === 1 && $r[0]['role'] === 'in'
        && $r[0]['itype'] == 1 && $r[0]['quantity'] == 3 && $stock($A) === $A0 - 8.0, [$r, $pa]);
    check('tồn B = ' . ($B0 + 3), $stock($B) === $B0 + 3.0, $stock($B));
    // 3. Nhận nốt 5 (nhận nhiều lần) → B 8; hết chờ → bỏ khỏi state.open.
    $docs = [$tv(201, 'received', $BRA, 'KBA', $BRB, '', [$ln(1, 8, 8)])];
    $pull($A, $docs);
    $pull($B, $docs);
    $rb = $live($B, 201);
    check('nhận đủ: B đầu nhận 8 (ghi đè tại chỗ, cùng id phiếu), tồn B ' . ($B0 + 8) . ', A ' . ($A0 - 8), count($rb) === 1 && $rb[0]['quantity'] == 8 && $rb[0]['lid'] === $r[0]['lid']
        && $stock($B) === $B0 + 8.0 && $stock($A) === $A0 - 8.0, [$rb, $stock($B), $stock($A)]);
    check('tổng hai shop không đổi sau khi nhận đủ (' . ($A0 + $B0) . ')', $stock($A) + $stock($B) === $A0 + $B0);
    check('nhận đủ → bỏ khỏi state.open', !isset(TGS_Acc_Site::opt($A, $K::STATE, [])['open']['201']) && !isset(TGS_Acc_Site::opt($B, $K::STATE, [])['open']['201']));
    $pa = $pull($A, $docs);
    $pb = $pull($B, $docs);
    check('kéo lại không đổi → 0 ghi ở cả hai shop (không trùng)', $pa['applied'] === 0 && $pb['applied'] === 0 && count($rows_of($A, 201)) === 1 && count($rows_of($B, 201)) === 1, [$pa, $pb]);

    // 4. Bỏ nhận → B trả về; nhận lại.
    $docs = [$tv(201, 'shipped', $BRA, 'KBA', $BRB, '', [$ln(1, 8)])];
    $pb = $pull($B, $docs);
    check('bỏ nhận (về shipped) → B xoá mềm đầu nhận, tồn B ' . $B0, $pb['removed'] === 1 && !$live($B, 201) && $stock($B) === $B0, [$pb, $stock($B)]);
    $docs = [$tv(201, 'received', $BRA, 'KBA', $BRB, '', [$ln(1, 8, 8)])];
    $pb = $pull($B, $docs);
    check('nhận lại → ghi lại đúng phiếu cũ (cùng id phiếu), tồn B ' . ($B0 + 8), $pb['applied'] === 1 && ($live($B, 201)[0]['lid'] ?? null) === $r[0]['lid'] && $stock($B) === $B0 + 8.0, $pb);

    // 5. Sửa SL (điều chỉnh): đang điều chỉnh → giữ bản sao; duyệt → ghi đè cả hai đầu.
    $adj = $tv(201, 'received', $BRA, 'KBA', $BRB, '', [$ln(1, 6, 6)], ['adjust' => ['reason' => 'nhập nhầm số', 'both' => true]]);
    $pa = $pull($A, [$adj]);
    $pb = $pull($B, [$adj]);
    check('đang điều chỉnh (chưa duyệt): giữ bản sao (held), tồn không đổi', $pa['held'] === 1 && $pb['held'] === 1 && $pa['applied'] === 0 && $pb['applied'] === 0
        && $stock($A) === $A0 - 8.0 && $stock($B) === $B0 + 8.0, [$pa, $pb]);
    unset($adj['adjust']);
    $pa = $pull($A, [$adj]);
    $pb = $pull($B, [$adj]);
    check('duyệt điều chỉnh 8 → 6: A đầu xuất 6, B đầu nhận 6, ghi đè tại chỗ', $pa['applied'] === 1 && $pb['applied'] === 1 && ($live($A, 201)[0]['quantity'] ?? 0) == 6
        && ($live($B, 201)[0]['quantity'] ?? 0) == 6 && $stock($A) === $A0 - 6.0 && $stock($B) === $B0 + 6.0, [$pa, $pb, $stock($A), $stock($B)]);

    // 6. Huỷ sau khi xuất (chưa nhận) / bên nhận từ chối → A trả lại tồn.
    $docs = [$tv(202, 'shipped', $BRA, 'KBA', $BRB, '', [$ln(1, 5)]), $tv(203, 'shipped', $BRA, '', $BRB, '', [$ln(1, 2)])];
    $pull($A, $docs);
    $pull($B, $docs);
    check('202 (KBA 5) + 203 (kho trống = kho bán, 2) duyệt xuất: A ' . ($A0 - 13), $stock($A) === $A0 - 13.0 && $stock($B) === $B0 + 6.0, [$stock($A), $stock($B)]);
    $docs = [$tv(202, 'cancelled', $BRA, 'KBA', $BRB, '', [$ln(1, 5)]), $tv(203, 'rejected', $BRA, '', $BRB, '', [$ln(1, 2)])];
    $pa = $pull($A, $docs);
    $pb = $pull($B, $docs);
    check('huỷ 202 sau khi xuất + B từ chối 203 → A xoá mềm 2 bản sao, tồn A ' . ($A0 - 6) . '; B không có gì để xoá', $pa['removed'] === 2 && !$live($A, 202) && !$live($A, 203)
        && $stock($A) === $A0 - 6.0 && $pb['removed'] === 0 && $stock($B) === $B0 + 6.0, [$pa, $pb]);

    // 7. B → A vào kho quà KKM của A (A nhiều kho): tồn quà A tăng, tồn bán A không đổi.
    $docs = [$tv(204, 'received', $BRB, '', $BRA, 'KKMA', [$ln(1, 4, 4)])];
    $pull($A, $docs);
    $pull($B, $docs);
    check('B → A kho KKMA 4: B −4, A quà +4, A bán không đổi', $stock($B) === $B0 + 2.0 && $stock($A, 'gift') === 4.0 && $stock($A) === $A0 - 6.0,
        [$stock($B), $stock($A, 'gift'), $stock($A)]);

    // 8. A(local) → B(ketoan): A ghi đầu xuất; B bỏ qua (tồn của B do kế toán trả).
    g5_mode($B, 'ketoan');
    $docs = [$tv(205, 'received', $BRA, 'KBA', $BRB, '', [$ln(1, 3, 3)])];
    $pa = $pull($A, $docs);
    $pb = $pull($B, $docs);
    check('A(local) → B(ketoan): A trừ 3 (' . ($A0 - 9) . '); B bỏ qua not_local, không ghi', $pa['applied'] === 1 && $stock($A) === $A0 - 9.0 && ($pb['skipped_reason'] ?? '') === 'not_local'
        && !$rows_of($B, 205), [$pa, $pb]);
    g5_mode($B, 'local');

    // 9. Không trùng chuyển kho mạng tsm: một lần chuyển A → B lập ở website (tsm) chỉ ở bảng chuyển kho mạng, KHO01 chỉ ở sổ.
    $all = [$tv(201, 'received', $BRA, 'KBA', $BRB, '', [$ln(1, 6, 6)]), $tv(204, 'received', $BRB, '', $BRA, 'KKMA', [$ln(1, 4, 4)]), $tv(205, 'received', $BRA, 'KBA', $BRB, '', [$ln(1, 3, 3)])];
    $pb = $pull($B, $all);
    check('B về local: kéo lại thì 205 vào B (+3, chỉ đầu nhận), 201 / 204 không đổi', $pb['applied'] === 1 && $pb['unchanged'] === 2 && $stock($B) === $B0 + 5.0, [$pb, $stock($B)]);
    if (class_exists('TGS_Global_Transfer') && TGS_Global_Transfer::ready() && method_exists('TGS_Global_Transfer', 'movements_sql')) {
        $wpdb->insert(TGS_Global_Transfer::table(), ['transfer_code' => 'G5T-LCGT1', 'transfer_type' => 1, 'doc_date' => $today, 'from_blog_id' => $A, 'from_zone' => 'KBA',
            'to_blog_id' => $B, 'to_zone' => '', 'export_status' => 1, 'export_approved_at' => $now, 'import_status' => 1, 'import_approved_at' => $now,
            'total_qty' => 2, 'created_at' => $now, 'updated_at' => $now, 'is_deleted' => 0]);
        $GTS[] = (int) $wpdb->insert_id;
        $wpdb->insert(TGS_Global_Transfer::item_table(), ['transfer_id' => end($GTS), 'line_no' => 1, 'sku' => 'G5T-SP1', 'product_name' => 'Sữa thử', 'unit_name' => 'Hộp', 'quantity' => 2,
            'unit_qty' => 2, 'created_at' => $now, 'updated_at' => $now, 'is_deleted' => 0]);
        $sa = $stock($A);
        $sb = $stock($B);
        check("chuyển kho mạng tsm A → B 2 (lập ở website): A $sa, B $sb — đếm MỘT lần qua bảng chuyển kho mạng", $sa === $A0 - 11.0 && $sb === $B0 + 7.0, [$sa, $sb]);
        $pa = $pull($A, $all);
        $pb = $pull($B, $all);
        check('kéo KHO01 sau đó: không ghi thêm gì, tồn hai shop không đổi (KHO01 không chứa phiếu tsm; bản sao không đọc bảng chuyển kho mạng)', $pa['applied'] === 0 && $pb['applied'] === 0 && $stock($A) === $sa
            && $stock($B) === $sb && (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->get_blog_prefix($A) . "local_ledger WHERE local_ledger_code = %s", 'G5T-LCGT1')) === 0, [$pa, $pb]);
    } else {
        check('tsm tắt: không có chuyển kho mạng — KHO01 vẫn chép (bỏ ca trùng tsm)', true);
    }

    // 10. Phiếu nội bộ chi nhánh như cũ (hai đầu ở A).
    $docs = [$tv(206, 'received', $BRA, 'KBA', $BRA, 'KKMA', [$ln(1, 1, 1)])];
    $pa = $pull($A, $docs);
    $r = $live($A, 206);
    check('phiếu nội bộ A (KBA → KKMA 1): vẫn hai đầu (internal), tổng A không đổi', $pa['internal'] === 1 && array_column($r, 'role') === ['out', 'in'] && $stock($A, 'gift') === 5.0, [$pa, $r]);
} finally {
    $cleanup();
    foreach ([$A, $B] as $s) $in_blog($s, static function () { g5_cleanup_shop(); });
    $wpdb->query("DROP TABLE IF EXISTS `{$sst}`");
    $wpdb->query("DROP TABLE IF EXISTS `{$zt}`");
    if ($had_sst) $wpdb->query("RENAME TABLE `{$sst}_lcnbak` TO `{$sst}`");
    if ($had_zt) $wpdb->query("RENAME TABLE `{$zt}_lcnbak` TO `{$zt}`");
    foreach ([$A, $B] as $s) {
        $o = $orig[$s];
        $o['cfg'] === null ? TGS_Acc_Site::del($s, $CFG) : TGS_Acc_Site::set($s, $CFG, $o['cfg']);
        $o['state'] === null ? TGS_Acc_Site::del($s, $K::STATE) : TGS_Acc_Site::set($s, $K::STATE, $o['state']);
        $o['branch'] === null ? TGS_Acc_Site::del($s, 'tgs_acc_branch_code') : TGS_Acc_Site::set($s, 'tgs_acc_branch_code', $o['branch']);
        g5_mode($s, $o['mode']);
    }
    $orig_net === null ? delete_site_option($CFG) : update_site_option($CFG, $orig_net);
    $left = 0;
    foreach ([$A, $B] as $s) {
        $left += (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->get_blog_prefix($s) . "local_ledger WHERE local_ledger_code LIKE 'G5T%' OR local_ledger_source_id LIKE 'pg:0c01-%'");
    }
    require_once ABSPATH . 'wp-admin/includes/ms.php';
    wpmu_delete_user($staff);
}
check('dọn: không còn phiếu thử / bản sao ở hai shop, trả lại cấu hình', $left === 0 && TGS_Acc_Site::opt($A, $CFG, null) === $orig[$A]['cfg'] && get_site_option($CFG, null) === $orig_net, "left=$left");
g5_done();
