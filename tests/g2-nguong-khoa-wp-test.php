<?php
/**
 * G2 — hằng wp-config THẮNG ô ngưỡng BH10 ở tab Cổng kiểm, màn biết ô bị khoá. Tự định nghĩa hằng rồi mới nạp WordPress:
 *   php wp-content/plugins/open-ketoan-bridge/tests/g2-nguong-khoa-wp-test.php
 * (hoặc: wp --exec="define('TGS_ACC_LEDGER_WINDOW_DAYS', 20);" eval-file …/tests/g2-nguong-khoa-wp-test.php)
 */
// [2026-12-23 Nguyễn Văn Thủy] G2 — test hằng wp-config thắng ngưỡng BH10 (đóng góp)
if (php_sapi_name() !== 'cli') exit;
if (!defined('TGS_ACC_LEDGER_WINDOW_DAYS')) define('TGS_ACC_LEDGER_WINDOW_DAYS', 20);
if (!defined('ABSPATH')) {
    $_SERVER['HTTP_HOST'] = getenv('WP_HOST') ?: 'localhost';
    $_SERVER['REQUEST_URI'] = '/';
    require dirname(__DIR__, 4) . '/wp-load.php';
}
if (!preg_match('/(\.local|127\.0\.0\.1|localhost)(:\d+)?$/i', (string) parse_url(network_site_url(), PHP_URL_HOST))) { fwrite(STDERR, "Từ chối: chỉ máy dev.\n"); exit(1); }
$ok = 0; $fail = 0;
$check = function ($name, $cond, $extra = '') use (&$ok, &$fail) { if ($cond) { $ok++; echo "  ok  {$name}\n"; } else { $fail++; echo "SAI: {$name}" . ($extra !== '' ? " — {$extra}" : '') . "\n"; } };
$G = 'TGS_Acc_Master_Gate';
$keep = [$G::SETTINGS_OPTION => get_site_option($G::SETTINGS_OPTION, null), $G::SETTINGS_LOG => get_site_option($G::SETTINGS_LOG, null)];
try {
    update_site_option($G::SETTINGS_OPTION, ['ledger_window_days' => 5, 'ledger_max_total' => 2000000]);
    $check('hằng thắng option: cửa sổ 20 ngày (option 5)', TGS_Acc_Ledger_Guard::setting('window_days') == 20 && $G::settings()['values']['ledger_window_days'] === 20);
    $check('ô không có hằng vẫn theo option (tiền 2.000.000)', TGS_Acc_Ledger_Guard::setting('max_total') == 2000000);
    $st = $G::settings();
    $check('màn biết ô bị khoá và bởi hằng nào (JS hiện "Đang bị khoá bởi wp-config")', ($st['locked']['ledger_window_days'] ?? '') === 'TGS_ACC_LEDGER_WINDOW_DAYS' && !isset($st['locked']['ledger_max_total']));
    $r = $G::save_settings(['ledger_window_days' => 7], 1);
    $check('lưu ô bị khoá → 409, option không đổi', is_wp_error($r) && ($r->get_error_data()['status'] ?? 0) === 409 && get_site_option($G::SETTINGS_OPTION)['ledger_window_days'] === 5);
} finally {
    foreach ($keep as $o => $v) { $v === null ? delete_site_option($o) : update_site_option($o, $v); }
}
echo ($fail ? 'KẾT QUẢ: SAI ' : 'KẾT QUẢ: ĐẠT ') . "{$ok}/" . ($ok + $fail) . "\n";
exit($fail ? 1 : 0);
