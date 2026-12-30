<?php
/**
 * G8 — cầu nối gửi bù PHIẾU TRẢ (`pos.return`) và ĐỔI HÀNG (`pos.exchange`) của shop nguồn `local` (tgs_pos TGS_POS_Local_Returns) sang kế
 * toán bằng phiên thu ngân của phiếu (pos:return — vé thu ngân vốn có; không dùng / không mở rộng khoá website). Kế toán tính hạn trả theo
 * ngày nhận: quá hạn → cầu nối gửi yêu cầu trả quá hạn id cố định, chờ kế toán duyệt rồi gửi lại kèm approvalId.
 * Chạy trên WordPress multisite TẠM có tgs_pos (bản có G8 hoàn / đổi) + cầu nối bật, site 2 = shop thử, và MÁY KẾ TOÁN GIẢ (máy giả G6b):
 *
 *   G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> php -S 127.0.0.1:<cổng> wp-content/plugins/open-ketoan-bridge/tests/g6b-stub-ke-toan.php &
 *   POS_SECURITY_DISPOSABLE=1 G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> G6B_STUB_URL=http://localhost:<cổng> \
 *     php wp-content/plugins/open-ketoan-bridge/tests/g8-hoan-doi-local-wp-test.php
 *
 * Dữ liệu thử G5T / a5e…; dọn sạch ở cuối, trả lại cấu hình kết nối + bảng hình thức thanh toán / cài đặt bán hàng.
 */
// [2026-12-25 Võ Hoàng] G8 — kiểm cầu nối gửi phiếu trả / đổi hàng của shop nguồn local (đóng góp)
if (PHP_SAPI !== 'cli') exit;
$lib = dirname(__DIR__, 2) . '/tgs_pos/tests/g5-test-lib.php';
if (!is_file($lib)) { fwrite(STDERR, "Cần tgs_pos có tests/g5-test-lib.php.\n"); exit(2); }
require $lib;
$STUB = rtrim((string) getenv('G6B_STUB_URL'), '/');
$DIR = (string) getenv('G6B_STUB_DIR');
$SECRET = (string) getenv('G6B_SSO_SECRET');
if ($STUB === '' || $DIR === '' || !is_dir($DIR) || strlen($SECRET) < 16) { fwrite(STDERR, "Đặt G6B_STUB_URL + G6B_STUB_DIR + G6B_SSO_SECRET.\n"); exit(2); }
if (!defined('TGS_POS_API_BASE')) define('TGS_POS_API_BASE', $STUB . '/api/v1/m');
$SITE = (int) (getenv('POS_SITE') ?: 2);
if (!class_exists('TGS_Acc_Pos_Local') || !method_exists('TGS_Acc_Pos_Local', 'send_return') || !class_exists('TGS_POS_Local_Returns') || !get_site($SITE)) {
    fwrite(STDERR, "Cần cầu nối bật (bản G8 hoàn / đổi) + tgs_pos G8 hoàn / đổi + site $SITE.\n");
    exit(2);
}
$L = 'TGS_Acc_Pos_Local';
$OB = 'TGS_POS_Local_Outbox';
$A = 'TGS_POS_Local_Api';
global $wpdb;

$ctl = [];
$put = static function () use (&$ctl, $DIR) { file_put_contents($DIR . '/control.json', json_encode($ctl, JSON_UNESCAPED_UNICODE)); return true; };
$calls = static function () use ($DIR) {
    return array_values(array_filter(array_map(static function ($l) { return json_decode($l, true); }, file($DIR . '/calls.jsonl', FILE_IGNORE_NEW_LINES) ?: [])));
};
$at = static function ($m, $re) use ($calls) {
    return array_values(array_filter($calls(), static function ($c) use ($m, $re) { return ($c['m'] ?? '') === $m && preg_match($re, (string) ($c['path'] ?? '')); }));
};
$ssos = static function () use ($calls) { return array_values(array_filter($calls(), static function ($c) { return ($c['path'] ?? '') === '/api/v1/auth/wp-sso'; })); };
foreach (['calls.jsonl', 'used.json', 'tokens.json', 'approvals.json', 'approval_used.json', 'returns_done.json'] as $f) @unlink($DIR . '/' . $f);
touch($DIR . '/calls.jsonl');
$put();

$staff = g5_user('g8x_staff2', [$SITE => 'tmd_pos_user']);
$boss = g5_user('g8x_boss2', [$SITE => 'editor']);
switch_to_blog($SITE);
$CFG = TGS_Acc_Config::OPTION;
$orig_cfg = TGS_Acc_Site::opt($SITE, $CFG, null);
$orig_net = get_site_option($CFG, null);
$orig_mode = TGS_POS_Site::opt($SITE, 'tgs_pos_source_mode', null);
$orig_branch = TGS_Acc_Site::opt($SITE, 'tgs_acc_branch_code', null);
$orig_apr = get_site_option(TGS_POS_Local_Return_Approvers::OPTION, null);
$connect = static function ($on) use ($SITE, $CFG, $STUB, $orig_cfg) {
    $v = is_array($orig_cfg) ? $orig_cfg : [];
    if ($on) { $v['url'] = $STUB; $v['key'] = 'kt_g8_stub_khong_that'; } else { unset($v['url'], $v['key']); }
    TGS_Acc_Site::set($SITE, $CFG, $v);
};
$sso = static function ($on) use ($CFG, $SECRET, $orig_net) {
    $v = is_array($orig_net) ? $orig_net : [];
    if ($on) $v['sso_secret'] = $SECRET; else unset($v['sso_secret']);
    update_site_option($CFG, $v);
};
if ((string) TGS_Acc_Source::shop_code($SITE) === '') TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', (string) (TGS_POS_React_Shell::branch_code($SITE) ?: 'G8TEST'));
$pm = $wpdb->base_prefix . 'tgs_acc_md_payment_method';
$sst = $wpdb->base_prefix . 'tgs_acc_md_sale_setting';
$had_pm = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $pm));
$had_sst = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $sst));
if ($had_pm) $wpdb->query("RENAME TABLE `{$pm}` TO `{$pm}_g8bak`");
if ($had_sst) $wpdb->query("RENAME TABLE `{$sst}` TO `{$sst}_g8bak`");
$wpdb->query("CREATE TABLE `{$pm}` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, source_code VARCHAR(64) NOT NULL, name VARCHAR(191) NOT NULL DEFAULT '', is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT NULL, is_deleted TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY (id)) " . $wpdb->get_charset_collate());
foreach (['TM' => 'Tiền mặt', 'CK' => 'Chuyển khoản'] as $c => $n) $wpdb->insert($pm, ['source_code' => $c, 'name' => $n]);
$wpdb->query("CREATE TABLE `{$sst}` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, source VARCHAR(16) NOT NULL DEFAULT 'ketoan', source_code VARCHAR(191) NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1, content_hash CHAR(64) NOT NULL DEFAULT '', tenant_ref VARCHAR(64) NOT NULL DEFAULT '', scope_type VARCHAR(8) NOT NULL DEFAULT '',
    branch_code VARCHAR(32) NOT NULL DEFAULT '', setting_group VARCHAR(32) NOT NULL DEFAULT '', return_days INT NULL, return_cross_shop TINYINT(1) NULL, features TEXT NULL,
    sale_warehouse VARCHAR(32) NULL, gift_warehouse VARCHAR(32) NULL, gift_issue VARCHAR(255) NULL, payload LONGTEXT NULL, is_deleted TINYINT(1) NOT NULL DEFAULT 0,
    deleted_at DATETIME NULL, created_at DATETIME NULL, updated_at DATETIME NULL, pulled_at DATETIME NULL, PRIMARY KEY (id), UNIQUE KEY source_code (source, source_code)) " . $wpdb->get_charset_collate());
$wpdb->insert($sst, ['source_code' => 'G8XT|pos', 'tenant_ref' => 'G8XT', 'scope_type' => 'tenant', 'setting_group' => 'pos', 'return_days' => 3, 'return_cross_shop' => 1,
    'features' => wp_json_encode(['sellOnCredit' => false]), 'payload' => wp_json_encode(['values' => ['returnDays' => 3]])]);
$T = $A::table('outbox');
$box = static function ($topic, $ref) use ($wpdb, $T) { return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$T} WHERE topic = %s AND ref_id = %s", $topic, $ref), ARRAY_A); };
$due = static function () use ($wpdb, $T) { $wpdb->query($wpdb->prepare("UPDATE {$T} SET next_at = %s WHERE status = 'pending'", gmdate('Y-m-d H:i:s', time() - 1))); };
$run = static function ($n = 2) use ($due, $OB) { for ($i = 0; $i < $n; $i++) { $due(); $OB::run(); } };
$id = static function ($n) { return sprintf('a5e%05d-0000-4000-8000-000000000000', $n); };
$sell = static function ($n, array $over = []) use ($id) {
    [$st, $d] = g5_rest('POST', '/pos/orders', g5_draft($n, $over), ['X-Device-Id' => 'MAY-1', 'Idempotency-Key' => 'k-' . $n]);
    return $st === 201 ? $d['data']['order'] : ['_err' => [$st, $d]];
};
$ret = static function ($rid, $oid, array $lines, $method = 'TM', array $over = []) use ($id) {
    return g5_rest('POST', '/pos/returns', array_merge(['id' => $id($rid), 'orderId' => $oid, 'lines' => $lines, 'refundMethod' => $method, 'reason' => 'Khách đổi ý'], $over),
        ['X-Device-Id' => 'MAY-1', 'Idempotency-Key' => 'r-' . $rid]);
};
wp_clear_scheduled_hook($OB::HOOK);
g5_cleanup_shop();
check('có bảng giá mặc định', g5_seed_shop($SITE) > 0);
g5_mode($SITE, 'local');
$BR = $A::branch_code();
$connect(true);
$sso(true);
wp_set_current_user($staff);

try {
    /* ---------------- phiếu trả: chờ đơn gốc tới kế toán ---------------- */
    $o1 = $sell(970);
    [$st, $d] = $ret(980, $id(970), [['lineId' => 'l1', 'qty' => 1]]);
    $r1 = $d['data'] ?? [];
    check('bán + trả ở WP (kế toán sập): 201, hộp thư pos.order + pos.return chờ', !isset($o1['_err']) && $st === 201 && $box('pos.order', $id(970)) && $box('pos.return', $id(980)), "$st " . wp_json_encode($d));
    $ctl['orders'][$id(970)] = 'e503'; $put();
    $run();
    $br = $box('pos.return', $id(980));
    check('đơn gốc chưa gửi được → pos.return chờ WAIT_ORDER (waits, không tính lần thử), không gọi /returns', $br['status'] === 'pending' && (int) $br['attempts'] === 0 && (int) $br['waits'] >= 1
        && strpos((string) $br['last_error'], 'WAIT_ORDER') !== false && !$at('POST', '#/m/pos/returns$#'), $br);
    $ctl['orders'][$id(970)] = 'ok'; $put();
    $n0 = count($ssos());
    $run(3);
    $br = $box('pos.return', $id(980));
    $rc = $at('POST', '#/m/pos/returns$#');
    $rcp = json_decode((string) $br['receipt'], true) ?: [];
    check('đơn tới kế toán → phiếu trả gửi bù: sent, biên nhận returnId + số phiếu kế toán', $box('pos.order', $id(970))['status'] === 'sent' && $br['status'] === 'sent'
        && ($rcp['returnId'] ?? '') === $id(980) && preg_match('/\.B\d{5}$/', (string) ($rcp['returnCode'] ?? '')), $br);
    check('POST /m/pos/returns: phiên thu ngân (bearer), khoá pos-return:<id>, thân id đơn gốc + chi nhánh shop, KHÔNG approvalId',
        count($rc) === 1 && $rc[0]['auth'] === 'bearer' && $rc[0]['idem'] === 'pos-return:' . $id(980) && $rc[0]['origOrderId'] === $id(970) && strtoupper((string) $rc[0]['branchCode']) === strtoupper($BR)
        && $rc[0]['approvalId'] === null && $rc[0]['refundMethod'] === 'TM', $rc);
    // [2026-12-30] phiên phiếu trả mang thêm catalog:read: kế toán trả hàng có quà đọc core.policy.list (thiếu → 403, phiếu chờ mãi)
    $rs = array_values(array_filter(array_slice($ssos(), $n0), static function ($c) { return ($c['sso']['perms'] ?? null) === ['catalog:read', 'pos:return']; }));
    check('vé phiên phiếu trả thu hẹp về đúng pos:return + catalog:read (quyền vé thu ngân vốn có), của thu ngân lập phiếu', count($rs) >= 1 && $rs[0]['sso']['wp_user_id'] === $staff, array_slice($ssos(), $n0));
    check('trước khi gửi thường: hỏi yêu cầu trả quá hạn id cố định (chưa có → 404)', count($at('GET', '#/m/pos/return-approvals/' . preg_quote($L::approval_id($id(980)), '#') . '$#')) === 1);

    /* ---------------- quá hạn (WP đã duyệt) → kế toán cũng báo quá hạn → xin duyệt ở kế toán ---------------- */
    update_site_option(TGS_POS_Local_Return_Approvers::OPTION, ['editor']);
    $o2 = $sell(971);
    $run(2);
    $wpdb->update($A::table('local_orders'), ['business_date' => gmdate('Y-m-d', strtotime($A::today() . ' -10 days'))], ['order_id' => $id(971)]);
    g5_rest('POST', '/pos/return-approvals', ['id' => $id(990), 'orderId' => $id(971), 'lines' => [['lineId' => 'l2', 'qty' => 1]], 'refundMethod' => 'TM', 'reason' => 'Hàng hỏng bao bì']);
    $x = TGS_POS_Local_Returns::decide($id(990), 'approve', 'Đồng ý', $boss);
    [$st, $d] = $ret(981, $id(971), [['lineId' => 'l2', 'qty' => 1]], 'TM', ['approvalId' => $id(990)]);
    $code2 = (string) ($d['data']['code'] ?? '');
    check('phiếu trả quá hạn ở WP (người được giao duyệt) → 201, hộp thư late + localApproval', !is_wp_error($x) && $st === 201 && ($b = $box('pos.return', $id(981)))
        && (json_decode($b['payload'], true)['late'] ?? false) === true, "$st " . wp_json_encode($d));
    $ctl['returns'][$id(981)] = 'expired'; $put();
    $apid = $L::approval_id($id(981));
    $run(2);
    $br = $box('pos.return', $id(981));
    $ap = $at('POST', '#/m/pos/return-approvals$#');
    check('kế toán báo POS_RETURN_EXPIRED (tính theo ngày nhận) → gửi yêu cầu trả quá hạn id cố định wpa-…, chờ WAIT_APPROVAL không tính lần thử',
        $br['status'] === 'pending' && (int) $br['attempts'] === 0 && strpos((string) $br['last_error'], 'WAIT_APPROVAL') !== false && count($ap) === 1 && $ap[0]['id'] === $apid
        && strlen($apid) <= 64 && $ap[0]['idem'] === 'pos-return-approval:' . $apid && $ap[0]['origOrderId'] === $id(971) && $ap[0]['refundMethod'] === 'TM', [$br, $ap]);
    check('ghi chú yêu cầu: số phiếu WP + người duyệt ở website, không tiền', strpos((string) $ap[0]['note'], $code2) !== false && strpos((string) $ap[0]['note'], 'website') !== false
        && strpos((string) $ap[0]['note'], '22000') === false, $ap[0]['note'] ?? '');
    $nRet = count($at('POST', '#/m/pos/returns$#'));
    $run(2);
    check('kế toán chưa duyệt → lượt sau chỉ hỏi yêu cầu (GET), không gửi lại phiếu / yêu cầu', count($at('POST', '#/m/pos/returns$#')) === $nRet && count($at('POST', '#/m/pos/return-approvals$#')) === 1
        && $box('pos.return', $id(981))['status'] === 'pending', $box('pos.return', $id(981)));
    $ctl['approval_set'][$apid] = 'approved'; $put();
    $run(2);
    $br = $box('pos.return', $id(981));
    $last = array_values(array_filter($at('POST', '#/m/pos/returns$#'), static function ($c) use ($id) { return ($c['id'] ?? '') === $id(981); }));
    $last = end($last);
    check('kế toán duyệt → gửi lại phiếu kèm approvalId (khoá riêng pos-return:<id>:<yêu cầu>) → sent, biên nhận approvalId', $br['status'] === 'sent' && $last && $last['approvalId'] === $apid
        && $last['idem'] === 'pos-return:' . $id(981) . ':' . $apid && (json_decode((string) $br['receipt'], true)['approvalId'] ?? '') === $apid, [$br, $last]);
    $wpdb->update($T, ['status' => 'pending', 'receipt' => null], ['topic' => 'pos.return', 'ref_id' => $id(981)]);
    $run(1);
    $br = $box('pos.return', $id(981));
    check('gửi lại sau khi đã nhận (mất biên nhận) → yêu cầu đã dùng → phiếu cũ, sent, không tạo yêu cầu mới', $br['status'] === 'sent' && count($at('POST', '#/m/pos/return-approvals$#')) === 1, $br);

    /* ---------------- kế toán từ chối ---------------- */
    [$st] = $ret(982, $id(970), [['lineId' => 'l1', 'qty' => 1]]);
    $ctl['returns'][$id(982)] = 'expired';
    $ctl['approval_set'][$L::approval_id($id(982))] = 'rejected'; $put();
    $run(2);
    $br = $box('pos.return', $id(982));
    check('kế toán từ chối yêu cầu trả quá hạn → lỗi hẳn (dead) POS_RETURN_APPROVAL_REJECTED (đối soát báo)', $st === 201 && $br['status'] === 'dead'
        && strpos((string) $br['last_error'], 'POS_RETURN_APPROVAL_REJECTED') !== false, $br);

    /* ---------------- đổi hàng ---------------- */
    $o3 = $sell(972);
    $run(2);
    $nd = g5_draft(973, ['customer' => ['retail' => true], 'payment' => ['mode' => 'split', 'parts' => [['method' => 'doi_tru', 'amount' => 22000], ['method' => 'TM', 'amount' => 86000]]],
        'lines' => [['lineId' => 'n1', 'productId' => 'G5T-SP1', 'sku' => 'G5T-SP1', 'unitName' => 'Hộp', 'unitQty' => 1, 'clientUnitPrice' => 108000]], 'clientTotal' => 108000]);
    [$st, $d] = g5_rest('POST', '/pos/exchanges', ['id' => $id(983), 'return' => ['id' => $id(983), 'orderId' => $id(972), 'lines' => [['lineId' => 'l2', 'qty' => 1]], 'refundMethod' => 'doi_tru', 'reason' => 'Đổi vị'],
        'order' => $nd], ['X-Device-Id' => 'MAY-1', 'Idempotency-Key' => 'x-983']);
    $xo = $d['data']['order']['order'] ?? [];
    check('đổi hàng ở WP → 201, một dòng pos.exchange (ref = đơn mới)', $st === 201 && ($bx = $box('pos.exchange', $id(973))) && $bx['status'] === 'pending', "$st " . wp_json_encode($d));
    $run(2);
    $bx = $box('pos.exchange', $id(973));
    $xc = $at('POST', '#/m/pos/exchanges$#');
    $xr = json_decode((string) $bx['receipt'], true) ?: [];
    check('POST /m/pos/exchanges: bearer, khoá pos-exchange:<id>, thân {id, return (đối trừ doi_tru, đơn gốc), order codeSource wp + số WP}', count($xc) === 1 && $xc[0]['auth'] === 'bearer'
        && $xc[0]['idem'] === 'pos-exchange:' . $id(983) && $xc[0]['id'] === $id(983) && $xc[0]['returnId'] === $id(983) && $xc[0]['origOrderId'] === $id(972) && $xc[0]['refundMethod'] === 'doi_tru'
        && $xc[0]['orderCodeSource'] === 'wp' && $xc[0]['orderReserved'] === ($xo['code'] ?? '-') && $xc[0]['keys'] === ['id', 'return', 'order'], $xc);
    check('biên nhận đổi hàng: sent, số phiếu trả + số đơn mới kế toán giữ đúng số WP (codeMatch)', $bx['status'] === 'sent' && ($xr['returnId'] ?? '') === $id(983) && ($xr['orderId'] ?? '') === $id(973)
        && ($xr['orderCode'] ?? '') === ($xo['code'] ?? '-') && ($xr['codeMatch'] ?? false) === true, $bx);
    [$st] = $ret(984, $id(973), [['lineId' => 'n1', 'qty' => 1]]);
    $run(2);
    check('trả hàng của đơn mới (đơn từ đổi hàng): chờ theo dòng pos.exchange đã gửi → sent', $st === 201 && $box('pos.return', $id(984))['status'] === 'sent', $box('pos.return', $id(984)));

    /* ---------------- hàm thuần ---------------- */
    check('id yêu cầu cố định theo phiếu, ≤ 64 ký tự', $L::approval_id('x-1') === $L::approval_id('x-1') && $L::approval_id('x-1') !== $L::approval_id('x-2') && strlen($L::approval_id(str_repeat('a', 64))) === 36);
    check('thiếu id phiếu / đơn gốc → lỗi hẳn', !empty($L::send('pos.return', ['draft' => ['orderId' => 'x']], ['outbox_id' => 0])['permanent'])
        && !empty($L::send('pos.exchange', ['return' => ['id' => $id(1), 'orderId' => $id(2)]], ['outbox_id' => 0])['permanent']));
    $note = $L::approval_note(['return' => ['code' => 'CN.BW00009'], 'localApproval' => ['decidedByName' => 'Chị Lan', 'decidedAt' => '2026-12-25T01:00:00Z']]);
    check('ghi chú yêu cầu: số WP + người duyệt ở website', strpos($note, 'CN.BW00009') !== false && strpos($note, 'Chị Lan') !== false);

    $log = (string) @file_get_contents(WP_CONTENT_DIR . '/debug.log');
    $mine = implode("\n", array_filter(explode("\n", $log), static function ($l) { return strpos($l, '[tgs_acc_pos_local]') !== false; }));
    check('nhật ký cầu nối không chứa khoá / số tiền', strpos($mine, 'kt_g8_stub') === false && strpos($mine, '108000') === false);
} finally {
    wp_clear_scheduled_hook($OB::HOOK);
    g5_cleanup_shop();
    $wpdb->query("DROP TABLE IF EXISTS `{$pm}`");
    $wpdb->query("DROP TABLE IF EXISTS `{$sst}`");
    if ($had_pm) $wpdb->query("RENAME TABLE `{$pm}_g8bak` TO `{$pm}`");
    if ($had_sst) $wpdb->query("RENAME TABLE `{$sst}_g8bak` TO `{$sst}`");
    if ($orig_apr === null) delete_site_option(TGS_POS_Local_Return_Approvers::OPTION); else update_site_option(TGS_POS_Local_Return_Approvers::OPTION, $orig_apr);
    $orig_branch === null ? TGS_Acc_Site::del($SITE, 'tgs_acc_branch_code') : TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', $orig_branch);
    $orig_cfg === null ? TGS_Acc_Site::del($SITE, $CFG) : TGS_Acc_Site::set($SITE, $CFG, $orig_cfg);
    $orig_net === null ? delete_site_option($CFG) : update_site_option($CFG, $orig_net);
    g5_mode($SITE, $orig_mode);
    restore_current_blog();
    require_once ABSPATH . 'wp-admin/includes/ms.php';
    wpmu_delete_user($staff);
    wpmu_delete_user($boss);
}
check('dọn: trả lại cấu hình kết nối', TGS_Acc_Site::opt($SITE, $CFG, null) === $orig_cfg && get_site_option($CFG, null) === $orig_net);
g5_done();
