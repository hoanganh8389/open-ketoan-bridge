<?php
/**
 * NT-BH-154 — cầu nối kéo tài khoản nhận QR máy bán theo chi nhánh (TGS_Acc_Qr_Account_Sync), đường gọi kế toán thay bằng hàm giả.
 * Chạy trên WordPress multisite TẠM có tgs_pos (tests/g5-test-lib.php) + cầu nối bật, site 2 / 3 = shop thử:
 *
 *   POS_SECURITY_DISPOSABLE=1 php wp-content/plugins/open-ketoan-bridge/tests/qr-account-sync-wp-test.php
 *
 * Kiểm: ghi nhớ thu ngân từ vé, chưa có thu ngân ⇒ no_user, chưa có chi nhánh ⇒ no_branch, thêm / giống / đổi (phiên bản + lịch sử) /
 * xoá mềm / khôi phục, khuôn sai không đụng bảng, lỗi gọi giữ dòng cũ, hai shop trùng mã chi nhánh giữ dòng riêng (hai tenant — P-0),
 * for_blog, tắt khẩn. Dòng của site 2 / 3 có sẵn được cất lại và trả về ở cuối.
 */
// [2027-01-03 Võ Hoàng] NT-BH-154 — kiểm kéo tài khoản nhận QR theo chi nhánh (đóng góp)
if (PHP_SAPI !== 'cli') exit;
$lib = dirname(__DIR__, 2) . '/tgs_pos/tests/g5-test-lib.php';
if (!is_file($lib)) { fwrite(STDERR, "Cần tgs_pos có tests/g5-test-lib.php.\n"); exit(2); }
require $lib;
if (!class_exists('TGS_Acc_Qr_Account_Sync') || !get_site(2) || !get_site(3)) { fwrite(STDERR, "Cần cầu nối bản NT-BH-154 + site 2, 3.\n"); exit(2); }
$Q = 'TGS_Acc_Qr_Account_Sync';
global $wpdb;

$rowsOf = static function () use ($Q, $wpdb) { return (array) $wpdb->get_results("SELECT * FROM " . $Q::table() . " WHERE source = 'ketoan' AND source_code IN ('2','3')", ARRAY_A); };
$Q::maybe_install();
$keep = ['rows' => $rowsOf(), 'user' => get_site_option($Q::USER_OPTION, null), 'state' => get_site_option($Q::STATE, null),
    'b2' => get_blog_option(2, 'tgs_acc_branch_code', null), 'b3' => get_blog_option(3, 'tgs_acc_branch_code', null)];
$hid = class_exists('TGS_Acc_Masterdata_Sync') ? (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM " . TGS_Acc_Masterdata_Sync::table('history')) : 0;
$cleanup = static function ($final = false) use ($Q, $keep, $wpdb, $hid) {
    $wpdb->query("DELETE FROM " . $Q::table() . " WHERE source = 'ketoan' AND source_code IN ('2','3')");
    if (class_exists('TGS_Acc_Masterdata_Sync')) $wpdb->query($wpdb->prepare("DELETE FROM " . TGS_Acc_Masterdata_Sync::table('history') . " WHERE kind = 'bank_account' AND source_code IN ('2','3') AND id > %d", $hid));
    if ($final) foreach ($keep['rows'] as $r) $wpdb->insert($Q::table(), $r);
    foreach (['user' => $Q::USER_OPTION, 'state' => $Q::STATE] as $k => $o) { $keep[$k] === null ? delete_site_option($o) : update_site_option($o, $keep[$k]); }
    foreach ([2 => 'b2', 3 => 'b3'] as $b => $k) { $keep[$k] === null ? delete_blog_option($b, 'tgs_acc_branch_code') : update_blog_option($b, 'tgs_acc_branch_code', $keep[$k]); }
    delete_site_option($Q::LOCK);
};

check('bảng tgs_acc_md_bank_account có', $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $Q::table())) === $Q::table());
$cleanup();
update_blog_option(2, 'tgs_acc_branch_code', 'QRT1');
update_blog_option(3, 'tgs_acc_branch_code', 'QRT1'); // cùng mã chi nhánh với shop 2 (mô hình bizcity: hai tenant có thể trùng mã)
delete_site_option($Q::USER_OPTION);

// ---- ghi nhớ thu ngân từ vé
$thu = g5_user('qrt_thu', [2 => 'tmd_pos_user']);
switch_to_blog(2);
$p = $Q::remember_user(['catalog:read'], get_user_by('id', $thu));
check('vé không có pos:sell ⇒ không nhớ', !isset($Q::users()[2]) && $p === ['catalog:read']);
$p = $Q::remember_user(['pos:sell', 'catalog:read'], get_user_by('id', $thu));
check('vé có pos:sell ⇒ nhớ blog 2 → thu ngân, quyền vé giữ nguyên', (int) ($Q::users()[2]['user'] ?? 0) === $thu && $p === ['pos:sell', 'catalog:read']);
restore_current_blog();

// ---- hàm giả thay kế toán
$calls = [];
$reply = null;
$fetch = static function ($blog, $user, $branch) use (&$calls, &$reply) { $calls[] = [$blog, $user, $branch]; return is_callable($reply) ? $reply($branch) : $reply; };
$acc = static function ($no = '1234567890', $holder = 'CONG TY THU', $bin = '970415') {
    return ['code' => '11219601', 'bankName' => 'VietinBank', 'bin' => $bin, 'accountNo' => $no, 'holder' => $holder, 'currency' => 'VND', 'scope' => 'branch'];
};
$row = static function ($b = 2) use ($Q, $wpdb) { return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . $Q::table() . " WHERE source = 'ketoan' AND source_code = %s", (string) $b), ARRAY_A); };
$hist = static function () use ($wpdb) { return array_map(static function ($r) { return $r['change_type'] . '#' . $r['version']; }, (array) $wpdb->get_results("SELECT change_type, version FROM " . TGS_Acc_Masterdata_Sync::table('history') . " WHERE kind = 'bank_account' AND source_code = '2' AND id > " . (int) $GLOBALS['hid'] . " ORDER BY id", ARRAY_A)); };

// shop 2 có thu ngân, shop 3 chưa ⇒ chỉ gọi cho shop 2
$reply = ['branchCode' => 'QRT1', 'account' => $acc()];
$r = $Q::run(['fetch' => $fetch, 'blogs' => [2, 3], 'force' => true]);
check('thêm: insert ở shop 2, shop 3 no_user, một lần gọi bằng thu ngân shop 2', ($r[2]['state'] ?? '') === 'insert' && ($r[3]['state'] ?? '') === 'no_user'
    && count($calls) === 1 && $calls[0] === [2, $thu, 'QRT1'], [$r, $calls]);
$x = $row();
check('dòng v1 đủ cột', $x && (int) $x['version'] === 1 && $x['branch_code'] === 'QRT1' && $x['bin'] === '970415' && $x['account_no'] === '1234567890' && $x['scope'] === 'branch' && !(int) $x['is_deleted']);
$f = $Q::for_blog(2);
check('for_blog(2) trả tài khoản; shop 3 chưa có ⇒ null', $Q::for_blog(3) === null && is_array($f) && $f['bin'] === '970415' && $f['holder'] === 'CONG TY THU');

$r = $Q::run(['fetch' => $fetch, 'blogs' => [2], 'force' => true]);
check('giống ⇒ same, không tăng phiên bản', ($r[2]['state'] ?? '') === 'same' && (int) $row()['version'] === 1);

$reply = ['branchCode' => 'QRT1', 'account' => $acc('9988776655', 'CONG TY MOI')];
$r = $Q::run(['fetch' => $fetch, 'blogs' => [2], 'force' => true]);
check('đổi ⇒ update v2', ($r[2]['state'] ?? '') === 'update' && (int) $row()['version'] === 2 && $row()['account_no'] === '9988776655');

// sửa thẳng CSDL (không ký lại được) ⇒ for_blog null; lượt kéo sau trả về đúng bản kế toán
$wpdb->update($Q::table(), ['account_no' => '1111222233'], ['source' => 'ketoan', 'source_code' => '2']);
check('sửa số TK trong CSDL ⇒ chữ ký sai ⇒ for_blog null (lùi nguồn cũ)', $Q::for_blog(2) === null);
$r = $Q::run(['fetch' => $fetch, 'blogs' => [2], 'force' => true]);
check('lượt kéo sau ghi lại bản kế toán ⇒ for_blog trả đúng số TK', ($r[2]['state'] ?? '') === 'same' && ($Q::for_blog(2)['account_no'] ?? '') === '9988776655', $r);
check('for_blog không trả cột sig', !array_key_exists('sig', (array) $Q::for_blog(2)));

// khuôn sai / lỗi gọi: giữ nguyên dòng
foreach ([
    'BIN sai' => ['branchCode' => 'QRT1', 'account' => $acc('9988776655', 'X', '97041')],
    'thiếu account' => ['branchCode' => 'QRT1'],
    'khác chi nhánh' => ['branchCode' => 'QRT9', 'account' => $acc()],
    'tiền khác VND' => ['branchCode' => 'QRT1', 'account' => ['currency' => 'USD'] + $acc()],
] as $name => $bad) {
    $reply = $bad;
    $r = $Q::run(['fetch' => $fetch, 'blogs' => [2], 'force' => true]);
    check("khuôn sai ($name) ⇒ shape, dòng giữ nguyên", ($r[2]['state'] ?? '') === 'shape' && (int) $row()['version'] === 2 && $row()['account_no'] === '9988776655', $r);
}
$reply = new WP_Error('KETOAN_DOWN', 'mất mạng', ['status' => 502]);
$r = $Q::run(['fetch' => $fetch, 'blogs' => [2], 'force' => true]);
check('lỗi gọi ⇒ error + mã, dòng giữ nguyên, for_blog vẫn trả', ($r[2]['state'] ?? '') === 'error' && strpos($r[2]['error'], 'KETOAN_DOWN') === 0
    && is_array($Q::for_blog(2)), $r);
check('trạng thái lượt gần nhất lưu lại', ($Q::state()[2]['state'] ?? '') === 'error' && ($Q::state()[2]['branch'] ?? '') === 'QRT1');

// kế toán gỡ cờ ⇒ xoá mềm ⇒ máy bán lùi nguồn cũ
$reply = ['branchCode' => 'QRT1', 'account' => null];
$r = $Q::run(['fetch' => $fetch, 'blogs' => [2], 'force' => true]);
check('account null ⇒ delete, for_blog null', ($r[2]['state'] ?? '') === 'delete' && (int) $row()['is_deleted'] === 1 && $Q::for_blog(2) === null);
$r = $Q::run(['fetch' => $fetch, 'blogs' => [2], 'force' => true]);
check('null lần nữa ⇒ none', ($r[2]['state'] ?? '') === 'none');
$reply = ['branchCode' => 'QRT1', 'account' => $acc('9988776655', 'CONG TY MOI')];
$r = $Q::run(['fetch' => $fetch, 'blogs' => [2], 'force' => true]);
check('khai lại đúng như cũ ⇒ restore', ($r[2]['state'] ?? '') === 'restore' && !(int) $row()['is_deleted'] && is_array($Q::for_blog(2)));
check('lịch sử đủ bước', $hist() === ['insert#1', 'update#2', 'delete#2', 'restore#2'], $hist());

// shop 3 (tenant khác, trùng mã QRT1) có thu ngân riêng ⇒ dòng riêng, không lẫn với shop 2
$thu3 = g5_user('qrt_thu3', [3 => 'tmd_pos_user']);
switch_to_blog(3);
$Q::remember_user(['pos:sell'], get_user_by('id', $thu3));
restore_current_blog();
$calls = [];
$reply = ['branchCode' => 'QRT1', 'account' => $acc('5555000011', 'TENANT KHAC', '970436')];
$r = $Q::run(['fetch' => $fetch, 'blogs' => [3], 'force' => true]);
check('trùng mã chi nhánh ở shop khác ⇒ dòng riêng theo blog, gọi bằng thu ngân shop 3', ($r[3]['state'] ?? '') === 'insert' && $calls === [[3, $thu3, 'QRT1']]
    && $Q::for_blog(3)['account_no'] === '5555000011' && $Q::for_blog(2)['account_no'] === '9988776655', [$r, $calls]);

// shop chưa có mã chi nhánh
update_blog_option(3, 'tgs_acc_branch_code', '');
add_filter('tgs_acc_branch_code', $noBranch = static function ($c, $b) { return (int) $b === 3 ? '' : $c; }, 99, 2);
$calls = [];
$r = $Q::run(['fetch' => $fetch, 'blogs' => [3], 'force' => true]);
check('shop chưa có mã chi nhánh ⇒ no_branch, không gọi kế toán', ($r[3]['state'] ?? '') === 'no_branch' && $calls === [], $r);
remove_filter('tgs_acc_branch_code', $noBranch, 99);

// khoá lượt
update_site_option($Q::LOCK, time());
$r = $Q::run(['fetch' => $fetch, 'blogs' => [2]]);
check('đang có lượt khác ⇒ busy', ($r['_']['state'] ?? '') === 'busy');
delete_site_option($Q::LOCK);

// for_blog không trả dữ liệu thiếu
$wpdb->update($Q::table(), ['bin' => ''], ['source' => 'ketoan', 'source_code' => '2']);
check('dòng thiếu BIN ⇒ for_blog null', $Q::for_blog(2) === null);
check('blog 0 ⇒ null', $Q::for_blog(0) === null);

// tắt khẩn (hằng chỉ đặt được một lần — để cuối)
define('TGS_ACC_PULL_QR_ACCOUNT', false);
check('TGS_ACC_PULL_QR_ACCOUNT=false ⇒ cron không chạy', $Q::enabled() === false && $Q::cron() === false);

$cleanup(true);
check('dọn sạch, trả dòng cũ của site 2 / 3', count($rowsOf()) === count($keep['rows']));
g5_done();
