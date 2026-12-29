<?php
/**
 * G4a — cổng kiểm dữ liệu chủ (TGS_Acc_Master_Gate) + hàng chờ duyệt. Chạy TRONG WordPress thử (host .local / localhost), bridge đã nạp:
 *
 *   wp eval-file wp-content/plugins/open-ketoan-bridge/tests/master-gate-wp-test.php                          (cổng bật — mặc định)
 *   wp --exec="define('TGS_ACC_STRICT_MASTER', false);" eval-file …/tests/master-gate-wp-test.php            (công tắc lùi: chỉ ghi nhật ký)
 *
 * Client kế toán giả (không gọi mạng). Mã thử G4A-T*; tự dọn: xoá mã thử, trả option kéo danh mục như cũ, bảng hàng chờ về như
 * trước khi chạy (chưa có thì xoá bảng). KHÔNG chạy trên site thật.
 */
// [2026-12-23 Nguyễn Văn Thủy] G4a — test cổng kiểm dữ liệu chủ (đóng góp)

if (!defined('ABSPATH')) { exit(1); }
if (!preg_match('/(\.local|127\.0\.0\.1|localhost)$/i', (string) parse_url(network_site_url(), PHP_URL_HOST))) {
    fwrite(STDERR, "Từ chối: chỉ chạy trên WordPress thử.\n");
    exit(1);
}
$ok = 0; $fail = 0;
$check = function ($name, $cond, $extra = '') use (&$ok, &$fail) { if ($cond) { $ok++; echo "  ok  {$name}\n"; } else { $fail++; echo "SAI: {$name}" . ($extra !== '' ? " — {$extra}" : '') . "\n"; } };

global $wpdb;
$G = 'TGS_Acc_Master_Gate';
$S = 'TGS_Acc_Catalog_Sync';
$P = $wpdb->base_prefix . 'global_product_name';
$U = $wpdb->base_prefix . 'global_htsoft_unit_base';
$C = $wpdb->base_prefix . 'global_htsoft_stock_convert';
$L = $wpdb->base_prefix . 'global_htsoft_price_list';
$H = $G::table();
$strict = $G::strict();
echo '  ·   cổng: ' . ($strict ? 'BẬT' : 'TẮT (TGS_ACC_STRICT_MASTER=false)') . ', SYNC_TAX=' . ($S::SYNC_TAX ? 'BẬT' : 'tắt') . "\n";

// ------------------------------------------------------------------------------------------------ dựng / dọn
$opts = [$S::CURSOR, $S::CURSOR_VERSION_OPT, $S::LAST, $S::LOCK, $S::DIRTY, $G::DB_OPTION, $G::SETTINGS_OPTION, $G::SETTINGS_LOG];
$keep = [];
foreach ($opts as $o) { $keep[$o] = get_site_option($o, null); }
delete_site_option($G::SETTINGS_OPTION); // bắt đầu từ mặc định
$had_table = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $H));
$hold_max = $had_table ? (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$H}") : 0;
$own_list = false;
$list = $wpdb->get_row("SELECT global_htsoft_price_list_id id, price_list_code code FROM {$L} WHERE COALESCE(is_deleted, 0) = 0 ORDER BY global_htsoft_price_list_id LIMIT 1", ARRAY_A);
if (!$list) {
    $wpdb->insert($L, ['price_list_code' => 'G4ATEST', 'price_list_name' => 'G4A test', 'price_list_status' => 1, 'is_deleted' => 0]);
    $list = ['id' => (int) $wpdb->insert_id, 'code' => 'G4ATEST'];
    $own_list = true;
}
$LID = (int) $list['id'];
$LC = (string) $list['code'];
$cleanup = function () use ($wpdb, $P, $U, $C, $L, $H, $keep, $had_table, $hold_max, $own_list, $LID) {
    $wpdb->query("DELETE FROM {$P} WHERE global_product_sku LIKE 'G4A-T%'");
    $wpdb->query("DELETE FROM {$U} WHERE global_product_sku LIKE 'G4A-T%'");
    $wpdb->query("DELETE FROM {$C} WHERE global_product_sku LIKE 'G4A-T%'");
    $wpdb->query("DELETE FROM {$wpdb->base_prefix}global_milk_under24m WHERE global_product_sku LIKE 'G4A-T%'");
    if ($own_list) { $wpdb->delete($L, ['global_htsoft_price_list_id' => $LID]); }
    if (!$had_table) {
        $wpdb->query("DROP TABLE IF EXISTS {$H}");
    } else {
        $wpdb->query($wpdb->prepare("DELETE FROM {$H} WHERE id > %d", $hold_max));
    }
    foreach ($keep as $o => $v) { $v === null ? delete_site_option($o) : update_site_option($o, $v); }
};
register_shutdown_function($cleanup);
// [2026-12-23 Nguyễn Văn Thủy] G4b — duyệt ở test này ghi thêm lịch sử dữ liệu chủ (bảng tgs_acc_md_*): bảng chưa có trước khi chạy thì gỡ đi, có rồi thì xoá dòng mới (đóng góp)
if (class_exists('TGS_Acc_Masterdata_Sync')) {
    $MD = 'TGS_Acc_Masterdata_Sync';
    $md_had = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $MD::table('history')));
    $md_max = $md_had ? (int) $wpdb->get_var('SELECT COALESCE(MAX(id), 0) FROM ' . $MD::table('history')) : 0;
    $md_opt = get_site_option($MD::DB_OPTION, null);
    register_shutdown_function(function () use ($wpdb, $MD, $md_had, $md_max, $md_opt) {
        if ($md_had) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . $MD::table('history') . ' WHERE id > %d', $md_max));
            return;
        }
        foreach (array_merge(array_keys($MD::KINDS), ['history']) as $k) { $wpdb->query('DROP TABLE IF EXISTS ' . $MD::table($k)); }
        $md_opt === null ? delete_site_option($MD::DB_OPTION) : update_site_option($MD::DB_OPTION, $md_opt);
    });
}
$cleanup_users = [];
register_shutdown_function(function () use (&$cleanup_users) { require_once ABSPATH . 'wp-admin/includes/user.php'; foreach ($cleanup_users as $u) { function_exists('wpmu_delete_user') ? wpmu_delete_user($u) : wp_delete_user($u); } });

$now = current_time('mysql');
$seed = function ($sku, $unit = 'Hộp', $price = 100000, $status = '1', $type = 0, $tax = 8) use ($wpdb, $P, $U, $C, $LID, $now) {
    $wpdb->insert($P, ['global_product_sku' => $sku, 'global_product_name' => "Mã thử {$sku}", 'global_product_unit' => $unit, 'global_product_status' => $status,
        'global_product_htsoft_type' => $type, 'global_product_tax' => $tax, 'global_blog_id' => get_main_site_id(), 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
    $wpdb->insert($U, ['global_product_sku' => $sku, 'convert_unit' => $unit, 'convert_from_tgs' => 1, 'convert_to_htsoft' => 1, 'is_default_unit' => 1, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
    $wpdb->insert($C, ['price_list_id' => $LID, 'global_product_sku' => $sku, 'convert_unit' => $unit, 'unit_price' => $price, 'convert_from_tgs' => 1, 'convert_to_htsoft' => 1, 'is_default_unit' => 1, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
};
foreach (['G4A-T1', 'G4A-T2', 'G4A-T3', 'G4A-T4', 'G4A-T5', 'G4A-T6', 'G4A-T7', 'G4A-T8'] as $s) { $seed($s); }
$check('mặc định: cổng bật theo hằng/ô, giá theo %, 50 %, 50 mã, đổi thuế phải duyệt, điền thuế mã trống BẬT',
    $G::price_mode() === 'pct' && $G::price_jump_pct() === 50.0 && $G::mass_stop_sale() === 50 && $G::tax_change_hold() === true && $G::tax_fill_empty() === true);
$ms = $G::save_settings(['mass_stop_sale' => 3], 1); // ngưỡng nhỏ để thử tắt bán hàng loạt bằng ít mã — đặt qua màn, không qua wp-config
$check('lưu ngưỡng tắt bán hàng loạt = 3 qua cài đặt', !is_wp_error($ms) && $G::mass_stop_sale() === 3);

$price = function ($sku, $unit = 'Hộp') use ($wpdb, $C, $LID) { $v = $wpdb->get_var($wpdb->prepare("SELECT unit_price FROM {$C} WHERE price_list_id = %d AND global_product_sku = %s AND convert_unit = %s", $LID, $sku, $unit)); return $v === null ? null : (float) $v; };
$prod = function ($sku) use ($wpdb, $P) { return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$P} WHERE global_product_sku = %s", $sku), ARRAY_A); };
$units = function ($sku) use ($wpdb, $U) { return $wpdb->get_col($wpdb->prepare("SELECT convert_unit FROM {$U} WHERE global_product_sku = %s AND COALESCE(is_deleted, 0) = 0 ORDER BY convert_unit", $sku)); };
$holds = function ($sku = null, $status = null) use ($wpdb, $H) {
    if (!$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $H))) { return []; }
    $w = ["sku LIKE 'G4A-T%'"];
    if ($sku) { $w[] = $wpdb->prepare('sku = %s', $sku); }
    if ($status) { $w[] = $wpdb->prepare('status = %s', $status); }
    return (array) $wpdb->get_results("SELECT * FROM {$H} WHERE " . implode(' AND ', $w) . ' ORDER BY id', ARRAY_A);
};

/** Client kế toán giả: một trang mặt hàng + một trang giá. */
$feed = ['products' => [], 'prices' => []];
$api = new class($feed) {
    public $f;
    public function __construct(&$f) { $this->f = &$f; }
    public function ready() { return true; }
    public function get($path, array $q = []) {
        if (substr($path, -5) === '/meta') { return ['data' => ['priceLists' => [], 'branches' => [], 'groups' => [], 'tombstones' => [], 'serverTime' => '']]; }
        $k = substr($path, -8) === 'products' ? 'products' : 'prices';
        return ['data' => ['items' => $this->f[$k], 'next' => '', 'more' => false]];
    }
};
$P1 = function ($sku, $unit = 'Hộp', array $extra = []) { return $extra + ['sku' => $sku, 'name' => "Mã thử {$sku}", 'unit' => $unit, 'units' => [['unit' => $unit, 'ratio' => 1, 'isDefault' => true]], 'isActive' => true, 'taxRate' => 8]; };
$PR = function ($sku, $p, $unit = 'Hộp') use ($LC) { return ['priceListCode' => $LC, 'sku' => $sku, 'unit' => $unit, 'price' => $p, 'isDefaultUnit' => false]; };
$sync = function () use ($S, $api) { return (new $S())->sync(['api' => $api, 'full' => true]); };

// ------------------------------------------------------------------------------------------------ 1. luật thuần
$check('luật giá: 110.000 (đổi 10 %) qua', $G::price_issue(110000, 100000) === null);
$check('luật giá: về 0 / bỏ trống khi đang > 0 → price-to-zero', $G::price_issue(0, 100000) === $G::R_PRICE_ZERO && $G::price_issue(null, 100000) === $G::R_PRICE_ZERO);
$check('luật giá: ×100 / ÷100 → price-jump', $G::price_issue(10000000, 100000) === $G::R_PRICE_JUMP && $G::price_issue(1000, 100000) === $G::R_PRICE_JUMP);
$check('luật giá: âm, > 10 tỷ, chữ → price-range; số lẻ → price-not-integer', $G::price_issue(-1) === $G::R_PRICE_RANGE && $G::price_issue(10000000001) === $G::R_PRICE_RANGE && $G::price_issue('abc') === $G::R_PRICE_RANGE && $G::price_issue(12345.5) === $G::R_PRICE_INT);
$check('luật giá: mã mới giá 0 / 10 tỷ qua (trùng G1: 0..MAX_VND)', $G::price_issue(0) === null && $G::price_issue(10000000000) === null);
$check('luật thuế: 7 / 37 / chữ → tax-rate-not-allowed', $G::tax_issue(7, 8) === $G::R_TAX_SET && $G::tax_issue(37) === $G::R_TAX_SET && $G::tax_issue('x') === $G::R_TAX_SET);
$check('luật thuế: chưa khai → 8 qua; null giữ null qua', $G::tax_issue(8, null) === null && $G::tax_issue(null, null) === null);
$check('luật thuế: 8 → 5 / 8 → bỏ khai → tax-change (chờ duyệt)', $G::tax_issue(5, 8) === $G::R_TAX_CHANGE && $G::tax_issue(null, 8) === $G::R_TAX_CHANGE);
$check('luật ĐVT: rỗng → unit-empty; tỉ lệ 0 / âm / chữ → unit-ratio', $G::units_issue('') === $G::R_UNIT_EMPTY && $G::units_issue('Hộp', [['unit' => ' ', 'ratio' => 1]]) === $G::R_UNIT_EMPTY && $G::units_issue('Hộp', [['unit' => 'Thùng', 'ratio' => 0]]) === $G::R_UNIT_RATIO && $G::units_issue('Hộp', [['unit' => 'Thùng', 'ratio' => 'x']]) === $G::R_UNIT_RATIO);
$check('luật duyệt: dữ liệu hỏng không duyệt được, đổi bất thường duyệt được', !$G::approvable($G::R_TAX_SET) && !$G::approvable($G::R_UNIT_EMPTY) && $G::approvable($G::R_PRICE_JUMP) && $G::approvable($G::R_PRICE_ZERO));

// ------------------------------------------------------------------------------------------------ 2. migration idempotent
$G::maybe_install();
$wpdb->insert($H, ['kind' => 'price', 'ref_key' => 'G4A-T0', 'sku' => 'G4A-T0', 'field' => 'x', 'rule' => 'x', 'hash' => md5('g4a-mig-' . microtime()), 'created_at' => $now]);
$mig_id = (int) $wpdb->insert_id;
delete_site_option($G::DB_OPTION);
$G::maybe_install();
$check('migration chạy lại (dbDelta) không mất dữ liệu', (bool) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE id = %d", $mig_id)) && get_site_option($G::DB_OPTION) === $G::DB_VERSION);
$wpdb->delete($H, ['id' => $mig_id]);

// ------------------------------------------------------------------------------------------------ 3. một lượt kéo đủ ca
$feed['products'] = [
    $P1('G4A-T1'),                                                     // hợp lệ
    $P1('G4A-T4', '', ['units' => [['unit' => '', 'ratio' => 1, 'isDefault' => true]]]), // ĐVT rỗng
    $P1('G4A-T5', 'Hộp', ['taxRate' => 7]),                            // thuế 7 (SYNC_TAX tắt → không chạm thuế)
    $P1('G4A-T9', '', ['units' => [['unit' => '', 'ratio' => 1]]]),    // mã MỚI ĐVT rỗng → không xuống bán
];
$feed['prices'] = [
    $PR('G4A-T1', 110000),          // hợp lệ (+10 %)
    $PR('G4A-T2', 0),               // về 0
    $PR('G4A-T3', 10000000),        // ×100
    $PR('G4A-T6', 12345.5),         // số lẻ
    $PR('G4A-T7', 100000, 'Thùng'), // dòng giá MỚI hợp lệ
    $PR('G4A-T8', 20000000000, 'Thùng'), // dòng giá MỚI quá 10 tỷ
];
$r = $sync();
$check('lượt kéo chạy không lỗi', !is_wp_error($r), is_wp_error($r) ? $r->get_error_message() : '');
$check('hợp lệ: giá G4A-T1 ghi 110.000', $price('G4A-T1') === 110000.0, (string) $price('G4A-T1'));
$check('hợp lệ: dòng giá mới G4A-T7/Thùng thêm', $price('G4A-T7', 'Thùng') === 100000.0);
$check('ghi chú lượt kéo không chứa giá trị (chỉ mã, trường, luật)', !preg_match('/10000000|12345|20000000000/', wp_json_encode($r['notes'] ?? [])));
if ($strict) {
    $check('giá 0: giữ 100.000, vào hàng chờ price-to-zero (duyệt được)', $price('G4A-T2') === 100000.0 && ($h2 = $holds('G4A-T2', 'pending')) && $h2[0]['rule'] === 'price-to-zero' && (int) $h2[0]['approvable'] === 1);
    $check('giá ×100: giữ 100.000, hàng chờ price-jump', $price('G4A-T3') === 100000.0 && ($h3 = $holds('G4A-T3', 'pending')) && $h3[0]['rule'] === 'price-jump');
    $check('giá số lẻ: giữ, hàng chờ price-not-integer (không duyệt được)', $price('G4A-T6') === 100000.0 && ($h6 = $holds('G4A-T6', 'pending')) && $h6[0]['rule'] === 'price-not-integer' && (int) $h6[0]['approvable'] === 0);
    $check('dòng giá mới 20 tỷ: không thêm, hàng chờ price-range', $price('G4A-T8', 'Thùng') === null && ($h8 = $holds('G4A-T8', 'pending')) && $h8[0]['rule'] === 'price-range');
    $p4 = $prod('G4A-T4');
    $check('ĐVT rỗng: giữ ĐVT "Hộp" + Bảng gốc cũ, hàng chờ unit-empty', $p4['global_product_unit'] === 'Hộp' && $units('G4A-T4') === ['Hộp'] && ($h4 = $holds('G4A-T4', 'pending')) && $h4[0]['rule'] === 'unit-empty');
    $check('mã MỚI ĐVT rỗng: không thêm vào bảng mạng, có dòng nhật ký', !$prod('G4A-T9') && count($holds('G4A-T9')) === 1);
    $check('thống kê lượt kéo có held theo luật', ($r['held']['price-jump'] ?? 0) === 1 && ($r['held']['unit-empty'] ?? 0) === 2 && $r['strict'] === true, wp_json_encode($r['held'] ?? null));
} else {
    $check('công tắc tắt: giá 0 vẫn ghi (như trước G4a)', $price('G4A-T2') === 0.0);
    $check('công tắc tắt: giá ×100 vẫn ghi', $price('G4A-T3') === 10000000.0);
    $check('công tắc tắt: ĐVT rỗng vẫn ghi', (string) $prod('G4A-T4')['global_product_unit'] === '');
    $check('công tắc tắt: dòng giá mới 20 tỷ vẫn thêm', $price('G4A-T8', 'Thùng') === 20000000000.0);
    $logged = $holds(null, 'logged');
    $check('công tắc tắt: mỗi vi phạm một dòng nhật ký `logged`, không có dòng pending', count($logged) >= 5 && !$holds(null, 'pending'), count($logged) . ' logged');
    $check('công tắc tắt: thống kê strict=false', $r['strict'] === false);
}
$check('thuế 7 với SYNC_TAX tắt: cột thuế không đổi (8)', abs((float) $prod('G4A-T5')['global_product_tax'] - 8) < 0.001);

// ------------------------------------------------------------------------------------------------ 4. idempotent: kéo lại cùng phiên bản
$n_before = count($holds());
$r2 = $sync();
$check('kéo lại cùng dữ liệu: không thêm dòng hàng chờ', count($holds()) === $n_before, $n_before . ' → ' . count($holds()));
if ($strict) {
    $h3b = $holds('G4A-T3', 'pending');
    $check('kéo lại: dòng chờ cũ đếm số lần thấy (seen_count 2), bản cũ vẫn giữ', $h3b && (int) $h3b[0]['seen_count'] === 2 && $price('G4A-T3') === 100000.0);
    $check('kéo lại: giá hợp lệ không ghi lại (không đổi)', empty($r2['tables']['global_htsoft_stock_convert']['update']) || $r2['tables']['global_htsoft_stock_convert']['update'] === 0, wp_json_encode($r2['tables']['global_htsoft_stock_convert'] ?? null));
}

if ($strict) {
    // -------------------------------------------------------------------------------------------- 5. duyệt / bỏ qua
    $ev = [];
    $on_ev = static function ($e) use (&$ev) { $ev[] = $e; };
    add_action('tgs_acc_hold_approved', $on_ev);
    $a = $G::approve((int) $h3[0]['id'], 1);
    $check('duyệt price-jump → ghi 10.000.000', !is_wp_error($a) && $price('G4A-T3') === 10000000.0 && $holds('G4A-T3')[0]['status'] === 'approved');
    // [2026-12-23 Nguyễn Văn Thủy] G4b câu 3 — duyệt phát sự kiện: ai, lúc nào, mã dòng chờ, cũ → mới (đóng góp)
    $e0 = $ev[0] ?? [];
    $pc = $e0 ? array_values(array_diff(array_keys((array) $e0['after']), ['updated_at'])) : [];
    $check('duyệt → sự kiện tgs_acc_hold_approved đủ: mã dòng chờ, người duyệt, lúc, cũ 100.000 → mới 10.000.000', count($ev) === 1 && $e0['hold_id'] === (int) $h3[0]['id'] && $e0['user_id'] === 1 && $e0['at'] !== '' && $e0['rule'] === 'price-jump'
        && $pc && (float) $e0['before'][$pc[0]] === 100000.0 && (float) $e0['after'][$pc[0]] === 10000000.0, wp_json_encode($e0));
    $i = $G::ignore((int) $h2[0]['id'], 1);
    $check('bỏ qua price-to-zero → không ghi', !is_wp_error($i) && $price('G4A-T2') === 100000.0 && $holds('G4A-T2')[0]['status'] === 'ignored');
    $bad = $G::approve((int) $h4[0]['id'], 1);
    $check('duyệt dòng dữ liệu hỏng (ĐVT rỗng) → từ chối 422, bản cũ giữ', is_wp_error($bad) && ($bad->get_error_data()['status'] ?? 0) === 422 && $prod('G4A-T4')['global_product_unit'] === 'Hộp');
    $twice = $G::approve((int) $h3[0]['id'], 1);
    $check('duyệt lại dòng đã duyệt → 409', is_wp_error($twice) && ($twice->get_error_data()['status'] ?? 0) === 409);
    $check('bỏ qua / duyệt hỏng / duyệt lại → không phát sự kiện duyệt', count($ev) === 1);
    remove_action('tgs_acc_hold_approved', $on_ev);
    $n = count($holds());
    $sync();
    $check('kéo lại sau duyệt / bỏ qua: giá đã duyệt giữ, giá đã bỏ qua vẫn không ghi, không thêm dòng', $price('G4A-T3') === 10000000.0 && $price('G4A-T2') === 100000.0 && count($holds()) === $n && $holds('G4A-T2')[0]['status'] === 'ignored');
    // kế toán sửa đúng → dòng chờ tự hết
    $feed['products'][1] = $P1('G4A-T4', 'Hộp');
    $sync();
    $check('kế toán sửa ĐVT đúng → dòng chờ unit-empty thành superseded', $holds('G4A-T4')[0]['status'] === 'superseded');
    // giá trị mới khác thay dòng chờ cũ
    $feed['prices'][5] = $PR('G4A-T8', 30000000000, 'Thùng');
    $sync();
    $h8b = $holds('G4A-T8');
    $check('giá trị bất thường mới thay dòng chờ cũ (cũ superseded, mới pending)', count($h8b) === 2 && $h8b[0]['status'] === 'superseded' && $h8b[1]['status'] === 'pending');

    // -------------------------------------------------------------------------------------------- 6. tắt bán hàng loạt
    $feed['products'] = [$P1('G4A-T1', 'Hộp', ['isActive' => false])];
    $feed['prices'] = [];
    $sync();
    $check('tắt bán lẻ (1 mã < ngưỡng 3) → ghi', (string) $prod('G4A-T1')['global_product_status'] === '0');
    $feed['products'] = [$P1('G4A-T5', 'Hộp', ['noSale' => true]), $P1('G4A-T6', 'Hộp', ['isActive' => false]), $P1('G4A-T7', 'Hộp', ['isActive' => false])];
    $sync();
    $check('tắt bán hàng loạt (3 mã ≥ ngưỡng) → giữ trạng thái bán, 3 dòng mass-stop-sale', (string) $prod('G4A-T6')['global_product_status'] === '1' && (int) $prod('G4A-T5')['global_product_htsoft_type'] === 0 && count(array_filter($holds(null, 'pending'), static function ($x) { return $x['rule'] === 'mass-stop-sale'; })) === 3);
    $hm = array_values(array_filter($holds('G4A-T6', 'pending'), static function ($x) { return $x['rule'] === 'mass-stop-sale'; }));
    $am = $G::approve((int) $hm[0]['id'], 1);
    $check('duyệt mass-stop-sale một mã → mã đó tắt bán', !is_wp_error($am) && (string) $prod('G4A-T6')['global_product_status'] === '0');

    // -------------------------------------------------------------------------------------------- 7. cổng thuế (viết sẵn, SYNC_TAX tắt)
    $m = new ReflectionMethod($S, 'tax_into');
    $m->setAccessible(true);
    $inst = new $S();
    $row = [];
    $m->invokeArgs($inst, [&$row, 'G4A-T5', 7, $prod('G4A-T5')]);
    $check('cổng thuế: thuế 7 → không đưa vào dòng ghi, hàng chờ tax-rate-not-allowed', !array_key_exists('global_product_tax', $row) && count(array_filter($holds('G4A-T5', 'pending'), static function ($x) { return $x['rule'] === 'tax-rate-not-allowed'; })) === 1);
    $row = [];
    $m->invokeArgs($inst, [&$row, 'G4A-T5', 5, $prod('G4A-T5')]);
    $check('cổng thuế: 8 → 5 → chờ duyệt tax-change', !array_key_exists('global_product_tax', $row) && count(array_filter($holds('G4A-T5', 'pending'), static function ($x) { return $x['rule'] === 'tax-change'; })) === 1);
    $row = [];
    $m->invokeArgs($inst, [&$row, 'G4A-T5', 8, $prod('G4A-T5')]);
    $check('cổng thuế: không đổi → không ghi, không chờ', !array_key_exists('global_product_tax', $row));
    $row = [];
    $m->invokeArgs($inst, [&$row, 'G4A-T5', 10, ['global_product_tax' => null] + $prod('G4A-T5')]);
    $check('cổng thuế: chưa khai → 10 → ghi', ($row['global_product_tax'] ?? null) === 10.0);
    $check('SYNC_TAX vẫn tắt (Q5)', $S::SYNC_TAX === false);

    // -------------------------------------------------------------------------------------------- 8. quyền màn duyệt (AJAX + REST)
    $pending = $holds(null, 'pending');
    $pid = (int) $pending[0]['id'];
    $uid = wp_insert_user(['user_login' => 'g4a_shop_' . wp_rand(1000, 9999), 'user_pass' => wp_generate_password(), 'role' => 'administrator']);
    $cleanup_users[] = $uid;
    add_filter('wp_doing_ajax', '__return_true');
    $die = function () { return function ($msg = '') { throw new RuntimeException('__ajax_done__' . (is_scalar($msg) ? $msg : '')); }; };
    add_filter('wp_die_ajax_handler', $die);
    $call = function ($fn, array $post) {
        $_POST = $post; $_REQUEST = $post;
        ob_start();
        try { call_user_func(['TGS_Acc_Master_Gate', $fn]); $out = ob_get_clean(); return ['ok' => false, 'out' => $out]; }
        catch (RuntimeException $e) { $out = ob_get_clean(); return ['ok' => true, 'out' => $out, 'msg' => $e->getMessage()]; }
    };
    wp_set_current_user($uid); // quản trị một shop, KHÔNG phải quản trị mạng
    $res = $call('ajax_approve', ['id' => $pid, 'nonce' => wp_create_nonce(TGS_Acc_Admin::NONCE)]);
    $check('quản trị shop (không phải quản trị mạng) duyệt → 403, dòng vẫn chờ', strpos($res['out'], '"success":false') !== false && $holds()[array_search($pid, array_map('intval', array_column($holds(), 'id')), true)]['status'] === 'pending', $res['out']);
    $check('REST master-hold: quản trị shop không đọc được', !$G::can_decide());
    wp_set_current_user(1);
    $res = $call('ajax_approve', ['id' => $pid, 'nonce' => 'sai']);
    $check('quản trị mạng, nonce sai → bị chặn (-1), dòng vẫn chờ', strpos($res['msg'] ?? '', '__ajax_done__-1') === 0 || $res['out'] === '-1', wp_json_encode($res));
    $res = $call('ajax_list', ['nonce' => wp_create_nonce(TGS_Acc_Admin::NONCE)]);
    $check('quản trị mạng + nonce đúng: xem danh sách chờ', strpos($res['out'], '"success":true') !== false && strpos($res['out'], '"pending"') !== false);
    $res = $call('ajax_ignore', ['id' => $pid, 'nonce' => wp_create_nonce(TGS_Acc_Admin::NONCE)]);
    $check('quản trị mạng + nonce đúng: bỏ qua được', strpos($res['out'], '"success":true') !== false);
    $check('REST master-hold đăng ký, chỉ GET', isset(rest_get_server()->get_routes()['/tgs-acc/v1/master-hold']) && array_keys(rest_get_server()->get_routes()['/tgs-acc/v1/master-hold'][0]['methods']) === ['GET']);
    remove_filter('wp_die_ajax_handler', $die);
    remove_filter('wp_doing_ajax', '__return_true');
}

// ------------------------------------------------------------------------------------------------ 10. cài đặt ngưỡng (màn) — chỉ khi cổng bật
if ($strict) {
    $before = get_site_option($G::SETTINGS_OPTION);
    $e1 = $G::save_settings(['price_jump_pct' => 4], 1);
    $e2 = $G::save_settings(['price_jump_pct' => 501], 1);
    $e3 = $G::save_settings(['mass_stop_sale' => 0], 1);
    $e4 = $G::save_settings(['price_mode' => 'x2'], 1);
    $check('lưu ngưỡng ngoài khoảng (4 %, 501 %, 0 mã, chế độ lạ) → 422, option không đổi', is_wp_error($e1) && is_wp_error($e2) && is_wp_error($e3) && is_wp_error($e4) && ($e1->get_error_data()['status'] ?? 0) === 422 && get_site_option($G::SETTINGS_OPTION) === $before);
    $sv = $G::save_settings(['price_jump_pct' => 20], 1);
    $log = $G::settings_log();
    $check('lưu ngưỡng 20 % → nhật ký: người đổi, lúc, cũ 50 → mới 20', !is_wp_error($sv) && $log && (int) $log[0]['user_id'] === 1 && $log[0]['changed']['price_jump_pct'] === [50.0, 20.0] && !empty($log[0]['at']));
    $sv2 = $G::save_settings(['price_jump_pct' => 20], 1);
    $check('lưu lại cùng giá trị → không thêm dòng nhật ký', !is_wp_error($sv2) && !$sv2['changed'] && count($G::settings_log()) === count($log));
    // ngưỡng mới có hiệu lực ở lượt kéo kế: +30 % bị giữ với ngưỡng 20 %
    $wpdb->query("UPDATE {$C} SET unit_price = 100000, is_deleted = 0 WHERE global_product_sku = 'G4A-T1' AND price_list_id = {$LID}");
    $feed['products'] = [];
    $feed['prices'] = [$PR('G4A-T1', 130000)];
    $sync();
    $check('ngưỡng 20 %: giá +30 % ở lượt kéo kế → giữ, chờ duyệt', $price('G4A-T1') === 100000.0 && count(array_filter($holds('G4A-T1', 'pending'), static function ($x) { return $x['rule'] === 'price-jump'; })) === 1);
    $G::save_settings(['price_mode' => 'x10'], 1);
    $feed['prices'] = [$PR('G4A-T1', 160000)];
    $sync();
    $check('chế độ "chỉ ×10/÷10": +60 % ghi qua, dòng chờ +30 % thành bị thay', $price('G4A-T1') === 160000.0 && !$holds('G4A-T1', 'pending'));
    $feed['prices'] = [$PR('G4A-T1', 1600000)];
    $sync();
    $check('chế độ "chỉ ×10/÷10": ×10 → giữ', $price('G4A-T1') === 160000.0 && count($holds('G4A-T1', 'pending')) === 1);
    $G::save_settings(['price_mode' => 'pct', 'price_jump_pct' => 50], 1);

    // ------------------------------------------------------------------------------------------------ 11. điền thuế cho mã WP chưa khai
    $wpdb->query("UPDATE {$P} SET global_product_tax = NULL, global_product_is_kct = 0 WHERE global_product_sku IN ('G4A-T2','G4A-T3')");
    $wpdb->query("UPDATE {$P} SET global_product_tax = 8, global_product_is_kct = 0 WHERE global_product_sku = 'G4A-T4'");
    $wpdb->query("UPDATE {$P} SET global_product_tax = NULL, global_product_is_kct = 1 WHERE global_product_sku = 'G4A-T7'");
    $feed['prices'] = [];
    $feed['products'] = [
        $P1('G4A-T2', 'Hộp', ['taxRate' => 5]),
        $P1('G4A-T3', 'Hộp', ['taxRate' => 7]),
        $P1('G4A-T4', 'Hộp', ['taxRate' => 5]),
        $P1('G4A-T7', 'Hộp', ['taxRate' => 10, 'isKct' => true]),
        $P1('G4A-T10', 'Hộp', ['taxRate' => 10]),
    ];
    $hb = count($holds());
    $sync();
    $tx = function ($s) use ($prod) { $r = $prod($s); return $r ? ($r['global_product_tax'] === null ? null : (float) $r['global_product_tax']) : 'none'; };
    $check('điền thuế: mã WP trống thuế → ghi 5 (SYNC_TAX vẫn tắt)', $tx('G4A-T2') === 5.0 && $S::SYNC_TAX === false);
    $check('điền thuế: mã đã khai 8 → không đụng, không chờ duyệt', $tx('G4A-T4') === 8.0 && !array_filter($holds('G4A-T4', 'pending'), static function ($x) { return strpos($x['rule'], 'tax') === 0; }));
    $check('điền thuế: mã trống, kế toán gửi 7 → không ghi, hàng chờ tax-rate-not-allowed', $tx('G4A-T3') === null && count(array_filter($holds('G4A-T3', 'pending'), static function ($x) { return $x['rule'] === 'tax-rate-not-allowed'; })) === 1);
    $check('điền thuế: mã cờ KCT (thuế trống) → không đụng', $tx('G4A-T7') === null);
    $check('điền thuế: mã MỚI kéo về → có thuế 10', $tx('G4A-T10') === 10.0);
    $G::save_settings(['tax_fill_empty' => '0'], 1);
    $wpdb->query("UPDATE {$P} SET global_product_tax = NULL WHERE global_product_sku = 'G4A-T2'");
    $sync();
    $check('tắt ô điền thuế → mã trống giữ trống', $tx('G4A-T2') === null);
    $G::save_settings(['tax_fill_empty' => '1'], 1);

    // ------------------------------------------------------------------------------------------------ 12. AJAX cài đặt + màn
    add_filter('wp_doing_ajax', '__return_true');
    $die = function () { return function ($msg = '') { throw new RuntimeException('__ajax_done__' . (is_scalar($msg) ? $msg : '')); }; };
    add_filter('wp_die_ajax_handler', $die);
    $call = function ($fn, array $post) {
        $_POST = $post; $_REQUEST = $post;
        ob_start();
        try { call_user_func(['TGS_Acc_Master_Gate', $fn]); return ['out' => ob_get_clean()]; }
        catch (RuntimeException $e) { return ['out' => ob_get_clean(), 'msg' => $e->getMessage()]; }
    };
    $uid2 = wp_insert_user(['user_login' => 'g4a_set_' . wp_rand(1000, 9999), 'user_pass' => wp_generate_password(), 'role' => 'administrator']);
    $cleanup_users[] = $uid2;
    $opt_before = get_site_option($G::SETTINGS_OPTION);
    wp_set_current_user($uid2);
    $res = $call('ajax_settings_save', ['price_jump_pct' => '80', 'nonce' => wp_create_nonce(TGS_Acc_Admin::NONCE)]);
    $check('lưu ngưỡng: quản trị shop → 403, không đổi', strpos($res['out'], '"success":false') !== false && get_site_option($G::SETTINGS_OPTION) === $opt_before, $res['out']);
    wp_set_current_user(1);
    $res = $call('ajax_settings_save', ['price_jump_pct' => '80', 'nonce' => 'sai']);
    $check('lưu ngưỡng: nonce sai → chặn, không đổi', ($res['out'] === '-1' || strpos($res['msg'] ?? '', '__ajax_done__-1') === 0) && get_site_option($G::SETTINGS_OPTION) === $opt_before);
    $res = $call('ajax_settings_save', ['price_jump_pct' => '900', 'nonce' => wp_create_nonce(TGS_Acc_Admin::NONCE)]);
    $check('lưu ngưỡng: 900 % → lỗi khoảng, không đổi', strpos($res['out'], '"success":false') !== false && $G::price_jump_pct() === 50.0);
    $res = $call('ajax_settings_save', ['price_jump_pct' => '80', 'nonce' => wp_create_nonce(TGS_Acc_Admin::NONCE)]);
    $check('lưu ngưỡng: quản trị mạng + nonce → lưu 80', strpos($res['out'], '"success":true') !== false && $G::price_jump_pct() === 80.0);
    $res = $call('ajax_settings', ['nonce' => wp_create_nonce(TGS_Acc_Admin::NONCE)]);
    $check('đọc cài đặt: có values / locked / limits / log', strpos($res['out'], '"limits"') !== false && strpos($res['out'], '"price_jump_pct":80') !== false && strpos($res['out'], '"log"') !== false);
    remove_filter('wp_die_ajax_handler', $die);
    remove_filter('wp_doing_ajax', '__return_true');

    // màn: tab + panel chỉ với quản trị mạng; JS chỉ nạp ở trang Cổng kế toán
    // Trang Cổng kế toán tự tạo khoá cổng chờ / đệm kết nối khi hiện — giữ và trả lại như cũ.
    $page_keep = ['cfg' => get_site_option(TGS_Acc_Config::OPTION, null), 'conn' => get_option('tgs_acc_conn_state', null)];
    register_shutdown_function(function () use ($page_keep) {
        $page_keep['cfg'] === null ? delete_site_option(TGS_Acc_Config::OPTION) : update_site_option(TGS_Acc_Config::OPTION, $page_keep['cfg']);
        $page_keep['conn'] === null ? delete_option('tgs_acc_conn_state') : update_option('tgs_acc_conn_state', $page_keep['conn']);
        delete_site_transient('tgs_okt_conn_' . get_current_blog_id());
    });
    $render = function () { ob_start(); include TGS_ACC_BRIDGE_PATH . 'admin/page-cong-ke-toan.php'; return ob_get_clean(); };
    $html = $render();
    $check('màn: quản trị mạng thấy tab + bảng hàng chờ + form ngưỡng', strpos($html, 'data-tab="gate"') !== false && strpos($html, 'id="taccHoldTable"') !== false && strpos($html, 'id="taccGateForm"') !== false);
    wp_set_current_user($uid2);
    $html2 = $render();
    $check('màn: quản trị shop không thấy tab cổng kiểm', strpos($html2, 'data-tab="gate"') === false && strpos($html2, 'taccHoldTable') === false);
    wp_set_current_user(1);
    $_GET = ['page' => 'tgs-shop-management', 'view' => TGS_Acc_Admin::VIEW];
    $G::enqueue();
    $check('màn: nạp assets/cong-kiem.js ở trang Cổng kế toán', wp_script_is('tgs-acc-cong-kiem', 'enqueued') && file_exists(TGS_ACC_BRIDGE_PATH . 'assets/cong-kiem.js'));
    wp_dequeue_script('tgs-acc-cong-kiem');
    $_GET = ['page' => 'tgs-shop-management', 'view' => 'khac'];
    $G::enqueue();
    $check('màn: trang khác không nạp', !wp_script_is('tgs-acc-cong-kiem', 'enqueued'));
    $_GET = [];
}

// ------------------------------------------------------------------------------------------------ 9. đếm lệch thuế (chỉ đọc)
$wpdb->query("UPDATE {$P} SET global_product_tax = 8, global_product_is_kct = 0 WHERE global_product_sku IN ('G4A-T1','G4A-T2','G4A-T3','G4A-T4','G4A-T5')");
$wpdb->query("UPDATE {$P} SET global_product_tax = NULL WHERE global_product_sku = 'G4A-T6'");
$feed['products'] = [
    $P1('G4A-T1', 'Hộp', ['taxRate' => 8]),
    $P1('G4A-T2', 'Hộp', ['taxRate' => 5]),
    $P1('G4A-T3', 'Hộp', ['taxRate' => null, 'isKct' => true]),
    $P1('G4A-T4', 'Hộp', ['taxRate' => null]),
    $P1('G4A-T5', 'Hộp', ['taxRate' => 7]),
    $P1('G4A-T6', 'Hộp', ['taxRate' => 10]),
    $P1('G4A-TX', 'Hộp', ['taxRate' => 8]),
];
$snap = md5(wp_json_encode($wpdb->get_results("SELECT * FROM {$P} WHERE global_product_sku LIKE 'G4A-T%' ORDER BY global_product_sku", ARRAY_A)));
$d = $S::tax_diff($api);
$check('đếm lệch thuế: 6 mã so được, khớp 1, lệch 5, 1 mã chỉ có ở kế toán', !is_wp_error($d) && $d['total'] === 6 && $d['same'] === 1 && $d['diff'] === 5 && $d['erpOnly'] === 1, wp_json_encode($d));
$check('đếm lệch thuế: phân loại khác mức 2 (8→5, 8→KCT) / kế toán chưa khai 1 / mức lạ 1 / WP chưa khai 1', !is_wp_error($d) && ($d['buckets']['khac-muc'] ?? 0) === 2 && ($d['buckets']['ketoan-chua-khai'] ?? 0) === 1 && ($d['buckets']['muc-la'] ?? 0) === 1 && ($d['buckets']['wp-chua-khai'] ?? 0) === 1, wp_json_encode($d['buckets'] ?? null));
$check('đếm lệch thuế: chỉ đọc (bảng mạng không đổi)', md5(wp_json_encode($wpdb->get_results("SELECT * FROM {$P} WHERE global_product_sku LIKE 'G4A-T%' ORDER BY global_product_sku", ARRAY_A))) === $snap);

echo ($fail ? 'KẾT QUẢ: SAI ' : 'KẾT QUẢ: ĐẠT ') . "{$ok}/" . ($ok + $fail) . "\n";
