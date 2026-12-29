<?php
/**
 * G8 — cầu nối gửi bù XÁC NHẬN QR (`pos.qr`) và HUỶ ĐƠN CHỜ (`pos.cancel`) của shop nguồn `local` (tgs_pos TGS_POS_Local_Qr) sang kế toán
 * bằng phiên thu ngân của đơn (như máy bán gọi khi kế toán sống — không dùng / không mở rộng khoá website).
 * Chạy trên WordPress multisite TẠM có tgs_pos (bản có G8 QR) + cầu nối bật, site 2 = shop thử, và MÁY KẾ TOÁN GIẢ (máy giả G6b):
 *
 *   G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> php -S 127.0.0.1:<cổng> wp-content/plugins/open-ketoan-bridge/tests/g6b-stub-ke-toan.php &
 *   POS_SECURITY_DISPOSABLE=1 G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> G6B_STUB_URL=http://localhost:<cổng> \
 *     php wp-content/plugins/open-ketoan-bridge/tests/g8-qr-local-wp-test.php
 *
 * Dữ liệu thử G5T / a5e…; dọn sạch ở cuối, trả lại cấu hình kết nối + bảng hình thức thanh toán.
 */
// [2026-12-25 Võ Hoàng] G8 — kiểm cầu nối gửi xác nhận QR / huỷ đơn chờ của shop nguồn local (đóng góp)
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
if (!class_exists('TGS_Acc_Pos_Local') || !method_exists('TGS_Acc_Pos_Local', 'send_order_action') || !class_exists('TGS_POS_Local_Qr') || !get_site($SITE)) {
    fwrite(STDERR, "Cần cầu nối bật (bản G8 QR) + tgs_pos G8 QR + site $SITE.\n");
    exit(2);
}
$L = 'TGS_Acc_Pos_Local';
$O = 'TGS_POS_Local_Outbox';
$A = 'TGS_POS_Local_Api';
global $wpdb;

$ctl = [];
$put = static function () use (&$ctl, $DIR) { file_put_contents($DIR . '/control.json', json_encode($ctl, JSON_UNESCAPED_UNICODE)); return true; };
$calls = static function () use ($DIR) {
    return array_values(array_filter(array_map(static function ($l) { return json_decode($l, true); }, file($DIR . '/calls.jsonl', FILE_IGNORE_NEW_LINES) ?: [])));
};
$acts = static function ($kind) use ($calls) {
    return array_values(array_filter($calls(), static function ($c) use ($kind) { return (bool) preg_match('#^/api/v1/m/pos/orders/[^/]+/' . preg_quote($kind, '#') . '$#', (string) ($c['path'] ?? '')); }));
};
$ssos = static function () use ($calls) { return array_values(array_filter($calls(), static function ($c) { return ($c['path'] ?? '') === '/api/v1/auth/wp-sso'; })); };
foreach (['calls.jsonl', 'used.json', 'tokens.json'] as $f) @unlink($DIR . '/' . $f);
touch($DIR . '/calls.jsonl');
$put();

$staff = g5_user('g8q_staff2', [$SITE => 'tmd_pos_user']);
switch_to_blog($SITE);
$CFG = TGS_Acc_Config::OPTION;
$orig_cfg = TGS_Acc_Site::opt($SITE, $CFG, null);
$orig_net = get_site_option($CFG, null);
$orig_mode = TGS_POS_Site::opt($SITE, 'tgs_pos_source_mode', null);
$orig_branch = TGS_Acc_Site::opt($SITE, 'tgs_acc_branch_code', null);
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
$had_pm = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $pm));
if ($had_pm) $wpdb->query("RENAME TABLE `{$pm}` TO `{$pm}_g8bak`");
$wpdb->query("CREATE TABLE `{$pm}` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, source_code VARCHAR(64) NOT NULL, name VARCHAR(191) NOT NULL DEFAULT '', is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT NULL, is_deleted TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY (id)) " . $wpdb->get_charset_collate());
foreach (['TM' => 'Tiền mặt', 'QR' => 'QR chuyển khoản'] as $c => $n) $wpdb->insert($pm, ['source_code' => $c, 'name' => $n]);
$T = $A::table('outbox');
$box = static function ($id, $topic) use ($wpdb, $T) { return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$T} WHERE topic = %s AND ref_id = %s", $topic, $id), ARRAY_A); };
$due = static function () use ($wpdb, $T) { $wpdb->query($wpdb->prepare("UPDATE {$T} SET next_at = %s WHERE status = 'pending'", gmdate('Y-m-d H:i:s', time() - 1))); };
$sell = static function ($n) {
    return g5_rest('POST', '/pos/orders', g5_draft($n, ['payment' => ['mode' => 'qr']]), ['X-Device-Id' => 'MAY-1', 'Idempotency-Key' => 'k-' . $n]);
};
wp_clear_scheduled_hook($O::HOOK);
g5_cleanup_shop();
check('có bảng giá mặc định', g5_seed_shop($SITE) > 0);
g5_mode($SITE, 'local');
$connect(true);
$sso(true);
wp_set_current_user($staff);

try {
    /* ---------------- đơn chưa tới kế toán → xác nhận chờ ---------------- */
    [$st, $d] = $sell(901);
    $o1 = $d['data']['order'] ?? [];
    [$st2] = g5_rest('POST', "/pos/orders/{$o1['id']}/qr/confirm", ['source' => 'manual', 'amount' => 238000, 'note' => 'Khách đưa màn hình']);
    check('đơn QR + xác nhận tay ở WP (kế toán sập): 201 / 200, hộp thư có pos.order + pos.qr chờ', $st === 201 && $st2 === 200 && $box($o1['id'], 'pos.order') && $box($o1['id'], 'pos.qr'), "$st $st2");
    $ctl['orders'][$o1['id']] = 'e503'; $put();
    $due();
    $O::run();
    $bq = $box($o1['id'], 'pos.qr');
    check('pos.order chưa gửi được → pos.qr chờ WAIT_ORDER (waits, không tính lần thử), không gọi qr/confirm', $bq['status'] === 'pending' && (int) $bq['attempts'] === 0 && (int) $bq['waits'] >= 1
        && strpos((string) $bq['last_error'], 'WAIT_ORDER') !== false && !$acts('qr/confirm'), $bq);
    $ctl['orders'][$o1['id']] = 'ok'; $put();
    $due();
    $O::run();
    $due();
    $O::run();
    $bq = $box($o1['id'], 'pos.qr');
    $qc = $acts('qr/confirm');
    check('đơn tới kế toán → xác nhận gửi bù: sent, biên nhận status completed', $box($o1['id'], 'pos.order')['status'] === 'sent' && $bq['status'] === 'sent'
        && (json_decode((string) $bq['receipt'], true)['status'] ?? '') === 'completed', $bq);
    check('POST /m/pos/orders/<id>/qr/confirm: phiên thu ngân (bearer), Idempotency-Key qr-confirm-<id> như máy bán, thân source manual + amount + note',
        count($qc) === 1 && $qc[0]['auth'] === 'bearer' && $qc[0]['idem'] === 'qr-confirm-' . $o1['id'] && $qc[0]['orderId'] === $o1['id'] && $qc[0]['source'] === 'manual'
        && $qc[0]['amount'] === 238000 && in_array('note', $qc[0]['keys'], true) && !in_array('orderId', $qc[0]['keys'], true), $qc);

    /* ---------------- huỷ đơn chờ → pos.cancel với phiên pos:cancel ---------------- */
    [, $d] = $sell(902);
    $o2 = $d['data']['order'] ?? [];
    [$st] = g5_rest('POST', "/pos/orders/{$o2['id']}/cancel", ['reason' => 'Khách đổi ý']);
    $n0 = count($ssos());
    $due();
    $O::run();
    $due();
    $O::run();
    $bc = $box($o2['id'], 'pos.cancel');
    $cc = $acts('cancel');
    $cs = array_values(array_filter(array_slice($ssos(), $n0), static function ($c) { return ($c['sso']['perms'] ?? null) === ['pos:cancel']; }));
    check('huỷ ở WP → pos.cancel sent, POST /m/pos/orders/<id>/cancel kèm lý do, khoá pos-cancel:<id>', $st === 200 && $bc['status'] === 'sent' && count($cc) === 1
        && $cc[0]['reason'] === 'Khách đổi ý' && $cc[0]['idem'] === 'pos-cancel:' . $o2['id'] && $cc[0]['auth'] === 'bearer', [$bc, $cc]);
    check('vé phiên huỷ thu hẹp về đúng pos:cancel (quyền vé thu ngân vốn có), của thu ngân đơn', count($cs) === 1 && $cs[0]['sso']['wp_user_id'] === $staff, array_slice($ssos(), $n0));

    /* ---------------- kế toán từ chối / bận ---------------- */
    [, $d] = $sell(903);
    $o3 = $d['data']['order'] ?? [];
    g5_rest('POST', "/pos/orders/{$o3['id']}/qr/confirm", ['source' => 'manual', 'amount' => 238000]);
    $ctl['qr'][$o3['id']] = 'e503'; $put();
    $due(); $O::run(); $due(); $O::run();
    $bq = $box($o3['id'], 'pos.qr');
    check('kế toán 503 lúc xác nhận → chờ (không tính lần thử)', $bq['status'] === 'pending' && (int) $bq['attempts'] === 0 && strpos((string) $bq['last_error'], 'HTTP 503') !== false, $bq);
    $ctl['qr'][$o3['id']] = 'expired'; $put();
    $due(); $O::run();
    $bq = $box($o3['id'], 'pos.qr');
    check('xác nhận tay tới kế toán sau ngày bán → kế toán POS_QR_EXPIRED → lỗi hẳn (dead, đối soát / kế toán xử lý)', $bq['status'] === 'dead' && strpos((string) $bq['last_error'], 'POS_QR_EXPIRED') !== false, $bq);
    check('hàm thuần: topic lạ vẫn lỗi hẳn', !empty($L::send('pos.la', [], ['outbox_id' => 0])['permanent']));
    check('thiếu id đơn → lỗi hẳn', !empty($L::send('pos.qr', ['source' => 'bank'], ['outbox_id' => 0])['permanent']));

    $log = (string) @file_get_contents(WP_CONTENT_DIR . '/debug.log');
    $mine = implode("\n", array_filter(explode("\n", $log), static function ($l) { return strpos($l, '[tgs_acc_pos_local]') !== false; }));
    check('nhật ký cầu nối không chứa khoá / số tiền', strpos($mine, 'kt_g8_stub') === false && strpos($mine, '238000') === false);
} finally {
    wp_clear_scheduled_hook($O::HOOK);
    wp_clear_scheduled_hook(TGS_POS_Local_Qr::HOOK);
    g5_cleanup_shop();
    $wpdb->query("DROP TABLE IF EXISTS `{$pm}`");
    if ($had_pm) $wpdb->query("RENAME TABLE `{$pm}_g8bak` TO `{$pm}`");
    $orig_branch === null ? TGS_Acc_Site::del($SITE, 'tgs_acc_branch_code') : TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', $orig_branch);
    $orig_cfg === null ? TGS_Acc_Site::del($SITE, $CFG) : TGS_Acc_Site::set($SITE, $CFG, $orig_cfg);
    $orig_net === null ? delete_site_option($CFG) : update_site_option($CFG, $orig_net);
    g5_mode($SITE, $orig_mode);
    restore_current_blog();
    require_once ABSPATH . 'wp-admin/includes/ms.php';
    wpmu_delete_user($staff);
}
check('dọn: trả lại cấu hình kết nối', TGS_Acc_Site::opt($SITE, $CFG, null) === $orig_cfg && get_site_option($CFG, null) === $orig_net);
g5_done();
