<?php
/**
 * G10 — voucher / đổi điểm ở shop nguồn `local`: đơn có voucher / đổi điểm, tgs_pos (TGS_POS_Local_Orders) gọi bộ lọc
 * tgs_pos_local_ketoan_order → cầu nối (TGS_Acc_Pos_Local::ketoan_order) gửi NGAY đơn lên kế toán bằng PHIÊN THU NGÂN (pos:sell, catalog:read,
 * loyalty:read, voucher:use — đều có sẵn trên vé thu ngân; không dùng khoá website). Kế toán kiểm + trừ voucher / điểm trong lệnh ghi đơn như hôm
 * nay; nhận thì WP ghi đơn theo tiền kế toán tính, hộp thư `sent`; không trả lời thì chặn. Chạy trên WordPress multisite TẠM có tgs_pos G10 +
 * cầu nối bật, site 2 = shop thử, và MÁY KẾ TOÁN GIẢ (tests/g6b-stub-ke-toan.php):
 *
 *   G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> php -S 127.0.0.1:<cổng> wp-content/plugins/open-ketoan-bridge/tests/g6b-stub-ke-toan.php &
 *   POS_SECURITY_DISPOSABLE=1 G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> G6B_STUB_URL=http://localhost:<cổng> \
 *     php wp-content/plugins/open-ketoan-bridge/tests/g10-voucher-diem-local-wp-test.php
 *
 * Kiểm: vé xin đúng 4 quyền; Idempotency-Key pos-order:<id>, X-Branch, codeSource wp, offlineCreatedAt; voucher TGS → đơn WP theo tổng kế toán,
 * hộp thư `sent`; cùng mã ở đơn khác → kế toán VOUCHER_USED, WP 422 giữ câu kế toán; gửi lại cùng id → không gọi lại; vai kế toán thiếu
 * voucher:use → câu kế toán; kế toán 503 / treo / không tới được → 409 "cần kết nối kế toán", không ghi gì; đổi điểm đủ / thiếu điểm; tích
 * điểm đơn bán lúc kế toán sập: tới kế toán mới cộng, gửi lại không cộng lần hai (cùng khoá). Dữ liệu thử G5T / a5e…, tự dọn.
 */
// [2027-01-02 Võ Hoàng] G10 — test cầu nối gửi ngay đơn voucher / đổi điểm của shop local lên kế toán (đóng góp)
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
if (!class_exists('TGS_Acc_Pos_Local') || !method_exists('TGS_Acc_Pos_Local', 'ketoan_order') || !class_exists('TGS_POS_Local_Voucher') || !class_exists('TGS_Acc_Ketoan_Session')
    || !TGS_Acc_Ketoan_Session::available() || !get_site($SITE)) {
    fwrite(STDERR, "Cần cầu nối có ketoan_order + tgs_pos G10 (TGS_POS_Local_Voucher) + site $SITE.\n");
    exit(2);
}
$ping = wp_remote_get($STUB . '/rang-khong', ['timeout' => 3]);
if (is_wp_error($ping)) { fwrite(STDERR, "Máy kế toán giả không trả lời ở $STUB.\n"); exit(2); }
global $wpdb;
$L = 'TGS_Acc_Pos_Local';
$V = 'TGS_POS_Local_Voucher';
$OB = 'TGS_POS_Local_Outbox';

$ctl = [];
$put = static function () use (&$ctl, $DIR) { file_put_contents($DIR . '/control.json', json_encode($ctl, JSON_UNESCAPED_UNICODE)); return true; };
$calls = static function () use ($DIR) {
    return array_values(array_filter(array_map(static function ($l) { return json_decode($l, true); }, file($DIR . '/calls.jsonl', FILE_IGNORE_NEW_LINES) ?: [])));
};
$ocalls = static function () use ($calls) { return array_values(array_filter($calls(), static function ($c) { return $c['path'] === '/api/v1/m/pos/orders'; })); };
$ssos = static function () use ($calls) { return array_values(array_filter($calls(), static function ($c) { return $c['path'] === '/api/v1/auth/wp-sso'; })); };
$state = static function ($n) use ($DIR) { return json_decode((string) @file_get_contents($DIR . '/' . $n . '.json'), true) ?: []; };
foreach (['calls.jsonl', 'used.json', 'tokens.json', 'g10_used.json', 'g10_points.json', 'g10_orders.json', 'g10_earned.json', 'g10_deliveries.json'] as $f) @unlink($DIR . '/' . $f);
touch($DIR . '/calls.jsonl');
$ctl = ['vouchers' => ['VC20K' => ['issuer' => 'tgs', 'faceValue' => 20000]], 'points' => ['KHG10' => 300], 'redeem_points' => 200, 'tax_rate' => 8];
$put();

$staff = g5_user('g10_bridge_staff', [$SITE => 'tmd_pos_user']);
$CFG = TGS_Acc_Config::OPTION;
$orig_cfg = TGS_Acc_Site::opt($SITE, $CFG, null);
$orig_net = get_site_option($CFG, null);
$orig_branch = TGS_Acc_Site::opt($SITE, 'tgs_acc_branch_code', null);
$orig_warn = get_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION, null);
$orig_off = get_site_option($V::OFF_OPTION, null);
$flush = static function () use ($wpdb) {
    foreach ((array) $wpdb->get_col("SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE '_site_transient_tgs_acc_ss_%'") as $k) delete_site_transient(substr($k, strlen('_site_transient_')));
};
$connect = static function ($url) use ($SITE, $CFG, $orig_cfg) {
    $v = is_array($orig_cfg) ? $orig_cfg : [];
    $v['url'] = $url;
    $v['key'] = 'kt_g10_stub_khong_that';
    TGS_Acc_Site::set($SITE, $CFG, $v);
};
$connect($STUB);
$n = is_array($orig_net) ? $orig_net : [];
$n['sso_secret'] = $SECRET;
update_site_option($CFG, $n);
if ((string) TGS_Acc_Source::shop_code($SITE) === '') TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', (string) (TGS_POS_React_Shell::branch_code($SITE) ?: 'G10TEST'));
$BR = strtoupper((string) TGS_Acc_Source::shop_code($SITE));
check('site thử có mã chi nhánh, cầu nối và vé tgs_pos cùng mã', $BR !== '' && strtoupper((string) TGS_POS_React_Shell::branch_code($SITE)) === $BR, $BR);
check('cầu nối móc bộ lọc tgs_pos_local_ketoan_order + tgs_pos_local_ketoan_ready', has_filter($V::FILTER, [$L, 'ketoan_order']) !== false && has_filter($V::READY, [$L, 'ketoan_ready']) !== false);
delete_site_option($V::OFF_OPTION);
$flush();

switch_to_blog($SITE);
$orig_mode = TGS_POS_Site::opt($SITE, 'tgs_pos_source_mode', null);
$orig_bt = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'tgs_pos_sale_seq_bt'));
$orig_pause = TGS_Acc_Site::opt($SITE, TGS_Acc_Events::PAUSE_OPTION, null);
wp_clear_scheduled_hook($OB::HOOK);
g5_cleanup_shop();
check('có bảng giá mặc định', g5_seed_shop($SITE) > 0);
$wpdb->insert("{$wpdb->prefix}local_ledger", ['local_ledger_code' => 'G5T-N10', 'local_ledger_type' => 1, 'local_ledger_approver_status' => 1, 'is_deleted' => 0, 'created_at' => current_time('mysql'), 'updated_at' => current_time('mysql')]);
$n10 = (int) $wpdb->insert_id;
foreach ([['G5T-SP1', 50], ['G5T-SP2', 30]] as [$sku, $qty]) {
    $wpdb->insert("{$wpdb->prefix}local_ledger_item", ['local_ledger_id' => $n10, 'local_product_sku' => $sku, 'local_ledger_item_type' => 1, 'quantity' => $qty, 'is_deleted' => 0, 'created_at' => current_time('mysql'), 'updated_at' => current_time('mysql')]);
}
g5_mode($SITE, 'local');
wp_set_current_user($staff);
$O = TGS_POS_Local_Api::table('local_orders');
$T = TGS_POS_Local_Api::table('outbox');
$id = static function ($n) { return sprintf('a5e%05d-0000-4000-8000-000000000000', $n); };
$post = static function (array $d) { return g5_rest('POST', '/pos/orders', $d, ['X-Device-Id' => 'MAY-G10B', 'Idempotency-Key' => 'k-' . $d['id']]); };
$orow = static function ($oid) use ($wpdb, $O) { return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$O} WHERE order_id = %s", $oid), ARRAY_A); };
$brow = static function ($oid) use ($wpdb, $T) { return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$T} WHERE ref_id = %s AND topic = 'pos.order'", $oid), ARRAY_A); };
$uses_of = static function ($oid) use ($wpdb) { return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . TGS_POS_Local_Api::table('code_uses') . ' WHERE order_id = %s', $oid)); };
$due = static function () use ($wpdb, $T) { $wpdb->query($wpdb->prepare("UPDATE {$T} SET next_at = %s WHERE status = 'pending'", gmdate('Y-m-d H:i:s', time() - 1))); };
$cust = ['partnerId' => 'KHG10', 'phone' => '0987654321', 'name' => 'Khách cũ G10'];
$vdraft = static function ($n, array $over = []) use ($cust) {
    return g5_draft($n, $over + ['customer' => $cust, 'vouchers' => ['VC20K'], 'clientTotal' => 218000, 'payment' => ['mode' => 'cash', 'cashGiven' => 300000]]);
};
$redeem = static function ($n) use ($cust) {
    return g5_draft($n, ['customer' => $cust, 'loyalty' => ['redeem' => [['index' => '0']]], 'lines' => [
        ['lineId' => 'l1', 'productId' => 'G5T-SP1', 'sku' => 'G5T-SP1', 'unitName' => 'Hộp', 'unitQty' => 2, 'clientUnitPrice' => 108000],
        ['lineId' => 'g1', 'productId' => 'G5T-SP2', 'sku' => 'G5T-SP2', 'unitName' => 'Gói', 'unitQty' => 1, 'clientUnitPrice' => 0, 'isGift' => true, 'giftKey' => 'lp:0'],
    ], 'clientTotal' => 216000, 'payment' => ['mode' => 'cash', 'cashGiven' => 216000]]);
};

try {
    /* ---------------- kế toán nhận voucher ---------------- */
    [$st, $d] = $post($vdraft(2001));
    $o = $d['data']['order'] ?? [];
    $oc = $ocalls();
    $sso = $ssos();
    check('voucher TGS, kế toán sống → 201, tổng theo kế toán 218.000, voucherUses VC20K, tiền thối 82.000', $st === 201 && ($o['total'] ?? 0) === 218000
        && ($o['voucherUses'][0]['code'] ?? '') === 'VC20K' && ($o['payment']['change'] ?? 0) === 82000, "$st " . wp_json_encode($d, JSON_UNESCAPED_UNICODE));
    check('một lượt gọi kế toán bằng phiên (Bearer), Idempotency-Key pos-order:<id>, X-Branch, codeSource wp, offlineCreatedAt, số WP', count($oc) === 1 && $oc[0]['auth'] === 'bearer'
        && $oc[0]['idem'] === 'pos-order:' . $id(2001) && strtoupper((string) $oc[0]['branch']) === $BR && $oc[0]['codeSource'] === 'wp' && !empty($oc[0]['offlineCreatedAt'])
        && ($oc[0]['reservedCode'] ?? '') === ($o['code'] ?? '-'), $oc);
    check('vé xin đúng quyền pos:sell, catalog:read, loyalty:read, voucher:use (đều có trên vé thu ngân), người bán là thu ngân', $sso
        && ($sp = (array) ($sso[count($sso) - 1]['sso']['perms'] ?? [])) && sort($sp) && ($want = $L::PERMS_VOUCHER) && sort($want) && $sp === $want && (int) ($sso[count($sso) - 1]['sso']['wp_user_id'] ?? 0) === $staff, $sso[count($sso) - 1]['sso'] ?? null);
    check('không dùng khoá website cho đơn (không có lượt X-Api-Key tới /pos/orders)', !array_filter($oc, static function ($c) { return $c['auth'] === 'key'; }));
    $r = $orow($id(2001));
    $b = $brow($id(2001));
    check('WP: dòng đơn total 218.000; hộp thư `sent` + biên nhận kế toán (không chờ gửi bù)', $r && (int) $r['total'] === 218000 && $b && $b['status'] === 'sent'
        && (json_decode((string) $b['receipt'], true)['orderCode'] ?? '') === ($o['code'] ?? '-'), [$r['total'] ?? null, $b]);
    check('kế toán ghi voucher đã dùng ở đơn này', ($state('g10_used')['VC20K'] ?? '') === $id(2001));

    [$st, $d, $h] = $post($vdraft(2001));
    check('gửi lại cùng id → 200 đơn cũ, không gọi kế toán lần hai (voucher không trừ hai lần)', $st === 200 && count($ocalls()) === 1 && ($d['data']['order']['code'] ?? '') === ($o['code'] ?? '-'), [$st, count($ocalls())]);
    $due();
    $OB::run();
    check('bộ gửi hộp thư chạy: không gửi lại đơn voucher', count($ocalls()) === 1 && ($brow($id(2001))['status'] ?? '') === 'sent');
    // Kế toán nhận trùng khoá (máy / mạng gửi lại thân cũ) → đơn cũ, không trừ lần hai.
    $res = apply_filters($V::FILTER, null, json_decode((string) $b['payload'], true)['draft'] ?? [], $staff);
    check('gửi lại thẳng kế toán cùng khoá → đơn cũ (Idempotent), voucher vẫn một lần', is_array($res) && !empty($res['ok']) && ($res['order']['code'] ?? '') === ($o['code'] ?? '-')
        && ($state('g10_used')['VC20K'] ?? '') === $id(2001), $res);

    /* ---------------- kế toán từ chối ---------------- */
    [, $rs] = g5_rest('POST', '/pos/sequences/reserve', ['kind' => 'sale', 'deviceId' => 'MAY-G10B']);
    $rcode = (string) ($rs['data']['codes'][0] ?? '');
    [$st, $d] = $post($vdraft(2002, ['reservedCode' => $rcode]));
    check('cùng mã ở đơn khác → kế toán VOUCHER_USED, WP 422 VOUCHER_REJECTED, giữ câu kế toán, không ghi đơn / hộp thư', $st === 422 && ($d['code'] ?? '') === 'VOUCHER_REJECTED'
        && ($d['error']['details']['reason'] ?? '') === 'VOUCHER_USED' && strpos((string) ($d['message'] ?? ''), 'Voucher VC20K đã dùng ở đơn ' . $id(2001)) !== false
        && !$orow($id(2002)) && !$brow($id(2002)), "$st " . wp_json_encode($d, JSON_UNESCAPED_UNICODE));
    check('kế toán từ chối hẳn → số máy vừa giữ trả lại cho máy (không tốn số)', $rcode !== '' && $uses_of($id(2002)) === 0, [$rcode, $uses_of($id(2002))]);
    [$st, $d] = $post($vdraft(2003, ['vouchers' => ['KHONGCO']]));
    check('mã không có ở kế toán → 422 câu kế toán "Không có voucher KHONGCO"', $st === 422 && strpos((string) ($d['message'] ?? ''), 'Không có voucher KHONGCO') !== false && !$orow($id(2003)), "$st " . wp_json_encode($d, JSON_UNESCAPED_UNICODE));
    $ctl['vouchers']['VC30K'] = ['issuer' => 'tgs', 'faceValue' => 30000];
    $ctl['sso_drop_perms'] = ['voucher:use'];
    $put();
    $flush();
    [$st, $d] = $post($vdraft(2004, ['vouchers' => ['VC30K'], 'clientTotal' => 208000]));
    check('vai kế toán của thu ngân thiếu voucher:use → 422 câu kế toán "thiếu quyền voucher:use", không ghi', $st === 422 && strpos((string) ($d['message'] ?? ''), 'thiếu quyền voucher:use') !== false
        && !$orow($id(2004)) && !isset($state('g10_used')['VC30K']), "$st " . wp_json_encode($d, JSON_UNESCAPED_UNICODE));
    unset($ctl['sso_drop_perms']);
    $put();
    $flush();

    /* ---------------- kế toán không trả lời ---------------- */
    $ctl['orders'][$id(2005)] = 'e503';
    $put();
    $before = count($ocalls());
    [$st, $d] = $post($vdraft(2005, ['vouchers' => ['VC30K'], 'clientTotal' => 208000]));
    check('kế toán 503 → 409 VOUCHER_NOT_AVAILABLE câu "cần kết nối kế toán", không ghi đơn / hộp thư, voucher chưa trừ', $st === 409 && ($d['code'] ?? '') === 'VOUCHER_NOT_AVAILABLE'
        && ($d['message'] ?? '') === $V::MSG_DOWN && !$orow($id(2005)) && !$brow($id(2005)) && !isset($state('g10_used')['VC30K']) && count($ocalls()) === $before + 1, "$st " . wp_json_encode($d, JSON_UNESCAPED_UNICODE));
    $ctl['orders'][$id(2006)] = 'slow';
    $ctl['slow'] = 4;
    $put();
    $cap = static function () { return 2; };
    add_filter('tgs_acc_pos_local_voucher_timeout', $cap);
    $t0 = microtime(true);
    [$st, $d] = $post($vdraft(2006, ['vouchers' => ['VC30K'], 'clientTotal' => 208000]));
    $dt = microtime(true) - $t0;
    remove_filter('tgs_acc_pos_local_voucher_timeout', $cap);
    check('kế toán treo quá giờ chờ → 409 câu "cần kết nối kế toán", không ghi', $st === 409 && ($d['message'] ?? '') === $V::MSG_DOWN && !$orow($id(2006)) && $dt < 4, [$st, round($dt, 2)]);
    $connect('http://127.0.0.1:9');
    $flush();
    [$st, $d] = $post($vdraft(2007, ['vouchers' => ['VC30K'], 'clientTotal' => 208000]));
    check('không tới được máy kế toán (mất mạng tới kế toán) → 409 câu "cần kết nối kế toán", không ghi', $st === 409 && ($d['message'] ?? '') === $V::MSG_DOWN && !$orow($id(2007)), "$st " . wp_json_encode($d, JSON_UNESCAPED_UNICODE));
    [$st] = $post(g5_draft(2008));
    check('cùng lúc đó đơn không voucher vẫn bán (201, hộp thư pending)', $st === 201 && ($brow($id(2008))['status'] ?? '') === 'pending', $st);
    $connect($STUB);
    $flush();
    TGS_Acc_Site::set($SITE, TGS_Acc_Events::PAUSE_OPTION, 1);
    [$st, $d] = $post($vdraft(2009, ['vouchers' => ['VC30K'], 'clientTotal' => 208000]));
    check('shop tạm dừng gửi kế toán (wp tgs-acc pause) → chặn ngay 422 câu "cần kết nối kế toán", không gọi kế toán, không giữ số', $st === 422 && ($d['message'] ?? '') === $V::MSG_DOWN
        && !$orow($id(2009)) && $uses_of($id(2009)) === 0 && !array_filter($ocalls(), static function ($c) use ($id) { return ($c['id'] ?? '') === $id(2009); }), "$st " . wp_json_encode($d, JSON_UNESCAPED_UNICODE));
    $orig_pause === null ? TGS_Acc_Site::del($SITE, TGS_Acc_Events::PAUSE_OPTION) : TGS_Acc_Site::set($SITE, TGS_Acc_Events::PAUSE_OPTION, $orig_pause);
    $ctl['orders'][$id(2005)] = 'ok';
    $put();
    [$st, $d] = $post($vdraft(2005, ['vouchers' => ['VC30K'], 'clientTotal' => 208000]));
    check('kế toán sống lại: bán lại đơn vừa bị chặn → 201, voucher trừ một lần', $st === 201 && ($d['data']['order']['total'] ?? 0) === 208000 && ($state('g10_used')['VC30K'] ?? '') === $id(2005), "$st " . wp_json_encode($d, JSON_UNESCAPED_UNICODE));

    /* ---------------- đổi điểm ---------------- */
    [$st, $d] = $post($redeem(2010));
    check('đổi điểm (300 điểm, đổi 200) → 201, kế toán trừ điểm, còn 100', $st === 201 && ($d['data']['order']['loyalty']['redeemed'] ?? 0) === 200 && ($state('g10_points')['KHG10'] ?? -1) === 100, "$st " . wp_json_encode($d, JSON_UNESCAPED_UNICODE));
    [$st, $d] = $post($redeem(2011));
    check('đổi tiếp khi còn 100 điểm → 422 câu kế toán "Không đủ điểm", không ghi, điểm giữ nguyên', $st === 422 && strpos((string) ($d['message'] ?? ''), 'Không đủ điểm: cần 200, còn 100') !== false
        && !$orow($id(2011)) && ($state('g10_points')['KHG10'] ?? -1) === 100, "$st " . wp_json_encode($d, JSON_UNESCAPED_UNICODE));

    /* ---------------- tích điểm đơn bán lúc kế toán sập (T4 4.5) ---------------- */
    $ctl['orders'][$id(2012)] = 'e503';
    $put();
    [$st] = $post(g5_draft(2012, ['customer' => $cust]));
    check('đơn có khách, không voucher, kế toán sập → vẫn bán (201), hộp thư pending', $st === 201 && ($brow($id(2012))['status'] ?? '') === 'pending', $st);
    $due();
    $OB::run();
    check('gửi bù lúc kế toán còn sập → chưa tích điểm', ($brow($id(2012))['status'] ?? '') === 'pending' && !isset($state('g10_earned')[$id(2012)]));
    $ctl['orders'][$id(2012)] = 'ok';
    $put();
    $due();
    $OB::run();
    $oc = array_values(array_filter($ocalls(), static function ($c) use ($id) { return ($c['id'] ?? '') === $id(2012); }));
    check('kế toán sống lại → đơn tới kế toán (`sent`), tích điểm một lần', ($brow($id(2012))['status'] ?? '') === 'sent' && ($state('g10_earned')[$id(2012)] ?? 0) === 1
        && ($state('g10_deliveries')[$id(2012)] ?? 0) === 1, [$brow($id(2012))['status'] ?? null, $state('g10_earned')]);
    $wpdb->update($T, ['status' => 'pending', 'next_at' => gmdate('Y-m-d H:i:s', time() - 1)], ['ref_id' => $id(2012), 'topic' => 'pos.order']);
    $OB::run();
    $oc2 = array_values(array_filter($ocalls(), static function ($c) use ($id) { return ($c['id'] ?? '') === $id(2012); }));
    check('gửi lại đơn đó (cùng khoá pos-order:<id>) → kế toán nhận 2 lượt, điểm vẫn tích một lần', ($state('g10_deliveries')[$id(2012)] ?? 0) === 2 && ($state('g10_earned')[$id(2012)] ?? 0) === 1
        && count(array_unique(array_column($oc2, 'idem'))) === 1 && $oc2[0]['idem'] === 'pos-order:' . $id(2012), [$state('g10_deliveries'), array_column($oc2, 'idem')]);

    /* ---------------- đường lùi ---------------- */
    $admin = (int) (get_user_by('login', (string) (get_super_admins()[0] ?? ''))->ID ?? 0);
    $V::set($SITE, false, $admin);
    $before = count($ocalls());
    [$st, $d] = $post($vdraft(2013, ['vouchers' => ['VC30K'], 'clientTotal' => 208000]));
    check('tắt G10 riêng shop → chặn như trước G10 (422 câu cũ), không gọi kế toán', $st === 422 && ($d['message'] ?? '') === $V::MSG_OFF && count($ocalls()) === $before, "$st " . wp_json_encode($d, JSON_UNESCAPED_UNICODE));
    $V::set($SITE, true, $admin);
} finally {
    g5_cleanup_shop();
    if ($orig_bt === null) $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", 'tgs_pos_sale_seq_bt'));
    else { $wpdb->update($wpdb->options, ['option_value' => $orig_bt], ['option_name' => 'tgs_pos_sale_seq_bt']); wp_cache_delete('tgs_pos_sale_seq_bt', 'options'); }
    wp_clear_scheduled_hook($OB::HOOK);
    if ($orig_mode === null) g5_mode($SITE, null); else g5_mode($SITE, $orig_mode);
    $orig_pause === null ? TGS_Acc_Site::del($SITE, TGS_Acc_Events::PAUSE_OPTION) : TGS_Acc_Site::set($SITE, TGS_Acc_Events::PAUSE_OPTION, $orig_pause);
    restore_current_blog();
    $flush();
    $orig_cfg === null ? TGS_Acc_Site::del($SITE, $CFG) : TGS_Acc_Site::set($SITE, $CFG, $orig_cfg);
    $orig_net === null ? delete_site_option($CFG) : update_site_option($CFG, $orig_net);
    $orig_branch === null ? TGS_Acc_Site::del($SITE, 'tgs_acc_branch_code') : TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', $orig_branch);
    $orig_warn === null ? delete_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION) : update_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION, $orig_warn);
    $orig_off === null ? delete_site_option($V::OFF_OPTION) : update_site_option($V::OFF_OPTION, $orig_off);
}
check('dọn: trả lại cấu hình kết nối', TGS_Acc_Site::opt($SITE, $CFG, null) === $orig_cfg && get_site_option($CFG, null) === $orig_net);
g5_done();
