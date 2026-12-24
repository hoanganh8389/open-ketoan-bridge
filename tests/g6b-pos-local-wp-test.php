<?php
/**
 * G6b — cầu nối gắn ba móc của shop nguồn `local` (tgs_pos): đường gửi hộp thư đi, quét BH10 hằng đêm, ca kế toán khi đổi nguồn.
 * Chạy trên WordPress multisite TẠM có tgs_pos (bản có G5/G6) + tsm + cầu nối bật, site 2 = shop thử, và MÁY KẾ TOÁN GIẢ:
 *
 *   G6B_STUB_DIR=<tmp> php -S 127.0.0.1:<cổng> wp-content/plugins/open-ketoan-bridge/tests/g6b-stub-ke-toan.php &
 *   POS_SECURITY_DISPOSABLE=1 G6B_STUB_DIR=<tmp> G6B_STUB_URL=http://localhost:<cổng> \   (localhost: WP_HTTP_BLOCK_EXTERNAL vẫn cho)
 *     php wp-content/plugins/open-ketoan-bridge/tests/g6b-pos-local-wp-test.php
 *
 * Dùng bộ dựng dữ liệu của tgs_pos (tests/g5-test-lib.php: mặt hàng G5T-*, đơn a5e…); dọn sạch ở cuối, trả lại cấu hình kết nối của site.
 */
// [2026-12-24 Nguyễn Văn Thủy] G6b — kiểm cầu nối shop nguồn local (đóng góp)
if (PHP_SAPI !== 'cli') exit;
$lib = dirname(__DIR__, 2) . '/tgs_pos/tests/g5-test-lib.php';
if (!is_file($lib)) { fwrite(STDERR, "Cần tgs_pos có tests/g5-test-lib.php (bản G5/G6).\n"); exit(2); }
require $lib; // nạp WP, chặn máy thật (POS_SECURITY_DISPOSABLE=1), check(), g5_*
$STUB = rtrim((string) getenv('G6B_STUB_URL'), '/');
$DIR = (string) getenv('G6B_STUB_DIR');
if ($STUB === '' || $DIR === '' || !is_dir($DIR)) { fwrite(STDERR, "Đặt G6B_STUB_URL + G6B_STUB_DIR (máy kế toán giả tests/g6b-stub-ke-toan.php).\n"); exit(2); }
$SITE = (int) (getenv('POS_SITE') ?: 2);
if (!class_exists('TGS_Acc_Pos_Local') || !class_exists('TGS_POS_Local_Outbox') || !get_site($SITE)) { fwrite(STDERR, "Cần cầu nối bật + tgs_pos G6 + site $SITE.\n"); exit(2); }
$L = 'TGS_Acc_Pos_Local';
$O = 'TGS_POS_Local_Outbox';
$A = 'TGS_POS_Local_Api';
global $wpdb;

$ctl = [];
$put = static function () use (&$ctl, $DIR) { file_put_contents($DIR . '/control.json', json_encode($ctl, JSON_UNESCAPED_UNICODE)); };
$calls = static function () use ($DIR) {
    return array_values(array_filter(array_map(static function ($l) { return json_decode($l, true); }, file($DIR . '/calls.jsonl', FILE_IGNORE_NEW_LINES) ?: [])));
};
@unlink($DIR . '/calls.jsonl');
touch($DIR . '/calls.jsonl');
$put();

/* ---------------- hàm thuần ---------------- */
$c = $L::classify(new WP_Error('http_request_failed', 'cURL error 28: timed out'));
check('mất mạng / quá giờ → lỗi tạm', empty($c['permanent']) && strpos($c['error'], 'http_request_failed') === 0, wp_json_encode($c));
foreach ([[500, ''], [503, ''], [401, ''], [403, ''], [429, ''], [409, 'POS_CODE_TAKEN'], [409, 'BLOG_NOT_LINKED']] as [$h, $r]) {
    $c = $L::classify(new WP_Error('X', 'm', ['status' => $h, 'reason' => $r]));
    check("HTTP $h $r → lỗi tạm", empty($c['permanent']), wp_json_encode($c));
}
foreach ([[409, 'CONFLICT', 'POS_ORDER_ID_REUSED'], [422, 'VALIDATION_ERROR', ''], [409, 'PERIOD_LOCKED', ''], [400, 'BAD_REQUEST', '']] as [$h, $code, $r]) {
    $c = $L::classify(new WP_Error($code, 'Khách Nguyễn Văn A — 238.000đ', ['status' => $h, 'reason' => $r]));
    check("HTTP $h $code $r → lỗi hẳn, chỉ ghi mã (không thông điệp)", !empty($c['permanent']) && strpos($c['error'], $code . ' HTTP ' . $h) === 0
        && strpos($c['error'], 'Nguyễn') === false && strpos($c['error'], '238') === false, wp_json_encode($c, JSON_UNESCAPED_UNICODE));
}
check('khoảng quét: chưa có con trỏ → lùi 3 ngày', $L::sweep_range('2026-12-24', '', 3) === ['2026-12-21', '2026-12-24']);
check('khoảng quét: con trỏ 22/12 → từ 19/12', $L::sweep_range('2026-12-24', '2026-12-22', 3) === ['2026-12-19', '2026-12-24']);
check('khoảng quét: con trỏ rất cũ → tối đa 31 ngày', $L::sweep_range('2026-12-24', '2026-01-01', 3)[0] === '2026-11-23');
check('khoảng quét: con trỏ sau ngày → theo ngày', $L::sweep_range('2026-12-24', '2026-12-30', 3) === ['2026-12-21', '2026-12-24']);

/* ---------------- dữ liệu ---------------- */
$staff = g5_user('g6b_staff2', [$SITE => 'tmd_pos_user']);
switch_to_blog($SITE);
$CFG = TGS_Acc_Config::OPTION;
$orig_cfg = TGS_Acc_Site::opt($SITE, $CFG, null);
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
$orig_branch = TGS_Acc_Site::opt($SITE, 'tgs_acc_branch_code', null);
if ((string) TGS_Acc_Source::shop_code($SITE) === '') TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', 'G6BTEST'); // site thử chưa nối chi nhánh → mã thử, dọn ở cuối
$BR = (string) TGS_Acc_Source::shop_code($SITE);
echo "site $SITE · chi nhánh " . ($BR ?: '(trống)') . " · kế toán giả $STUB\n";
check('site thử có mã chi nhánh (cần cho quét BH10 / ca)', $BR !== '');
wp_clear_scheduled_hook($O::HOOK);
g5_cleanup_shop();
check('có bảng giá mặc định', g5_seed_shop($SITE) > 0);
g5_mode($SITE, 'local');

try {
    /* ---------------- 1. đường gửi ---------------- */
    $connect(false);
    $can_off = TGS_Acc_Config::ready_for($SITE) === false;
    check('chưa nối kế toán → cầu nối KHÔNG gắn đường gửi (dòng chờ, không tính lần thử)', !$can_off || $O::transport() === null, $can_off ? '' : 'mạng có khoá chung — bỏ qua');
    $connect(true);
    check('đã nối kế toán → đường gửi = cầu nối', $O::transport() === [$L, 'send']);
    TGS_Acc_Events::pause($SITE, 'g6b test');
    check('shop tạm dừng (wp tgs-acc pause) → không gắn đường gửi', $O::transport() === null);
    TGS_Acc_Events::resume($SITE);
    check('tiếp tục → gắn lại', $O::transport() === [$L, 'send']);

    wp_set_current_user($staff);
    [, $d] = g5_rest('POST', '/pos/sequences/reserve', ['kind' => 'sale', 'deviceId' => 'MAY-1']);
    $codes = (array) ($d['data']['codes'] ?? []);
    $modes = ['ok', 'dup', 'conflict', 'validation', 'taken', 'e503', 'html', 'auth', 'slow'];
    $orders = [];
    foreach ($modes as $i => $m) {
        $n = $i + 1;
        $draft = g5_draft($n, ['reservedCode' => $codes[$i] ?? null, 'clientTotal' => 108000,
            'lines' => [['lineId' => 'l1', 'productId' => 'G5T-SP1', 'sku' => 'G5T-SP1', 'unitName' => 'Hộp', 'unitQty' => 1, 'clientUnitPrice' => 108000]]]);
        [$st, $d] = g5_rest('POST', '/pos/orders', $draft, ['X-Device-Id' => 'MAY-1']);
        $orders[$m] = $d['data']['order'] ?? [];
        if ($st !== 201) check("đơn thử $m ghi được", false, "$st " . substr(wp_json_encode($d), 0, 300));
    }
    check('9 đơn gốc WP ghi được, 9 dòng hộp thư chờ', count(array_filter(array_column($orders, 'id'))) === 9
        && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $A::table('outbox') . " WHERE status = 'pending'") === 9);
    foreach ($orders as $m => $o) $ctl['orders'][$o['id']] = $m;
    $ctl['slow'] = 4;
    $put();
    $tmo = static function () { return 2; };
    add_filter('tgs_acc_pos_local_send_timeout', $tmo);
    $T = $A::table('outbox');
    $row = static function ($m) use ($wpdb, $T, &$orders) { return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$T} WHERE ref_id = %s", $orders[$m]['id']), ARRAY_A); };
    $due = static function () use ($wpdb, $T) { $wpdb->query($wpdb->prepare("UPDATE {$T} SET next_at = %s WHERE status = 'pending'", gmdate('Y-m-d H:i:s', time() - 1))); };
    $due();
    $r = $O::run();
    check('một lượt: 2 gửi được (mới + trùng), 2 lỗi hẳn, 5 lỗi tạm', $r['sent'] === 2 && $r['dead'] === 2 && $r['retry'] === 5, wp_json_encode($r));
    $rc = json_decode((string) $row('ok')['receipt'], true);
    check('gửi được → biên nhận: id đơn, số kế toán = số WP (codeMatch), không tiền / khách', $row('ok')['status'] === 'sent' && $rc['orderId'] === $orders['ok']['id']
        && $rc['code'] === $orders['ok']['code'] && $rc['codeMatch'] === true && !isset($rc['total']) && strpos(wp_json_encode($rc), '238') === false, wp_json_encode($rc));
    check('kế toán trả "đã nhận" (gửi trùng, 200) → sent', $row('dup')['status'] === 'sent');
    check('CONFLICT POS_ORDER_ID_REUSED → dead, ghi mã', $row('conflict')['status'] === 'dead' && strpos($row('conflict')['last_error'], 'CONFLICT HTTP 409 POS_ORDER_ID_REUSED') === 0, $row('conflict')['last_error']);
    $ve = (string) $row('validation')['last_error'];
    check('VALIDATION_ERROR → dead, lỗi không mang tên khách / số tiền', $row('validation')['status'] === 'dead' && strpos($ve, 'VALIDATION_ERROR HTTP 422') === 0 && strpos($ve, 'Nguyễn') === false && strpos($ve, '238') === false, $ve);
    foreach (['taken' => 'POS_CODE_TAKEN', 'e503' => 'HTTP 503', 'html' => 'ketoan_bad_response', 'auth' => 'HTTP 403', 'slow' => 'không tới được'] as $m => $needle) {
        $x = $row($m);
        check("$m → lỗi tạm (pending, lần thử 1, ghi $needle)", $x['status'] === 'pending' && (int) $x['attempts'] === 1 && strpos((string) $x['last_error'], $needle) !== false, (string) $x['last_error']);
    }
    $posts = array_values(array_filter($calls(), static function ($c) { return $c['m'] === 'POST' && $c['path'] === '/api/v1/m/pos/orders'; }));
    $p1 = current(array_filter($posts, static function ($c) use ($orders) { return $c['id'] === $orders['ok']['id']; }));
    check('thân gửi: id đơn, số WP (reservedCode), offlineCreatedAt, chi nhánh + ca; header Idempotency-Key = pos-order:<id>, X-Branch, có khoá', $p1
        && $p1['reservedCode'] === $orders['ok']['code'] && $p1['offlineCreatedAt'] === $orders['ok']['createdAt'] && $p1['idem'] === 'pos-order:' . $orders['ok']['id']
        && $p1['branch'] === $p1['branchCode'] && $p1['branchCode'] !== '' && $p1['key'] === 'set', wp_json_encode($p1));
    check('mỗi đơn gửi đúng một lần trong lượt (khoá chống trùng khác nhau)', count($posts) === 9 && count(array_unique(array_column($posts, 'idem'))) === 9);

    sleep((int) $ctl['slow']); // máy giả một luồng: chờ nó xong lượt chậm (đơn slow) rồi mới thử lại
    // Thử lại: kế toán hết lỗi; số kế toán khác số WP → biên nhận codeMatch = false (đối soát thấy).
    foreach (['taken', 'e503', 'html', 'auth', 'slow'] as $m) $ctl['orders'][$orders[$m]['id']] = 'ok';
    $ctl['codes'][$orders['e503']['id']] = 'BH2612000099';
    $put();
    $due();
    $r = $O::run();
    check('lượt sau: 5 dòng lỗi tạm gửi được', $r['sent'] === 5 && $row('slow')['status'] === 'sent', wp_json_encode($r));
    $rc = json_decode((string) $row('e503')['receipt'], true);
    check('kế toán ghi số khác số WP → biên nhận codeMatch = false, giữ cả hai số', $rc['codeMatch'] === false && $rc['code'] === 'BH2612000099' && $rc['reservedCode'] === $orders['e503']['code'], wp_json_encode($rc));
    check('gửi lại tay dòng dead sau khi kế toán sửa → sent', $O::replay((int) $row('conflict')['outbox_id']) && ($ctl['orders'][$orders['conflict']['id']] = 'dup') && $put() !== false && $O::run()['sent'] === 1);
    remove_filter('tgs_acc_pos_local_send_timeout', $tmo);
    $x = $L::send('pos.return', [], ['outbox_id' => 1]);
    check('loại dòng cầu nối chưa gửi → lỗi hẳn', $x['ok'] === false && !empty($x['permanent']));
    $x = $L::send('pos.order', ['draft' => []], ['outbox_id' => 1]);
    check('thân thiếu id đơn → lỗi hẳn', $x['ok'] === false && !empty($x['permanent']));
    $connect(false);
    if ($can_off) {
        $x = $L::send('pos.order', json_decode((string) $row('ok')['payload'], true), $row('ok'));
        check('mất cấu hình giữa chừng → lỗi tạm KETOAN_NOT_CONFIGURED', $x['ok'] === false && empty($x['permanent']) && strpos($x['error'], 'KETOAN_NOT_CONFIGURED') === 0, wp_json_encode($x));
    }
    $connect(true);

    /* ---------------- 2. quét BH10 ---------------- */
    $today = current_time('Y-m-d');
    $ago = static function ($n) use ($today) { return gmdate('Y-m-d', strtotime($today . " -{$n} days")); };
    $bid = static function ($n) { return sprintf('a5eb1000-0000-4000-8000-%012d', $n); };
    $bdoc = static function ($n, $date, $total, $status = 'approved', $branch = null) use ($bid, $BR) {
        return ['id' => $bid($n), 'docType' => 'sale', 'status' => $status, 'docNo' => 'G5TB' . $n, 'docDate' => $date, 'branchCode' => $branch ?? $BR,
            'lines' => [['lineKey' => 'l1', 'sku' => 'G5T-SP1', 'qty' => 1, 'unit' => 'Hộp', 'unitRatio' => 1, 'unitPrice' => $total, 'amountBeforeTax' => $total, 'discount' => 0, 'taxCode' => 'R08', 'taxAmount' => 0]],
            'totals' => ['total' => $total], 'partner' => ['code' => '', 'name' => 'Khách lẻ'], 'payments' => [['methodCode' => 'TM', 'amount' => $total]], 'saleType' => 'retail'];
    };
    $ctl['docs'] = [
        $bdoc(1, $today, 108000), $bdoc(2, $ago(2), 108000), $bdoc(3, $today, 60000000), $bdoc(4, $today, 108000, 'cancelled'),
        $bdoc(5, $today, 108000, 'draft'), $bdoc(6, $today, 108000, 'approved', 'KHAC99'), $bdoc(7, $ago(10), 108000),
        // "phiếu BH10" mang id của một đơn POS gốc WP → không đè (chống chéo nguồn)
        ['id' => $orders['ok']['id']] + $bdoc(8, $today, 1000),
    ];
    $put();
    TGS_Acc_Site::del($SITE, $L::SWEEP_OPTION);
    $snap_ok = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}local_ledger WHERE local_ledger_source_id = %s ORDER BY local_ledger_id", 'pg:' . $orders['ok']['id']), ARRAY_A);
    $s = $L::bh10_sweep($SITE, $today);
    check('quét lần 1: đọc 6 phiếu trong khoảng (ngoài khoảng / chi nhánh khác không về), ghi 2, chờ xem 1 (quá tiền), bỏ nháp', $s['ok'] === true && $s['fetched'] === 6
        && $s['applied'] === 2 && $s['held'] === 1 && $s['from'] === $ago(3) && $s['to'] === $today, wp_json_encode($s));
    check('phiếu BH10 về sổ shop qua đường bản sao (phiếu bán G5TB1, G5TB2)', TGS_Acc_Ledger_Mirror::ledger_id_of($SITE, $bid(1), 'sale') > 0 && TGS_Acc_Ledger_Mirror::ledger_id_of($SITE, $bid(2), 'sale') > 0
        && $wpdb->get_var($wpdb->prepare("SELECT local_ledger_code FROM {$wpdb->prefix}local_ledger WHERE local_ledger_id = %d", TGS_Acc_Ledger_Mirror::ledger_id_of($SITE, $bid(1), 'sale'))) === 'G5TB1');
    check('phiếu quá ngưỡng tiền G2 → chờ xem, không ghi', !TGS_Acc_Ledger_Mirror::has_mirror($SITE, $bid(3)) && in_array('held', TGS_Acc_Ketoan_Events::subject_statuses('phieu-ban.doc:' . $bid(3)), true));
    check('đơn POS gốc WP không bị phiếu kế toán cùng id đè', $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}local_ledger WHERE local_ledger_source_id = %s ORDER BY local_ledger_id", 'pg:' . $orders['ok']['id']), ARRAY_A) === $snap_ok);
    check('con trỏ tiến tới ngày quét', ($L::sweep_state($SITE)['cursor'] ?? '') === $today);
    $n_ledger = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}local_ledger WHERE local_ledger_source_id LIKE 'pg:a5eb1%'");
    $s = $L::bh10_sweep($SITE, $today);
    check('quét lại: không ghi trùng (đã có 2, chờ xem 1 giữ nguyên, không dựng lại)', $s['ok'] && $s['applied'] === 0 && $s['present'] >= 2 && $s['held'] === 1
        && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}local_ledger WHERE local_ledger_source_id LIKE 'pg:a5eb1%'") === $n_ledger, wp_json_encode($s));
    $ctl['docs'][0]['status'] = 'cancelled';
    $put();
    $s = $L::bh10_sweep($SITE, $today);
    check('kế toán huỷ phiếu đã về → quét huỷ bản sao (xoá mềm)', $s['cancelled'] === 1 && TGS_Acc_Ledger_Mirror::ledger_id_of($SITE, $bid(1), 'sale') === 0, wp_json_encode($s));
    $ctl['docs_mode'] = 'e500';
    $put();
    $s = $L::bh10_sweep($SITE, $ago(-1));
    check('kế toán lỗi → quét chưa xong, con trỏ giữ nguyên', $s['ok'] === false && $s['errors'] && ($L::sweep_state($SITE)['cursor'] ?? '') === $today, wp_json_encode($s));
    $ctl['docs_mode'] = 'ok';
    $put();
    $connect(false);
    if ($can_off) {
        $s = $L::bh10_sweep($SITE, $today);
        check('chưa nối kế toán → bỏ qua quét (not_connected), không gọi', ($s['skipped_reason'] ?? '') === 'not_connected');
    }
    $connect(true);
    $n = count($calls());
    $rep = TGS_POS_Local_Reconcile::run($today);
    check('đối soát hằng đêm của tgs_pos bắn móc → cầu nối quét BH10 (lưu kết quả ngày)', ($L::sweep_state($SITE)['last']['date'] ?? '') === $today && count($calls()) > $n);

    /* ---------------- 3. ca kế toán khi đổi nguồn ---------------- */
    $shift_calls = static function () use ($calls) { return count(array_filter($calls(), static function ($c) { return $c['path'] === '/api/v1/m/pos/shifts/current'; })); };
    $ctl['shift'] = 'none'; $put();
    check('kế toán không có ca mở → false', $L::shift_open(false, $SITE, 'local', 'ketoan') === false);
    $last = array_values(array_filter($calls(), static function ($c) { return $c['path'] === '/api/v1/m/pos/shifts/current'; }));
    check('hỏi đúng chi nhánh của shop', ($last[count($last) - 1]['q']['branch'] ?? '') === $BR);
    $ctl['shift'] = 'open'; $put();
    check('kế toán có ca mở → true', $L::shift_open(false, $SITE, 'local', 'ketoan') === true);
    $k = $shift_calls();
    check('ca WP đã mở → true, không hỏi kế toán', $L::shift_open(true, $SITE, 'local', 'ketoan') === true && $shift_calls() === $k);
    $ctl['shift'] = 'e500'; $put();
    check('kế toán lỗi = chưa biết → chặn đổi (true)', $L::shift_open(false, $SITE, 'local', 'ketoan') === true);
    $allow = static function () { return false; };
    add_filter('tgs_acc_shift_open_unknown', $allow);
    check('bộ lọc tgs_acc_shift_open_unknown cho đổi khi chưa biết', $L::shift_open(false, $SITE, 'local', 'ketoan') === false);
    remove_filter('tgs_acc_shift_open_unknown', $allow);
    $connect(false);
    if ($can_off) check('chưa nối kế toán → giữ kết quả ca WP (false), không hỏi', $L::shift_open(false, $SITE, 'local', 'ketoan') === false);
    $connect(true);
    // Qua đường thật của tgs_pos (TGS_POS_Source_Mode::set, quản trị mạng).
    $super = 0;
    foreach (get_super_admins() as $login) { $u = get_user_by('login', $login); if ($u) { $super = (int) $u->ID; break; } }
    if (class_exists('TGS_POS_Local_Shift') && method_exists('TGS_POS_Local_Shift', 'has_open') && TGS_POS_Local_Shift::has_open($SITE)) {
        check('không có ca WP mở trước khi thử đổi nguồn', false);
    }
    $ctl['shift'] = 'open'; $put();
    $r = TGS_POS_Source_Mode::set($SITE, 'ketoan', $super);
    check('đổi nguồn local → ketoan khi kế toán còn ca mở → tgs_pos từ chối 409', is_wp_error($r) && $r->get_error_code() === 'tgs_pos_source_mode_shift_open' && TGS_POS_Source_Mode::get($SITE) === 'local', is_wp_error($r) ? $r->get_error_code() : wp_json_encode($r));
    $ctl['shift'] = 'none'; $put();
    $r = TGS_POS_Source_Mode::set($SITE, 'ketoan', $super);
    check('kế toán không còn ca → đổi được', !is_wp_error($r) && TGS_POS_Source_Mode::get($SITE) === 'ketoan', is_wp_error($r) ? $r->get_error_code() : '');
} finally {
    /* ---------------- dọn ---------------- */
    wp_clear_scheduled_hook($O::HOOK);
    wp_clear_scheduled_hook('tgs_pos_local_reconcile_nightly');
    g5_cleanup_shop();
    $wpdb->query("DELETE FROM {$wpdb->base_prefix}tgs_acc_ketoan_inbox WHERE event_id LIKE 'bh10-sweep:a5e%'");
    $orig_branch === null ? TGS_Acc_Site::del($SITE, 'tgs_acc_branch_code') : TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', $orig_branch);
    $orig_cfg === null ? TGS_Acc_Site::del($SITE, $CFG) : TGS_Acc_Site::set($SITE, $CFG, $orig_cfg);
    $orig_sweep === null ? TGS_Acc_Site::del($SITE, $L::SWEEP_OPTION) : TGS_Acc_Site::set($SITE, $L::SWEEP_OPTION, $orig_sweep);
    if ($orig_pause === null && TGS_Acc_Events::paused($SITE)) TGS_Acc_Events::resume($SITE);
    $orig_guard === null ? delete_site_option(TGS_Acc_Ledger_Guard::LOG) : update_site_option(TGS_Acc_Ledger_Guard::LOG, $orig_guard);
    if ($orig_rec === null) delete_option('tgs_pos_local_reconcile'); else update_option('tgs_pos_local_reconcile', $orig_rec, false);
    if ($orig_bt === null) $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", 'tgs_pos_sale_seq_bt'));
    else { $wpdb->update($wpdb->options, ['option_value' => $orig_bt], ['option_name' => 'tgs_pos_sale_seq_bt']); wp_cache_delete('tgs_pos_sale_seq_bt', 'options'); }
    g5_mode($SITE, $orig_mode);
    $left = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}local_ledger WHERE local_ledger_code LIKE 'G5T%' OR local_ledger_source_id LIKE 'pg:a5e%'");
    restore_current_blog();
    require_once ABSPATH . 'wp-admin/includes/ms.php';
    wpmu_delete_user($staff);
}
check('dọn: không còn phiếu thử, trả lại cấu hình kết nối + nguồn của site', $left === 0 && TGS_Acc_Site::opt($SITE, $CFG, null) === $orig_cfg, "left=$left");
g5_done();
