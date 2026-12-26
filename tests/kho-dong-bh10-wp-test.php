<?php
/**
 * Nhiều kho (chốt anh Hoàng 26/12/2026): phiếu bán / phiếu trả kế toán lập (BH10 / BH11) và phiếu trả máy bán chép về website ghi KHO của
 * từng dòng vào local_ledger_item_warehouse_zone (mã phân kho website = mã kho kế toán, TGS_Acc_Warehouse_Sync chép). Mã lạ → không kho +
 * nhật ký. Chạy TRONG WordPress multisite thử (site 2, bridge đã nạp); bảng phân kho của site đổi tên tạm rồi trả, phiếu thử tự dọn.
 *
 *   wp eval-file wp-content/plugins/open-ketoan-bridge/tests/kho-dong-bh10-wp-test.php
 */
// [2026-12-26 Võ Hoàng] Nhiều kho — dòng phiếu BH10 / BH11 mang kho về website (đóng góp)

if (!defined('ABSPATH')) { exit(1); }
if (!preg_match('/(\.local|127\.0\.0\.1|localhost)$/i', (string) parse_url(network_site_url(), PHP_URL_HOST))) { fwrite(STDERR, "Từ chối: chỉ chạy trên WordPress thử.\n"); exit(1); }
$ok = 0; $fail = 0;
$check = function ($name, $cond, $extra = '') use (&$ok, &$fail) { if ($cond) { $ok++; echo "  ok  {$name}\n"; } else { $fail++; echo "SAI: {$name}" . ($extra !== '' ? " — " . (is_string($extra) ? $extra : wp_json_encode($extra, JSON_UNESCAPED_UNICODE)) : '') . "\n"; } };

global $wpdb;
$SITE = (int) (getenv('POS_SITE') ?: 2);
if (!is_multisite() || !get_site($SITE) || !method_exists('TGS_Acc_Trade_Mapper', 'zone_of')) { fwrite(STDERR, "Cần multisite có site {$SITE} và cầu nối có kho theo dòng.\n"); exit(2); }
$T = 'TGS_Acc_Trade_Mapper';
$zt = $wpdb->get_blog_prefix($SITE) . 'local_warehouse_zone';
$L = $wpdb->get_blog_prefix($SITE) . 'local_ledger';
$I = $wpdb->get_blog_prefix($SITE) . 'local_ledger_item';
$S = $wpdb->get_blog_prefix($SITE) . 'tgs_pos_mirror';
$P = $wpdb->base_prefix . 'global_product_name';
$had_zt = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $zt));
if ($had_zt) $wpdb->query("RENAME TABLE `{$zt}` TO `{$zt}_khobak`");
$wpdb->query("CREATE TABLE `{$zt}` (id BIGINT NOT NULL AUTO_INCREMENT, zone_code VARCHAR(50) NOT NULL, zone_name VARCHAR(255) NULL, sort_order INT DEFAULT 0, is_deleted TINYINT DEFAULT 0,
    created_at DATETIME NULL, updated_at DATETIME NULL, deleted_at DATETIME NULL, user_id BIGINT NULL, PRIMARY KEY (id), UNIQUE KEY uq_zone_code (zone_code)) " . $wpdb->get_charset_collate());
foreach ([['KBH-T', 0], ['KKM-T', 0], ['KTL-T', 0], ['KCU-T', 1]] as [$c, $del]) $wpdb->insert($zt, ['zone_code' => $c, 'zone_name' => 'Kho ' . $c, 'is_deleted' => $del]);
$now = current_time('mysql');
foreach (['KHOT-SP1', 'KHOT-SP2'] as $sku) {
    $wpdb->insert($P, ['global_blog_id' => 1, 'global_product_sku' => $sku, 'global_product_name' => 'Hàng thử ' . $sku, 'global_product_unit' => 'Hộp', 'global_product_status' => '1',
        'global_product_tax' => 8, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
}
$pgs = [];
$logs = [];
$elog = ini_get('error_log');
$tmp_log = tempnam(sys_get_temp_dir(), 'kho-bh10');
ini_set('error_log', $tmp_log);

$line = function ($key, $sku, $qty, array $over = []) {
    return array_merge(['lineKey' => $key, 'sku' => $sku, 'qty' => $qty, 'unit' => 'Hộp', 'unitRatio' => 1, 'unitPrice' => 100000, 'amountBeforeTax' => 100000 * $qty, 'discount' => 0,
        'taxCode' => 'R08', 'taxAmount' => 8000 * $qty], $over);
};
$sale = function (array $lines, array $over = []) {
    return array_merge(['docNo' => 'BHT' . wp_rand(10000, 99999), 'docDate' => current_time('Y-m-d'), 'lines' => $lines, 'totals' => ['total' => 108000 * count($lines)],
        'payments' => [['methodCode' => 'TM', 'amount' => 108000 * count($lines)]], 'partner' => ['code' => '', 'name' => 'Khách lẻ']], $over);
};
$zones_of = function (array $body) { return array_map(static function ($it) { return array_key_exists('local_ledger_item_warehouse_zone', $it) ? $it['local_ledger_item_warehouse_zone'] : 'THIẾU-Ô'; }, (array) ($body['rows']['items'] ?? [])); };

try {
    switch_to_blog($SITE);
    $Z = $T::zones($SITE);
    $check('bảng phân kho của website: 3 kho đang dùng (kho đã ẩn KCU-T không tính)', $Z === ['KBH-T' => 'KBH-T', 'KKM-T' => 'KKM-T', 'KTL-T' => 'KTL-T'], $Z);
    $check('zone_of: mã của dòng có trong bảng → giữ', $T::zone_of(['warehouseCode' => 'KKM-T'], [], $Z) === 'KKM-T');
    $check('zone_of: khác hoa thường → mã như trong bảng', $T::zone_of(['warehouseCode' => 'ktl-t'], [], $Z) === 'KTL-T');
    $check('zone_of: dòng không có, phiếu có warehouseCode → mã phiếu (như kế toán toPosting)', $T::zone_of([], ['warehouseCode' => 'KBH-T'], $Z) === 'KBH-T');
    $check('zone_of: dòng thắng phiếu', $T::zone_of(['warehouseCode' => 'KKM-T'], ['warehouseCode' => 'KBH-T'], $Z) === 'KKM-T');
    $check('zone_of: không có mã → null (kho bán, như cũ)', $T::zone_of([], [], $Z) === null && $T::zone_of(['warehouseCode' => '  '], [], $Z) === null);
    $check('zone_of: mã lạ / kho đã ẩn → null', $T::zone_of(['warehouseCode' => 'KHO-LA'], [], $Z) === null && $T::zone_of(['warehouseCode' => 'KCU-T'], [], $Z) === null);
    clearstatcache();
    $log = (string) @file_get_contents($tmp_log);
    $check('mã lạ ghi nhật ký (mã kho, mã hàng, số phiếu)', strpos($log, 'KHO-LA') !== false && strpos($log, 'tgs_acc_trade_mapper') !== false, $log);

    // Phiếu bán BH10: dòng bán ghi kho bán, dòng quà KKM, dòng không ghi kho, dòng mã lạ.
    $pg = wp_generate_uuid4(); $pgs[] = $pg;
    $doc = $sale([$line('a', 'KHOT-SP1', 2, ['warehouseCode' => 'KBH-T']), $line('b', 'KHOT-SP1', 1, ['isGift' => true, 'warehouseCode' => 'KKM-T', 'amountBeforeTax' => 0, 'taxAmount' => 0]),
        $line('c', 'KHOT-SP2', 1), $line('d', 'KHOT-SP2', 1, ['warehouseCode' => 'KHO-LA'])]);
    $body = $T::sale_to_mirror($doc, ['blog_id' => $SITE, 'doc_id' => $pg, 'version' => 1, 'user_id' => 0]);
    $check('BH10 → bản sao: kho từng dòng KBH-T / KKM-T / null / null (mã lạ)', !is_wp_error($body) && $zones_of($body) === ['KBH-T', 'KKM-T', null, null], is_wp_error($body) ? $body->get_error_message() : $zones_of($body));
    $doc2 = $sale([$line('a', 'KHOT-SP1', 1), $line('b', 'KHOT-SP2', 1)], ['warehouseCode' => 'KKM-T']);
    $b2 = $T::sale_to_mirror($doc2, ['blog_id' => $SITE, 'doc_id' => wp_generate_uuid4(), 'version' => 1, 'user_id' => 0]);
    $check('BH10 phiếu ghi kho ở đầu phiếu (dòng không có) → mọi dòng KKM-T', !is_wp_error($b2) && $zones_of($b2) === ['KKM-T', 'KKM-T'], is_wp_error($b2) ? $b2->get_error_message() : $zones_of($b2));
    restore_current_blog();
    $r = TGS_Acc_Ledger_Mirror::apply($body);
    $sale_id = is_wp_error($r) ? 0 : (int) ($r['ledger_ids']['sale'] ?? 0);
    $exp_id = is_wp_error($r) ? 0 : (int) ($r['ledger_ids']['export'] ?? 0);
    $rows = $exp_id ? (array) $wpdb->get_results($wpdb->prepare("SELECT local_product_sku AS sku, local_ledger_item_gift_type AS g, local_ledger_item_warehouse_zone AS zone, quantity FROM {$I} WHERE local_ledger_id = %d ORDER BY local_ledger_item_id", $exp_id), ARRAY_A) : [];
    $check('ghi sổ website: dòng xuất mang đúng kho (KBH-T, KKM-T quà, null, null)', count($rows) === 4 && $rows[0]['zone'] === 'KBH-T' && $rows[1]['zone'] === 'KKM-T' && (int) $rows[1]['g'] === 1
        && $rows[2]['zone'] === null && $rows[3]['zone'] === null, is_wp_error($r) ? $r->get_error_message() : $rows);

    // Phiếu trả BH11: hàng lỗi về KTL.
    switch_to_blog($SITE);
    $rpg = wp_generate_uuid4(); $pgs[] = $rpg;
    $ret = $sale([$line('a', 'KHOT-SP1', 1, ['warehouseCode' => 'KTL-T']), $line('b', 'KHOT-SP1', 1, ['isGift' => true, 'warehouseCode' => 'KKM-T', 'amountBeforeTax' => 0, 'taxAmount' => 0])],
        ['docNo' => 'TLT' . wp_rand(10000, 99999), 'originalDocNo' => $doc['docNo']]);
    $rb = $T::return_to_mirror($ret, ['blog_id' => $SITE, 'doc_id' => $rpg, 'version' => 1, 'user_id' => 0, 'parent_ledger_id' => max(1, $sale_id), 'parent_code' => $doc['docNo']]);
    restore_current_blog();
    $check('BH11 → bản sao: dòng hoàn loại 3, hàng lỗi KTL-T, quà KKM-T', !is_wp_error($rb) && $zones_of($rb) === ['KTL-T', 'KKM-T'] && (string) ($rb['rows']['items'][0]['local_ledger_item_type'] ?? '') === '3',
        is_wp_error($rb) ? $rb->get_error_message() : $zones_of($rb));
    $rr = is_wp_error($rb) ? $rb : TGS_Acc_Ledger_Mirror::apply($rb);
    $rid = is_wp_error($rr) ? 0 : (int) ($rr['ledger_ids']['return'] ?? 0);
    $rz = $rid ? (array) $wpdb->get_col($wpdb->prepare("SELECT local_ledger_item_warehouse_zone FROM {$I} WHERE local_ledger_id = %d ORDER BY local_ledger_item_id", $rid)) : [];
    $check('ghi sổ website: phiếu hoàn có dòng KTL-T + KKM-T', $rz === ['KTL-T', 'KKM-T'], is_wp_error($rr) ? $rr->get_error_message() : $rz);

    // Không có bảng phân kho (website chưa có tsm / chưa đồng bộ kho) → không ghi kho, không lỗi.
    $wpdb->query("RENAME TABLE `{$zt}` TO `{$zt}_khotmp`");
    switch_to_blog($SITE);
    $b3 = $T::sale_to_mirror($sale([$line('a', 'KHOT-SP1', 1, ['warehouseCode' => 'KBH-T'])]), ['blog_id' => $SITE, 'doc_id' => wp_generate_uuid4(), 'version' => 1, 'user_id' => 0]);
    restore_current_blog();
    $wpdb->query("RENAME TABLE `{$zt}_khotmp` TO `{$zt}`");
    $check('website chưa có bảng phân kho → dòng không ghi kho (như cũ), không lỗi', !is_wp_error($b3) && $zones_of($b3) === [null], is_wp_error($b3) ? $b3->get_error_message() : $zones_of($b3));
} finally {
    if (ms_is_switched()) restore_current_blog();
    ini_set('error_log', (string) $elog);
    @unlink($tmp_log);
    foreach ($pgs as $pg) {
        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT local_ledger_id FROM {$L} WHERE local_ledger_source_id = %s", 'pg:' . $pg)));
        if ($ids) {
            $in = implode(',', $ids);
            $metas = array_filter(array_map('intval', (array) $wpdb->get_col("SELECT local_ledger_meta_id FROM {$L} WHERE local_ledger_id IN ({$in})")));
            if ($metas) $wpdb->query('DELETE FROM ' . $wpdb->get_blog_prefix($SITE) . 'local_ledger_meta WHERE local_ledger_meta_id IN (' . implode(',', $metas) . ')');
            $wpdb->query("DELETE FROM {$I} WHERE local_ledger_id IN ({$in})");
            $wpdb->query("DELETE FROM {$L} WHERE local_ledger_id IN ({$in})");
        }
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $S))) $wpdb->query($wpdb->prepare("DELETE FROM {$S} WHERE pg_id = %s", $pg));
    }
    $wpdb->query("DELETE FROM {$P} WHERE global_product_sku LIKE 'KHOT-%'");
    $wpdb->query("DROP TABLE IF EXISTS `{$zt}`");
    if ($had_zt) $wpdb->query("RENAME TABLE `{$zt}_khobak` TO `{$zt}`");
}
echo ($fail ? 'KẾT QUẢ: SAI ' : 'KẾT QUẢ: ĐẠT ') . "{$ok}/" . ($ok + $fail) . "\n";
if ($fail) exit(1);
