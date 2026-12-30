<?php
/**
 * G7 / NT-BH-151 — lượt khuyến mại theo khách cho shop nguồn local: lúc nhận đơn có mã hạn mức theo khách, tgs_pos gọi bộ lọc
 * tgs_pos_promo_customer_refresh → cầu nối (TGS_Acc_Promo_Local::refresh_customer) hỏi kế toán bằng PHIÊN THU NGÂN (catalog:read, không khoá
 * website) GET /api/v1/m/pos/promo/quota?phone= rồi ghi qua tgs_pos_promo_store_customer_quota(). Chạy trên WordPress multisite TẠM có tgs_pos
 * (bảng lượt theo khách) + cầu nối bật, site 2 = shop thử, và MÁY KẾ TOÁN GIẢ (tests/g6b-stub-ke-toan.php):
 *
 *   G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> php -S 127.0.0.1:<cổng> wp-content/plugins/open-ketoan-bridge/tests/g6b-stub-ke-toan.php &
 *   POS_SECURITY_DISPOSABLE=1 G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> G6B_STUB_URL=http://localhost:<cổng> \
 *     php wp-content/plugins/open-ketoan-bridge/tests/g7-km-khach-local-wp-test.php
 *
 * Kiểm: đúng quyền catalog:read, SĐT chỉ chữ số, mã đã hỏi; ghi số kế toán đếm + mã khách chính; đệm 60 giây (không hỏi lại); kế toán lỗi /
 * bản cũ (không có khoá customer) → không ghi, nghỉ 60 giây (đơn sau không chờ); kế toán chậm → trả về ≤ 4,5 giây; mã kế toán không còn hạn mức
 * theo khách → xoá dòng của SĐT. Mã thử G7K-*, tự dọn.
 */
// [2026-12-30 Võ Hoàng] G7 — test cầu nối hỏi lượt theo khách lúc bán cho shop local (đóng góp)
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
if (!class_exists('TGS_Acc_Promo_Local') || !method_exists('TGS_Acc_Promo_Local', 'refresh_customer') || !class_exists('TGS_Acc_Ketoan_Session') || !TGS_Acc_Ketoan_Session::available()
    || !function_exists('tgs_pos_promo_store_customer_quota') || !get_site($SITE)) {
    fwrite(STDERR, "Cần cầu nối có refresh_customer + tgs_pos có bảng lượt theo khách + site $SITE.\n");
    exit(2);
}
$ping = wp_remote_get($STUB . '/rang-khong', ['timeout' => 3]);
if (is_wp_error($ping)) { fwrite(STDERR, "Máy kế toán giả không trả lời ở $STUB.\n"); exit(2); }
global $wpdb;
$P = 'TGS_Acc_Promo_Local';
$S = 'TGS_POS_Promo_Store';

$ctl = [];
$put = static function () use (&$ctl, $DIR) { file_put_contents($DIR . '/control.json', json_encode($ctl, JSON_UNESCAPED_UNICODE)); return true; };
$calls = static function () use ($DIR) {
    return array_values(array_filter(array_map(static function ($l) { return json_decode($l, true); }, file($DIR . '/calls.jsonl', FILE_IGNORE_NEW_LINES) ?: [])));
};
$qcalls = static function () use ($calls) { return array_values(array_filter($calls(), static function ($c) { return $c['path'] === '/api/v1/m/pos/promo/quota'; })); };
$ssos = static function () use ($calls) { return array_values(array_filter($calls(), static function ($c) { return $c['path'] === '/api/v1/auth/wp-sso'; })); };
foreach (['calls.jsonl', 'used.json', 'tokens.json'] as $f) @unlink($DIR . '/' . $f);
touch($DIR . '/calls.jsonl');
$put();

$S::ensure_schema();
$staff = g5_user('kmkhach_b2', [$SITE => 'tmd_pos_user']);
$CFG = TGS_Acc_Config::OPTION;
$orig_cfg = TGS_Acc_Site::opt($SITE, $CFG, null);
$orig_net = get_site_option($CFG, null);
$orig_branch = TGS_Acc_Site::opt($SITE, 'tgs_acc_branch_code', null);
$orig_warn = get_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION, null);
$flush = static function () use ($wpdb) {
    foreach ((array) $wpdb->get_col("SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE '_site_transient_tgs_acc_ss_%' OR meta_key LIKE '_site_transient_tgs_acc_promo_cust%'") as $k) {
        delete_site_transient(substr($k, strlen('_site_transient_')));
    }
};
$clean = static function () use ($wpdb, $S) {
    foreach (['cust_def', 'cust_quota', 'uses', 'log'] as $n) $wpdb->query('DELETE FROM ' . $S::table($n) . " WHERE policy_key LIKE 'G7K-%'");
};
$clean();
$flush();
$v = is_array($orig_cfg) ? $orig_cfg : [];
$v['url'] = $STUB;
$v['key'] = 'kt_km_khach_stub_khong_that';
TGS_Acc_Site::set($SITE, $CFG, $v);
$n = is_array($orig_net) ? $orig_net : [];
$n['sso_secret'] = $SECRET;
update_site_option($CFG, $n);
if ((string) TGS_Acc_Source::shop_code($SITE) === '') TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', (string) (TGS_POS_React_Shell::branch_code($SITE) ?: 'KMKTEST'));
$BR = strtoupper((string) TGS_Acc_Source::shop_code($SITE));
check('site thử có mã chi nhánh, cầu nối và vé tgs_pos cùng mã', $BR !== '' && strtoupper((string) TGS_POS_React_Shell::branch_code($SITE)) === $BR, $BR);
switch_to_blog($SITE);
wp_set_current_user($staff);

// Mức chung (cầu nối kéo 5 phút / lần): G7K-A 2 lượt mỗi khách.
tgs_pos_promo_store_customer_quota(['phone' => '', 'items' => [['key' => 'G7K-A', 'quota' => 2, 'used' => 0], ['key' => 'G7K-B', 'quota' => 1, 'used' => 0]]], ['keys' => ['G7K-A', 'G7K-B'], 'complete' => true]);
check('mức chung: G7K-A, G7K-B có hạn mức theo khách', $S::customer_keys(['G7K-A', 'G7K-B', 'G7K-X']) === ['G7K-A', 'G7K-B']);
$st = $S::customer_state('0901234567', ['G7K-A']);
check('chưa hỏi kế toán: chỉ đếm đơn WP (0/2), chưa kéo theo SĐT', ($st[0]['used'] ?? -1) === 0 && ($st[0]['pulled'] ?? true) === false && $st[0]['customer'] === '0901234567', $st);

// ---------------- hỏi được kế toán
$ctl = ['cust' => ['0901234567' => ['code' => 'KH-0901', 'partners' => ['KH-0901', 'KH-0901B'], 'items' => [['key' => 'G7K-A', 'quota' => 2, 'used' => 1], ['key' => 'G7K-B', 'quota' => 1, 'used' => 0]]]]];
$put();
$r = apply_filters('tgs_pos_promo_customer_refresh', null, $BR, '0901 234-567', ['G7K-B', 'G7K-A']);
$q = $qcalls();
$sso = $ssos();
check('hỏi kế toán bằng phiên thu ngân: một lượt, Bearer, đúng chi nhánh', $r === true && count($q) === 1 && $q[0]['auth'] === 'bearer' && strtoupper((string) $q[0]['q']['branch']) === $BR, [$r, $q]);
check('vé xin đúng quyền catalog:read (không quyền ghi)', $sso && ($sso[count($sso) - 1]['sso']['perms'] ?? null) === ['catalog:read'], $sso);
check('SĐT gửi chỉ chữ số; mã đã hỏi xếp chữ', ($q[0]['q']['phone'] ?? '') === '0901234567' && ($q[0]['q']['keys'] ?? '') === 'G7K-A,G7K-B', $q[0]['q'] ?? null);
$st = $S::customer_state('0901234567', ['G7K-A', 'G7K-B']);
check('ghi số kế toán đếm + mã khách chính: G7K-A 1/2, G7K-B 0/1, khách KH-0901', count($st) === 2 && $st[0]['used'] === 1 && $st[0]['left'] === 1 && $st[0]['customer'] === 'KH-0901'
    && $st[0]['pulled'] && $st[1]['used'] === 0, $st);

// ---------------- đệm 60 giây
$r = apply_filters('tgs_pos_promo_customer_refresh', null, $BR, '0901234567', ['G7K-A', 'G7K-B']);
check('hỏi lại ngay cùng SĐT × mã: dùng đệm, không gọi kế toán', $r === null && count($qcalls()) === 1, count($qcalls()));

// ---------------- kế toán bỏ hạn mức theo khách của một mã
$flush();
$ctl['cust']['0901234567']['items'] = [['key' => 'G7K-A', 'quota' => 2, 'used' => 2]];
$put();
$r = apply_filters('tgs_pos_promo_customer_refresh', null, $BR, '0901234567', ['G7K-A', 'G7K-B']);
$st = $S::customer_state('0901234567', ['G7K-A', 'G7K-B']);
$ex = array_column($st, null, 'key');
check('kế toán không trả G7K-B → xoá dòng của SĐT (còn mức chung, đếm đơn WP); G7K-A 2/2 → hết lượt', $r === true && ($ex['G7K-A']['used'] ?? 0) === 2
    && ($ex['G7K-B']['pulled'] ?? true) === false && count($S::customer_shorts('0901234567', ['G7K-A'])) === 1, $st);
check('câu báo hết lượt như kế toán (mã khách chính)', strpos($S::customer_message($S::customer_shorts('0901234567', ['G7K-A'])), 'Khách KH-0901 đã dùng hết lượt khuyến mại: G7K-A (đã dùng 2/2)') === 0,
    $S::customer_message($S::customer_shorts('0901234567', ['G7K-A'])));

// ---------------- kế toán lỗi → nghỉ, không ghi
$flush();
$ctl['cust_mode'] = 'e500';
$put();
$before = count($qcalls());
$r = apply_filters('tgs_pos_promo_customer_refresh', null, $BR, '0907777777', ['G7K-A']);
check('kế toán lỗi 500: không ghi, trả nguyên (tgs_pos đếm đơn WP)', $r === null && count($qcalls()) === $before + 1 && ($S::customer_state('0907777777', ['G7K-A'])[0]['pulled'] ?? true) === false);
$r = apply_filters('tgs_pos_promo_customer_refresh', null, $BR, '0908888888', ['G7K-A']);
check('vừa lỗi: nghỉ 60 giây — đơn kế tiếp không gọi kế toán', $r === null && count($qcalls()) === $before + 1, count($qcalls()) - $before);

// ---------------- kế toán bản cũ (không có khoá customer)
$flush();
$ctl['cust_mode'] = 'old';
$put();
$r = apply_filters('tgs_pos_promo_customer_refresh', null, $BR, '0907777777', ['G7K-A']);
check('kế toán bản cũ (không trả customer): không ghi, nghỉ', $r === null && get_site_transient($P::CUST_BACKOFF) !== false && ($S::customer_state('0907777777', ['G7K-A'])[0]['pulled'] ?? true) === false);

// ---------------- kế toán chậm
$flush();
$ctl['cust_mode'] = 'slow';
$ctl['slow'] = 8;
$put();
$t0 = microtime(true);
$r = apply_filters('tgs_pos_promo_customer_refresh', null, $BR, '0906666666', ['G7K-A']);
$dt = microtime(true) - $t0;
check('kế toán treo: nhận đơn chờ ngắn (≤ 4,5 giây), không ghi', $r === null && $dt <= 4.5, round($dt, 2));

// ---------------- đầu vào lạ
$flush();
$ctl['cust_mode'] = 'ok';
$put();
$before = count($qcalls());
check('SĐT dưới 9 số / không mã / chưa đăng nhập: không gọi kế toán', apply_filters('tgs_pos_promo_customer_refresh', null, $BR, '12345', ['G7K-A']) === null
    && apply_filters('tgs_pos_promo_customer_refresh', null, $BR, '0901234567', []) === null && count($qcalls()) === $before);
wp_set_current_user(0);
check('không có thu ngân (người dùng 0): không gọi', apply_filters('tgs_pos_promo_customer_refresh', null, $BR, '0901234567', ['G7K-A']) === null && count($qcalls()) === $before);

// ---------------- dọn
restore_current_blog();
$clean();
$flush();
$orig_cfg === null ? TGS_Acc_Site::del($SITE, $CFG) : TGS_Acc_Site::set($SITE, $CFG, $orig_cfg);
$orig_net === null ? delete_site_option($CFG) : update_site_option($CFG, $orig_net);
$orig_branch === null ? TGS_Acc_Site::del($SITE, 'tgs_acc_branch_code') : TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', $orig_branch);
$orig_warn === null ? delete_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION) : update_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION, $orig_warn);
check('dọn: không còn dòng thử, trả lại cấu hình kết nối', (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $S::table('cust_quota') . " WHERE policy_key LIKE 'G7K-%'") === 0
    && TGS_Acc_Site::opt($SITE, $CFG, null) === $orig_cfg && get_site_option($CFG, null) === $orig_net);
g5_done();
