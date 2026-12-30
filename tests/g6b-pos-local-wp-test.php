<?php
/**
 * G6b — cầu nối gắn ba móc của shop nguồn `local` (tgs_pos): đường gửi hộp thư đi, quét BH10 / BH11 hằng đêm, ca kế toán khi đổi nguồn;
 * gửi đơn / hỏi ca bằng PHIÊN của thu ngân (vé TGS_POS_React_Shell::ticket thu hẹp về pos:sell, đổi qua wp-sso — TGS_Acc_Ketoan_Session);
 * quét BH10 bằng vé quét của tài khoản kỹ thuật theo shop (TGS_POS_Sweep_Ticket — chỉ phieu-ban:read, gắn chi nhánh) qua bộ lọc
 * tgs_acc_bh10_client; không bao giờ dùng khoá website cho lệnh module. Ca kế toán: người đổi nguồn không có vé → thu ngân ca gần nhất.
 * Chạy trên WordPress multisite TẠM có tgs_pos (bản có G5/G6) + tsm + cầu nối bật, site 2 = shop thử, và MÁY KẾ TOÁN GIẢ:
 *
 *   G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> php -S 127.0.0.1:<cổng> wp-content/plugins/open-ketoan-bridge/tests/g6b-stub-ke-toan.php &
 *   POS_SECURITY_DISPOSABLE=1 G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> G6B_STUB_URL=http://localhost:<cổng> \
 *     php wp-content/plugins/open-ketoan-bridge/tests/g6b-pos-local-wp-test.php      (localhost: WP_HTTP_BLOCK_EXTERNAL vẫn cho)
 *
 * Dùng bộ dựng dữ liệu của tgs_pos (tests/g5-test-lib.php: mặt hàng G5T-*, đơn a5e…); dọn sạch ở cuối, trả lại cấu hình kết nối.
 */
// [2026-12-24 Nguyễn Văn Thủy] G6b — kiểm cầu nối shop nguồn local (đóng góp)
if (PHP_SAPI !== 'cli') exit;
$lib = dirname(__DIR__, 2) . '/tgs_pos/tests/g5-test-lib.php';
if (!is_file($lib)) { fwrite(STDERR, "Cần tgs_pos có tests/g5-test-lib.php (bản G5/G6).\n"); exit(2); }
require $lib; // nạp WP, chặn máy thật (POS_SECURITY_DISPOSABLE=1), check(), g5_*
$STUB = rtrim((string) getenv('G6B_STUB_URL'), '/');
$DIR = (string) getenv('G6B_STUB_DIR');
$SECRET = (string) getenv('G6B_SSO_SECRET');
if ($STUB === '' || $DIR === '' || !is_dir($DIR) || strlen($SECRET) < 16) { fwrite(STDERR, "Đặt G6B_STUB_URL + G6B_STUB_DIR + G6B_SSO_SECRET (máy kế toán giả tests/g6b-stub-ke-toan.php).\n"); exit(2); }
if ((defined('TGS_KETOAN_SSO_SECRET') && TGS_KETOAN_SSO_SECRET !== '') || (defined('TGS_POS_SSO_SECRET') && TGS_POS_SSO_SECRET !== '')) { fwrite(STDERR, "Máy thử có hằng khoá SSO — bài kiểm cần đặt khoá thử qua option.\n"); exit(2); }
// Vé thu ngân chỉ mang pos:sell khi gốc API máy bán là module /m (TGS_POS_React_Shell::default_perms) — máy thử chưa đặt thì đặt trỏ máy giả.
if (!defined('TGS_POS_API_BASE')) define('TGS_POS_API_BASE', rtrim((string) getenv('G6B_STUB_URL'), '/') . '/api/v1/m');
if (!preg_match('#/m/?$#', (string) TGS_POS_API_BASE)) { fwrite(STDERR, "TGS_POS_API_BASE của máy thử không phải module /m.\n"); exit(2); }
$SITE = (int) (getenv('POS_SITE') ?: 2);
if (!class_exists('TGS_Acc_Pos_Local') || !class_exists('TGS_Acc_Ketoan_Session') || !TGS_Acc_Ketoan_Session::available() || !class_exists('TGS_POS_Sweep_Ticket') || !class_exists('TGS_POS_Local_Outbox') || !get_site($SITE)) { fwrite(STDERR, "Cần cầu nối bật + tgs_pos G6 + site $SITE.\n"); exit(2); }
$L = 'TGS_Acc_Pos_Local';
$SS = 'TGS_Acc_Ketoan_Session';
$O = 'TGS_POS_Local_Outbox';
$A = 'TGS_POS_Local_Api';
global $wpdb;

$ctl = [];
$put = static function () use (&$ctl, $DIR) { file_put_contents($DIR . '/control.json', json_encode($ctl, JSON_UNESCAPED_UNICODE)); return true; };
$calls = static function () use ($DIR) {
    return array_values(array_filter(array_map(static function ($l) { return json_decode($l, true); }, file($DIR . '/calls.jsonl', FILE_IGNORE_NEW_LINES) ?: [])));
};
$ssos = static function () use ($calls) { return array_values(array_filter($calls(), static function ($c) { return $c['path'] === '/api/v1/auth/wp-sso'; })); };
foreach (['calls.jsonl', 'used.json', 'tokens.json'] as $f) @unlink($DIR . '/' . $f);
touch($DIR . '/calls.jsonl');
$put();

/* ---------------- hàm thuần ---------------- */
$c = $L::classify(new WP_Error('http_request_failed', 'cURL error 28: timed out'));
check('mất mạng / quá giờ → lỗi tạm', empty($c['permanent']) && strpos($c['error'], 'http_request_failed') === 0, wp_json_encode($c));
foreach ([[500, 'X', ''], [503, 'X', ''], [401, 'UNAUTHORIZED', ''], [403, 'FORBIDDEN', ''], [429, 'X', ''], [409, 'CONFLICT', 'POS_CODE_TAKEN'], [409, 'X', 'BLOG_NOT_LINKED'],
    [409, 'PERIOD_LOCKED', ''], [422, 'POSTING_FAILED', '']] as [$h, $code, $r]) {
    $c = $L::classify(new WP_Error($code, 'm', ['status' => $h, 'reason' => $r]));
    check("HTTP $h $code $r → lỗi tạm", empty($c['permanent']), wp_json_encode($c));
}
foreach ([[409, 'CONFLICT', 'POS_ORDER_ID_REUSED', ''], [409, 'CONFLICT', 'POS_CODE_TAKEN', 'wp'], [422, 'VALIDATION_ERROR', '', ''], [400, 'VALIDATION_ERROR', '', ''], [404, 'NOT_FOUND', '', '']] as [$h, $code, $r, $src]) {
    $c = $L::classify(new WP_Error($code, 'Khách Nguyễn Văn A — 238.000đ', ['status' => $h, 'reason' => $r, 'code_source' => $src]));
    check("HTTP $h $code $r" . ($src ? " codeSource=$src" : '') . ' → lỗi hẳn, chỉ ghi mã (không thông điệp)', !empty($c['permanent']) && strpos($c['error'], $code . ' HTTP ' . $h) === 0
        && strpos($c['error'], 'Nguyễn') === false && strpos($c['error'], '238') === false, wp_json_encode($c, JSON_UNESCAPED_UNICODE));
}
check('khoảng quét: chưa có con trỏ → lùi 3 ngày', $L::sweep_range('2026-12-24', '', 3) === ['2026-12-21', '2026-12-24']);
check('khoảng quét: con trỏ 22/12 → từ 19/12 (quét lại vài ngày, phiếu duyệt muộn mang ngày cũ)', $L::sweep_range('2026-12-24', '2026-12-22', 3) === ['2026-12-19', '2026-12-24']);
check('khoảng quét: con trỏ rất cũ → tối đa 31 ngày', $L::sweep_range('2026-12-24', '2026-01-01', 3)[0] === '2026-11-23');
check('khoảng quét: con trỏ sau ngày → theo ngày', $L::sweep_range('2026-12-24', '2026-12-30', 3) === ['2026-12-21', '2026-12-24']);
$jwt = 'x.' . rtrim(strtr(base64_encode('{"exp":' . (time() + 300) . '}'), '+/', '-_'), '=') . '.y';
check('hạn phiên đọc từ JWT; không đọc được → 10 phút; tối đa 30 phút', $SS::token_expiry($jwt) === time() + 300 && $SS::token_expiry('khong-phai-jwt', 1000) === 1600
    && $SS::token_expiry('x.' . rtrim(strtr(base64_encode('{"exp":99999999999}'), '+/', '-_'), '=') . '.y', 1000) === 2800);

/* ---------------- dữ liệu ---------------- */
$staff = g5_user('g6b_staff2', [$SITE => 'tmd_pos_user']);
$outsider = g5_user('g6b_outsider', [$SITE => 'subscriber']); // không được dùng POS ở shop (SEC-07)
$super = 0;
foreach (get_super_admins() as $login) { $u = get_user_by('login', $login); if ($u) { $super = (int) $u->ID; break; } }
$orig_warn = get_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION, null);
$orig_sweep_acc = get_site_option(TGS_POS_Sweep_Ticket::OPTION, null);
$orig_sweep_log = get_site_option(TGS_POS_Sweep_Ticket::LOG, null);
switch_to_blog($SITE);
$CFG = TGS_Acc_Config::OPTION;
$orig_cfg = TGS_Acc_Site::opt($SITE, $CFG, null);
$orig_net = get_site_option($CFG, null);
$orig_mode = TGS_POS_Site::opt($SITE, 'tgs_pos_source_mode', null);
$orig_sweep = TGS_Acc_Site::opt($SITE, $L::SWEEP_OPTION, null);
$orig_pause = TGS_Acc_Site::opt($SITE, TGS_Acc_Events::PAUSE_OPTION, null);
$orig_guard = get_site_option(TGS_Acc_Ledger_Guard::LOG, null);
$orig_bt = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'tgs_pos_sale_seq_bt'));
$orig_rec = get_option('tgs_pos_local_reconcile', null);
$connect = static function ($on) use ($SITE, $CFG, $STUB, $orig_cfg) {
    $v = is_array($orig_cfg) ? $orig_cfg : [];
    if ($on) { $v['url'] = $STUB; $v['key'] = 'kt_g6b_stub_khong_that'; } else { unset($v['url'], $v['key']); }
    TGS_Acc_Site::set($SITE, $CFG, $v);
};
$sso = static function ($on) use ($CFG, $SECRET, $orig_net) {
    $v = is_array($orig_net) ? $orig_net : [];
    if ($on) $v['sso_secret'] = $SECRET; else unset($v['sso_secret']);
    update_site_option($CFG, $v);
};
$flush = static function () use ($wpdb) { // bỏ mọi phiên đệm của cầu nối (site transient)
    foreach ((array) $wpdb->get_col("SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE '_site_transient_tgs_acc_ss_%'") as $k) delete_site_transient(substr($k, strlen('_site_transient_')));
};
$orig_branch = TGS_Acc_Site::opt($SITE, 'tgs_acc_branch_code', null);
// Site thử chưa nối chi nhánh ở cầu nối → lấy mã chi nhánh tgs_pos ghi lên vé (hoặc mã thử), dọn ở cuối. Hai bên phải cùng mã.
if ((string) TGS_Acc_Source::shop_code($SITE) === '') TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', (string) (TGS_POS_React_Shell::branch_code($SITE) ?: 'G6BTEST'));
$BR = strtoupper((string) TGS_Acc_Source::shop_code($SITE));
echo "site $SITE · chi nhánh " . ($BR ?: '(trống)') . " · kế toán giả $STUB\n";
check('site thử có mã chi nhánh, cầu nối và vé tgs_pos cùng mã (cần cho phiên / quét BH10 / ca)', $BR !== '' && strtoupper((string) TGS_POS_React_Shell::branch_code($SITE)) === $BR,
    (string) TGS_POS_React_Shell::branch_code($SITE));
wp_clear_scheduled_hook($O::HOOK);
g5_cleanup_shop();
check('có bảng giá mặc định', g5_seed_shop($SITE) > 0);
g5_mode($SITE, 'local');
$left = -1;

try {
    $flush();
    /* ---------------- 0. phiên thu ngân ---------------- */
    $connect(true);
    $sso(true);
    $b64 = static function ($x) { return json_decode(base64_decode(strtr($x, '-_', '+/')), true); };
    $u0 = get_current_user_id();
    $m = $SS::mint($SITE, $staff, ['pos:sell', 'pos:report']);
    [$tb, $ts] = explode('.', is_array($m) ? $m['ticket'] : 'x.y');
    $cl = $b64($tb);
    check('vé = vé thu ngân của tgs_pos (sub wp:<id>, chữ ký khoá chung, hạn ≤ 60 giây, gắn chi nhánh shop), quyền thu hẹp về pos:sell', is_array($m)
        && hash_equals(rtrim(strtr(base64_encode(hash_hmac('sha256', $tb, $SECRET, true)), '+/', '-_'), '='), $ts) && $cl['sub'] === 'wp:' . $staff && $cl['perms'] === ['pos:sell']
        && strtoupper($cl['branch_code']) === $BR && $m['branch'] === $BR && $cl['exp'] - $cl['iat'] <= 60, wp_json_encode($cl));
    check('ký vé xong trả lại người dùng + blog như cũ', get_current_user_id() === $u0 && get_current_blog_id() === $SITE);
    if ($super) {
        $ms = $SS::mint($SITE, $super, ['pos:sell']);
        $cs = is_array($ms) ? $b64(explode('.', $ms['ticket'])[0]) : [];
        check('quản trị mạng: vé KHÔNG mang pos:report (không gỡ phạm vi chi nhánh)', is_array($ms) && $cs['perms'] === ['pos:sell'], wp_json_encode($cs['perms'] ?? $ms));
    }
    $sx = $SS::mint($SITE, $outsider, ['pos:sell']);
    $wn = $SS::warnings()[$SITE . ':' . $outsider] ?? null;
    check('người không được dùng POS ở shop (SEC-07) → không có vé + cảnh báo quản trị mạng', is_wp_error($sx) && $sx->get_error_code() === 'KETOAN_SESSION_NO_TICKET'
        && $wn && $wn['code'] === 'KETOAN_SESSION_NO_TICKET', is_wp_error($sx) ? $sx->get_error_code() : 'có vé');
    ob_start(); wp_set_current_user($super); $SS::notice(); wp_set_current_user($u0); $html = (string) ob_get_clean();
    check('màn quản trị mạng hiện cảnh báo (không lộ vé)', !$super || (strpos($html, 'người dùng #' . $outsider) !== false && strpos($html, $SECRET) === false));
    check('người dùng không tồn tại / 0 → không có vé', is_wp_error($SS::mint($SITE, 0, ['pos:sell'])) && is_wp_error($SS::mint($SITE, 999999999, ['pos:sell'])));
    $tok = $SS::token($SITE, $staff, ['pos:sell']);
    $tok2 = $SS::token($SITE, $staff, ['pos:sell']);
    check('đổi vé lấy phiên (thân chỉ { ticket }, không refreshTransport, không khoá API); lần sau dùng phiên đệm', is_array($tok) && $tok === $tok2 && count($ssos()) === 1
        && $ssos()[0]['sso']['refreshTransport'] === false && $ssos()[0]['sso']['key'] === false && $ssos()[0]['sso']['wp_user_id'] === $staff, wp_json_encode($ssos()));
    $tok = is_array($tok) ? $tok['token'] : '';
    if ($super) check('người dùng khác → phiên khác (đệm theo blog + người dùng)', $SS::token($SITE, $super, ['pos:sell'])['token'] !== $tok && count($ssos()) === 2);
    $ctl['sso'] = 'e401'; $put();
    $flush();
    $e1 = $SS::token($SITE, $staff, ['pos:sell']);
    $n = count($ssos());
    $e2 = $SS::token($SITE, $staff, ['pos:sell']);
    check('đổi vé lỗi → nghỉ đổi vé (không gọi lại ngay — không đốt hạn mức 30 lần / 15 phút / IP)', is_wp_error($e1) && is_wp_error($e2) && $e2->get_error_code() === 'KETOAN_SESSION_BACKOFF' && count($ssos()) === $n);
    $ctl['sso'] = 'ok'; $put();
    $flush();

    /* ---------------- 1. đường gửi ---------------- */
    $connect(false);
    $can_off = TGS_Acc_Config::ready_for($SITE) === false;
    check('chưa nối kế toán → cầu nối KHÔNG gắn đường gửi (dòng chờ, không tính lần thử)', !$can_off || $O::transport() === null, $can_off ? '' : 'mạng có khoá chung — bỏ qua');
    $connect(true);
    $sso(false);
    check('nối kế toán mà chưa có khoá chung SSO → không gắn (không gửi bằng khoá website)', $O::transport() === null);
    $sso(true);
    check('đã nối + có khoá SSO → đường gửi = cầu nối', $O::transport() === [$L, 'send']);
    TGS_Acc_Events::pause($SITE, 'g6b test');
    check('shop tạm dừng (wp tgs-acc pause) → không gắn đường gửi', $O::transport() === null);
    TGS_Acc_Events::resume($SITE);

    wp_set_current_user($staff);
    [, $d] = g5_rest('POST', '/pos/sequences/reserve', ['kind' => 'sale', 'deviceId' => 'MAY-1']);
    $codes = (array) ($d['data']['codes'] ?? []);
    $modes = ['ok', 'dup', 'pending', 'conflict', 'validation', 'bad400', 'taken_wp', 'taken', 'period', 'posting', 'e503', 'html', 'auth', 'slow'];
    $orders = [];
    foreach ($modes as $i => $m) {
        $draft = g5_draft($i + 1, ['reservedCode' => $codes[$i] ?? null, 'clientTotal' => 108000,
            'lines' => [['lineId' => 'l1', 'productId' => 'G5T-SP1', 'sku' => 'G5T-SP1', 'unitName' => 'Hộp', 'unitQty' => 1, 'clientUnitPrice' => 108000]]]);
        [$st, $d] = g5_rest('POST', '/pos/orders', $draft, ['X-Device-Id' => 'MAY-1']);
        $orders[$m] = $d['data']['order'] ?? [];
        if ($st !== 201) check("đơn thử $m ghi được", false, "$st " . substr(wp_json_encode($d), 0, 300));
    }
    $N = count($modes);
    check("$N đơn gốc WP ghi được, $N dòng hộp thư chờ", count(array_filter(array_column($orders, 'id'))) === $N
        && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $A::table('outbox') . " WHERE status = 'pending'") === $N);
    foreach ($orders as $m => $o) $ctl['orders'][$o['id']] = $m;
    $ctl['slow'] = 3;
    $put();
    $tmo = static function () { return 1; };
    add_filter('tgs_acc_pos_local_send_timeout', $tmo);
    $T = $A::table('outbox');
    $row = static function ($m) use ($wpdb, $T, &$orders) { return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$T} WHERE ref_id = %s", $orders[$m]['id']), ARRAY_A); };
    $due = static function () use ($wpdb, $T) { $wpdb->query($wpdb->prepare("UPDATE {$T} SET next_at = %s WHERE status = 'pending'", gmdate('Y-m-d H:i:s', time() - 1))); };
    $flush();
    $n0 = count($ssos());
    $due();
    $r = $O::run();
    // [2026-12-30] tgs_pos (chốt 24/12): chưa tới được kế toán (5xx / 401 / quá giờ / trả HTML) và kỳ khoá → CHỜ (waiting), không tính lần thử;
    // chỉ lỗi nghiệp vụ tạm (POS_CODE_TAKEN, POSTING_FAILED) mới tính lần thử (retry).
    // [2026-12-31 Võ Hoàng] tgs_pos (chốt Hoàng 31/12): kế toán trả 403 (thiếu quyền) → hỏng NGAY, lý do đầu "FORBIDDEN: … thiếu quyền" (đóng góp)
    check('một lượt: 3 gửi được (mới / trùng / chờ duyệt), 4 lỗi hẳn + 1 thiếu quyền (403) hỏng ngay, 2 lỗi tạm tính lần thử, 4 chờ kế toán (không tính lần thử)',
        $r['sent'] === 3 && $r['dead'] === 5 && $r['retry'] === 2 && $r['waiting'] === 4, wp_json_encode($r));
    // [2026-12-30] phiên thu ngân gửi đơn mang thêm catalog:read (kế toán đọc core.policy.list khi nhận đơn) — vé thu ngân vốn có
    check('cả lượt dùng MỘT phiên pos:sell + catalog:read của thu ngân ghi đơn (đệm), không khoá API', count($ssos()) === $n0 + 1 && $ssos()[$n0]['sso']['perms'] === ['catalog:read', 'pos:sell']
        && $ssos()[$n0]['sso']['wp_user_id'] === $staff);
    $rc = json_decode((string) $row('ok')['receipt'], true);
    check('biên nhận: orderCode = số WP (kế toán nhận nguyên số), outcome posted, không tiền / khách', $row('ok')['status'] === 'sent' && $rc['orderCode'] === $orders['ok']['code']
        && $rc['codeMatch'] === true && $rc['outcome'] === 'posted' && !isset($rc['total']) && strpos(wp_json_encode($rc), '238') === false, wp_json_encode($rc));
    check('đơn cũ khi gửi lại (200) → sent', $row('dup')['status'] === 'sent');
    check('đơn chờ duyệt ở kế toán → sent, outcome pending_approval', $row('pending')['status'] === 'sent' && json_decode((string) $row('pending')['receipt'], true)['outcome'] === 'pending_approval');
    foreach (['conflict' => 'CONFLICT HTTP 409 POS_ORDER_ID_REUSED', 'validation' => 'VALIDATION_ERROR HTTP 422', 'bad400' => 'VALIDATION_ERROR HTTP 400',
        'taken_wp' => 'CONFLICT HTTP 409 POS_CODE_TAKEN codeSource=wp', 'auth' => null] as $m => $needle) {
        if ($needle === null) continue;
        $x = $row($m);
        check("$m → dead, ghi $needle", $x['status'] === 'dead' && strpos((string) $x['last_error'], $needle) === 0 && strpos((string) $x['last_error'], 'Nguyễn') === false, (string) $x['last_error']);
    }
    foreach (['taken' => 'POS_CODE_TAKEN', 'posting' => 'POSTING_FAILED'] as $m => $needle) {
        $x = $row($m);
        check("$m → lỗi tạm (pending, lần thử 1, ghi $needle)", $x['status'] === 'pending' && (int) $x['attempts'] === 1 && strpos((string) $x['last_error'], $needle) !== false, (string) $x['last_error']);
    }
    $x = $row('auth');
    check('auth (kế toán 403) → dead ngay, 1 lần thử, không chờ, lỗi đầu FORBIDDEN: … thiếu quyền, giữ mã gốc HTTP 403', $x['status'] === 'dead' && (int) $x['attempts'] === 1
        && (int) $x['waits'] === 0 && strpos((string) $x['last_error'], 'FORBIDDEN: ') === 0 && strpos((string) $x['last_error'], 'thiếu quyền') !== false
        && strpos((string) $x['last_error'], 'HTTP 403') !== false, (string) $x['last_error']);
    foreach (['period' => 'PERIOD_LOCKED', 'e503' => 'HTTP 503', 'html' => 'ketoan_bad_response', 'slow' => 'không tới được'] as $m => $needle) {
        $x = $row($m);
        check("$m → chờ kế toán (pending, lần thử 0, lần chờ 1, ghi $needle)", $x['status'] === 'pending' && (int) $x['attempts'] === 0 && (int) $x['waits'] === 1
            && strpos((string) $x['last_error'], $needle) !== false, (string) $x['last_error'] . ' attempts=' . $x['attempts'] . ' waits=' . $x['waits']);
    }
    $posts = array_values(array_filter($calls(), static function ($c) { return $c['m'] === 'POST' && $c['path'] === '/api/v1/m/pos/orders'; }));
    $p1 = current(array_filter($posts, static function ($c) use ($orders) { return $c['id'] === $orders['ok']['id']; }));
    $draft1 = json_decode((string) $row('ok')['payload'], true)['draft'];
    check('thân gửi = payload.draft nguyên vẹn + codeSource "wp"; Idempotency-Key pos-order:<id>, X-Branch; xác thực bằng phiên (Bearer)', $p1
        && $p1['codeSource'] === 'wp' && $p1['reservedCode'] === $orders['ok']['code'] && $p1['offlineCreatedAt'] === $orders['ok']['createdAt']
        && $p1['keys'] === array_values(array_unique(array_merge(array_keys($draft1), ['codeSource']))) // nháp hộp thư đã mang codeSource 'wp' (tgs_pos f7191815) && $p1['idem'] === 'pos-order:' . $orders['ok']['id']
        && strtoupper($p1['branch']) === strtoupper((string) $p1['branchCode']) && $p1['auth'] === 'bearer', wp_json_encode($p1));
    check("mỗi đơn gửi đúng một lần trong lượt", count($posts) === $N && count(array_unique(array_column($posts, 'idem'))) === $N);

    // Phiên bị thu giữa chừng (401) → đổi phiên mới, gửi lại một lần trong cùng lượt.
    sleep((int) $ctl['slow']); // máy giả một luồng: chờ nó xong lượt chậm
    foreach (['taken', 'period', 'posting', 'e503', 'html', 'auth', 'slow'] as $m) $ctl['orders'][$orders[$m]['id']] = 'ok';
    $ctl['codes'][$orders['e503']['id']] = 'BH2612000099';
    $ctl['revoke'] = array_values(array_unique(array_filter(array_column($calls(), 'session'))));
    $put();
    $n1 = count($ssos());
    $due();
    $r = $O::run();
    check('phiên cũ bị thu (401) → đổi phiên mới một lần, 6 dòng lỗi tạm gửi được (dòng 403 đã hỏng, không tự gửi)', $r['sent'] === 6 && $row('auth')['status'] === 'dead' && count($ssos()) === $n1 + 1 && $row('slow')['status'] === 'sent', wp_json_encode($r) . ' sso+' . (count($ssos()) - $n1));
    $rc = json_decode((string) $row('e503')['receipt'], true);
    check('kế toán ghi số khác số WP → codeMatch = false, giữ cả hai số', $rc['codeMatch'] === false && $rc['orderCode'] === 'BH2612000099' && $rc['reservedCode'] === $orders['e503']['code'], wp_json_encode($rc));
    check('gửi lại tay dòng dead sau khi kế toán sửa → sent', $O::replay((int) $row('conflict')['outbox_id']) && ($ctl['orders'][$orders['conflict']['id']] = 'dup') && $put() && $O::run()['sent'] === 1);
    check('dòng 403: cấp lại quyền rồi bấm Gửi lại → sent', $O::replay((int) $row('auth')['outbox_id']) && $O::run()['sent'] === 1 && $row('auth')['status'] === 'sent');
    remove_filter('tgs_acc_pos_local_send_timeout', $tmo);
    $x = $L::send('pos.return', [], ['outbox_id' => 1]);
    check('loại dòng cầu nối chưa gửi → lỗi hẳn', $x['ok'] === false && !empty($x['permanent']));
    $x = $L::send('pos.order', ['draft' => []], ['outbox_id' => 1]);
    check('thân thiếu id đơn → lỗi hẳn', $x['ok'] === false && !empty($x['permanent']));
    $sso(false);
    $x = $L::send('pos.order', json_decode((string) $row('ok')['payload'], true), $row('ok'));
    check('mất khoá SSO giữa chừng → lỗi tạm KETOAN_NOT_CONFIGURED', $x['ok'] === false && empty($x['permanent']) && strpos($x['error'], 'KETOAN_NOT_CONFIGURED') === 0, wp_json_encode($x));
    $sso(true);
    // Thu ngân của đơn mất quyền POS ở shop (SEC-07) → không gửi, dòng chờ (lỗi tạm), cảnh báo quản trị mạng.
    $ok_row = $row('ok');
    $wpdb->update($A::table('local_orders'), ['user_id' => $outsider], ['order_id' => $orders['ok']['id']]);
    $n2 = count($ssos());
    $x = $L::send('pos.order', json_decode((string) $ok_row['payload'], true), $ok_row);
    check('thu ngân của đơn = người ghi đơn (tgs_pos_local_orders); mất quyền POS → lỗi tạm KETOAN_SESSION_NO_TICKET, không đổi vé',
        $L::cashier_of($SITE, $orders['ok']['id']) === $outsider && $x['ok'] === false && empty($x['permanent']) && strpos($x['error'], 'KETOAN_SESSION_NO_TICKET') === 0 && count($ssos()) === $n2, wp_json_encode($x));
    $wpdb->update($A::table('local_orders'), ['user_id' => $staff], ['order_id' => $orders['ok']['id']]);
    $pl = json_decode((string) $ok_row['payload'], true);
    check('không có dòng đơn → thu ngân theo order.cashierId user:<id>', $L::cashier_of($SITE, 'khong-co-don-nay', $pl) === $staff);
    $ctl['revoke'] = [];
    $put();

    /* ---------------- 2. quét BH10 / BH11 ---------------- */
    $today = current_time('Y-m-d');
    $ago = static function ($n) use ($today) { return gmdate('Y-m-d', strtotime($today . " -{$n} days")); };
    $bid = static function ($n) { return sprintf('a5eb1000-0000-4000-8000-%012d', $n); };
    $bdoc = static function ($n, $date, $total, $status = 'approved', $branch = null, $type = 'sale', array $extra = []) use ($bid, $BR) {
        return $extra + ['id' => $bid($n), 'docType' => $type, 'status' => $status, 'docNo' => ($type === 'sale' ? 'G5TB' : 'G5TR') . $n, 'docDate' => $date, 'branchCode' => $branch ?? $BR,
            'lines' => [['lineKey' => 'l1', 'sku' => 'G5T-SP1', 'qty' => 1, 'unit' => 'Hộp', 'unitRatio' => 1, 'unitPrice' => $total, 'amountBeforeTax' => $total, 'discount' => 0, 'taxCode' => 'R08', 'taxAmount' => 0]],
            'totals' => ['total' => $total], 'partner' => ['code' => '', 'name' => 'Khách lẻ'], 'payments' => [['methodCode' => 'TM', 'amount' => $total]], 'saleType' => 'retail'];
    };
    $ctl['docs'] = [
        $bdoc(1, $today, 108000), $bdoc(2, $ago(2), 108000, 'approved', null, 'sale', ['ledgerVersion' => 3]), $bdoc(3, $today, 60000000), $bdoc(4, $today, 108000, 'cancelled'),
        $bdoc(5, $today, 108000, 'draft'), $bdoc(6, $today, 108000, 'approved', 'KHAC99'), $bdoc(7, $ago(10), 108000),
        // "phiếu BH10" mang id của một đơn POS gốc WP → không đè (chống chéo nguồn)
        ['id' => $orders['ok']['id']] + $bdoc(8, $today, 1000),
        // phiếu trả BH11 của G5TB2 (gắn theo số phiếu gốc; kế toán chưa trả originalDocId)
        $bdoc(9, $today, 108000, 'approved', null, 'sale_return', ['originalDocNo' => 'G5TB2']),
    ];
    $put();
    TGS_Acc_Site::del($SITE, $L::SWEEP_OPTION);
    TGS_POS_Sweep_Ticket::disable($SITE, $super);
    $c0 = count($calls());
    $s = $L::bh10_sweep($SITE, $today);
    check('shop chưa bật tài khoản quét → bỏ qua (no_sweep_account) + lời nhắc, KHÔNG gọi kế toán (không lùi về khoá website), con trỏ không tiến',
        ($s['skipped_reason'] ?? '') === 'no_sweep_account' && strpos((string) ($s['hint'] ?? ''), 'sweep-account enable') !== false && count($calls()) === $c0
        && !isset($L::sweep_state($SITE)['cursor']), wp_json_encode($s, JSON_UNESCAPED_UNICODE));
    check('quản trị mạng bật tài khoản quét BH10 cho shop (tgs_pos)', is_array(TGS_POS_Sweep_Ticket::enable($SITE, $super)));
    $n_sso = count($ssos());
    $snap_ok = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}local_ledger WHERE local_ledger_source_id = %s ORDER BY local_ledger_id", 'pg:' . $orders['ok']['id']), ARRAY_A);
    $c0 = count($calls());
    $s = $L::bh10_sweep($SITE, $today);
    $sw = array_slice($calls(), $c0);
    $lists = array_values(array_filter($sw, static function ($c) { return $c['path'] === '/api/v1/m/phieu-ban/docs'; }));
    $details = array_values(array_filter($sw, static function ($c) { return strpos($c['path'], '/api/v1/m/phieu-ban/docs/') === 0; }));
    $sw_sso = array_slice($ssos(), $n_sso);
    check('quét đổi MỘT vé quét: quyền đúng [phieu-ban:read], sub tài khoản kỹ thuật biz:tgs-pos-sweep-b<shop>, gắn chi nhánh, không khoá API, không refreshTransport',
        count($sw_sso) === 1 && $sw_sso[0]['sso']['perms'] === ['phieu-ban:read'] && $sw_sso[0]['sso']['sub'] === 'biz:tgs-pos-sweep-b' . $SITE
        && strtoupper((string) $sw_sso[0]['sso']['branch_code']) === $BR && $sw_sso[0]['sso']['key'] === false && $sw_sso[0]['sso']['refreshTransport'] === false
        && $sw_sso[0]['sso']['wp_user_id'] === null, wp_json_encode($sw_sso));
    check('quét: 4 danh sách (bán / trả × đã ghi sổ / đã huỷ), pageSize 500, đúng chi nhánh, phiên quét (Bearer)', count($lists) === 4
        && count(array_filter($lists, static function ($c) use ($BR) { return $c['q']['pageSize'] === '500' && $c['q']['branchCodes'] === $BR && $c['auth'] === 'bearer'; })) === 4
        && array_column(array_column($lists, 'q'), 'status') === ['approved', 'cancelled', 'approved', 'cancelled'] && array_column(array_column($lists, 'q'), 'docType') === ['sale', 'sale', 'sale_return', 'sale_return'], wp_json_encode(array_column($lists, 'q')));
    check('chi tiết chỉ đọc cho phiếu chưa có bản sao (/docs/:id)', count($details) === 4, wp_json_encode(array_column($details, 'path')));
    check('quét lần 1: ghi 2 phiếu bán + 1 phiếu trả, chờ xem 1 (quá tiền), nháp / ngoài khoảng / chi nhánh khác không về', $s['ok'] === true && $s['applied'] === 2 && $s['returns'] === 1
        && $s['held'] === 1 && $s['from'] === $ago(3) && $s['to'] === $today, wp_json_encode($s));
    $sale1 = TGS_Acc_Ledger_Mirror::ledger_id_of($SITE, $bid(1), 'sale');
    check('phiếu BH10 về sổ shop qua đường bản sao, có dòng hàng từ chi tiết', $sale1 > 0 && TGS_Acc_Ledger_Mirror::ledger_id_of($SITE, $bid(2), 'sale') > 0
        && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}local_ledger_item i JOIN {$wpdb->prefix}local_ledger l ON l.local_ledger_id = i.local_ledger_id WHERE l.local_ledger_source_id = %s", 'pg:' . $bid(1))) > 0);
    check('bản số = ledgerVersion của kế toán (G5TB2 = 3)', (int) $wpdb->get_var($wpdb->prepare("SELECT MAX(version) FROM {$wpdb->prefix}tgs_pos_mirror WHERE pg_id = %s", $bid(2))) === 3);
    check('phiếu trả BH11 gắn phiếu gốc theo số phiếu → bản sao phiếu hoàn', TGS_Acc_Ledger_Mirror::ledger_id_of($SITE, $bid(9), 'return') > 0);
    check('phiếu quá ngưỡng tiền G2 → chờ xem, không ghi', !TGS_Acc_Ledger_Mirror::has_mirror($SITE, $bid(3)) && in_array('held', TGS_Acc_Ketoan_Events::subject_statuses('phieu-ban.doc:' . $bid(3)), true));
    check('đơn POS gốc WP không bị phiếu kế toán cùng id đè', $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}local_ledger WHERE local_ledger_source_id = %s ORDER BY local_ledger_id", 'pg:' . $orders['ok']['id']), ARRAY_A) === $snap_ok);
    check('con trỏ tiến tới ngày quét', ($L::sweep_state($SITE)['cursor'] ?? '') === $today);
    $n_ledger = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}local_ledger WHERE local_ledger_source_id LIKE 'pg:a5eb1%'");
    $c0 = count($calls());
    $s = $L::bh10_sweep($SITE, $today);
    $det2 = count(array_filter(array_slice($calls(), $c0), static function ($c) { return strpos($c['path'], '/api/v1/m/phieu-ban/docs/') === 0; }));
    check('quét lại dùng phiên quét đệm (không đổi vé mới)', count($ssos()) === $n_sso + 1);
    check('quét lại: không ghi trùng, không đọc lại chi tiết phiếu đã có (khử trùng pg:<id>), chờ xem giữ nguyên', $s['ok'] && $s['applied'] + $s['returns'] === 0 && $s['held'] === 1 && $det2 === 0
        && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}local_ledger WHERE local_ledger_source_id LIKE 'pg:a5eb1%'") === $n_ledger, wp_json_encode($s) . " chi tiết=$det2");
    // Phiên quét bị thu (401) → đổi vé quét mới một lần, quét vẫn xong.
    $ctl['revoke'] = array_values(array_unique(array_filter(array_column($calls(), 'session'))));
    $ctl['docs'][0]['status'] = 'cancelled';
    $put();
    $n_sso = count($ssos());
    $s = $L::bh10_sweep($SITE, $today);
    check('phiên quét bị thu (401) → đổi vé quét mới một lần, quét xong', $s['ok'] === true && count($ssos()) === $n_sso + 1, wp_json_encode($s));
    $ctl['revoke'] = [];
    $put();
    check('kế toán huỷ phiếu đã về → quét huỷ bản sao (xoá mềm)', $s['cancelled'] === 1 && TGS_Acc_Ledger_Mirror::ledger_id_of($SITE, $bid(1), 'sale') === 0, wp_json_encode($s));
    $ctl['docs'][] = $bdoc(10, $today, 108000);
    $ctl['detail_fail'] = [$bid(10)];
    $put();
    $s = $L::bh10_sweep($SITE, $ago(-1));
    check('đọc chi tiết lỗi → quét chưa xong, con trỏ giữ nguyên', $s['ok'] === false && $s['errors'] && ($L::sweep_state($SITE)['cursor'] ?? '') === $today, wp_json_encode($s));
    $ctl['detail_fail'] = [];
    $ctl['docs_mode'] = 'e500';
    $put();
    $s = $L::bh10_sweep($SITE, $ago(-1));
    check('danh sách lỗi → quét chưa xong, con trỏ giữ nguyên', $s['ok'] === false && $s['errors'] && ($L::sweep_state($SITE)['cursor'] ?? '') === $today, wp_json_encode($s));
    $ctl['docs_mode'] = 'ok';
    $put();
    $connect(false);
    $s = $L::bh10_sweep($SITE, $today);
    if ($can_off) check('chưa nối kế toán → bỏ qua quét (not_connected)', ($s['skipped_reason'] ?? '') === 'not_connected');
    $connect(true);
    $n = count($calls());
    TGS_POS_Local_Reconcile::run($today);
    check('đối soát hằng đêm của tgs_pos bắn móc → cầu nối quét (lưu kết quả ngày, phiếu 10 về)', ($L::sweep_state($SITE)['last']['date'] ?? '') === $today && count($calls()) > $n
        && TGS_Acc_Ledger_Mirror::ledger_id_of($SITE, $bid(10), 'sale') > 0);
    // [2026-12-31 Võ Hoàng] G6b — UAT 6.4: phiếu BH10 bán quá tồn website vẫn ghi, gắn cờ + hàng chờ xem; quét lại không thêm (đóng góp)
    if (class_exists('TGS_Acc_Bh10_Oversold')) {
        $sp2 = (float) (TGS_POS_Doc_Lap_Rest::stock_rows(['G5T-SP2'], $SITE, 'sale')[0]['available'] ?? 0);
        $over = $bdoc(11, $today, 22000);
        $over['lines'][0] = ['sku' => 'G5T-SP2', 'qty' => $sp2 + 7] + $over['lines'][0];
        $ctl['docs'][] = $over;
        $put();
        $s = $L::bh10_sweep($SITE, $today);
        $rq = $wpdb->get_results($wpdb->prepare("SELECT sku, qty_sold + 0 AS sold, qty_available + 0 AS avail, status FROM {$wpdb->prefix}tgs_pos_stock_review WHERE pg_id = %s", $bid(11)), ARRAY_A);
        $sp2b = (float) (TGS_POS_Doc_Lap_Rest::stock_rows(['G5T-SP2'], $SITE, 'sale')[0]['available'] ?? 0);
        check('quét BH10 bán quá tồn (còn N, bán N+7) → vẫn ghi, tồn −7, tóm tắt quét đếm quá tồn 1, một dòng chờ xem', ($s['applied'] ?? 0) === 1 && ($s['oversold'] ?? 0) === 1
            && abs($sp2b + 7) < 1e-6 && count($rq) === 1 && (float) $rq[0]['avail'] === $sp2 && $rq[0]['status'] === 'pending', wp_json_encode([$s, $rq, $sp2, $sp2b]));
        $s = $L::bh10_sweep($SITE, $today);
        check('quét lại: không ghi lại, không thêm dòng chờ xem, tồn giữ nguyên', ($s['applied'] ?? 0) === 0 && ($s['oversold'] ?? 0) === 0
            && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}tgs_pos_stock_review WHERE pg_id = %s", $bid(11))) === 1
            && abs((float) (TGS_POS_Doc_Lap_Rest::stock_rows(['G5T-SP2'], $SITE, 'sale')[0]['available'] ?? 0) + 7) < 1e-6, wp_json_encode($s));
    }
    if (class_exists('TGS_Acc_Cli') && method_exists('TGS_Acc_Cli', 'bh10_sweep')) {
        check('lệnh tay wp tgs-acc bh10-sweep có (@subcommand bh10-sweep)', strpos((string) (new ReflectionMethod('TGS_Acc_Cli', 'bh10_sweep'))->getDocComment(), '@subcommand bh10-sweep') !== false);
    }
    // Kế toán khoá phiên quét theo chi nhánh của vé; phiên không có phieu-ban:read (phiên thu ngân) bị 403.
    $sw = TGS_Acc_Ketoan_Session::sweep_token($SITE);
    $r1 = is_array($sw) ? TGS_Acc_Api_Client::session($STUB, $sw['token'])->get('/api/v1/m/phieu-ban/docs', ['docType' => 'sale', 'branchCodes' => 'KHAC99', 'pageSize' => 10]) : null;
    $d1 = is_wp_error($r1) ? $r1->get_error_data() : [];
    check('phiên quét đọc chi nhánh khác → 403 BRANCH_OUT_OF_SCOPE', is_wp_error($r1) && (int) ($d1['status'] ?? 0) === 403 && $r1->get_error_code() === 'BRANCH_OUT_OF_SCOPE', is_wp_error($r1) ? $r1->get_error_code() : wp_json_encode($r1));
    $ct = TGS_Acc_Ketoan_Session::token($SITE, $staff, ['pos:sell']);
    $r2 = is_array($ct) ? TGS_Acc_Api_Client::session($STUB, $ct['token'])->get('/api/v1/m/phieu-ban/docs', ['docType' => 'sale', 'branchCodes' => $BR, 'pageSize' => 10]) : null;
    check('phiên thu ngân (không phieu-ban:read) đọc BH10 → 403', is_wp_error($r2) && (int) (($r2->get_error_data() ?: [])['status'] ?? 0) === 403);
    $r3 = TGS_Acc_Api_Client::raw($STUB, 'kt_g6b_stub_khong_that')->get('/api/v1/m/phieu-ban/docs', ['docType' => 'sale', 'branchCodes' => $BR, 'pageSize' => 10]);
    check('khoá website đọc BH10 → 403 (cầu nối không dùng đường này)', is_wp_error($r3) && (int) (($r3->get_error_data() ?: [])['status'] ?? 0) === 403);
    check('cả bài: không lệnh module nào đi bằng khoá website từ cầu nối', !array_filter($calls(), static function ($c) {
        return strpos($c['path'], '/api/v1/m/') === 0 && $c['auth'] === 'key' && ($c['q']['pageSize'] ?? '') !== '10'; // pageSize 10 = lượt thử khoá ở trên
    }));
    TGS_POS_Sweep_Ticket::disable($SITE, $super);
    $c0 = count($calls());
    $s = $L::bh10_sweep($SITE, $today);
    check('quản trị mạng tắt tài khoản quét → bỏ luôn phiên quét đệm, lượt sau bỏ qua, không gọi kế toán', ($s['skipped_reason'] ?? '') === 'no_sweep_account' && count($calls()) === $c0, wp_json_encode($s));
    TGS_POS_Sweep_Ticket::enable($SITE, $super);

    /* ---------------- 3. ca kế toán khi đổi nguồn ---------------- */
    $shift_calls = static function () use ($calls) { return array_values(array_filter($calls(), static function ($c) { return $c['path'] === '/api/v1/m/pos/shifts/current'; })); };
    $ctl['shift'] = 'none'; $put();
    check('kế toán không có ca mở → false', $L::shift_open(false, $SITE, 'local', 'ketoan') === false);
    $last = $shift_calls();
    check('hỏi đúng chi nhánh của shop (chi nhánh trên vé), bằng phiên pos:sell của người đang đổi nguồn', ($last[count($last) - 1]['q']['branch'] ?? '') === $BR
        && $last[count($last) - 1]['auth'] === 'bearer' && strtoupper((string) $last[count($last) - 1]['branch']) === $BR);
    // Thu ngân thử mở rồi chốt một ca WP (ca gần nhất của shop; chốt rồi để đổi nguồn không vướng ca WP).
    wp_set_current_user($staff);
    [, $d] = g5_rest('POST', '/pos/shifts/open', ['openingCash' => 0]);
    $sh = (string) ($d['data']['id'] ?? '');
    [$st_close] = g5_rest('POST', '/pos/shifts/close', ['shiftId' => $sh, 'countedCash' => (int) $wpdb->get_var($wpdb->prepare('SELECT COALESCE(SUM(cash_in), 0) FROM ' . $A::table('local_orders') . ' WHERE shift_id = %s', $sh))]);
    check('ca WP thử mở + chốt được', $sh !== '' && $st_close === 200, "$sh $st_close");
    $lastc = $L::last_shift_cashier($SITE);
    check('thu ngân ca gần nhất ở shop = thu ngân thử', $lastc === $staff, "last=$lastc");
    $warn0 = $SS::warnings();
    wp_set_current_user($outsider);
    $flush();
    $n_sso = count($ssos());
    $r = $L::shift_open(false, $SITE, 'local', 'ketoan');
    $ls = array_slice($ssos(), $n_sso);
    check('người đổi nguồn không lấy được vé ở shop → hỏi bằng thu ngân ca gần nhất (kế toán không có ca → false)', $r === false && $ls && end($ls)['sso']['wp_user_id'] === $staff
        && end($ls)['sso']['perms'] === ['catalog:read', 'pos:sell'], wp_json_encode($ls));
    check('hỏi ca không thêm cảnh báo "đơn chưa gửi" cho người đổi nguồn', !isset($SS::warnings()[$SITE . ':' . $outsider]) || isset($warn0[$SITE . ':' . $outsider]));
    wp_set_current_user(0);
    check('không có người dùng hiện tại (cron / CLI) → cũng hỏi bằng thu ngân ca gần nhất', $L::shift_open(false, $SITE, 'local', 'ketoan') === false);
    $ST = $A::table('shifts');
    $keep_sh = $wpdb->get_results("SELECT shift_id, user_id FROM {$ST}", ARRAY_A);
    $wpdb->query("UPDATE {$ST} SET user_id = 0");
    $k0 = count($shift_calls());
    wp_set_current_user($outsider);
    check('không có ca nào có thu ngân → chưa biết → chặn, không hỏi', $L::shift_open(false, $SITE, 'local', 'ketoan') === true && count($shift_calls()) === $k0);
    foreach ($keep_sh as $x) $wpdb->update($ST, ['user_id' => (int) $x['user_id']], ['shift_id' => $x['shift_id']]);
    wp_set_current_user($staff);
    $ctl['shift'] = 'open'; $put();
    check('kế toán có ca mở → true', $L::shift_open(false, $SITE, 'local', 'ketoan') === true);
    $k = count($shift_calls());
    check('ca WP đã mở → true, không hỏi kế toán', $L::shift_open(true, $SITE, 'local', 'ketoan') === true && count($shift_calls()) === $k);
    $ctl['shift'] = 'e500'; $put();
    check('kế toán lỗi = chưa biết → chặn đổi (true)', $L::shift_open(false, $SITE, 'local', 'ketoan') === true);
    $allow = static function () { return false; };
    add_filter('tgs_acc_shift_open_unknown', $allow);
    check('bộ lọc tgs_acc_shift_open_unknown cho đổi khi chưa biết', $L::shift_open(false, $SITE, 'local', 'ketoan') === false);
    remove_filter('tgs_acc_shift_open_unknown', $allow);
    $sso(false);
    check('nối kế toán mà không đổi được phiên (thiếu khoá SSO) = chưa biết → chặn', $L::shift_open(false, $SITE, 'local', 'ketoan') === true);
    $sso(true);
    $connect(false);
    if ($can_off) check('chưa nối kế toán → giữ kết quả ca WP (false), không hỏi', $L::shift_open(false, $SITE, 'local', 'ketoan') === false);
    $connect(true);
    $ctl['shift'] = 'open'; $put();
    $r = TGS_POS_Source_Mode::set($SITE, 'ketoan', $super);
    check('đổi nguồn local → ketoan khi kế toán còn ca mở → tgs_pos từ chối 409', is_wp_error($r) && $r->get_error_code() === 'tgs_pos_source_mode_shift_open' && TGS_POS_Source_Mode::get($SITE) === 'local', is_wp_error($r) ? $r->get_error_code() : wp_json_encode($r));
    $ctl['shift'] = 'none'; $put();
    $r = TGS_POS_Source_Mode::set($SITE, 'ketoan', $super);
    check('kế toán không còn ca → đổi được', !is_wp_error($r) && TGS_POS_Source_Mode::get($SITE) === 'ketoan', is_wp_error($r) ? $r->get_error_code() : '');

    /* ---------------- không lộ khoá / phiên ---------------- */
    $log = (string) @file_get_contents(WP_CONTENT_DIR . '/debug.log');
    $mine = implode("\n", array_filter(explode("\n", $log), static function ($l) { return strpos($l, '[tgs_acc_session]') !== false || strpos($l, '[tgs_acc_pos_local]') !== false; }));
    check('nhật ký cầu nối không chứa vé / phiên / khoá chung', strpos($mine, $SECRET) === false && ($tok === '' || strpos($mine, (string) $tok) === false) && strpos($mine, 'Bearer') === false);
} finally {
    /* ---------------- dọn ---------------- */
    $flush();
    wp_clear_scheduled_hook($O::HOOK);
    wp_clear_scheduled_hook('tgs_pos_local_reconcile_nightly');
    g5_cleanup_shop();
    $wpdb->query("DELETE FROM {$wpdb->base_prefix}tgs_acc_ketoan_inbox WHERE event_id LIKE 'bh10-sweep:a5e%'");
    if ($wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}tgs_pos_stock_review'")) $wpdb->query("DELETE FROM {$wpdb->prefix}tgs_pos_stock_review WHERE pg_id LIKE 'a5e%'"); // [2026-12-31 Võ Hoàng] G6b quá tồn
    $orig_branch === null ? TGS_Acc_Site::del($SITE, 'tgs_acc_branch_code') : TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', $orig_branch);
    $orig_cfg === null ? TGS_Acc_Site::del($SITE, $CFG) : TGS_Acc_Site::set($SITE, $CFG, $orig_cfg);
    $orig_net === null ? delete_site_option($CFG) : update_site_option($CFG, $orig_net);
    $orig_sweep === null ? TGS_Acc_Site::del($SITE, $L::SWEEP_OPTION) : TGS_Acc_Site::set($SITE, $L::SWEEP_OPTION, $orig_sweep);
    if ($orig_pause === null && TGS_Acc_Events::paused($SITE)) TGS_Acc_Events::resume($SITE);
    $orig_guard === null ? delete_site_option(TGS_Acc_Ledger_Guard::LOG) : update_site_option(TGS_Acc_Ledger_Guard::LOG, $orig_guard);
    if ($orig_rec === null) delete_option('tgs_pos_local_reconcile'); else update_option('tgs_pos_local_reconcile', $orig_rec, false);
    if ($orig_bt === null) $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", 'tgs_pos_sale_seq_bt'));
    else { $wpdb->update($wpdb->options, ['option_value' => $orig_bt], ['option_name' => 'tgs_pos_sale_seq_bt']); wp_cache_delete('tgs_pos_sale_seq_bt', 'options'); }
    g5_mode($SITE, $orig_mode);
    $orig_warn === null ? delete_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION) : update_site_option(TGS_Acc_Ketoan_Session::WARN_OPTION, $orig_warn);
    $orig_sweep_acc === null ? delete_site_option(TGS_POS_Sweep_Ticket::OPTION) : update_site_option(TGS_POS_Sweep_Ticket::OPTION, $orig_sweep_acc);
    $orig_sweep_log === null ? delete_site_option(TGS_POS_Sweep_Ticket::LOG) : update_site_option(TGS_POS_Sweep_Ticket::LOG, $orig_sweep_log);
    $left = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}local_ledger WHERE local_ledger_code LIKE 'G5T%' OR local_ledger_source_id LIKE 'pg:a5e%'");
    restore_current_blog();
    require_once ABSPATH . 'wp-admin/includes/ms.php';
    wpmu_delete_user($staff);
    wpmu_delete_user($outsider);
}
check('dọn: không còn phiếu thử, trả lại cấu hình kết nối + khoá SSO + nguồn của site', $left === 0 && TGS_Acc_Site::opt($SITE, $CFG, null) === $orig_cfg && get_site_option($CFG, null) === $orig_net, "left=$left");
g5_done();
