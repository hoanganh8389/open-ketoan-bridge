<?php
/**
 * G2 — khoá đường kế toán ghi ngược (cầu nối): chống chéo nguồn (mọi shop) + chờ xem phiếu BH10 bất thường (shop local).
 * Chạy trên bản sao WP tạm có tgs_pos + tsm + cầu nối, blog 2 / 3 nối chi nhánh (TGS_ACC_BRANCH_CODES), mã hàng có trong danh mục blog 2.
 *   php wp-content/plugins/open-ketoan-bridge/tests/g2-khoa-ghi-nguoc-wp-test.php   (env G2_BLOG, G2_BLOG2, G2_SKU tuỳ chọn)
 */
// [2026-12-23 Nguyễn Văn Thủy] G2 — test (đóng góp)
if (php_sapi_name() !== 'cli') exit;
if (!defined('ABSPATH')) {
    $_SERVER['HTTP_HOST'] = getenv('WP_HOST') ?: 'localhost';
    $_SERVER['REQUEST_URI'] = '/';
    require dirname(__DIR__, 4) . '/wp-load.php';
}
if (!preg_match('/(\.local|127\.0\.0\.1|localhost)(:\d+)?$/i', (string) parse_url(network_site_url(), PHP_URL_HOST))) { fwrite(STDERR, "Từ chối: chỉ máy dev.\n"); exit(1); }
global $wpdb;
$ok = 0; $fail = 0;
$check = function ($name, $cond, $extra = '') use (&$ok, &$fail) { if ($cond) { $ok++; echo "  ok  {$name}\n"; } else { $fail++; echo "SAI: {$name}" . ($extra !== '' ? " — {$extra}" : '') . "\n"; } };
wp_set_current_user(1);
rest_get_server();
$B = (int) (getenv('G2_BLOG') ?: 2);
$B2 = (int) (getenv('G2_BLOG2') ?: 3);
$BR = TGS_Acc_Source::shop_code($B);
$BR2 = TGS_Acc_Source::shop_code($B2);
$SKU = getenv('G2_SKU') ?: (string) $wpdb->get_var('SELECT global_product_sku FROM ' . tgs_catalog_table('product', $B) . ' WHERE COALESCE(is_deleted,0)=0 ORDER BY global_product_sku LIMIT 1');
$SKU2 = (string) $wpdb->get_var('SELECT global_product_sku FROM ' . tgs_catalog_table('product', $B2) . ' WHERE COALESCE(is_deleted,0)=0 ORDER BY global_product_sku LIMIT 1');
echo "blog {$B} ({$BR}) · blog {$B2} ({$BR2}) · mã {$SKU}\n";
if ($BR === '' || $BR2 === '' || $SKU === '') { fwrite(STDERR, "Thiếu chi nhánh / mã hàng thử.\n"); exit(1); }
$mode_before = get_blog_option($B, 'tgs_pos_source_mode', null);
$run = substr(md5((string) microtime(true)), 0, 8);
$id = function ($n) use ($run) { return sprintf('0193a000-0000-7000-b%03d-0000%s', $n, $run); };
$keys = [];

$doc = function ($no, $date, $total, $sku, $extra = []) {
    return $extra + ['docNo' => $no, 'docDate' => $date, 'lines' => [['lineKey' => 'l1', 'sku' => $sku, 'qty' => 1, 'unit' => 'Hộp', 'unitRatio' => 1, 'unitPrice' => $total,
        'amountBeforeTax' => $total, 'discount' => 0, 'taxCode' => 'R00', 'taxAmount' => 0]], 'totals' => ['total' => $total], 'partner' => ['code' => '', 'name' => 'Khách lẻ'],
        'payments' => [['methodCode' => 'TM', 'amount' => $total]], 'saleType' => 'retail'];
};
$evt = function ($type, $data, $eid = null) { return ['id' => $eid ?? wp_generate_uuid4(), 'type' => $type, 'subject' => $type, 'data' => $data]; };
$sale = function ($branch, $docId, $version, $d) use ($evt, &$keys) {
    $keys[] = $docId;
    return $evt('phieu-ban.doc.recorded', ['docId' => $docId, 'docKey' => 'phieu-ban:' . $docId, 'version' => $version, 'kind' => 'sale', 'branchCode' => $branch, 'cashier' => ['name' => ''], 'doc' => $d]);
};
$rest = function (array $e) {
    $body = wp_json_encode($e, JSON_UNESCAPED_UNICODE);
    $ts = (string) time();
    $r = new WP_REST_Request('POST', '/tgs-acc/v1/ketoan-events');
    $r->set_header('content-type', 'application/json');
    $r->set_header('bizcity_signature', 't=' . $ts . ',v1=' . hash_hmac('sha256', $ts . '.' . $body, TGS_Acc_Ketoan_Events::secret()));
    $r->set_body($body);
    $res = rest_do_request($r);
    return [$res->get_status(), (array) $res->get_data()];
};
$snap = function ($blog, $pg) use ($wpdb) {
    $p = $wpdb->get_blog_prefix($blog);
    $ids = $wpdb->get_col($wpdb->prepare("SELECT ledger_id FROM {$p}tgs_pos_mirror WHERE pg_id = %s ORDER BY role", $pg));
    if (!$ids) return '';
    $in = implode(',', array_map('intval', $ids));
    return md5(wp_json_encode([$wpdb->get_results("SELECT * FROM {$p}local_ledger WHERE local_ledger_id IN ({$in}) ORDER BY local_ledger_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$p}local_ledger_item WHERE local_ledger_id IN ({$in}) ORDER BY local_ledger_item_id", ARRAY_A)]));
};
$GT = 'TGS_Acc_Master_Gate';
$keep_gate = [$GT::SETTINGS_OPTION => get_site_option($GT::SETTINGS_OPTION, null), $GT::SETTINGS_LOG => get_site_option($GT::SETTINGS_LOG, null)];
$today = current_time('Y-m-d');
$old = date('Y-m-d', strtotime($today) - 10 * DAY_IN_SECONDS);

try {
    delete_blog_option($B, 'tgs_pos_source_mode');
    /* ---- Shop ketoan (mặc định): như cũ ---- */
    $A = $id(1);
    $e = $sale($BR, $A, 1, $doc('BHG2A' . $run, $old, 120000, $SKU));
    [$s, $d] = $rest($e);
    $check('ketoan: phiếu bán đúng (kể cả ngày cũ) → applied như cũ', $s === 200 && ($d['status'] ?? '') === 'applied', $s . ' ' . wp_json_encode($d, JSON_UNESCAPED_UNICODE));
    [$s, $d] = $rest($e);
    $check('gửi lặp cùng id sự kiện → replayed', !empty($d['replayed']), wp_json_encode($d));
    $snapA = $snap($B, $A);
    $r = TGS_Acc_Ketoan_Events::process($sale($BR, $A, 1, $doc('BHG2A' . $run, $old, 999000, $SKU)));
    $check('gửi lặp cùng bản số (id mới, nội dung khác) → skipped, sổ không đổi', ($r['status'] ?? '') === 'skipped' && $snap($B, $A) === $snapA, wp_json_encode($r));

    /* ---- Chống chéo nguồn (mọi shop): "đơn POS" P giả lập = phiếu bán + khoá entity order ---- */
    $P = $id(2);
    $keys[] = $P;
    $p = $wpdb->get_blog_prefix($B);
    $wpdb->insert("{$p}local_ledger", ['local_ledger_code' => 'POSG2' . $run, 'local_ledger_type' => 10, 'local_ledger_total_amount' => 50000, 'local_ledger_source_id' => 'pg:' . $P, 'is_deleted' => 0, 'created_at' => current_time('mysql'), 'updated_at' => current_time('mysql')]);
    $PL = (int) $wpdb->insert_id;
    TGS_Acc_Ledger_Mirror::ensure_state_table();
    $wpdb->insert("{$p}tgs_pos_mirror", ['pg_id' => $P, 'role' => 'sale', 'ledger_id' => $PL, 'entity' => 'order', 'version' => 1, 'updated_at' => current_time('mysql')]);
    $snapP = $snap($B, $P);
    $r = TGS_Acc_Ketoan_Events::process($sale($BR, $P, 50, $doc('BHG2P' . $run, $today, 1000, $SKU)));
    $check('phieu-ban.doc.recorded mang docId = đơn POS → refused, đơn POS không đổi', ($r['status'] ?? '') === 'refused' && $snap($B, $P) === $snapP, wp_json_encode($r, JSON_UNESCAPED_UNICODE));
    $r = TGS_Acc_Ketoan_Events::process($evt('phieu-ban.doc.cancelled', ['docId' => $P, 'version' => 99, 'branchCode' => $BR]));
    $check('phieu-ban.doc.cancelled mang docId = đơn POS → refused, đơn POS không xoá', ($r['status'] ?? '') === 'refused' && (int) $wpdb->get_var("SELECT is_deleted FROM {$p}local_ledger WHERE local_ledger_id = {$PL}") === 0, wp_json_encode($r));
    $R = $id(3);
    $keys[] = $R;
    $r = TGS_Acc_Ketoan_Events::process($evt('phieu-ban.doc.recorded', ['docId' => $R, 'version' => 1, 'kind' => 'sale_return', 'branchCode' => $BR, 'originalDocKey' => 'phieu-ban:' . $P,
        'doc' => $doc('TLG2' . $run, $today, 1000, $SKU, ['originalDocNo' => 'POSG2' . $run])]));
    $check('phiếu trả BH11 gắn đơn POS làm phiếu gốc → refused, không có phiếu hoàn', ($r['status'] ?? '') === 'refused' && $snap($B, $R) === '', wp_json_encode($r, JSON_UNESCAPED_UNICODE));
    $r = TGS_Acc_Ketoan_Events::process($evt('phieu-ban.einvoice.requested', ['docId' => $P, 'docNo' => 'X', 'version' => 1, 'branchCode' => $BR]));
    $check('phát hành hoá đơn BH10 cho docId = đơn POS → refused', ($r['status'] ?? '') === 'refused', wp_json_encode($r));
    $r = TGS_Acc_Ledger_Mirror::cancel($B, $P, 99);
    $check('lõi: cancel() khoá đơn POS → lỗi cross_source', is_wp_error($r) && $r->get_error_code() === 'tgs_mirror_cross_source');
    $r = TGS_Acc_Ledger_Mirror::apply(['blog_id' => $B, 'entity' => 'manual_sale', 'id' => $P, 'version' => 99, 'rows' => ['ledger' => [['role' => 'sale', 'local_ledger_type' => 10]], 'items' => []]]);
    $check('lõi: apply() manual_sale lên khoá đơn POS → lỗi cross_source, sổ không đổi', is_wp_error($r) && $r->get_error_code() === 'tgs_mirror_cross_source' && $snap($B, $P) === $snapP);
    $log = TGS_Acc_Ledger_Guard::log()[0] ?? [];
    $check('nhật ký cross-source không chứa số tiền', ($log['rule'] ?? '') === 'cross-source' && strpos(wp_json_encode($log), '1000') === false, wp_json_encode($log));

    /* ---- Shop local: phiếu đúng ghi; bất thường → chờ xem ---- */
    update_blog_option($B, 'tgs_pos_source_mode', 'local');
    $G = $id(4);
    $r = TGS_Acc_Ketoan_Events::process($sale($BR, $G, 1, $doc('BHG2G' . $run, $today, 120000, $SKU)));
    $check('local: phiếu BH10 đúng (đúng chi nhánh, hôm nay) → applied, nguồn ketoan khoá pg:', ($r['status'] ?? '') === 'applied' && $snap($B, $G) !== '' && TGS_Acc_Ledger_Guard::owner($B, $G) === 'manual_sale', wp_json_encode($r, JSON_UNESCAPED_UNICODE));
    $H = $id(5);
    $eH = $sale($BR, $H, 1, $doc('BHG2H' . $run, $old, 120000, $SKU));
    [$s, $d] = $rest($eH);
    $check('local: ngày ngoài khoảng → held, không ghi, chưa trừ tồn', $s === 200 && ($d['status'] ?? '') === 'held' && $snap($B, $H) === '', $s . ' ' . wp_json_encode($d, JSON_UNESCAPED_UNICODE));
    [$s, $d] = $rest($eH);
    $check('chờ xem gửi lặp → replayed held, vẫn không ghi', !empty($d['replayed']) && ($d['status'] ?? '') === 'held' && $snap($B, $H) === '');
    $F = $id(6);
    $r = TGS_Acc_Ketoan_Events::process($sale($BR, $F, 1, $doc('BHG2F' . $run, date('Y-m-d', strtotime($today) + 5 * DAY_IN_SECONDS), 1000, $SKU)));
    $check('local: ngày tương lai → held', ($r['status'] ?? '') === 'held' && $snap($B, $F) === '');
    $M = $id(7);
    $r = TGS_Acc_Ketoan_Events::process($sale($BR, $M, 1, $doc('BHG2M' . $run, $today, 60000000, $SKU)));
    $check('local: tổng tiền quá ngưỡng → held (amount-cap)', ($r['status'] ?? '') === 'held' && strpos((string) $r['reason'], 'amount-cap') !== false && $snap($B, $M) === '', wp_json_encode($r, JSON_UNESCAPED_UNICODE));
    $W = $id(8);
    $r = TGS_Acc_Ketoan_Events::process($sale($BR, $W, 1, $doc('BHG2W' . $run, $today, 1000, $SKU, ['branchCode' => $BR2])));
    $check('local: thân phiếu mang chi nhánh khác → held (branch-mismatch)', ($r['status'] ?? '') === 'held' && strpos((string) $r['reason'], 'branch-mismatch') !== false && $snap($B, $W) === '', wp_json_encode($r, JSON_UNESCAPED_UNICODE));
    $X = $id(9);
    if ($SKU2 !== '') {
        $r0 = TGS_Acc_Ketoan_Events::process($sale($BR2, $X, 1, $doc('BHG2X' . $run, $today, 1000, $SKU2)));
        $r = TGS_Acc_Ketoan_Events::process($sale($BR, $X, 2, $doc('BHG2X' . $run, $today, 1000, $SKU)));
        $check('local: cùng docId đã có bản sao ở site khác → held (branch-mismatch)', ($r0['status'] ?? '') === 'applied' && ($r['status'] ?? '') === 'held' && strpos((string) $r['reason'], 'branch-mismatch') !== false && $snap($B, $X) === '', wp_json_encode([$r0, $r], JSON_UNESCAPED_UNICODE));
    }
    $held = array_column(TGS_Acc_Ketoan_Events::held(), 'event_id');
    $check('chờ xem có phiếu ngày cũ', in_array($eH['id'], $held, true));
    $r = TGS_Acc_Ketoan_Events::process($sale($BR, $G, 2, $doc('BHG2G' . $run, $today, 130000, $SKU)));
    $check('local: duyệt lại phiếu kế toán đã có (bản 2) → applied (phiếu của kế toán, ghi đè được)', ($r['status'] ?? '') === 'applied', wp_json_encode($r));

    /* ---- Quyền duyệt chờ xem (REST, quản trị mạng + nonce) ---- */
    $u = wp_insert_user(['user_login' => 'g2acc' . $run, 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
    add_user_to_blog($B, $u, 'administrator');
    $hold = function ($nonce) use ($eH) {
        $r = new WP_REST_Request('POST', '/tgs-acc/v1/ledger-hold');
        $r->set_header('content-type', 'application/json');
        if ($nonce !== null) $r->set_header('x_wp_nonce', $nonce);
        $r->set_body(wp_json_encode(['eventId' => $eH['id'], 'action' => 'approve']));
        $res = rest_do_request($r);
        return [$res->get_status(), (array) $res->get_data()];
    };
    wp_set_current_user($u);
    [$s] = $hold(wp_create_nonce('wp_rest'));
    $check('quản trị shop (không phải quản trị mạng) duyệt chờ xem → 403', $s === 403, (string) $s);
    wp_set_current_user(1);
    [$s] = $hold(null);
    $check('quản trị mạng không nonce → 403', $s === 403, (string) $s);
    [$s, $d] = $hold(wp_create_nonce('wp_rest'));
    $check('quản trị mạng + nonce duyệt → applied, phiếu ghi', $s === 200 && ($d['status'] ?? '') === 'applied' && $snap($B, $H) !== '', $s . ' ' . wp_json_encode($d, JSON_UNESCAPED_UNICODE));
    require_once ABSPATH . 'wp-admin/includes/ms.php';
    wpmu_delete_user($u);

    /* ---- Shop local: phiếu trả máy bán (pos.return.recorded) không ghi từ kế toán ---- */
    $RT = $id(10);
    $keys[] = $RT;
    $r = TGS_Acc_Ketoan_Events::process($evt('pos.return.recorded', ['branchCode' => $BR, 'orderId' => $P, 'returnId' => $RT, 'code' => 'RTG2' . $run, 'version' => 1,
        'return' => ['id' => $RT, 'lines' => [['sku' => $SKU, 'qty' => 1, 'refund' => 1000]], 'refundTotal' => 1000]]));
    $check('local: pos.return.recorded → không ghi phiếu hoàn (held / receipted)', in_array($r['status'] ?? '', ['held', 'receipted'], true) && $snap($B, $RT) === '', wp_json_encode($r, JSON_UNESCAPED_UNICODE));

    /* ---- Ngưỡng BH10 ở tab "Cổng kiểm dữ liệu chủ" (chốt 23/12): mặc định, khoảng, nhật ký, quyền ---- */
    delete_site_option($GT::SETTINGS_OPTION);
    $st = $GT::settings();
    $check('màn Cổng kiểm có 3 ô ngưỡng BH10, mặc định 3 / 1 / 50.000.000đ, có khoảng', $st['values']['ledger_window_days'] === 3 && $st['values']['ledger_future_days'] === 1 && $st['values']['ledger_max_total'] === 50000000
        && $st['limits']['ledger_window_days'] === [0, 60] && $st['limits']['ledger_max_total'] === [1000000, 10000000000], wp_json_encode($st['values']));
    $r = $GT::save_settings(['ledger_window_days' => 61], 1);
    $r2 = $GT::save_settings(['ledger_max_total' => 500], 1);
    $r3 = $GT::save_settings(['ledger_future_days' => '1.5'], 1);
    $check('ngoài khoảng / không nguyên → 422, không lưu', is_wp_error($r) && is_wp_error($r2) && is_wp_error($r3) && ($r->get_error_data()['status'] ?? 0) === 422 && TGS_Acc_Ledger_Guard::setting('window_days') == 3);
    $r = $GT::save_settings(['ledger_window_days' => 15], 1);
    $lg = $GT::settings_log()[0] ?? [];
    $check('quản trị mạng lưu 15 ngày → có hiệu lực + nhật ký cũ → mới', !is_wp_error($r) && TGS_Acc_Ledger_Guard::setting('window_days') == 15 && ($lg['changed']['ledger_window_days'] ?? null) === [3, 15], wp_json_encode($lg));
    $O15 = $id(12);
    $r = TGS_Acc_Ketoan_Events::process($sale($BR, $O15, 1, $doc('BHG2O15' . $run, $old, 1000, $SKU)));
    $check('local: ngưỡng 15 ngày → phiếu 10 ngày trước được ghi', ($r['status'] ?? '') === 'applied', wp_json_encode($r));
    add_filter('wp_doing_ajax', '__return_true');
    add_filter('wp_die_ajax_handler', function () { return function ($msg = '') { throw new RuntimeException('__ajax_done__' . (is_scalar($msg) ? $msg : '')); }; });
    $ajax = function (array $post) {
        $_POST = $post; $_REQUEST = $post;
        ob_start();
        try { TGS_Acc_Master_Gate::ajax_settings_save(); return ['out' => ob_get_clean(), 'msg' => '']; }
        catch (RuntimeException $e) { return ['out' => ob_get_clean(), 'msg' => $e->getMessage()]; }
    };
    $u2 = wp_insert_user(['user_login' => 'g2nguong' . $run, 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
    add_user_to_blog($B, $u2, 'administrator');
    wp_set_current_user($u2);
    $res = $ajax(['ledger_window_days' => '30', 'nonce' => wp_create_nonce(TGS_Acc_Admin::NONCE)]);
    $check('AJAX lưu ngưỡng: quản trị shop → 403, không đổi', strpos($res['out'], '"success":false') !== false && TGS_Acc_Ledger_Guard::setting('window_days') == 15, $res['out']);
    wp_set_current_user(1);
    $res = $ajax(['ledger_window_days' => '30', 'nonce' => 'sai']);
    $check('AJAX lưu ngưỡng: quản trị mạng sai nonce → bị chặn', (strpos($res['msg'], '__ajax_done__-1') === 0 || $res['out'] === '-1') && TGS_Acc_Ledger_Guard::setting('window_days') == 15, wp_json_encode($res));
    $res = $ajax(['ledger_window_days' => '30', 'nonce' => wp_create_nonce(TGS_Acc_Admin::NONCE)]);
    $check('AJAX lưu ngưỡng: quản trị mạng + nonce → lưu 30', strpos($res['out'], '"success":true') !== false && TGS_Acc_Ledger_Guard::setting('window_days') == 30, $res['out']);
    remove_all_filters('wp_doing_ajax');
    wpmu_delete_user($u2);

    /* ---- Công tắc về ketoan → như cũ ---- */
    delete_blog_option($B, 'tgs_pos_source_mode');
    $O = $id(11);
    $r = TGS_Acc_Ketoan_Events::process($sale($BR, $O, 1, $doc('BHG2O' . $run, $old, 60000000, $SKU)));
    $check('ketoan: phiếu ngày cũ + tiền lớn → applied (không chờ xem, như trước G2)', ($r['status'] ?? '') === 'applied', wp_json_encode($r));
} catch (Throwable $e) {
    $check('không lỗi PHP', false, $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ([$B, $B2] as $blog) {
        $p = $wpdb->get_blog_prefix($blog);
        foreach (array_unique($keys) as $k) {
            foreach ($wpdb->get_col($wpdb->prepare("SELECT ledger_id FROM {$p}tgs_pos_mirror WHERE pg_id = %s", $k)) as $lid) {
                $wpdb->delete("{$p}local_ledger_item", ['local_ledger_id' => (int) $lid]);
                $wpdb->delete("{$p}local_ledger", ['local_ledger_id' => (int) $lid]);
            }
            $wpdb->delete("{$p}tgs_pos_mirror", ['pg_id' => $k]);
        }
    }
    foreach ($keep_gate as $o => $v) { $v === null ? delete_site_option($o) : update_site_option($o, $v); }
    if ($mode_before === null || $mode_before === false) delete_blog_option($B, 'tgs_pos_source_mode'); else update_blog_option($B, 'tgs_pos_source_mode', $mode_before);
}
echo ($fail ? 'KẾT QUẢ: SAI ' : 'KẾT QUẢ: ĐẠT ') . "{$ok}/" . ($ok + $fail) . "\n";
exit($fail ? 1 : 0);
