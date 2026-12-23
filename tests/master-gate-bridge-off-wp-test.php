<?php
/**
 * G4a — P-0 ý 4: TẮT bridge (không nạp plugin) thì tsm vẫn nhập tay được thuế / giá / mặt hàng. Chạy TRONG WordPress thử có tsm,
 * KHÔNG nạp open-ketoan-bridge:
 *
 *   wp --skip-plugins=open-ketoan-bridge eval-file wp-content/plugins/open-ketoan-bridge/tests/master-gate-bridge-off-wp-test.php
 *
 * Nhập tay một thuế suất qua đúng AJAX của tsm (tgs_shop_tax_save_one) cho mã thử G4A-OFF1, rồi xoá mã thử.
 */
// [2026-12-23 Nguyễn Văn Thủy] G4a — test tắt bridge: tsm vẫn nhập tay (đóng góp)

if (!defined('ABSPATH')) { exit(1); }
if (!preg_match('/(\.local|127\.0\.0\.1|localhost)$/i', (string) parse_url(network_site_url(), PHP_URL_HOST))) {
    fwrite(STDERR, "Từ chối: chỉ chạy trên WordPress thử.\n");
    exit(1);
}
$ok = 0; $fail = 0;
$check = function ($name, $cond, $extra = '') use (&$ok, &$fail) { if ($cond) { $ok++; echo "  ok  {$name}\n"; } else { $fail++; echo "SAI: {$name}" . ($extra !== '' ? " — {$extra}" : '') . "\n"; } };

$check('bridge không nạp (không có cổng, không có kéo danh mục)', !class_exists('TGS_Acc_Master_Gate') && !class_exists('TGS_Acc_Catalog_Sync'));
// [2026-12-23 Nguyễn Văn Thủy] G4b — tắt bridge thì không ai kéo định nghĩa KM / hạn mức / kênh / hình thức TT; tsm / POS không đọc bảng tgs_acc_md_*
$check('G4b: không có lượt kéo dữ liệu chủ (lớp không nạp, cron kéo danh mục không có ai nghe)', !class_exists('TGS_Acc_Masterdata_Sync') && !has_action('tgs_acc_catalog_sync'));
if (!function_exists('tgs_catalog_source') || !class_exists('TGS_Ajax_Tax')) { fwrite(STDERR, "Cần tsm (tgs_shop_management) đang chạy.\n"); exit(1); }
$B = (int) get_current_blog_id();
$check('tsm: nguồn danh mục local, không khoá sửa', tgs_catalog_source($B) === 'local' && !tgs_catalog_is_readonly());
$check('tsm: cổng ghi cho qua mặt hàng / giá / thuế', tgs_catalog_write_gate('erp', $B, false) === true && tgs_catalog_write_gate('price', $B, false) === true && tgs_catalog_write_gate('tax', $B, false) === true);

global $wpdb;
$T = tgs_catalog_table('product');
$now = current_time('mysql');
$wpdb->insert($T, ['global_product_sku' => 'G4A-OFF1', 'global_product_name' => 'Mã thử tắt bridge', 'global_product_unit' => 'Hộp', 'global_product_status' => '1', 'global_product_tax' => 8, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
$id = (int) $wpdb->insert_id;
register_shutdown_function(function () use ($wpdb, $T) { $wpdb->query("DELETE FROM {$T} WHERE global_product_sku = 'G4A-OFF1'"); });

add_filter('wp_doing_ajax', '__return_true');
add_filter('wp_die_ajax_handler', function () { return function () { throw new RuntimeException('__ajax_done__'); }; });
$_POST = $_REQUEST = ['id' => $id, 'tax_code' => '5%', 'nonce' => wp_create_nonce(TGS_Ajax_Tax::NONCE_ACTION)];
ob_start();
try { TGS_Ajax_Tax::ajax_save_one(); } catch (RuntimeException $e) { /* wp_send_json_* */ }
$out = ob_get_clean();
$tax = (float) $wpdb->get_var($wpdb->prepare("SELECT global_product_tax FROM {$T} WHERE global_product_name_id = %d", $id));
$check('tsm: nhập tay thuế 5% qua AJAX tgs_shop_tax_save_one → ghi', strpos($out, '"success":true') !== false && abs($tax - 5) < 0.001, $out);

echo ($fail ? 'KẾT QUẢ: SAI ' : 'KẾT QUẢ: ĐẠT ') . "{$ok}/" . ($ok + $fail) . "\n";
