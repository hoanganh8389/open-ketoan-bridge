<?php
/**
 * G4a — hằng wp-config THẮNG ô cài đặt của cổng kiểm. Chạy với hai hằng:
 *
 *   wp --exec="define('TGS_ACC_MASTER_PRICE_JUMP_PCT', 30); define('TGS_ACC_MASTER_TAX_FILL_EMPTY', false);" eval-file …/tests/master-gate-locked-wp-test.php
 *
 * Tự dọn: trả option cài đặt + nhật ký như cũ.
 */
// [2026-12-23 Nguyễn Văn Thủy] G4a — test hằng wp-config thắng option (đóng góp)

if (!defined('ABSPATH')) { exit(1); }
if (!preg_match('/(\.local|127\.0\.0\.1|localhost)$/i', (string) parse_url(network_site_url(), PHP_URL_HOST))) { fwrite(STDERR, "Từ chối: chỉ chạy trên WordPress thử.\n"); exit(1); }
if (!defined('TGS_ACC_MASTER_PRICE_JUMP_PCT') || !defined('TGS_ACC_MASTER_TAX_FILL_EMPTY')) { fwrite(STDERR, "Cần định nghĩa hai hằng (xem đầu tệp).\n"); exit(1); }
$ok = 0; $fail = 0;
$check = function ($name, $cond, $extra = '') use (&$ok, &$fail) { if ($cond) { $ok++; echo "  ok  {$name}\n"; } else { $fail++; echo "SAI: {$name}" . ($extra !== '' ? " — {$extra}" : '') . "\n"; } };
$G = 'TGS_Acc_Master_Gate';
$keep = [$G::SETTINGS_OPTION => get_site_option($G::SETTINGS_OPTION, null), $G::SETTINGS_LOG => get_site_option($G::SETTINGS_LOG, null)];
register_shutdown_function(function () use ($keep) { foreach ($keep as $o => $v) { $v === null ? delete_site_option($o) : update_site_option($o, $v); } });

update_site_option($G::SETTINGS_OPTION, ['price_jump_pct' => 80, 'tax_fill_empty' => true, 'mass_stop_sale' => 7]);
$check('hằng thắng option: ngưỡng giá 30 (option 80), điền thuế tắt (option bật)', $G::price_jump_pct() === 30.0 && $G::tax_fill_empty() === false);
$check('ô không có hằng vẫn theo option (tắt bán hàng loạt 7)', $G::mass_stop_sale() === 7);
$st = $G::settings();
$check('màn biết ô bị khoá và bởi hằng nào', ($st['locked']['price_jump_pct'] ?? '') === 'TGS_ACC_MASTER_PRICE_JUMP_PCT' && ($st['locked']['tax_fill_empty'] ?? '') === 'TGS_ACC_MASTER_TAX_FILL_EMPTY' && !isset($st['locked']['mass_stop_sale']));
$r = $G::save_settings(['price_jump_pct' => 60], 1);
$check('lưu ô bị khoá → 409, option không đổi', is_wp_error($r) && ($r->get_error_data()['status'] ?? 0) === 409 && get_site_option($G::SETTINGS_OPTION)['price_jump_pct'] === 80);
$check('luật giá dùng ngưỡng hằng: +40 % bị giữ, +20 % qua', $G::price_issue(140000, 100000) === $G::R_PRICE_JUMP && $G::price_issue(120000, 100000) === null);
echo ($fail ? 'KẾT QUẢ: SAI ' : 'KẾT QUẢ: ĐẠT ') . "{$ok}/" . ($ok + $fail) . "\n";
