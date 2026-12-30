<?php
/**
 * G6b — phiếu BH10 chép về shop nguồn `local` mà bán quá tồn website (UAT 6.4): VẪN GHI (tồn âm), gắn cờ quá tồn trên dòng xuất + phiếu bán,
 * thêm một dòng "chờ xem" (bảng {prefix}tgs_pos_stock_review, kind bh10_oversold) với mã hàng, kho, số bán, số còn. Quét lại / gửi lại không thêm
 * dòng; kế toán tăng số bản thì cờ giữ nguyên, không tính lại. Shop `ketoan` như cũ.
 * Đi đúng đường bộ quét BH10 dùng (TGS_Acc_Ketoan_Events::receive với sự kiện bh10-sweep:<id>:approved → Trade_Mapper → Ledger_Mirror).
 * Chạy trên WordPress multisite TẠM có tgs_pos (tests/g5-test-lib.php) + tsm + cầu nối bật, site 2 = shop thử:
 *
 *   POS_SECURITY_DISPOSABLE=1 php wp-content/plugins/open-ketoan-bridge/tests/g6b-qua-ton-wp-test.php
 */
// [2026-12-31 Võ Hoàng] G6b — kiểm cờ quá tồn + hàng chờ xem khi phiếu BH10 về shop local bán quá tồn (đóng góp)
if (PHP_SAPI !== 'cli') exit;
$lib = dirname(__DIR__, 2) . '/tgs_pos/tests/g5-test-lib.php';
if (!is_file($lib)) { fwrite(STDERR, "Cần tgs_pos có tests/g5-test-lib.php.\n"); exit(2); }
require $lib; // nạp WP, chặn máy thật (POS_SECURITY_DISPOSABLE=1), check(), g5_*
$SITE = (int) (getenv('POS_SITE') ?: 2);
if (!class_exists('TGS_Acc_Ketoan_Events') || !class_exists('TGS_Acc_Ledger_Mirror') || !get_site($SITE)) { fwrite(STDERR, "Cần cầu nối bật + site $SITE.\n"); exit(2); }
global $wpdb;
$has_cls = class_exists('TGS_Acc_Bh10_Oversold');
check('cầu nối có lớp cờ quá tồn BH10 (TGS_Acc_Bh10_Oversold)', $has_cls);

switch_to_blog($SITE);
$orig_mode = TGS_POS_Site::opt($SITE, 'tgs_pos_source_mode', null);
$orig_branch = TGS_Acc_Site::opt($SITE, 'tgs_acc_branch_code', null);
if ((string) TGS_Acc_Source::shop_code($SITE) === '') TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', (string) (TGS_POS_React_Shell::branch_code($SITE) ?: 'G6BTEST'));
$BR = strtoupper((string) TGS_Acc_Source::shop_code($SITE));
check('site thử có mã chi nhánh và cầu nối tìm ra site theo mã', $BR !== '' && TGS_Acc_Ketoan_Events::blog_for_branch($BR) === $SITE, $BR);
$p = $wpdb->prefix;
$RT = $p . 'tgs_pos_stock_review';
$INBOX = $wpdb->base_prefix . 'tgs_acc_ketoan_inbox';
$clean = static function () use ($wpdb, $RT, $INBOX) {
    if ($wpdb->get_var("SHOW TABLES LIKE '{$RT}'")) $wpdb->query("DELETE FROM {$RT} WHERE pg_id LIKE 'a5eb2%'");
    if ($wpdb->get_var("SHOW TABLES LIKE '{$INBOX}'")) $wpdb->query("DELETE FROM {$INBOX} WHERE event_id LIKE 'bh10-sweep:a5eb2%' OR event_id LIKE 'qt-a5eb2%'");
};
wp_clear_scheduled_hook(TGS_POS_Local_Outbox::HOOK);
g5_cleanup_shop();
$clean();
check('có bảng giá mặc định', g5_seed_shop($SITE) > 0);
$now = current_time('mysql');
// G5T-SP2 có 5 (g5_seed_shop) → xuất 2 → tồn 3.
$wpdb->insert("{$p}local_ledger", ['local_ledger_code' => 'G5T-X1', 'local_ledger_type' => 2, 'local_ledger_approver_status' => 1, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
$wpdb->insert("{$p}local_ledger_item", ['local_ledger_id' => (int) $wpdb->insert_id, 'local_product_sku' => 'G5T-SP2', 'local_ledger_item_type' => 2, 'quantity' => 2, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
g5_mode($SITE, 'local');
$stock = static function ($sku) use ($SITE) {
    $r = TGS_POS_Doc_Lap_Rest::stock_rows([$sku], $SITE, 'sale');
    return (float) ($r[0]['available'] ?? 0);
};
check('tồn G5T-SP2 trước quét = 3', abs($stock('G5T-SP2') - 3) < 1e-6, $stock('G5T-SP2'));

$today = current_time('Y-m-d');
$bid = static function ($n) { return sprintf('a5eb2000-0000-4000-8000-%012d', $n); };
$line = static function ($sku, $qty, array $over = []) {
    return $over + ['lineKey' => 'l' . wp_rand(1, 99999), 'sku' => $sku, 'qty' => $qty, 'unit' => 'Gói', 'unitRatio' => 1, 'unitPrice' => 20000, 'amountBeforeTax' => 20000 * $qty,
        'discount' => 0, 'taxCode' => 'R10', 'taxAmount' => 2000 * $qty];
};
$evt = static function ($n, array $lines, $version = 1, $prefix = 'bh10-sweep:') use ($bid, $BR, $today) {
    $total = 0; foreach ($lines as $l) $total += empty($l['isGift']) ? 22000 * $l['qty'] : 0;
    $doc = ['id' => $bid($n), 'docType' => 'sale', 'status' => 'approved', 'docNo' => 'G5TQ' . $n, 'docDate' => $today, 'branchCode' => $BR, 'lines' => $lines,
        'totals' => ['total' => $total], 'partner' => ['code' => '', 'name' => 'Khách lẻ'], 'payments' => [['methodCode' => 'TM', 'amount' => $total]], 'saleType' => 'retail'];
    return ['id' => $prefix . $bid($n) . ':approved' . ($version > 1 ? ':v' . $version : ''), 'type' => 'phieu-ban.doc.recorded', 'version' => 1, 'subject' => 'phieu-ban.doc:' . $bid($n),
        'occurredAt' => gmdate('Y-m-d\TH:i:s\Z'), 'actor' => ['type' => 'system', 'id' => 'tgs-acc-bh10-sweep'],
        'data' => ['docId' => $bid($n), 'docKey' => 'phieu-ban:' . $bid($n), 'version' => $version, 'kind' => 'sale', 'branchCode' => $BR, 'cashier' => ['name' => ''], 'doc' => $doc]];
};
$reviews = static function ($n = null) use ($wpdb, $RT, $bid) {
    if (!$wpdb->get_var("SHOW TABLES LIKE '{$RT}'")) return [];
    $where = $n === null ? "pg_id LIKE 'a5eb2%'" : $wpdb->prepare('pg_id = %s', $bid($n));
    return (array) $wpdb->get_results("SELECT kind, pg_id, doc_code, ledger_id, sku, warehouse, qty_sold + 0 AS qty_sold, qty_available + 0 AS qty_available, stock_after + 0 AS stock_after, status FROM {$RT} WHERE {$where} ORDER BY review_id", ARRAY_A);
};
$item_meta = static function ($n) use ($wpdb, $p, $SITE, $bid) {
    $exp = TGS_Acc_Ledger_Mirror::ledger_id_of($SITE, $bid($n), 'export');
    return array_map(static function ($m) { return json_decode((string) $m, true) ?: []; },
        (array) $wpdb->get_col($wpdb->prepare("SELECT local_ledger_item_meta FROM {$p}local_ledger_item WHERE local_ledger_id = %d ORDER BY local_ledger_item_id", $exp)));
};
$sale_meta = static function ($n) use ($wpdb, $p, $SITE, $bid) {
    $sale = TGS_Acc_Ledger_Mirror::ledger_id_of($SITE, $bid($n), 'sale');
    return json_decode((string) $wpdb->get_var($wpdb->prepare("SELECT m.local_ledger_meta_value FROM {$p}local_ledger l JOIN {$p}local_ledger_meta m ON m.local_ledger_meta_id = l.local_ledger_meta_id WHERE l.local_ledger_id = %d", $sale)), true) ?: [];
};

try {
    restore_current_blog();
    /* ---------------- 1. bán 10 khi tồn 3 ---------------- */
    $r = TGS_Acc_Ketoan_Events::receive($evt(1, [$line('G5T-SP2', 10)]));
    switch_to_blog($SITE);
    check('phiếu BH10 bán 10 khi tồn 3 → vẫn ghi bản sao (kế toán là gốc)', !is_wp_error($r) && ($r['status'] ?? '') === 'applied' && TGS_Acc_Ledger_Mirror::ledger_id_of($SITE, $bid(1), 'sale') > 0,
        is_wp_error($r) ? $r->get_error_message() : $r);
    check('tồn G5T-SP2 sau quét = −7 (cho âm)', abs($stock('G5T-SP2') + 7) < 1e-6, $stock('G5T-SP2'));
    $rv = $reviews(1);
    check('một dòng chờ xem bh10_oversold: mã hàng, số bán 10, còn 3, tồn sau −7, chờ xem, đúng số phiếu + phiếu bán', count($rv) === 1 && $rv[0]['kind'] === 'bh10_oversold'
        && $rv[0]['sku'] === 'G5T-SP2' && (float) $rv[0]['qty_sold'] === 10.0 && (float) $rv[0]['qty_available'] === 3.0 && (float) $rv[0]['stock_after'] === -7.0
        && $rv[0]['status'] === 'pending' && $rv[0]['doc_code'] === 'G5TQ1' && (int) $rv[0]['ledger_id'] === TGS_Acc_Ledger_Mirror::ledger_id_of($SITE, $bid(1), 'sale'), $rv);
    $im = $item_meta(1);
    check('dòng xuất mang cờ oversold {available 3, sold 10}', count($im) === 1 && ($im[0]['oversold']['available'] ?? null) == 3 && ($im[0]['oversold']['sold'] ?? null) == 10 && ($im[0]['sku'] ?? '') === 'G5T-SP2', $im);
    $sm = $sale_meta(1);
    check('phiếu bán mang cờ oversold (mã bh10_oversold, 1 mã hàng), giữ meta cũ', ($sm['oversold']['code'] ?? '') === 'bh10_oversold' && (int) ($sm['oversold']['lines'] ?? 0) === 1
        && ($sm['ketoan_doc_key'] ?? '') === 'phieu-ban:' . $bid(1), $sm);

    /* ---------------- 2. quét lại / gửi lại / bản mới ---------------- */
    restore_current_blog();
    $r2 = TGS_Acc_Ketoan_Events::receive($evt(1, [$line('G5T-SP2', 10)]));
    $r3 = TGS_Acc_Ketoan_Events::receive($evt(1, [$line('G5T-SP2', 10)], 1, 'qt-'));
    switch_to_blog($SITE);
    check('quét lại cùng sự kiện → replayed; webhook cùng bản → skipped; không thêm dòng chờ xem, tồn giữ −7', ($r2['replayed'] ?? false) === true && ($r3['status'] ?? '') === 'skipped'
        && count($reviews()) === 1 && abs($stock('G5T-SP2') + 7) < 1e-6, [$r2, $r3, count($reviews())]);
    restore_current_blog();
    $r4 = TGS_Acc_Ketoan_Events::receive($evt(1, [$line('G5T-SP2', 10)], 2));
    switch_to_blog($SITE);
    $im = $item_meta(1);
    $sm = $sale_meta(1);
    check('kế toán tăng số bản (ghi đè meta) → cờ dòng + phiếu gắn lại theo dòng chờ xem, không tính lại, vẫn một dòng', ($r4['status'] ?? '') === 'applied'
        && ($im[0]['oversold']['available'] ?? null) == 3 && ($sm['oversold']['code'] ?? '') === 'bh10_oversold' && $reviews(1) == $rv, [$r4, $im, $reviews(1)]);

    /* ---------------- 3. không quá tồn ---------------- */
    restore_current_blog();
    $r5 = TGS_Acc_Ketoan_Events::receive($evt(2, [$line('G5T-SP1', 2)]));
    switch_to_blog($SITE);
    $im = $item_meta(2);
    check('phiếu còn đủ tồn (SP1 30, bán 2) → không cờ, không dòng chờ xem', ($r5['status'] ?? '') === 'applied' && $reviews(2) === [] && !isset($im[0]['oversold']) && !isset($sale_meta(2)['oversold']), [$r5, $im]);

    /* ---------------- 4. hai dòng cùng mã (bán + tặng) cộng số bán ---------------- */
    restore_current_blog();
    $r6 = TGS_Acc_Ketoan_Events::receive($evt(3, [$line('G5T-SP1', 20), $line('G5T-SP1', 9, ['isGift' => true, 'amountBeforeTax' => 0, 'taxAmount' => 0])]));
    switch_to_blog($SITE);
    $rv3 = $reviews(3);
    $im = $item_meta(3);
    check('hai dòng cùng mã cùng kho (28 còn, bán 20 + tặng 9) → một dòng chờ xem bán 29 / còn 28, cả hai dòng mang cờ', ($r6['status'] ?? '') === 'applied' && count($rv3) === 1
        && (float) $rv3[0]['qty_sold'] === 29.0 && (float) $rv3[0]['qty_available'] === 28.0 && count(array_filter($im, static function ($m) { return isset($m['oversold']); })) === 2, [$rv3, $im]);

    /* ---------------- 5. shop ketoan như cũ ---------------- */
    g5_mode($SITE, 'ketoan');
    restore_current_blog();
    $r7 = TGS_Acc_Ketoan_Events::receive($evt(4, [$line('G5T-SP2', 50)]));
    switch_to_blog($SITE);
    check('shop nguồn ketoan: phiếu BH10 quá tồn ghi như cũ — không cờ, không dòng chờ xem', ($r7['status'] ?? '') === 'applied' && $reviews(4) === [] && !isset($item_meta(4)[0]['oversold']), [$r7, $reviews(4)]);
    g5_mode($SITE, 'local');
} finally {
    if (get_current_blog_id() !== $SITE) switch_to_blog($SITE);
    $clean();
    g5_cleanup_shop();
    $wpdb->query("DELETE FROM {$p}local_ledger WHERE local_ledger_code = 'G5T-X1'");
    g5_mode($SITE, $orig_mode);
    if ($orig_branch === null) TGS_Acc_Site::del($SITE, 'tgs_acc_branch_code'); else TGS_Acc_Site::set($SITE, 'tgs_acc_branch_code', $orig_branch);
    restore_current_blog();
}
g5_done();
