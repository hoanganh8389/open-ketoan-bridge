<?php
/**
 * G4b — kéo định nghĩa KM BH18 / hạn mức / kênh bán / hình thức TT về bảng WP (TGS_Acc_Masterdata_Sync). Chạy TRONG WordPress thử,
 * bridge đã nạp:
 *
 *   wp eval-file wp-content/plugins/open-ketoan-bridge/tests/masterdata-sync-wp-test.php
 *
 * Client kế toán giả trả đúng khuôn API đọc từ mã nguồn open-ketoan (core.policy.list, GET /sale-programs, pos.channel.list,
 * GET /posting/payment-methods). Tự dọn: bảng tgs_acc_md_* / hàng chờ / option về như trước khi chạy.
 */
// [2026-12-23 Nguyễn Văn Thủy] G4b — test kéo dữ liệu chủ bán hàng (đóng góp)

if (!defined('ABSPATH')) { exit(1); }
if (!preg_match('/(\.local|127\.0\.0\.1|localhost)$/i', (string) parse_url(network_site_url(), PHP_URL_HOST))) { fwrite(STDERR, "Từ chối: chỉ chạy trên WordPress thử.\n"); exit(1); }
$ok = 0; $fail = 0;
$check = function ($name, $cond, $extra = '') use (&$ok, &$fail) { if ($cond) { $ok++; echo "  ok  {$name}\n"; } else { $fail++; echo "SAI: {$name}" . ($extra !== '' ? " — {$extra}" : '') . "\n"; } };

global $wpdb;
$M = 'TGS_Acc_Masterdata_Sync';
$G = 'TGS_Acc_Master_Gate';
$tables = [];
foreach (array_keys($M::KINDS) as $k) { $tables[$k] = $M::table($k); }
$tables['history'] = $M::table('history');
$had = [];
foreach ($tables as $k => $t) { $had[$k] = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)); }
if (array_filter($had)) { fwrite(STDERR, "Bảng tgs_acc_md_* đã có dữ liệu ở môi trường này — test cần môi trường sạch.\n"); exit(1); }
$H = $G::table();
$had_hold = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $H));
$hold_max = $had_hold ? (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$H}") : 0;
$opts = [$M::DB_OPTION, $M::STATE, $M::LOCK, $G::DB_OPTION, $G::SETTINGS_OPTION, $G::SETTINGS_LOG];
$keep = [];
foreach ($opts as $o) { $keep[$o] = get_site_option($o, null); }
register_shutdown_function(function () use ($wpdb, $tables, $H, $had_hold, $hold_max, $keep) {
    foreach ($tables as $t) { $wpdb->query("DROP TABLE IF EXISTS {$t}"); }
    $had_hold ? $wpdb->query($wpdb->prepare("DELETE FROM {$H} WHERE id > %d", $hold_max)) : $wpdb->query("DROP TABLE IF EXISTS {$H}");
    foreach ($keep as $o => $v) { $v === null ? delete_site_option($o) : update_site_option($o, $v); }
});
delete_site_option($G::SETTINGS_OPTION);

// ------------------------------------------------------------------------------------------------ dữ liệu giả theo khuôn API
$promo = function ($key, $ver, array $params, array $extra = []) {
    return $extra + ['policyKey' => $key, 'policyId' => "sale.promo.price_lines@2:{$key}", 'version' => $ver, 'ruleContract' => 'sale.promo.price_lines@2', 'ownerModule' => null,
        'store' => 'inline', 'scope' => ['branchCodes' => ['GT1'], 'channels' => []], 'effectiveFrom' => '2026-12-01', 'effectiveTo' => '2026-12-31',
        'contentHash' => md5(wp_json_encode($params) . $ver), 'params' => $params];
};
$prog = function ($code, $ver, array $quotas) {
    return ['id' => '1', 'code' => $code, 'name' => "CT {$code}", 'programKind' => 'KM', 'mode' => 'gift', 'sku' => 'SUA1', 'buyQty' => 2, 'giftSku' => 'QUA1', 'giftQty' => 1,
        'discountPct' => null, 'discountAmount' => null, 'salePrice' => null, 'validFrom' => '2026-12-01', 'validTo' => '2026-12-31', 'isActive' => true, 'state' => 'running',
        'version' => $ver, 'contentHash' => "h{$ver}", 'quotas' => $quotas, 'policyRef' => ['key' => $code, 'version' => $ver, 'hash' => "h{$ver}"]];
};
$q = function ($br, $qty, $used = 0) { return ['branchCode' => $br, 'quotaQty' => $qty, 'usedQty' => $used, 'remaining' => max(0, $qty - $used)]; };
$ch = function ($code, $name, $kind = 'offline') { return ['code' => $code, 'name' => $name, 'kind' => $kind, 'sortOrder' => 1, 'active' => true, 'used' => false, 'seeded' => true, 'updatedAt' => '2026-12-01T00:00:00Z', 'updatedByName' => '']; };
$pm = function ($code, $name, $rate = null) { return ['code' => $code, 'name' => $name, 'accountCode' => '1111', 'bankAccountCode' => null, 'isReceivable' => false, 'isActive' => true, 'note' => null, 'sortOrder' => 1, 'discountRate' => $rate, 'partnerCode' => null]; };

$F = [
    'promotion' => [$promo('KM-A', 1, ['lines' => [['sku' => 'SUA1', 'price' => 100000]]]), $promo('KM-B', 3, ['lines' => [['sku' => 'SUA2', 'price' => 50000]]])],
    'quota' => [$prog('CT1', 1, [$q('GT1', 100, 5), $q('GT2', 50)])],
    'channel' => [$ch('TAI_QUAY', 'Tại quầy'), $ch('ZALO', 'Zalo', 'online')],
    'payment_method' => [$pm('TM', 'Tiền mặt'), $pm('CK', 'Chuyển khoản', 0)],
    'err' => [],
];
$api = new class($F) {
    public $f; public $calls = [];
    public function __construct(&$f) { $this->f = &$f; }
    public function ready() { return true; }
    public function get($path, array $q = []) {
        $this->calls[] = $path;
        $kind = ['/api/v1/policies' => 'promotion', '/api/v1/sale-programs' => 'quota', '/api/v1/m/pos/channels' => 'channel', '/api/v1/posting/payment-methods' => 'payment_method'][$path] ?? '';
        if (in_array($kind, $this->f['err'], true)) { return new WP_Error('http_500', 'Kế toán lỗi'); }
        $items = $this->f[$kind];
        if ($kind === 'promotion') { return ['data' => ['asOf' => '2026-12-23', 'etag' => md5(wp_json_encode($items)), 'items' => $items]]; }
        if ($kind === 'channel') { return ['data' => ['defaultCode' => 'TAI_QUAY', 'items' => $items]]; }
        return ['data' => $items];
    }
};
$run = function (array $o = []) use ($M, $api) { return (new $M())->run($o + ['api' => $api]); };
$row = function ($kind, $code) use ($wpdb, $tables) { return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$tables[$kind]} WHERE source = 'ketoan' AND source_code = %s", $code), ARRAY_A); };
$hist = function ($kind = null) use ($wpdb, $tables) { return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tables['history']}" . ($kind ? $wpdb->prepare(' WHERE kind = %s', $kind) : '')); };
$holds = function ($kind, $status = 'pending') use ($wpdb, $H) { return (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM {$H} WHERE kind = %s AND status = %s ORDER BY id", $kind, $status), ARRAY_A); };

// ------------------------------------------------------------------------------------------------ 1. bảng + migration
$check('mặc định: ô kéo dữ liệu chủ BẬT', $M::enabled());
$M::maybe_install();
$check('tạo đủ 5 bảng (4 loại + lịch sử), cấp mạng (base_prefix)', count(array_filter(array_map(function ($t) use ($wpdb) { return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)); }, $tables))) === 5 && strpos($tables['promotion'], $wpdb->base_prefix) === 0);
$cols = $wpdb->get_col("SHOW COLUMNS FROM {$tables['channel']}");
$check('bảng có nguồn, mã gốc, phiên bản, băm, updated_at', !array_diff(['source', 'source_code', 'version', 'content_hash', 'updated_at', 'is_deleted', 'payload'], $cols));
$check('không dùng bảng plugin cũ wp_global_selling_policy*', !preg_grep('/selling_policy/', $tables));

// ------------------------------------------------------------------------------------------------ 2. ghi mới
$r = $run();
$check('lượt đầu: thêm 2 KM, 2 hạn mức, 2 kênh, 2 hình thức TT', !is_wp_error($r) && $r['promotion']['insert'] === 2 && $r['quota']['insert'] === 2 && $r['channel']['insert'] === 2 && $r['payment_method']['insert'] === 2, wp_json_encode($r));
$a = $row('promotion', 'KM-A');
$check('KM-A: nguồn ketoan, phiên bản = version kế toán (1), rule contract, phạm vi, params trong payload', $a && $a['source'] === 'ketoan' && (int) $a['version'] === 1 && $a['rule_contract'] === 'sale.promo.price_lines@2' && json_decode($a['branch_codes'], true) === ['GT1'] && json_decode($a['payload'], true)['params']['lines'][0]['price'] === 100000);
$check('KM-B giữ phiên bản kế toán 3', (int) $row('promotion', 'KM-B')['version'] === 3);
$qr = $row('quota', 'CT1|GT1');
$check('hạn mức CT1|GT1: 100, đã dùng 5, phiên bản 1, bản chương trình 1', $qr && (float) $qr['quota_qty'] === 100.0 && (float) $qr['used_qty'] === 5.0 && (int) $qr['version'] === 1 && (int) $qr['program_version'] === 1);
$check('kênh ZALO online; TAI_QUAY là kênh mặc định', $row('channel', 'ZALO')['channel_kind'] === 'online' && (int) $row('channel', 'TAI_QUAY')['is_default'] === 1);
$check('hình thức CK: tỉ lệ chiết khấu 0, đang dùng', $row('payment_method', 'CK')['discount_rate'] !== null && (float) $row('payment_method', 'CK')['discount_rate'] === 0.0 && (int) $row('payment_method', 'CK')['is_active'] === 1);
$check('lịch sử: 8 dòng insert', $hist() === 8);

// ------------------------------------------------------------------------------------------------ 3. idempotent
$h0 = $hist();
$r = $run();
$check('kéo lại cùng dữ liệu: chính sách bỏ qua theo etag, loại khác "giống", không ghi lịch sử', $r['promotion']['skipped'] === 'etag' && $r['quota']['same'] === 2 && $r['channel']['same'] === 2 && $r['payment_method']['same'] === 2 && $hist() === $h0, wp_json_encode($r));
$r = $run(['full' => true]);
$check('kéo lại toàn bộ (bỏ etag): 2 KM giống, không ghi', $r['promotion']['same'] === 2 && $r['promotion']['update'] === 0 && $hist() === $h0);

// ------------------------------------------------------------------------------------------------ 4. đổi phiên bản
$F['promotion'][0] = $promo('KM-A', 2, ['lines' => [['sku' => 'SUA1', 'price' => 90000]]]);
$F['channel'][1]['name'] = 'Zalo OA';
$F['quota'][0]['quotas'][0]['usedQty'] = 9;          // chỉ số đã dùng đổi
$F['quota'][0]['quotas'][1]['quotaQty'] = 80;        // hạn mức đổi
$r = $run();
$a = $row('promotion', 'KM-A');
$check('KM-A bản 2: phiên bản 2, giá mới trong payload', (int) $a['version'] === 2 && json_decode($a['payload'], true)['params']['lines'][0]['price'] === 90000);
$check('lịch sử giữ cả bản 1 và bản 2 của KM-A', (int) $wpdb->get_var("SELECT COUNT(DISTINCT version) FROM {$tables['history']} WHERE kind = 'promotion' AND source_code = 'KM-A'") === 2);
$check('kênh đổi tên → phiên bản tự tăng lên 2', (int) $row('channel', 'ZALO')['version'] === 2 && $row('channel', 'ZALO')['name'] === 'Zalo OA');
$check('hạn mức: chỉ "đã dùng" đổi → cập nhật, KHÔNG lên phiên bản', (float) $row('quota', 'CT1|GT1')['used_qty'] === 9.0 && (int) $row('quota', 'CT1|GT1')['version'] === 1);
$check('hạn mức: số hạn mức đổi → phiên bản 2', (float) $row('quota', 'CT1|GT2')['quota_qty'] === 80.0 && (int) $row('quota', 'CT1|GT2')['version'] === 2);

// ------------------------------------------------------------------------------------------------ 5. xoá mềm
array_pop($F['promotion']); // KM-B hết hiệu lực / ngừng
$r = $run();
$b = $row('promotion', 'KM-B');
$check('KM-B không còn ở kế toán → xoá mềm (dòng còn, is_deleted = 1), lịch sử delete', $b && (int) $b['is_deleted'] === 1 && $r['promotion']['delete'] === 1 && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tables['history']} WHERE source_code = 'KM-B' AND change_type = 'delete'") === 1);
$F['promotion'][] = $promo('KM-B', 3, ['lines' => [['sku' => 'SUA2', 'price' => 50000]]]);
$run();
$check('KM-B quay lại cùng nội dung → hết xoá mềm, giữ phiên bản 3', (int) $row('promotion', 'KM-B')['is_deleted'] === 0 && (int) $row('promotion', 'KM-B')['version'] === 3);

// ------------------------------------------------------------------------------------------------ 6. dữ liệu hỏng → hàng chờ, giữ bản cũ
$F['promotion'][0] = $promo('KM-A', 4, [], ['params' => null, 'problem' => 'nội dung không đúng khuôn của Rule Contract']);
$F['promotion'][] = $promo('KM-C', 1, ['x' => 1], ['effectiveTo' => '2026-11-01']); // ngày kết thúc trước ngày bắt đầu
$F['channel'][] = $ch('FB', 'Facebook', 'mxh');
$F['payment_method'][] = $pm('THE', 'Thẻ', 150);
$F['quota'][0]['quotas'][] = $q('GT3', -5);
$r = $run();
$check('KM-A bản hỏng: giữ bản 2, hàng chờ def-invalid (không duyệt được)', (int) $row('promotion', 'KM-A')['version'] === 2 && ($hp = array_values(array_filter($holds('promotion'), static function ($x) { return $x['ref_key'] === 'KM-A'; }))) && $hp[0]['rule'] === 'def-invalid' && (int) $hp[0]['approvable'] === 0);
$check('KM-C ngày sai: không thêm, vào hàng chờ', !$row('promotion', 'KM-C') && count(array_filter($holds('promotion'), static function ($x) { return $x['ref_key'] === 'KM-C'; })) === 1);
$check('kênh loại lạ / hình thức chiết khấu 150 % / hạn mức âm: không thêm, vào hàng chờ', !$row('channel', 'FB') && !$row('payment_method', 'THE') && !$row('quota', 'CT1|GT3') && count($holds('channel')) === 1 && count($holds('payment_method')) === 1 && count($holds('quota')) === 1);
$check('mục hỏng KHÔNG bị coi là biến mất (KM-A không xoá mềm)', (int) $row('promotion', 'KM-A')['is_deleted'] === 0);
$bad = $G::approve((int) $hp[0]['id'], 1);
$check('duyệt định nghĩa hỏng → từ chối', is_wp_error($bad));
$n = count($holds('promotion'));
$run(['full' => true]);
$check('kéo lại cùng dữ liệu hỏng: không thêm dòng chờ', count($holds('promotion')) === $n);

// ------------------------------------------------------------------------------------------------ 7. phiên bản lùi / cùng bản khác nội dung
$F['promotion'] = [
    $promo('KM-A', 1, ['lines' => [['sku' => 'SUA1', 'price' => 1]]]),   // lùi từ bản 2 về bản 1
    $promo('KM-B', 3, ['lines' => [['sku' => 'SUA2', 'price' => 1]]]),   // vẫn bản 3 nhưng nội dung khác
];
$run();
$hb = array_values(array_filter($holds('promotion'), static function ($x) { return $x['rule'] === 'version-back'; }));
$hr = array_values(array_filter($holds('promotion'), static function ($x) { return $x['rule'] === 'version-reuse'; }));
$check('KM-A bản 1 (lùi từ 2): giữ bản 2, chờ duyệt version-back; dòng def-invalid cũ bị thay', (int) $row('promotion', 'KM-A')['version'] === 2 && count($hb) === 1 && (int) $hb[0]['approvable'] === 1 && !array_filter($holds('promotion'), static function ($x) { return $x['rule'] === 'def-invalid' && $x['ref_key'] === 'KM-A'; }));
$check('KM-B bản 3 nội dung khác: giữ, chờ duyệt version-reuse', json_decode($row('promotion', 'KM-B')['payload'], true)['params']['lines'][0]['price'] === 50000 && count($hr) === 1);
$ap = $G::approve((int) $hb[0]['id'], 1);
$check('duyệt version-back → ghi bản 1 của kế toán', !is_wp_error($ap) && (int) $row('promotion', 'KM-A')['version'] === 1 && json_decode($row('promotion', 'KM-A')['payload'], true)['params']['lines'][0]['price'] === 1);
$G::ignore((int) $hr[0]['id'], 1);
$run(['full' => true]);
$check('bỏ qua version-reuse → kéo lại vẫn không ghi', json_decode($row('promotion', 'KM-B')['payload'], true)['params']['lines'][0]['price'] === 50000);

// ------------------------------------------------------------------------------------------------ 8. biến mất hàng loạt
$G::save_settings(['mass_stop_sale' => 2], 1);
$keep_ch = $F['channel'];
$F['channel'] = [];
$r = $run();
$check('kênh trả về rỗng (2 kênh biến mất ≥ ngưỡng 2) → không xoá, 2 dòng chờ mass-delete', (int) $row('channel', 'ZALO')['is_deleted'] === 0 && (int) $row('channel', 'TAI_QUAY')['is_deleted'] === 0 && count(array_filter($holds('channel'), static function ($x) { return $x['rule'] === 'mass-delete'; })) === 2, wp_json_encode($r['channel']));
$F['channel'] = $keep_ch;
$G::save_settings(['mass_stop_sale' => 50], 1);
$run();
$check('kênh quay lại → dòng chờ mass-delete thành bị thay', !array_filter($holds('channel'), static function ($x) { return $x['rule'] === 'mass-delete'; }));

// ------------------------------------------------------------------------------------------------ 9. lỗi API một loại / khuôn sai
$F['err'] = ['channel'];
$F['payment_method'][0]['name'] = 'Tiền mặt (quầy)';
$r = $run();
$check('API kênh lỗi → bảng kênh giữ nguyên, ghi lỗi; loại khác vẫn chạy', ($r['channel']['error'] ?? '') === 'http_500' && $row('channel', 'ZALO')['name'] === 'Zalo OA' && $row('payment_method', 'TM')['name'] === 'Tiền mặt (quầy)' && ($M::state()['channel']['error'] ?? '') === 'http_500');
$F['err'] = [];
$F['payment_method'] = ['khong' => 'phai danh sach'];
$r = $run();
$check('khuôn sai hẳn (không phải danh sách) → không đụng bảng, báo shape', ($r['payment_method']['error'] ?? '') === 'shape' && (int) $row('payment_method', 'TM')['is_deleted'] === 0);
$F['payment_method'] = [$pm('TM', 'Tiền mặt (quầy)'), $pm('CK', 'Chuyển khoản', 0)];

// ------------------------------------------------------------------------------------------------ 10. thử (dry) + công tắc lịch
$F['channel'][] = $ch('SHOPEE', 'Shopee', 'online');
$h0 = $hist();
$r = $run(['dry' => true]);
$check('chạy thử: đếm 1 kênh mới, không ghi bảng, không ghi lịch sử', $r['channel']['insert'] === 1 && !$row('channel', 'SHOPEE') && $hist() === $h0);
$G::save_settings(['pull_masterdata' => '0'], 1);
$st = $M::state();
$nc = count($api->calls);
$cr = $M::cron($api);
$check('tắt ô kéo dữ liệu chủ → lịch không chạy (không gọi kế toán, không ghi)', $cr === false && !$M::enabled() && count($api->calls) === $nc && $M::state() === $st && !$row('channel', 'SHOPEE'));
$G::save_settings(['pull_masterdata' => '1'], 1);
$cr = $M::cron($api);
$check('bật lại → lịch chạy, kênh SHOPEE vào bảng', is_array($cr) && $row('channel', 'SHOPEE') && count($api->calls) > $nc);
$check('do_action không truyền client, chưa cấu hình kế toán → không chạy, không lỗi', TGS_Acc_Config::ready() || $M::cron('') === false);
$check('lịch gắn vào cron kéo danh mục sẵn có (ưu tiên 20)', has_action(TGS_Acc_Catalog_Sync::CRON, [$M, 'cron']) === 20);

// ------------------------------------------------------------------------------------------------ 11. migration chạy lại không mất dữ liệu
$n = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tables['promotion']}");
delete_site_option($M::DB_OPTION);
$M::maybe_install();
$check('migration chạy lại (dbDelta) không mất dữ liệu', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tables['promotion']}") === $n && $n > 0);

echo ($fail ? 'KẾT QUẢ: SAI ' : 'KẾT QUẢ: ĐẠT ') . "{$ok}/" . ($ok + $fail) . "\n";
