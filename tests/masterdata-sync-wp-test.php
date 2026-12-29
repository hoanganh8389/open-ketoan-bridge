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
$ch = function ($code, $name, $kind = 'offline') { return ['code' => $code, 'name' => $name, 'kind' => $kind, 'sortOrder' => 1, 'active' => true, 'used' => false, 'seeded' => true, 'updatedAt' => '2026-12-01T00:00:00Z', 'updatedByName' => 'Kế toán A']; };
$pm = function ($code, $name, $rate = null) { return ['code' => $code, 'name' => $name, 'accountCode' => '1111', 'bankAccountCode' => null, 'isReceivable' => false, 'isActive' => true, 'note' => null, 'sortOrder' => 1, 'discountRate' => $rate, 'partnerCode' => null]; };

$F = [
    'promotion' => [$promo('KM-A', 1, ['lines' => [['sku' => 'SUA1', 'price' => 100000]]]), $promo('KM-B', 3, ['lines' => [['sku' => 'SUA2', 'price' => 50000]]])],
    'quota' => [$prog('CT1', 1, [$q('GT1', 100, 5), $q('GT2', 50)])],
    'channel' => [$ch('TAI_QUAY', 'Tại quầy'), $ch('ZALO', 'Zalo', 'online')],
    'payment_method' => [$pm('TM', 'Tiền mặt'), $pm('CK', 'Chuyển khoản', 0)],
    'promotion_ahead' => [], // core.policy.list tại ?at = hôm nay + N ngày (câu 1, 23/12)
    'ss' => null,            // cài đặt bán hàng (tenant / admin/settings / gift-warehouse); null = khoá không đọc được (403)
    'err' => [],
];
$api = new class($F) {
    public $f; public $calls = []; public $queries = [];
    public function __construct(&$f) { $this->f = &$f; }
    public function ready() { return true; }
    public function get($path, array $q = []) {
        $this->calls[] = $path;
        $this->queries[] = [$path, $q];
        $kind = ['/api/v1/policies' => 'promotion', '/api/v1/sale-programs' => 'quota', '/api/v1/m/pos/channels' => 'channel', '/api/v1/posting/payment-methods' => 'payment_method'][$path] ?? '';
        if ($kind === 'promotion' && isset($q['at'])) { $kind = 'promotion_ahead'; }
        if ($path === '/api/v1/tenant') { return $this->f['ss'] === null ? new WP_Error('http_403', 'Không có quyền') : ['data' => ['id' => '01TEN', 'code' => $this->f['ss']['tenant'], 'name' => 'Công ty']]; }
        // lệnh hẹp pos.settings.read: kế toán mới trả đúng các khoá an toàn; ss_read_404 = kế toán cũ chưa có lệnh, ss_read_403 = khoá chưa được cấp quyền hẹp
        if ($path === '/api/v1/m/pos/sale-settings') {
            if (in_array('ss_read_404', $this->f['err'], true)) { return new WP_Error('NOT_FOUND', 'Không có đường này', ['status' => 404]); }
            if (in_array('ss_read_403', $this->f['err'], true)) { return new WP_Error('FORBIDDEN', 'Thiếu quyền pos:settings-read', ['status' => 403]); }
            if (in_array('ss_read_500', $this->f['err'], true)) { return new WP_Error('http_500', 'Kế toán lỗi'); }
            $safe = array_flip(['returnDays', 'returnDaysByShop', 'returnCrossShop', 'returnCrossShopOffShops', 'featureCustomerEdit', 'featureStockOthers', 'featureManualPromoAll',
                'featureSellOnCredit', 'featureOnlineOrders', 'featureInvoiceHold', 'featureShipCollect']);
            return ['data' => ['values' => array_intersect_key($this->f['ss']['pos']['values'], $safe), 'keys' => array_intersect_key($this->f['ss']['pos']['keys'], $safe)]];
        }
        if ($path === '/api/v1/m/pos/admin/settings') { return in_array('ss_pos', $this->f['err'], true) ? new WP_Error('http_403', 'Thiếu quyền pos:report') : ['data' => $this->f['ss']['pos']]; }
        if ($path === '/api/v1/m/pos/gift-warehouse') {
            $b = (string) ($q['branch'] ?? '');
            if (in_array('gift:' . $b, $this->f['err'], true)) { return new WP_Error('http_500', 'Kế toán lỗi'); }
            return ['data' => $this->f['ss']['gift'][$b] ?? ['branch' => $b, 'saleWarehouse' => 'KBH-' . $b, 'giftWarehouse' => null, 'issue' => null]];
        }
        if (in_array($kind, $this->f['err'], true)) { return new WP_Error('http_500', 'Kế toán lỗi'); }
        $items = $this->f[$kind];
        if ($kind === 'promotion' || $kind === 'promotion_ahead') { return ['data' => ['asOf' => '2026-12-23', 'etag' => md5(wp_json_encode($items)), 'items' => $items]]; }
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
$check('tạo đủ 6 bảng (5 loại + lịch sử), cấp mạng (base_prefix)', count(array_filter(array_map(function ($t) use ($wpdb) { return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)); }, $tables))) === 6 && strpos($tables['promotion'], $wpdb->base_prefix) === 0);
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
$z = $row('channel', 'ZALO');
$check('câu 4: kênh có cột riêng used / seeded / updated_by_name, điền từ API', (int) $z['used'] === 0 && (int) $z['seeded'] === 1 && $z['updated_by_name'] === 'Kế toán A' && $z['source_updated_at'] === '2026-12-01T00:00:00Z');
$pq = array_values(array_filter($api->queries, static function ($x) { return $x[0] === '/api/v1/policies'; }));
$check('câu 1: chính sách gọi 2 lần — hôm nay (không at) và at = hôm nay + 30 ngày', count($pq) === 2 && !isset($pq[0][1]['at']) && ($pq[1][1]['at'] ?? '') === $M::ahead_day(30) && $M::ahead_day(30) === gmdate('Y-m-d', current_time('timestamp') + 30 * DAY_IN_SECONDS));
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
$F['err'] = ['promotion_ahead'];
$r = $run(['kinds' => ['promotion'], 'full' => true]);
$check('câu 1: lượt gọi mốc trước lỗi → cả loại KM báo lỗi, bảng KM giữ nguyên (không xoá mềm nhầm)', ($r['promotion']['error'] ?? '') === 'ahead:http_500' && $r['promotion']['delete'] === 0);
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


// ------------------------------------------------------------------------------------------------ 12. câu 1: kéo trước KM sắp chạy
$h_before = $hist();
$F['promotion_ahead'] = [
    $promo('KM-A', 9, ['lines' => [['sku' => 'SUA1', 'price' => 7]]]),                                        // bản tương lai của mã đang chạy → bỏ, giữ bản hôm nay
    $promo('KM-F', 1, ['lines' => [['sku' => 'SUA3', 'price' => 20000]]], ['effectiveFrom' => '2027-01-10', 'effectiveTo' => '2027-01-31']),
];
$r = $run();
$f = $row('promotion', 'KM-F');
$check('KM sắp chạy (chỉ có ở mốc +30 ngày) → thêm, upcoming = 1, có ngày hiệu lực', $f && (int) $f['upcoming'] === 1 && $f['effective_from'] === '2027-01-10' && $f['effective_to'] === '2027-01-31' && (int) $f['is_deleted'] === 0);
$check('mã đang chạy hôm nay: giữ bản hôm nay (không lấy bản 9 của mốc trước), upcoming = 0', (int) $row('promotion', 'KM-A')['version'] === 1 && (int) $row('promotion', 'KM-A')['upcoming'] === 0);
$r = $run();
$check('kéo lại (2 etag không đổi) → bỏ qua', ($r['promotion']['skipped'] ?? '') === 'etag');
$F['promotion'] = [$promo('KM-A', 1, ['lines' => [['sku' => 'SUA1', 'price' => 1]]])]; // KM-B hết hạn: không còn ở hôm nay, không có ở mốc trước
$F['promotion_ahead'] = [$F['promotion_ahead'][1]];
$r = $run();
$check('KM hết hạn (KM-B) → xoá mềm; KM chưa tới ngày (KM-F) → KHÔNG xoá mềm', (int) $row('promotion', 'KM-B')['is_deleted'] === 1 && (int) $row('promotion', 'KM-F')['is_deleted'] === 0);
$hf = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tables['history']} WHERE source_code = 'KM-F'");
$F['promotion'][] = $F['promotion_ahead'][0]; // KM-F tới ngày: có ở danh sách hôm nay, cùng bản, cùng nội dung
$F['promotion_ahead'] = [];
$r = $run();
$check('KM-F tới ngày → upcoming về 0, không lên phiên bản, không thêm lịch sử', (int) $row('promotion', 'KM-F')['upcoming'] === 0 && (int) $row('promotion', 'KM-F')['version'] === 1 && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tables['history']} WHERE source_code = 'KM-F'") === $hf);
$check('số ngày kéo trước: ngoài 0–365 → từ chối 422', is_wp_error($e = $G::save_settings(['promo_lookahead_days' => 400], 1)) && ($e->get_error_data()['status'] ?? 0) === 422 && $G::setting('promo_lookahead_days') === 30);
$G::save_settings(['promo_lookahead_days' => 7], 1);
$n0 = count($api->queries);
$run(['full' => true, 'kinds' => ['promotion']]);
$pq = array_slice($api->queries, $n0);
$check('số ngày = 7 → mốc trước là hôm nay + 7 ngày (có hiệu lực ngay lượt kế)', count($pq) === 2 && ($pq[1][1]['at'] ?? '') === $M::ahead_day(7));
$G::save_settings(['promo_lookahead_days' => 0], 1);
$n0 = count($api->queries);
$run(['full' => true, 'kinds' => ['promotion']]);
$check('số ngày = 0 → chỉ gọi KM hiệu lực hôm nay (1 lần, không at)', count($api->queries) - $n0 === 1 && !isset($api->queries[$n0][1]['at']));
$G::save_settings(['promo_lookahead_days' => 30], 1);
$check('nhật ký đổi ngưỡng ghi đổi số ngày kéo trước', isset($G::settings_log()[0]['changed']['promo_lookahead_days']));

// ------------------------------------------------------------------------------------------------ 13. câu 3: duyệt → thêm dòng lịch sử
$ap = $wpdb->get_row("SELECT * FROM {$tables['history']} WHERE change_type = 'approve' AND kind = 'promotion' AND source_code = 'KM-A'", ARRAY_A);
$pl = $ap ? json_decode($ap['payload'], true) : [];
$check('duyệt version-back (mục 7) → lịch sử approve: mã dòng chờ, người duyệt, lúc duyệt, cũ bản 2 → mới bản 1', $ap && (int) $ap['hold_id'] === (int) $hb[0]['id'] && (int) $ap['actor_id'] === 1 && $ap['actor_login'] !== '' && $ap['created_at'] !== null
    && (int) $ap['version'] === 1 && (int) $pl['old']['version'] === 2 && (int) $pl['new']['version'] === 1 && $pl['rule'] === 'version-back', wp_json_encode($ap));
$check('bỏ qua (version-reuse) → không ghi lịch sử approve', (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$tables['history']} WHERE change_type = 'approve' AND hold_id = %d", (int) $hr[0]['id'])) === 0);
// G4a dùng chung đường duyệt: một dòng chờ tắt bán của bảng mặt hàng tsm.
$PT = $wpdb->base_prefix . 'global_product_name';
$now = current_time('mysql');
$wpdb->insert($PT, ['global_product_sku' => 'G4B-APR', 'global_product_name' => 'Mã thử duyệt G4b', 'global_product_unit' => 'Hộp', 'global_product_status' => '1', 'global_product_tax' => 8, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
register_shutdown_function(function () use ($wpdb, $PT) { $wpdb->query("DELETE FROM {$PT} WHERE global_product_sku = 'G4B-APR'"); });
(new $G())->hold('product', 'G4B-APR', 'G4B-APR', 'sale_status', $G::R_MASS_STOP, ['global_product_status' => '1'], ['global_product_status' => '0'],
    ['table' => 'global_product_name', 'where' => ['global_product_sku' => 'G4B-APR'], 'set' => ['global_product_status' => '0']]);
$hid = (int) $wpdb->get_var("SELECT id FROM {$H} WHERE ref_key = 'G4B-APR' AND status = 'pending'");
$G::approve($hid, 1);
$ap = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$tables['history']} WHERE change_type = 'approve' AND hold_id = %d", $hid), ARRAY_A);
$pl = $ap ? json_decode($ap['payload'], true) : [];
$check('duyệt hàng chờ G4a (tắt bán, bảng tsm) → cũng ghi lịch sử: mã G4B-APR, trạng thái 1 → 0, người duyệt', $ap && $ap['kind'] === 'product' && $ap['source_code'] === 'G4B-APR' && (string) $pl['old']['global_product_status'] === '1'
    && (string) $pl['new']['global_product_status'] === '0' && (int) $ap['actor_id'] === 1 && (string) $wpdb->get_var("SELECT global_product_status FROM {$PT} WHERE global_product_sku = 'G4B-APR'") === '0', wp_json_encode($ap));

// ------------------------------------------------------------------------------------------------ 14. câu 4: cột phụ của kênh
$v0 = (int) $row('channel', 'ZALO')['version'];
$hc = $hist('channel');
foreach ($F['channel'] as &$c) { if (($c['code'] ?? '') === 'ZALO') { $c['used'] = true; $c['updatedByName'] = 'Kế toán B'; $c['updatedAt'] = '2026-12-22T08:00:00Z'; } }
unset($c);
$run();
$z = $row('channel', 'ZALO');
$check('kênh đã dùng / người sửa đổi → cập nhật cột, KHÔNG lên phiên bản, không thêm lịch sử', (int) $z['used'] === 1 && $z['updated_by_name'] === 'Kế toán B' && $z['source_updated_at'] === '2026-12-22T08:00:00Z' && (int) $z['version'] === $v0 && $hist('channel') === $hc);
// Bảng dựng ở bản 1 (chưa có cột mới) → migration bản 2 thêm cột, không mất dòng; lượt kéo kế điền lại từ API.
$nch = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tables['channel']}");
$nh = $hist();
$wpdb->query("ALTER TABLE {$tables['channel']} DROP COLUMN used, DROP COLUMN seeded, DROP COLUMN updated_by_name");
$wpdb->query("ALTER TABLE {$tables['promotion']} DROP COLUMN upcoming");
$wpdb->query("ALTER TABLE {$tables['history']} DROP INDEX hold_id, DROP COLUMN hold_id, DROP COLUMN actor_id, DROP COLUMN actor_login");
update_site_option($M::DB_OPTION, '1');
$M::maybe_install();
$cc = $wpdb->get_col("SHOW COLUMNS FROM {$tables['channel']}");
$hcols = $wpdb->get_col("SHOW COLUMNS FROM {$tables['history']}");
$check('migration bản 1 → 2: thêm lại cột kênh / KM / lịch sử, không mất dòng', !array_diff(['used', 'seeded', 'updated_by_name'], $cc) && !array_diff(['hold_id', 'actor_id', 'actor_login'], $hcols)
    && in_array('upcoming', $wpdb->get_col("SHOW COLUMNS FROM {$tables['promotion']}"), true) && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tables['channel']}") === $nch && $hist() === $nh && get_site_option($M::DB_OPTION) === $M::DB_VERSION);
$run();
$z = $row('channel', 'ZALO');
$check('sau migration: lượt kéo điền cột kênh từ API, giữ phiên bản', (int) $z['used'] === 1 && (int) $z['seeded'] === 1 && $z['updated_by_name'] === 'Kế toán B' && (int) $z['version'] === $v0);


// ------------------------------------------------------------------------------------------------ 15. cài đặt bán hàng BH17 (chốt 23/12)
add_filter('tgs_acc_md_branches', $brf = static function () use (&$BR) { return $BR; });
$BR = ['GT1', 'GT2'];
// Khuôn pos.admin.settings: { values: posSettings (modules/pos/api/settings.ts POS_SETTING_DEFAULTS), keys: POS_SETTING_KEYS }
$posv = ['returnDays' => 3, 'requireOpenShift' => false, 'shiftScope' => 'branch', 'cashDiffAlert' => 0, 'cashDiffJournal' => true, 'cashShortReason' => 'POS-THIEU-KET',
    'cashOverReason' => 'POS-THUA-KET', 'returnBadWarehouses' => [], 'giftWarehouses' => ['GT1=KKM-GT1'], 'returnDaysByShop' => ['GT2=7'], 'returnCrossShop' => true,
    'returnCrossShopOffShops' => ['GT2'], 'featureCustomerEdit' => false, 'featureStockOthers' => true, 'featureManualPromoAll' => false, 'featureSellOnCredit' => true,
    'featureOnlineOrders' => false, 'featureInvoiceHold' => false, 'featureShipCollect' => false, 'expiryPushPct' => 30, 'transferReserveDays' => 5, 'billZMode' => 'gift_only',
    'postingMode' => 'chot-ngay', 'postingNowShops' => []];
$F['ss'] = ['tenant' => 'TGS', 'pos' => ['values' => $posv, 'keys' => ['returnDays' => 'bizcity.pos.return_days']], 'gift' => [
    'GT1' => ['branch' => 'GT1', 'saleWarehouse' => 'KBH-GT1', 'giftWarehouse' => 'KKM-GT1', 'issue' => null],
    'GT2' => ['branch' => 'GT2', 'saleWarehouse' => 'KBH-GT2', 'giftWarehouse' => null, 'issue' => 'Cửa hàng chưa khai kho quà'],
]];
$ss = function ($code) use ($row) { return $row('sale_setting', $code); };
$r = $run(['kinds' => ['sale_setting']]);
$t = $ss('TGS|pos');
$check('cài đặt bán hàng: thêm 1 dòng cả tenant + 2 dòng chi nhánh (kho quà)', ($r['sale_setting']['insert'] ?? 0) === 3, wp_json_encode($r));
$check('kế toán có lệnh hẹp: đọc /sale-settings, KHÔNG gọi admin/settings', ($r['sale_setting']['settings_via'] ?? '') === 'sale-settings'
    && in_array('/api/v1/m/pos/sale-settings', $api->calls, true) && !in_array('/api/v1/m/pos/admin/settings', $api->calls, true));
$check('dòng tenant: tenant_ref TGS, scope tenant, hạn trả 3, nhận trả khác shop, công tắc tính năng (bán nợ, xem tồn shop khác bật)', $t && $t['tenant_ref'] === 'TGS' && $t['scope_type'] === 'tenant' && $t['branch_code'] === ''
    && (int) $t['return_days'] === 3 && (int) $t['return_cross_shop'] === 1 && json_decode($t['features'], true) === ['customerEdit' => false, 'stockOthers' => true, 'manualPromoAll' => false, 'sellOnCredit' => true, 'onlineOrders' => false, 'invoiceHold' => false, 'shipCollect' => false]
    && (int) $t['version'] === 1 && $t['source'] === 'ketoan');
$g1 = $ss('TGS|gift:GT1'); $g2 = $ss('TGS|gift:GT2');
$check('dòng chi nhánh: GT1 kho quà KKM-GT1; GT2 chưa khai (gift null, có lý do)', $g1 && $g1['scope_type'] === 'branch' && $g1['branch_code'] === 'GT1' && $g1['gift_warehouse'] === 'KKM-GT1' && $g1['sale_warehouse'] === 'KBH-GT1'
    && $g2 && $g2['gift_warehouse'] === null && $g2['gift_issue'] === 'Cửa hàng chưa khai kho quà');
$p1 = $M::return_policy('GT1', 'TGS'); $p2 = $M::return_policy('GT2', 'TGS');
$check('chính sách trả hàng theo chi nhánh (đúng luật bootstrap): GT1 3 ngày, trả khác shop; GT2 7 ngày, chỉ cùng shop', $p1['days'] === 3 && $p1['crossShop'] === 'same_tax_code' && $p2['days'] === 7 && $p2['crossShop'] === 'same_shop', wp_json_encode([$p1, $p2]));
$h0 = $hist('sale_setting');
$r = $run(['kinds' => ['sale_setting']]);
$check('kéo lại cùng dữ liệu → 3 giống, không ghi lịch sử', $r['sale_setting']['same'] === 3 && $hist('sale_setting') === $h0);
$pl = json_decode($t['payload'], true);
$check('chỉ giữ khoá an toàn (hạn trả, shop, công tắc): không lý do két, kho, chế độ ghi sổ, bill Z', isset($pl['values']['returnDays'], $pl['values']['returnDaysByShop'], $pl['values']['featureSellOnCredit'])
    && !array_intersect(['cashShortReason', 'cashOverReason', 'giftWarehouses', 'returnBadWarehouses', 'billZMode', 'postingMode', 'postingNowShops', 'cashDiffAlert'], array_keys($pl['values'])), wp_json_encode($pl));
// kế toán chưa lên bản có lệnh hẹp (404) / khoá chưa có quyền hẹp (403) → lùi admin/settings; cùng nội dung thì không đổi phiên bản
foreach (['ss_read_404' => 404, 'ss_read_403' => 403] as $e => $st) {
    $F['err'] = [$e];
    $api->calls = [];
    $r = $run(['kinds' => ['sale_setting']]);
    $check("lệnh hẹp trả {$st} → lùi admin/settings, dòng tenant giống hệt (không lên phiên bản, không lịch sử)", ($r['sale_setting']['settings_via'] ?? '') === 'admin/settings'
        && in_array('/api/v1/m/pos/admin/settings', $api->calls, true) && $r['sale_setting']['same'] === 3 && (int) $ss('TGS|pos')['version'] === 1 && $hist('sale_setting') === $h0, wp_json_encode($r));
}
$check('đi đường admin/settings vẫn không lưu khoá ngoài danh sách an toàn', !isset(json_decode($ss('TGS|pos')['payload'], true)['values']['cashShortReason']));
$F['err'] = ['ss_read_500'];
$api->calls = [];
$r = $run(['kinds' => ['sale_setting']]);
$check('lệnh hẹp lỗi 500 → KHÔNG lùi (không gọi admin/settings), giữ dòng tenant, báo lỗi một phần', !in_array('/api/v1/m/pos/admin/settings', $api->calls, true)
    && ($r['sale_setting']['partial']['pos'] ?? '') === 'http_500' && (int) $ss('TGS|pos')['is_deleted'] === 0 && (int) $ss('TGS|pos')['return_days'] === 3, wp_json_encode($r));
$F['err'] = [];
$F['ss']['pos']['values']['returnDays'] = 5;
$run(['kinds' => ['sale_setting']]);
$check('đổi hạn trả 3 → 5 → phiên bản 2, có lịch sử update', (int) $ss('TGS|pos')['version'] === 2 && (int) $ss('TGS|pos')['return_days'] === 5 && $hist('sale_setting') === $h0 + 1 && $M::return_policy('GT1', 'TGS')['days'] === 5);
// hỏng → hàng chờ, giữ bản cũ
$F['ss']['pos']['values']['returnDays'] = 999;
$F['ss']['gift']['GT1']['giftWarehouse'] = 123;
$r = $run(['kinds' => ['sale_setting']]);
$hs = $holds('sale_setting');
$check('hạn trả 999 / mã kho quà là số → không ghi, giữ bản cũ, 2 dòng chờ def-invalid (không duyệt được)', (int) $ss('TGS|pos')['return_days'] === 5 && $ss('TGS|gift:GT1')['gift_warehouse'] === 'KKM-GT1'
    && count($hs) === 2 && !array_filter($hs, static function ($x) { return $x['rule'] !== 'def-invalid' || (int) $x['approvable'] !== 0; }) && (int) $ss('TGS|pos')['is_deleted'] === 0, wp_json_encode($r));
$F['ss']['pos']['values']['featureSellOnCredit'] = 'co';
$F['ss']['pos']['values']['returnDays'] = 5;
$run(['kinds' => ['sale_setting']]);
$check('công tắc tính năng không phải true/false → hỏng, giữ bản cũ', json_decode($ss('TGS|pos')['features'], true)['sellOnCredit'] === true && count(array_filter($holds('sale_setting'), static function ($x) { return $x['ref_key'] === 'TGS|pos'; })) === 1);
$F['ss']['pos']['values']['featureSellOnCredit'] = true;
$F['ss']['gift']['GT1']['giftWarehouse'] = 'KKM-GT1';
$run(['kinds' => ['sale_setting']]);
$check('kế toán sửa đúng → dòng chờ thành bị thay', count($holds('sale_setting')) === 0);
// một nhóm lỗi → giữ nhóm đó
$F['err'] = ['gift:GT2'];
$r = $run(['kinds' => ['sale_setting']]);
$check('đọc kho quà GT2 lỗi → dòng GT2 giữ nguyên (không xoá mềm), báo lỗi một phần; nhóm khác vẫn chạy', (int) $ss('TGS|gift:GT2')['is_deleted'] === 0 && ($r['sale_setting']['partial']['gift:GT2'] ?? '') === 'http_500' && $r['sale_setting']['same'] === 2, wp_json_encode($r));
$F['err'] = ['ss_read_404', 'ss_pos'];
$r = $run(['kinds' => ['sale_setting']]);
$check('lệnh hẹp 404 và admin/settings bị từ chối (403) → giữ bản cũ: dòng tenant giữ nguyên, kho quà vẫn kéo', (int) $ss('TGS|pos')['is_deleted'] === 0 && (int) $ss('TGS|pos')['return_days'] === 5 && ($r['sale_setting']['partial']['pos'] ?? '') === 'http_403');
$F['err'] = [];
$keep_ss = $F['ss']; $F['ss'] = null;
$r = $run(['kinds' => ['sale_setting']]);
$check('không đọc được mã tenant → cả loại báo lỗi, bảng giữ nguyên', ($r['sale_setting']['error'] ?? '') === 'tenant:http_403' && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tables['sale_setting']} WHERE is_deleted = 0") === 3);
$F['ss'] = $keep_ss;
// chi nhánh bỏ khỏi mạng → xoá mềm
$BR = ['GT1'];
$r = $run(['kinds' => ['sale_setting']]);
$check('chi nhánh GT2 không còn trong mạng → dòng kho quà GT2 xoá mềm', (int) $ss('TGS|gift:GT2')['is_deleted'] === 1 && $r['sale_setting']['delete'] === 1);
// tenant khác: không xoá chéo
$F['ss']['tenant'] = 'OCHUONG';
$r = $run(['kinds' => ['sale_setting']]);
$check('khoá của tenant khác (OCHUONG) → thêm dòng riêng của tenant đó, KHÔNG xoá mềm dòng của TGS', $r['sale_setting']['insert'] === 2 && $r['sale_setting']['delete'] === 0 && (int) $ss('TGS|pos')['is_deleted'] === 0
    && (int) $ss('TGS|gift:GT1')['is_deleted'] === 0 && $ss('OCHUONG|pos')['tenant_ref'] === 'OCHUONG' && $M::return_policy('GT1', 'TGS')['tenant'] === 'TGS');
$check('bảng có cột tenant_ref / scope_type / branch_code', !array_diff(['tenant_ref', 'scope_type', 'branch_code', 'setting_group'], $wpdb->get_col("SHOW COLUMNS FROM {$tables['sale_setting']}")));
// [2026-12-26 Võ Hoàng] Nhiều kho — kho hàng lỗi (KTL) ở /m/pos/gift-warehouse: trường MỚI của kế toán, đọc khoan dung (đóng góp)
$check('bảng sale_setting có cột bad_warehouse / bad_issue (DB_VERSION 4)', !array_diff(['bad_warehouse', 'bad_issue'], $wpdb->get_col("SHOW COLUMNS FROM {$tables['sale_setting']}")) && $M::DB_VERSION === '4');
$g = $ss('OCHUONG|gift:GT1');
$check('kế toán chưa trả trường kho lỗi → cột trống, payload không có badWarehouse, bad_warehouse() chưa kéo', $g && $g['bad_warehouse'] === null && $g['bad_issue'] === null
    && !array_key_exists('badWarehouse', json_decode($g['payload'], true)) && $M::bad_warehouse('GT1', 'OCHUONG') === ['code' => null, 'issue' => null, 'pulled' => false], wp_json_encode($g));
$base = ['branch' => 'GT1', 'saleWarehouse' => 'KBH-GT1', 'giftWarehouse' => 'KKM-GT1', 'issue' => null];
$check('hàm thuần: không có trường → present=false (băm nội dung như cũ)', $M::bad_warehouse_of($base, 'KBH-GT1') === ['present' => false, 'code' => null, 'issue' => null]);
$check('hàm thuần: badWarehouse KTL-GT1 → mã', $M::bad_warehouse_of($base + ['badWarehouse' => ' KTL-GT1 '], 'KBH-GT1') === ['present' => true, 'code' => 'KTL-GT1', 'issue' => null]);
$check('hàm thuần: null + lý do (tên thật badWarehouseIssue) → null, giữ lý do', $M::bad_warehouse_of($base + ['badWarehouse' => null, 'badWarehouseIssue' => 'Kho KTL9 không thuộc chi nhánh'], 'KBH-GT1') === ['present' => true, 'code' => null, 'issue' => 'Kho KTL9 không thuộc chi nhánh']);
$check('hàm thuần: tên trường khác (returnBadWarehouse / badIssue) vẫn đọc', $M::bad_warehouse_of($base + ['returnBadWarehouse' => 'KTL-GT1', 'badIssue' => ''], 'KBH-GT1')['code'] === 'KTL-GT1'
    && $M::bad_warehouse_of($base + ['badWarehouse' => null, 'badIssue' => 'lý do cũ'], 'KBH-GT1')['issue'] === 'lý do cũ');
$check('hàm thuần: sai khuôn (số / rỗng / quá 32 ký tự) → null + lý do', $M::bad_warehouse_of($base + ['badWarehouse' => 123], 'KBH-GT1')['code'] === null
    && $M::bad_warehouse_of($base + ['badWarehouse' => ''], 'KBH-GT1')['issue'] !== null && $M::bad_warehouse_of($base + ['badWarehouse' => str_repeat('K', 33)], 'KBH-GT1')['code'] === null);
$check('hàm thuần: trùng kho bán → null + lý do', $M::bad_warehouse_of($base + ['badWarehouse' => 'kbh-gt1'], 'KBH-GT1')['code'] === null);
$F['ss']['gift']['GT1'] = $base + ['badWarehouse' => 'KTL-GT1', 'badWarehouseIssue' => null, 'saleWarehouseIssue' => null];
$r = $run(['kinds' => ['sale_setting']]);
$g = $ss('OCHUONG|gift:GT1');
$check('kế toán trả badWarehouse KTL-GT1 → ghi cột + payload, kho bán / kho quà giữ; bad_warehouse() = KTL-GT1 đã kéo', $g['bad_warehouse'] === 'KTL-GT1' && $g['sale_warehouse'] === 'KBH-GT1' && $g['gift_warehouse'] === 'KKM-GT1'
    && json_decode($g['payload'], true)['badWarehouse'] === 'KTL-GT1' && $M::bad_warehouse('GT1', 'OCHUONG') === ['code' => 'KTL-GT1', 'issue' => null, 'pulled' => true], wp_json_encode([$r, $g]));
$v = (int) $g['version'];
$r = $run(['kinds' => ['sale_setting']]);
$check('kéo lại cùng dữ liệu → không lên phiên bản', (int) $ss('OCHUONG|gift:GT1')['version'] === $v, wp_json_encode($r));
$F['ss']['gift']['GT1'] = $base + ['badWarehouse' => 123];
$run(['kinds' => ['sale_setting']]);
$g = $ss('OCHUONG|gift:GT1');
$check('kế toán trả kho lỗi sai khuôn → kho lỗi trống + lý do, dòng vẫn nhận (kho bán / kho quà không mất)', $g['bad_warehouse'] === null && (string) $g['bad_issue'] !== '' && $g['gift_warehouse'] === 'KKM-GT1'
    && (int) $g['is_deleted'] === 0 && $M::bad_warehouse('GT1', 'OCHUONG')['pulled'] === true, wp_json_encode($g));
$F['ss']['gift']['GT1'] = $base + ['badWarehouse' => null, 'badWarehouseIssue' => 'Chưa khai kho hàng lỗi', 'saleWarehouseIssue' => 'chi nhánh có 2 kho đang dùng (KBH-GT1, KTL-GT1) nhưng chưa có kho mặc định'];
$run(['kinds' => ['sale_setting']]);
$check('kế toán trả null + lý do → kho lỗi trống, giữ lý do', $M::bad_warehouse('GT1', 'OCHUONG') === ['code' => null, 'issue' => 'Chưa khai kho hàng lỗi', 'pulled' => true]);
// [2026-12-26 Võ Hoàng] NT-BH-149: payload theo tên thật badWarehouseIssue; cảnh báo kho bán saleWarehouseIssue (đóng góp)
$gp = json_decode($ss('OCHUONG|gift:GT1')['payload'], true);
$check('payload ghi badWarehouseIssue (tên thật của kế toán), không còn badIssue', ($gp['badWarehouseIssue'] ?? null) === 'Chưa khai kho hàng lỗi' && !array_key_exists('badIssue', $gp), wp_json_encode($gp));
$check('saleWarehouseIssue kế toán trả → sale_warehouse_issue() đọc được', strpos((string) $M::sale_warehouse_issue('GT1', 'OCHUONG'), 'chưa có kho mặc định') !== false);
$F['ss']['gift']['GT1'] = $base;
$run(['kinds' => ['sale_setting']]);
$check('kế toán bỏ trường (bản cũ) → về như cũ: cột trống, chưa kéo', $M::bad_warehouse('GT1', 'OCHUONG')['pulled'] === false && $ss('OCHUONG|gift:GT1')['bad_warehouse'] === null);
remove_filter('tgs_acc_md_branches', $brf);

echo ($fail ? 'KẾT QUẢ: SAI ' : 'KẾT QUẢ: ĐẠT ') . "{$ok}/" . ($ok + $fail) . "\n";
