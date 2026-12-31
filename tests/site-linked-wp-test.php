<?php
/**
 * [2026-12-30] G9b (phiếu UAT 8.2) — filter `tgs_pos_ketoan_site_linked`: tgs_pos chỉ ghi dấu "đã từng nối kế toán" khi cầu nối trả lời
 * site đã bắt tay kế toán được VÀ đã kéo xong danh mục cho site đó. Chạy TRONG WordPress thử (multisite, có blog 3):
 *
 *   wp eval-file wp-content/plugins/open-ketoan-bridge/tests/site-linked-wp-test.php
 *
 * Client kế toán giả, bắt tay giả bằng đệm kết nối 60 giây (site transient tgs_okt_conn_<blog>) — không gọi mạng. Tự dọn. KHÔNG chạy trên site thật.
 */

if (!defined('ABSPATH')) { exit(1); }
if (!preg_match('/(\.local|127\.0\.0\.1|localhost)$/i', (string) parse_url(network_site_url(), PHP_URL_HOST))) {
    fwrite(STDERR, "Từ chối: chỉ chạy trên WordPress thử.\n");
    exit(1);
}
$ok = 0; $fail = 0;
$check = function ($name, $cond, $extra = '') use (&$ok, &$fail) { if ($cond) { $ok++; echo "  ok  {$name}\n"; } else { $fail++; echo "SAI: {$name}" . ($extra !== '' ? " — {$extra}" : '') . "\n"; } };

global $wpdb;
$S = 'TGS_Acc_Catalog_Sync';
$B = (int) (getenv('TGS_TEST_BLOG') ?: 3);
$CODE = 'G9B-BR' . $B;
$TR = 'tgs_okt_conn_' . $B;
$PLT = $wpdb->base_prefix . 'global_htsoft_price_list';
$keep = [];
foreach ([$S::BRANCHES_SEEN, $S::CURSOR, $S::CURSOR_VERSION_OPT, $S::LAST, $S::LOCK, $S::DIRTY] as $o) { $keep[$o] = get_site_option($o, null); }
$keepBr = get_blog_option($B, 'tgs_acc_branch_code', null);
$ownList = 0;
if (!(int) $wpdb->get_var("SELECT COUNT(*) FROM {$PLT} WHERE COALESCE(is_deleted,0)=0 AND is_company_default = 1")) {
    $wpdb->insert($PLT, ['price_list_code' => 'G9BBR', 'price_list_name' => 'G9B bridge test', 'price_list_status' => 1, 'is_deleted' => 0, 'is_company_default' => 1]);
    $ownList = (int) $wpdb->insert_id;
}
register_shutdown_function(function () use ($keep, $keepBr, $B, $TR, $wpdb, $PLT, $ownList) {
    foreach ($keep as $o => $v) { $v === null ? delete_site_option($o) : update_site_option($o, $v); }
    $keepBr === null ? delete_blog_option($B, 'tgs_acc_branch_code') : update_blog_option($B, 'tgs_acc_branch_code', $keepBr);
    delete_site_transient($TR);
    if ($ownList) { $wpdb->delete($PLT, ['global_htsoft_price_list_id' => $ownList]); }
});
$memo = new ReflectionProperty('TGS_Acc_Connection', 'memo');
$memo->setAccessible(true);
$hand = function ($okHand) use ($B, $TR, $memo) {
    $memo->setValue(null, []);
    if ($okHand === null) { delete_site_transient($TR); return; }
    set_site_transient($TR, ['blog' => $B, 'state' => $okHand ? 'connected' : 'standalone', 'ok' => (bool) $okHand, 'url' => '', 'tenant' => $okHand ? 'T' : '',
        'key_mode' => 'legacy', 'checked_at' => gmdate('c'), 'error' => '', 'conditions' => []], 60);
};
$api = function ($fail, array $known) {
    return new class($fail, $known) {
        private $fail; private $known;
        public function __construct($fail, $known) { $this->fail = $fail; $this->known = $known; }
        public function ready() { return true; }
        public function get($path, array $q = []) {
            if (substr($path, -5) === '/meta') { return ['data' => ['priceLists' => [], 'branches' => [], 'knownBranches' => $this->known, 'groups' => [], 'tombstones' => [], 'serverTime' => '']]; }
            if ($this->fail) { return new WP_Error('UNREACHABLE', 'không tới được kế toán'); }
            return ['data' => ['items' => [], 'next' => '', 'more' => false]];
        }
    };
};
$http = [];
add_filter('pre_http_request', function ($pre, $args, $url) use (&$http) { $http[] = $url; return new WP_Error('tgs_test_blocked', 'chặn'); }, 1, 3);

$check('filter tgs_pos_ketoan_site_linked có đăng ký', has_filter('tgs_pos_ketoan_site_linked', [$S, 'site_linked']) !== false);

// 1. Shop mới: chưa mã chi nhánh, chưa kéo danh mục — dù bắt tay được (khoá chung) vẫn chưa nối, không gọi mạng
delete_site_option($S::BRANCHES_SEEN);
delete_blog_option($B, 'tgs_acc_branch_code');
$hand(true);
$http = [];
$check('shop mới (chưa mã chi nhánh, chưa kéo danh mục) → chưa nối', apply_filters('tgs_pos_ketoan_site_linked', false, $B) === false);
$check('  → không gọi kế toán', $http === [], wp_json_encode($http));
$check('  lý do (màn mạng POS React): no_branch', apply_filters('tgs_pos_ketoan_site_link_reason', '', $B) === 'no_branch');

// 2. Có mã chi nhánh, chưa kéo
update_blog_option($B, 'tgs_acc_branch_code', $CODE);
$check('có mã chi nhánh, chưa lượt kéo nào thấy chi nhánh → chưa nối', $S::pulled_for($B) === false && apply_filters('tgs_pos_ketoan_site_linked', false, $B) === false);
$check('  lý do: not_pulled', apply_filters('tgs_pos_ketoan_site_link_reason', '', $B) === 'not_pulled');

// 3. Lượt kéo: chạy thử / lỗi giữa chừng / kế toán không biết chi nhánh → không ghi
(new $S())->sync(['api' => $api(false, [$CODE]), 'full' => true, 'dry' => true]);
$check('kéo thử (dry) không ghi chi nhánh đã thấy', $S::pulled_for($B) === false);
$r = (new $S())->sync(['api' => $api(true, [$CODE]), 'full' => true]);
$check('lượt kéo lỗi giữa chừng không ghi', is_wp_error($r) && $S::pulled_for($B) === false);
(new $S())->sync(['api' => $api(false, ['CN-KHAC']), 'full' => true]);
$check('kế toán không báo chi nhánh của site → vẫn chưa kéo cho site', $S::pulled_for($B) === false);

// 4. Lượt kéo thành công thấy chi nhánh
$r = (new $S())->sync(['api' => $api(false, [$CODE]), 'full' => true]);
$seen = (array) get_site_option($S::BRANCHES_SEEN, []);
$check('lượt kéo thành công ghi chi nhánh đã thấy (giữ cả chi nhánh cũ)', !is_wp_error($r) && isset($seen[$CODE], $seen['CN-KHAC']) && $S::pulled_for($B) === true, wp_json_encode($seen));
$t0 = $seen[$CODE];
(new $S())->sync(['api' => $api(false, [$CODE]), 'full' => true]);
$check('kéo lại không ghi đè thời điểm thấy lần đầu', ((array) get_site_option($S::BRANCHES_SEEN, []))[$CODE] === $t0);

// 5. Bắt tay
$hand(false);
$check('đã kéo danh mục, bắt tay hỏng → chưa nối', apply_filters('tgs_pos_ketoan_site_linked', false, $B) === false);
$check('  lý do: handshake_failed', apply_filters('tgs_pos_ketoan_site_link_reason', '', $B) === 'handshake_failed');
$hand(true);
$check('đã kéo danh mục + bắt tay được → đã nối', apply_filters('tgs_pos_ketoan_site_linked', false, $B) === true);
$check('  lý do: rỗng (đã nối)', apply_filters('tgs_pos_ketoan_site_link_reason', '', $B) === '');
$check('filter lý do có đăng ký; lý do từ nơi khác giữ nguyên; blog 0 → no_branch', has_filter('tgs_pos_ketoan_site_link_reason', [$S, 'site_link_reason']) !== false
    && apply_filters('tgs_pos_ketoan_site_link_reason', 'x', $B) === 'x' && $S::site_link_reason('', 0) === 'no_branch');
$check('giá trị true từ nơi khác (đường lùi) giữ nguyên', apply_filters('tgs_pos_ketoan_site_linked', true, 0) === true);
$check('blog 0 / âm → chưa nối', $S::site_linked(false, 0) === false && $S::site_linked(false, -1) === false);

echo "KẾT QUẢ: {$ok} đạt, {$fail} sai\n";
if ($fail) { exit(1); }
