<?php
/**
 * [2026-12-30] G4a — hàng chờ duyệt giá TỰ ĐÓNG khi kế toán trả về đúng giá đang dùng (UAT 2.1 / 2.2: giá về 0, giá ×100 rồi sửa lại).
 * Chạy TRONG WordPress thử (host .local / localhost), bridge đã nạp:
 *
 *   wp eval-file wp-content/plugins/open-ketoan-bridge/tests/master-gate-tu-dong-wp-test.php
 *
 * Client kế toán giả (không gọi mạng). Mã thử G4AZ-T*; tự dọn: xoá mã thử, trả option kéo danh mục như cũ, xoá dòng hàng chờ mới.
 * KHÔNG chạy trên site thật.
 */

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
if (!$G::strict()) {
    echo "  ·   cổng TẮT (TGS_ACC_STRICT_MASTER=false) — không có hàng chờ để đóng, bỏ qua bài này\n";
    echo "KẾT QUẢ: 0 đạt, 0 sai\n";
    return;
}

$opts = [$S::CURSOR, $S::CURSOR_VERSION_OPT, $S::LAST, $S::LOCK, $S::DIRTY, $G::DB_OPTION, $G::SETTINGS_OPTION];
$keep = [];
foreach ($opts as $o) { $keep[$o] = get_site_option($o, null); }
delete_site_option($G::SETTINGS_OPTION);
$had_table = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $H));
$hold_max = $had_table ? (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$H}") : 0;
$own_list = false;
$list = $wpdb->get_row("SELECT global_htsoft_price_list_id id, price_list_code code FROM {$L} WHERE COALESCE(is_deleted, 0) = 0 ORDER BY global_htsoft_price_list_id LIMIT 1", ARRAY_A);
if (!$list) {
    $wpdb->insert($L, ['price_list_code' => 'G4AZTEST', 'price_list_name' => 'G4AZ test', 'price_list_status' => 1, 'is_deleted' => 0]);
    $list = ['id' => (int) $wpdb->insert_id, 'code' => 'G4AZTEST'];
    $own_list = true;
}
$LID = (int) $list['id'];
$LC = (string) $list['code'];
register_shutdown_function(function () use ($wpdb, $P, $U, $C, $L, $H, $keep, $had_table, $hold_max, $own_list, $LID) {
    foreach ([$P, $U, $C, $wpdb->base_prefix . 'global_milk_under24m'] as $t) { $wpdb->query("DELETE FROM {$t} WHERE global_product_sku LIKE 'G4AZ-T%'"); }
    if ($own_list) { $wpdb->delete($L, ['global_htsoft_price_list_id' => $LID]); }
    if (!$had_table) { $wpdb->query("DROP TABLE IF EXISTS {$H}"); } else { $wpdb->query($wpdb->prepare("DELETE FROM {$H} WHERE id > %d", $hold_max)); }
    foreach ($keep as $o => $v) { $v === null ? delete_site_option($o) : update_site_option($o, $v); }
});

$now = current_time('mysql');
$seed = function ($sku, $price) use ($wpdb, $P, $U, $C, $LID, $now) {
    $wpdb->insert($P, ['global_product_sku' => $sku, 'global_product_name' => "Mã thử {$sku}", 'global_product_unit' => 'Hộp', 'global_product_status' => '1',
        'global_product_htsoft_type' => 0, 'global_product_tax' => 8, 'global_blog_id' => get_main_site_id(), 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
    $wpdb->insert($U, ['global_product_sku' => $sku, 'convert_unit' => 'Hộp', 'convert_from_tgs' => 1, 'convert_to_htsoft' => 1, 'is_default_unit' => 1, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
    $wpdb->insert($C, ['price_list_id' => $LID, 'global_product_sku' => $sku, 'convert_unit' => 'Hộp', 'unit_price' => $price, 'convert_from_tgs' => 1, 'convert_to_htsoft' => 1, 'is_default_unit' => 1, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
};
foreach (['G4AZ-T1', 'G4AZ-T2', 'G4AZ-T3', 'G4AZ-T4'] as $s) { $seed($s, 216000); }
$price = function ($sku) use ($wpdb, $C, $LID) { $v = $wpdb->get_var($wpdb->prepare("SELECT unit_price FROM {$C} WHERE price_list_id = %d AND global_product_sku = %s AND convert_unit = 'Hộp'", $LID, $sku)); return $v === null ? null : (float) $v; };
$holds = function ($sku) use ($wpdb, $H) {
    if (!$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $H))) { return []; }
    return (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM {$H} WHERE sku = %s ORDER BY id", $sku), ARRAY_A);
};
$pending = function ($sku) use ($holds) { return array_values(array_filter($holds($sku), static function ($r) { return $r['status'] === 'pending'; })); };

$feed = ['prices' => []];
$api = new class($feed) {
    public $f;
    public function __construct(&$f) { $this->f = &$f; }
    public function ready() { return true; }
    public function get($path, array $q = []) {
        if (substr($path, -5) === '/meta') { return ['data' => ['priceLists' => [], 'branches' => [], 'groups' => [], 'tombstones' => [], 'serverTime' => '']]; }
        if (substr($path, -8) === 'products') { return ['data' => ['items' => [], 'next' => '', 'more' => false]]; }
        return ['data' => ['items' => $this->f['prices'], 'next' => '', 'more' => false]];
    }
};
$PR = function ($sku, $p) use ($LC) { return ['priceListCode' => $LC, 'sku' => $sku, 'unit' => 'Hộp', 'price' => $p, 'isDefaultUnit' => false]; };
$sync = function (array $prices, $dry = false) use ($S, $api, &$feed) { $feed['prices'] = $prices; return (new $S())->sync(['api' => $api, 'full' => true, 'dry' => $dry]); };
$notes = function ($r) { return is_array($r) ? implode("\n", (array) $r['notes']) : ''; };

// ---------------------------------------------------------------- 1. UAT 2.1: giá về 0 rồi kế toán sửa lại đúng giá cũ
$r = $sync([$PR('G4AZ-T1', 0)]);
$p1 = $pending('G4AZ-T1');
$check('giá về 0 → giữ giá cũ, 1 dòng chờ price-to-zero', $price('G4AZ-T1') === 216000.0 && count($p1) === 1 && $p1[0]['rule'] === $G::R_PRICE_ZERO, wp_json_encode($holds('G4AZ-T1')));
$r = $sync([$PR('G4AZ-T1', 216000)]);
$h1 = $holds('G4AZ-T1');
$check('kế toán trả về đúng giá đang dùng → dòng chờ tự đóng (không còn pending)', count($pending('G4AZ-T1')) === 0, wp_json_encode($h1));
$check('  → lý do đóng ghi ở close_reason = same-as-current, decided_at có, decided_by = 0',
    isset($h1[0]['close_reason']) && $h1[0]['close_reason'] === $G::CLOSE_SAME && $h1[0]['status'] === $G::ST_SUPERSEDED && !empty($h1[0]['decided_at']) && (int) $h1[0]['decided_by'] === 0, wp_json_encode($h1));
$check('  → nhật ký lượt kéo có dòng "tự đóng … trả về đúng giá trị đang dùng" (không ghi giá trị)',
    strpos($notes($r), 'tự đóng 1 dòng chờ duyệt — kế toán trả về đúng giá trị đang dùng') !== false && strpos($notes($r), '216000') === false, $notes($r));
$check('  → giá vẫn 216.000', $price('G4AZ-T1') === 216000.0);

// ---------------------------------------------------------------- 2. UAT 2.2: giá ×100 rồi sửa lại
$sync([$PR('G4AZ-T2', 21600000)]);
$p2 = $pending('G4AZ-T2');
$check('giá ×100 → 1 dòng chờ price-jump', count($p2) === 1 && $p2[0]['rule'] === $G::R_PRICE_JUMP, wp_json_encode($holds('G4AZ-T2')));
$sync([$PR('G4AZ-T2', 21600000)]);
$check('kế toán gửi lại đúng giá ×100 → vẫn chờ (đếm thêm lần thấy, không tự đóng)', count($pending('G4AZ-T2')) === 1 && (int) $pending('G4AZ-T2')[0]['seen_count'] === 2);
$sync([$PR('G4AZ-T2', 216000)]);
$h2 = $holds('G4AZ-T2');
$check('giá ×100 rồi trả về giá đang dùng → tự đóng, lý do same-as-current', count($pending('G4AZ-T2')) === 0 && ($h2[0]['close_reason'] ?? '') === $G::CLOSE_SAME, wp_json_encode($h2));

// ---------------------------------------------------------------- 3. cùng lượt: mã khác bị giữ TRƯỚC, mã này trả về giá cũ SAU
$sync([$PR('G4AZ-T3', 0)]);
$check('T3 về 0 → chờ', count($pending('G4AZ-T3')) === 1);
$r = $sync([$PR('G4AZ-T4', 0), $PR('G4AZ-T3', 216000)]);
$check('cùng lượt: T4 bị giữ trước vẫn không làm sót T3 — T3 tự đóng', count($pending('G4AZ-T3')) === 0 && ($holds('G4AZ-T3')[0]['close_reason'] ?? '') === $G::CLOSE_SAME, wp_json_encode($holds('G4AZ-T3')));
$check('  → T4 vào hàng chờ', count($pending('G4AZ-T4')) === 1);

// ---------------------------------------------------------------- 4. giá mới khác qua luật → đóng với lý do passed-rule
$sync([$PR('G4AZ-T4', 230000)]);
$h4 = $holds('G4AZ-T4');
$check('giá mới hợp lệ (đổi < 50 %) → ghi giá mới, dòng chờ đóng lý do passed-rule', $price('G4AZ-T4') === 230000.0 && count($pending('G4AZ-T4')) === 0 && ($h4[0]['close_reason'] ?? '') === $G::CLOSE_PASSED, wp_json_encode($h4));

// ---------------------------------------------------------------- 5. đã bỏ qua thì giữ nguyên; chạy thử (dry) không đóng
$sync([$PR('G4AZ-T1', 0)]);
$id = (int) ($pending('G4AZ-T1')[0]['id'] ?? 0);
$G::ignore($id, 1);
$sync([$PR('G4AZ-T1', 216000)]);
$row = $wpdb->get_row($wpdb->prepare("SELECT status, close_reason FROM {$H} WHERE id = %d", $id), ARRAY_A);
$check('dòng đã bỏ qua: giá trả về cũng không đổi trạng thái (vẫn ignored)', $row && $row['status'] === $G::ST_IGNORED && $row['close_reason'] === null, wp_json_encode($row));
$sync([$PR('G4AZ-T2', 0)]);
$sync([$PR('G4AZ-T2', 216000)], true);
$check('chạy thử (dry) không đóng dòng chờ', count($pending('G4AZ-T2')) === 1);
$sync([$PR('G4AZ-T2', 216000)]);
$check('chạy thật sau đó thì đóng', count($pending('G4AZ-T2')) === 0);

// ---------------------------------------------------------------- 6. bảng bản cũ (v1, chưa có close_reason) tự nâng khi kéo
update_site_option($G::DB_OPTION, '1');
$sync([$PR('G4AZ-T3', 216000)]);
$check('bảng bản cũ: lượt kéo tự nâng lên bản mới (có cột close_reason)', get_site_option($G::DB_OPTION) === $G::DB_VERSION && (bool) $wpdb->get_var("SHOW COLUMNS FROM {$H} LIKE 'close_reason'"));

echo "KẾT QUẢ: {$ok} đạt, {$fail} sai\n";
if ($fail) { exit(1); }
