<?php
/**
 * G8 — cầu nối gửi KHÁCH tạo / sửa ở WP của shop nguồn `local` (hộp thư tgs_pos topic `pos.customer`) sang kế toán bằng khoá cổng kế toán
 * của blog (POST /api/v1/partners/upsert — kênh NT-BH-035 / 106 đang dùng, không mở rộng khoá), gộp theo SĐT, chỉ trường WP đổi; bộ lọc
 * `tgs_acc_mirror_person_row` của bản sao kế toán (bản sửa sau thắng theo trường).
 * Chạy trên WordPress multisite TẠM có tgs_pos (bản có G8) + cầu nối bật, site 2 = shop thử, và MÁY KẾ TOÁN GIẢ (cùng máy giả G6b):
 *
 *   G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> php -S 127.0.0.1:<cổng> wp-content/plugins/open-ketoan-bridge/tests/g6b-stub-ke-toan.php &
 *   POS_SECURITY_DISPOSABLE=1 G6B_STUB_DIR=<tmp> G6B_SSO_SECRET=<khoá thử> G6B_STUB_URL=http://localhost:<cổng> \
 *     php wp-content/plugins/open-ketoan-bridge/tests/g8-khach-local-wp-test.php
 *
 * SĐT thử 091200810x; dọn sạch ở cuối, trả lại cấu hình kết nối.
 */
// [2026-12-25 Võ Hoàng] G8 — kiểm cầu nối gửi khách của shop nguồn local (đóng góp)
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
if (!class_exists('TGS_Acc_Pos_Local') || !method_exists('TGS_Acc_Pos_Local', 'send_customer') || !class_exists('TGS_POS_Local_Customers') || !get_site($SITE)) {
    fwrite(STDERR, "Cần cầu nối bật (bản G8) + tgs_pos G8 + site $SITE.\n");
    exit(2);
}
$L = 'TGS_Acc_Pos_Local';
$O = 'TGS_POS_Local_Outbox';
$A = 'TGS_POS_Local_Api';
$C = 'TGS_POS_Local_Customers';
global $wpdb;

$ctl = [];
$put = static function () use (&$ctl, $DIR) { file_put_contents($DIR . '/control.json', json_encode($ctl, JSON_UNESCAPED_UNICODE)); return true; };
$calls = static function () use ($DIR) {
    return array_values(array_filter(array_map(static function ($l) { return json_decode($l, true); }, file($DIR . '/calls.jsonl', FILE_IGNORE_NEW_LINES) ?: [])));
};
$parts = static function ($v = null) use ($DIR) {
    if ($v !== null) { file_put_contents($DIR . '/partners.json', json_encode($v, JSON_UNESCAPED_UNICODE)); return $v; }
    return json_decode((string) @file_get_contents($DIR . '/partners.json'), true) ?: [];
};
foreach (['calls.jsonl', 'used.json', 'tokens.json', 'partners.json'] as $f) @unlink($DIR . '/' . $f);
touch($DIR . '/calls.jsonl');
$put();

/* ---------------- hàm thuần ---------------- */
$f = ['name' => ['value' => 'An Mới', 'base' => 'An', 'editedAt' => 'T'], 'address' => ['value' => 'HN', 'base' => '', 'editedAt' => 'T']];
$p = $L::customer_plan('0912008101', $f, null, 'An Mới', 'thu.ngan');
check('kế toán chưa có SĐT: mã = SĐT, gửi tên + địa chỉ + SĐT + người tạo, không xung đột', $p['code'] === '0912008101' && $p['body'] === ['code' => '0912008101', 'name' => 'An Mới', 'kind' => 'customer', 'address' => 'HN', 'phone' => '0912008101', 'createdBy' => 'thu.ngan'] && $p['conflicts'] === [], $p);
$p = $L::customer_plan('0912008101', $f, ['code' => 'KH9', 'name' => 'An', 'address' => 'HN', 'kind' => 'customer'], '', '');
check('kế toán có (mã KH9): gộp theo SĐT, chỉ gửi trường khác (tên), không gửi SĐT / người tạo, không xung đột (kế toán = base)', $p['code'] === 'KH9' && $p['body'] === ['code' => 'KH9', 'name' => 'An Mới', 'kind' => 'customer'] && $p['conflicts'] === [], $p);
$p = $L::customer_plan('0912008101', $f, ['code' => 'KH9', 'name' => 'An KT sửa', 'address' => '', 'kind' => 'supplier'], '', '');
check('kế toán cũng sửa tên khi WP sửa (khác base, khác WP) → gửi bản WP + xung đột; giữ loại đối tượng', $p['body']['name'] === 'An Mới' && $p['body']['kind'] === 'supplier' && $p['body']['address'] === 'HN'
    && $p['conflicts'] === [['field' => 'name', 'ketoan' => 'An KT sửa', 'wp' => 'An Mới']], $p);
$p = $L::customer_plan('0912008101', $f, ['code' => 'KH9', 'name' => 'An Mới', 'address' => 'HN'], '', '');
check('kế toán đã đúng hết → không gửi (body null)', $p['body'] === null && $p['code'] === 'KH9', $p);
$p = $L::customer_plan('0912008101', ['email' => ['value' => 'a@b.vn', 'base' => '']], null, '', '');
check('kế toán chưa có, thân thiếu tên → tên = tên gửi kèm, không có thì SĐT', $p['body']['name'] === '0912008101', $p);

/* ---------------- dữ liệu ---------------- */
$staff = g5_user('g8b_staff2', [$SITE => 'tmd_pos_user']);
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
$P = $wpdb->prefix . 'local_ledger_person';
$PH = ['0912008101', '0912008102', '0912008103', '0912008104', '0912008105'];
$in = "'" . implode("','", $PH) . "'";
$T = $A::table('outbox');
$person = static function ($ph) use ($wpdb, $P) { return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$P} WHERE local_ledger_person_phone = %s AND is_deleted = 0", $ph), ARRAY_A); };
$box = static function ($ph) use ($wpdb, $T) { return (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM {$T} WHERE topic = 'pos.customer' AND (ref_id = %s OR ref_id LIKE %s) ORDER BY outbox_id", $ph, $ph . '#%'), ARRAY_A); };
$due = static function () use ($wpdb, $T) { $wpdb->query($wpdb->prepare("UPDATE {$T} SET next_at = %s WHERE status = 'pending'", gmdate('Y-m-d H:i:s', time() - 1))); };
$ups = static function () use ($calls) { return array_values(array_filter($calls(), static function ($c) { return ($c['m'] ?? '') === 'UPSERT'; })); };
$clean = static function () use ($wpdb, $P, $in, $C) {
    $fence = remove_filter('query', ['TGS_POS_Write_Fence', 'on_query'], 5);
    $wpdb->query("DELETE FROM {$P} WHERE local_ledger_person_phone IN ({$in})");
    $wpdb->query('DROP TABLE IF EXISTS ' . $C::log_table());
    delete_option($C::SCHEMA_OPTION);
    if ($fence) add_filter('query', ['TGS_POS_Write_Fence', 'on_query'], 5);
};
$sst = $wpdb->base_prefix . 'tgs_acc_md_sale_setting';
$had_sst = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $sst));
if ($had_sst) $wpdb->query("RENAME TABLE `{$sst}` TO `{$sst}_g8bak`");
$clean();
g5_cleanup_shop();
wp_clear_scheduled_hook($O::HOOK);
g5_mode($SITE, 'local');
$connect(true);
$sso(true);
wp_set_current_user($staff);

try {
    /* ---------------- tạo khách → gửi kế toán ---------------- */
    [$st, $d] = g5_rest('POST', '/customers', ['name' => 'Khách G8B Một', 'phone' => $PH[0], 'address' => '1 Tràng Tiền']);
    check('tạo khách ở WP (shop local): 200, chưa gọi kế toán', $st === 200 && ($d['source'] ?? '') === 'new' && !$ups(), "$st " . wp_json_encode($d));
    $due();
    $r = $O::run();
    $b = $box($PH[0]);
    $pt = $parts()[$PH[0]] ?? null;
    $u = $ups();
    check('hộp thư: dòng pos.customer gửi được → sent, biên nhận created + mã = SĐT', $b && $b[0]['status'] === 'sent' && (json_decode($b[0]['receipt'], true)['status'] ?? '') === 'created'
        && (json_decode($b[0]['receipt'], true)['partnerCode'] ?? '') === $PH[0], wp_json_encode($r) . wp_json_encode($b));
    check('kế toán có đối tượng mã = SĐT, tên / địa chỉ / SĐT / người tạo đúng', $pt && $pt['name'] === 'Khách G8B Một' && $pt['address'] === '1 Tràng Tiền' && $pt['phone'] === $PH[0] && $pt['createdBy'] === 'g8b_staff2', $pt);
    $pc = array_values(array_filter($calls(), static function ($c) { return ($c['path'] ?? '') === '/api/v1/partners' || ($c['path'] ?? '') === '/api/v1/partners/upsert'; }));
    check('gọi bằng khoá cổng kế toán của blog (X-Api-Key), không đổi vé / phiên thu ngân', $pc && !array_filter($pc, static function ($c) { return isset($c['auth']) && $c['auth'] !== 'key'; })
        && !array_filter($calls(), static function ($c) { return ($c['path'] ?? '') === '/api/v1/auth/wp-sso'; }), $pc);

    /* ---------------- kế toán sập → chờ, không tính lần thử; lên lại → gửi ---------------- */
    $ctl['partners'] = 'e503'; $put();
    g5_rest('POST', '/customers', ['name' => 'Khách G8B Hai', 'phone' => $PH[1]]);
    $due();
    $O::run();
    $b = $box($PH[1]);
    check('kế toán 503 → dòng chờ (pending), waits 1, attempts 0, lỗi chỉ mã', $b && $b[0]['status'] === 'pending' && (int) $b[0]['waits'] === 1 && (int) $b[0]['attempts'] === 0
        && strpos((string) $b[0]['last_error'], 'HTTP 503') !== false && strpos((string) $b[0]['last_error'], $PH[1]) === false, $b);
    $ctl['partners'] = 'ok'; $ctl['upsert'] = 'e403'; $put();
    $due();
    $O::run();
    $b = $box($PH[1]);
    // [2026-12-31 Võ Hoàng] chốt anh Hoàng 31/12: kế toán trả 403 → Hỏng "thiếu quyền" ngay, không thử lại mãi; cấp quyền rồi bấm Gửi lại (đóng góp)
    check('khoá thiếu quyền ghi (403) → Hỏng (dead) lý do thiếu quyền, không mở rộng khoá', $b[0]['status'] === 'dead'
        && strpos((string) $b[0]['last_error'], 'FORBIDDEN: ') === 0 && strpos((string) $b[0]['last_error'], 'thiếu quyền') !== false, $b);
    $ctl['upsert'] = 'ok'; $put();
    $due();
    $O::run();
    check('chưa bấm Gửi lại → dòng Hỏng giữ nguyên (không tự thử lại)', $box($PH[1])[0]['status'] === 'dead' && !isset($parts()[$PH[1]]));
    $O::replay((int) $b[0]['outbox_id']);
    $due();
    $O::run();
    check('cấp lại quyền + Gửi lại → gửi bù (sent), đối tượng có ở kế toán', $box($PH[1])[0]['status'] === 'sent' && isset($parts()[$PH[1]]));

    /* ---------------- gộp theo SĐT + xung đột ---------------- */
    $all = $parts();
    $all['KH000777'] = ['id' => 'p-x', 'code' => 'KH000777', 'name' => 'Tên kế toán', 'phone' => $PH[2], 'address' => 'Địa chỉ KT', 'kind' => 'customer', 'isActive' => true];
    $parts($all);
    g5_rest('POST', '/customers', ['name' => 'Tên WP', 'phone' => $PH[2]]);
    $due();
    $O::run();
    $b = $box($PH[2]);
    $rc = json_decode((string) $b[0]['receipt'], true);
    $pt = $parts()['KH000777'];
    check('kế toán đã có SĐT (mã KH000777) → gộp vào đối tượng đó, không tạo mã SĐT', $b[0]['status'] === 'sent' && !isset($parts()[$PH[2]]) && ($rc['partnerCode'] ?? '') === 'KH000777' && ($rc['status'] ?? '') === 'updated', $rc);
    check('chỉ trường WP có gửi; địa chỉ kế toán giữ nguyên; tên theo bản WP + xung đột ghi biên nhận', $pt['name'] === 'Tên WP' && $pt['address'] === 'Địa chỉ KT'
        && ($rc['conflicts'] ?? []) === [['field' => 'name', 'ketoan' => 'Tên kế toán', 'wp' => 'Tên WP']], [$pt, $rc]);
    $p3 = $person($PH[2]);
    $lg = $C::history($PH[2]);
    check('WP: mã khách đổi theo mã kế toán + nhật ký xung đột', $p3['local_ledger_person_code'] === 'KH000777' && (bool) array_filter($lg, static function ($r) { return $r['outcome'] === 'conflict'; }), [$p3, $lg]);

    /* ---------------- đối tượng khoá / không phải khách → dead ---------------- */
    $all = $parts();
    $all['NCC01'] = ['id' => 'p-n', 'code' => 'NCC01', 'name' => 'Nhà cung cấp', 'phone' => $PH[3], 'kind' => 'supplier', 'isActive' => true];
    $parts($all);
    g5_rest('POST', '/customers', ['name' => 'Khách trùng NCC', 'phone' => $PH[3]]);
    $due();
    $O::run();
    $b = $box($PH[3]);
    check('SĐT thuộc nhà cung cấp → lỗi hẳn (dead) PARTNER_UNUSABLE, không ghi đè', $b[0]['status'] === 'dead' && strpos((string) $b[0]['last_error'], 'PARTNER_UNUSABLE') !== false && $parts()['NCC01']['name'] === 'Nhà cung cấp', $b);

    /* ---------------- sửa ở WP → chỉ trường đổi ---------------- */
    $wpdb->query("CREATE TABLE `{$sst}` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, source VARCHAR(16) NOT NULL DEFAULT 'ketoan', source_code VARCHAR(191) NOT NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1, content_hash CHAR(64) NOT NULL DEFAULT '', tenant_ref VARCHAR(64) NOT NULL DEFAULT '', scope_type VARCHAR(8) NOT NULL DEFAULT '',
        branch_code VARCHAR(32) NOT NULL DEFAULT '', setting_group VARCHAR(32) NOT NULL DEFAULT '', return_days INT NULL, return_cross_shop TINYINT(1) NULL, features TEXT NULL,
        sale_warehouse VARCHAR(32) NULL, gift_warehouse VARCHAR(32) NULL, gift_issue VARCHAR(255) NULL, payload LONGTEXT NULL, is_deleted TINYINT(1) NOT NULL DEFAULT 0,
        deleted_at DATETIME NULL, created_at DATETIME NULL, updated_at DATETIME NULL, pulled_at DATETIME NULL, PRIMARY KEY (id), UNIQUE KEY source_code (source, source_code)) " . $wpdb->get_charset_collate());
    $wpdb->insert($sst, ['source_code' => 'G8TT|pos', 'tenant_ref' => 'G8TT', 'scope_type' => 'tenant', 'setting_group' => 'pos', 'features' => wp_json_encode(['customerEdit' => true]), 'payload' => '{}']);
    $all = $parts();
    $all[$PH[0]]['address'] = 'Kế toán sửa địa chỉ';
    $parts($all);
    $n0 = count($ups());
    [$st] = g5_rest('PUT', '/customers/' . $PH[0], ['name' => 'Khách G8B Một Sửa', 'email' => 'mot@example.vn']);
    $due();
    $O::run();
    $u = array_slice($ups(), $n0);
    $pt = $parts()[$PH[0]];
    check('sửa ở WP (kế toán sập hay không) → upsert chỉ tên + email; địa chỉ kế toán vừa sửa giữ nguyên', $st === 200 && count($u) === 1 && $u[0]['fields'] === ['code', 'name', 'kind', 'email']
        && $pt['name'] === 'Khách G8B Một Sửa' && $pt['email'] === 'mot@example.vn' && $pt['address'] === 'Kế toán sửa địa chỉ', [$u, $pt]);
    check('dòng sửa là dòng thứ hai (SĐT#2), sent', ($box($PH[0])[1]['ref_id'] ?? '') === $PH[0] . '#2' && $box($PH[0])[1]['status'] === 'sent');

    /* ---------------- 422 → dead ---------------- */
    $ctl['upsert'] = 'bad422'; $put();
    g5_rest('POST', '/customers', ['name' => 'Khách 422', 'phone' => $PH[4]]);
    $due();
    $O::run();
    check('kế toán trả 422 → lỗi hẳn (dead)', $box($PH[4])[0]['status'] === 'dead');
    $ctl['upsert'] = 'ok'; $put();

    /* ---------------- bản sao kế toán: bộ lọc trong upsert_person ---------------- */
    $up = new ReflectionMethod('TGS_Acc_Ledger_Mirror', 'upsert_person');
    $up->setAccessible(true);
    $flag = new ReflectionProperty('TGS_Acc_Ledger_Mirror', 'mirroring');
    $flag->setAccessible(true);
    [$st] = g5_rest('PUT', '/customers/' . $PH[1], ['name' => 'Hai sửa chờ gửi']); // dòng chờ chưa gửi
    $flag->setValue(null, true);
    try {
        $id = $up->invoke(null, ['local_ledger_person_phone' => $PH[1], 'local_ledger_person_name' => 'Hai theo BH10', 'local_ledger_person_address' => 'Địa chỉ BH10'], current_time('mysql'), ['at' => current_time('mysql')]);
    } finally {
        $flag->setValue(null, false);
    }
    $p2 = $person($PH[1]);
    check('bản sao phiếu kế toán: tên WP còn chờ gửi → giữ bản WP; địa chỉ (WP chưa sửa) → nhận kế toán', is_int($id) && $id > 0 && $p2['local_ledger_person_name'] === 'Hai sửa chờ gửi' && $p2['local_ledger_person_address'] === 'Địa chỉ BH10', $p2);
    g5_mode($SITE, 'ketoan');
    $flag->setValue(null, true);
    try {
        $up->invoke(null, ['local_ledger_person_phone' => $PH[1], 'local_ledger_person_name' => 'Hai theo BH10'], current_time('mysql'), ['at' => current_time('mysql')]);
    } finally {
        $flag->setValue(null, false);
    }
    check('shop ketoan: bản sao ghi đè như cũ', $person($PH[1])['local_ledger_person_name'] === 'Hai theo BH10');
    g5_mode($SITE, 'local');

    /* ---------------- cầu nối chưa nối → không gắn đường gửi (chờ NO_TRANSPORT) ---------------- */
    $connect(false);
    check('blog chưa nối kế toán → không gắn đường gửi', $O::transport() === null);
    $connect(true);

    $log = (string) @file_get_contents(WP_CONTENT_DIR . '/debug.log');
    $mine = implode("\n", array_filter(explode("\n", $log), static function ($l) { return strpos($l, '[tgs_acc_pos_local]') !== false; }));
    check('nhật ký cầu nối không chứa SĐT / tên khách / khoá', strpos($mine, '091200810') === false && strpos($mine, 'Khách G8B') === false && strpos($mine, 'kt_g8_stub') === false);
} finally {
    wp_clear_scheduled_hook($O::HOOK);
    $wpdb->query("DROP TABLE IF EXISTS `{$sst}`");
    if ($had_sst) $wpdb->query("RENAME TABLE `{$sst}_g8bak` TO `{$sst}`");
    $clean();
    g5_cleanup_shop();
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
