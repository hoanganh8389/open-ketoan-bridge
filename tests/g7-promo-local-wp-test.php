<?php
/**
 * G7 — cầu nối kéo chương trình KM BH18 + hạn mức về bảng mạng của tgs_pos (TGS_Acc_Promo_Local). Chạy TRONG WordPress multisite thử,
 * bridge + tgs_pos (có G7: tgs_pos_promo_store_defs …) đã nạp:
 *
 *   wp eval-file wp-content/plugins/open-ketoan-bridge/tests/g7-promo-local-wp-test.php
 *
 * Client kế toán giả trả đúng khuôn API (core.policy.list, pos.promo.limits.log, GET /sale-programs, pos.promo.quota, pos.bill-z-mode).
 * [2026-12-30] + hạn mức lượt theo shop local (GET /m/pos/promo/quota) và chế độ bill Z BH17 (GET /m/pos/bill-z-mode). Mã thử G7B-*, tự dọn; shop thử trả
 * về nguồn ketoan. [2026-12-30] + mức lượt theo khách (?phone=), nhóm / nhãn (GET /item-classes/group + /products lật trang), lô (?lots=1) — chỉ kéo
 * khi có chương trình cần; kế toán cũ / lỗi giữa chừng → giữ bộ cũ.
 */
// [2026-12-25 Võ Hoàng] G7 — test cầu nối kéo khuyến mãi tại chỗ (đóng góp)

if (!defined('ABSPATH')) { exit(1); }
if (!preg_match('/(\.local|127\.0\.0\.1|localhost)$/i', (string) parse_url(network_site_url(), PHP_URL_HOST))) { fwrite(STDERR, "Từ chối: chỉ chạy trên WordPress thử.\n"); exit(1); }
if (!class_exists('TGS_Acc_Promo_Local') || !function_exists('tgs_pos_promo_store_defs') || !class_exists('TGS_POS_Promo_Store')) { fwrite(STDERR, "Cần cầu nối + tgs_pos có G7.\n"); exit(1); }
$ok = 0; $fail = 0;
$check = function ($name, $cond, $extra = '') use (&$ok, &$fail) { if ($cond) { $ok++; echo "  ok  {$name}\n"; } else { $fail++; echo "SAI: {$name}" . ($extra !== '' ? ' — ' . (is_string($extra) ? $extra : wp_json_encode($extra, JSON_UNESCAPED_UNICODE)) : '') . "\n"; } };

global $wpdb;
$P = 'TGS_Acc_Promo_Local';
$S = 'TGS_POS_Promo_Store';
$SITE = (int) (getenv('POS_SITE') ?: 2);
$cleanup = function () use ($wpdb, $S, $P, $SITE) {
    if ($S::has_schema()) {
        foreach (['defs', 'limits', 'used', 'uses', 'log'] as $n) $wpdb->query('DELETE FROM ' . $S::table($n) . " WHERE policy_key LIKE 'G7B-%'" . ($n === 'log' ? " OR detail LIKE '%G7B-%'" : ''));
        if (method_exists($S, 'quota_ready') && $S::quota_ready()) $wpdb->query('DELETE FROM ' . $S::table('quota') . " WHERE policy_key LIKE 'G7B-%'");
        if (method_exists($S, 'context_ready') && $S::context_ready()) {
            foreach (['cust_def', 'cust_quota'] as $n) $wpdb->query('DELETE FROM ' . $S::table($n) . " WHERE policy_key LIKE 'G7B-%'");
            $wpdb->query('DELETE FROM ' . $S::table('cls_group') . " WHERE code LIKE 'G7B-%'");
            $wpdb->query('DELETE FROM ' . $S::table('cls_item') . " WHERE sku LIKE 'G7B-%' OR group_code LIKE 'G7B-%'");
            $wpdb->query('DELETE FROM ' . $S::table('lots') . " WHERE branch_code LIKE 'G7S%' OR lot_no IN ('L1', 'L2')");
        }
    }
    if (class_exists('TGS_POS_Bill_Z')) delete_site_option(TGS_POS_Bill_Z::MODE_OPTION);
    delete_site_option($P::STATE);
    delete_site_option($P::LOCK);
    delete_site_option($S::SYNC_OPTION);
    TGS_POS_Site::del($SITE, 'tgs_pos_source_mode');
    delete_site_transient(TGS_POS_Promo_Rest::WANTED_CACHE);
};
$cleanup();
register_shutdown_function($cleanup);
$S::ensure_schema();
$others = array_values(array_filter($S::live_defs(), static function ($d) { return strpos($d['policyKey'], 'G7B-') !== 0; }));
if ($others) { fwrite(STDERR, "Bảng chương trình đã có dữ liệu khác — test cần môi trường sạch.\n"); exit(1); }

$today = current_time('Y-m-d');
$def = function ($key, $ver, array $params, array $over = []) use ($today) {
    return $over + ['policyKey' => $key, 'policyId' => "ban-hang:{$key}", 'version' => $ver, 'ruleContract' => 'sale.promo.price_lines@2', 'ownerModule' => 'ban-hang',
        'store' => 'inline', 'scope' => [], 'effectiveFrom' => $today, 'effectiveTo' => null, 'contentHash' => md5(wp_json_encode($params) . $ver), 'params' => $params];
};
$A = $def('G7B-A', 1, ['lines' => [['sku' => 'SUA400', 'pct' => 10]]]);
$B = $def('G7B-B', 1, ['lines' => [['sku' => 'SUA900', 'pct' => 5]]]);
$C = $def('G7B-C', 1, ['lines' => [['sku' => 'SUA900', 'pct' => 7]]], ['effectiveFrom' => gmdate('Y-m-d', strtotime($today . ' +3 day'))]);
$BAD = $def('G7B-BAD', 1, ['lines' => 'không phải danh sách']);
$F = [
    'today' => ['asOf' => $today, 'etag' => 'e1', 'items' => [$A, $B, $BAD]],
    'ahead' => ['asOf' => 'x', 'etag' => 'a1', 'items' => [$A, $C]],
    'limits' => ['items' => [['key' => 'G7B-A', 'limits' => ['discountQty' => ['total' => 20, 'perShop' => 8]], 'used' => ['total' => ['gift' => 0, 'discountQty' => 3], 'shops' => [['branch' => 'G7S1', 'unit' => '', 'gift' => 0, 'discountQty' => 3]]]]], 'groups' => []],
    'programs' => [['id' => '9', 'code' => 'G7B-CT', 'isActive' => true, 'validFrom' => $today, 'validTo' => $today, 'quotas' => [['branchCode' => 'G7S1', 'quotaQty' => 5, 'usedQty' => 2, 'remaining' => 3]]]],
    'quota' => [['key' => 'G7B-A', 'quota' => 3, 'used' => 1, 'left' => 2]],
    'billz' => ['mode' => 'any'],
    'custdef' => [['key' => 'G7B-A', 'quota' => 2, 'used' => 0, 'left' => 2]],
    'groups' => [['code' => 'G7B-SUA', 'parentCode' => null, 'name' => 'Sữa', 'isActive' => true], ['code' => 'G7B-SUA-BOT', 'parentCode' => 'G7B-SUA', 'name' => 'Sữa bột', 'isActive' => true]],
    'products' => [],
    'lots' => [['sku' => 'SUA400', 'itemId' => null, 'lotNo' => 'L1', 'expDate' => '2027-01-31', 'qty' => 5], ['sku' => 'SUA400', 'itemId' => null, 'lotNo' => 'L2', 'expDate' => null, 'qty' => 3]],
    'err' => [],
];
$api = new class($F) {
    public $f; public $calls = [];
    public function __construct(&$f) { $this->f = &$f; }
    public function ready() { return true; }
    public function get($path, array $q = []) {
        $this->calls[] = [$path, $q];
        if ($path === '/api/v1/policies') {
            $k = isset($q['at']) ? 'ahead' : 'today';
            if (in_array($k, $this->f['err'], true)) return new WP_Error('http_503', 'Kế toán không trả lời', ['status' => 503]);
            return ['data' => $this->f[$k]];
        }
        if ($path === '/api/v1/m/pos/promo/limits/log') return in_array('limits', $this->f['err'], true) ? new WP_Error('FORBIDDEN', 'x', ['status' => 403]) : ['data' => $this->f['limits']];
        if ($path === '/api/v1/sale-programs') return ['data' => $this->f['programs']];
        if ($path === '/api/v1/m/pos/promo/quota') {
            if (in_array('quota', $this->f['err'], true)) return new WP_Error('http_503', 'Kế toán không trả lời', ['status' => 503]);
            $want = explode(',', (string) ($q['keys'] ?? ''));
            $data = ['branch' => (string) ($q['branch'] ?? ''), 'items' => array_values(array_filter($this->f['quota'], static function ($i) use ($want) { return in_array($i['key'], $want, true); })), 'limits' => []];
            // [2026-12-30] NT-BH-151: ?phone= → customer (kế toán cũ: không có khoá); ?lots=1 → lots.
            if (isset($q['phone']) && !in_array('old', $this->f['err'], true)) {
                $data['customer'] = ['phone' => preg_replace('/\D+/', '', $q['phone']), 'code' => null, 'partners' => [],
                    'items' => array_values(array_filter($this->f['custdef'], static function ($i) use ($want) { return in_array($i['key'], $want, true); }))];
            }
            if (($q['lots'] ?? '') === '1' && !in_array('old', $this->f['err'], true)) {
                if (in_array('lots', $this->f['err'], true)) return new WP_Error('http_503', 'x', ['status' => 503]);
                $data['lots'] = ['warehouseCode' => 'KBX', 'items' => $this->f['lots']];
            }
            return ['data' => $data];
        }
        if ($path === '/api/v1/item-classes/group') return in_array('classes', $this->f['err'], true) ? new WP_Error('http_503', 'x', ['status' => 503]) : ['data' => $this->f['groups']];
        if ($path === '/api/v1/products') {
            if (in_array('products', $this->f['err'], true) && (int) $q['page'] === 2) return new WP_Error('http_503', 'x', ['status' => 503]);
            return ['data' => array_slice($this->f['products'], ((int) $q['page'] - 1) * (int) $q['pageSize'], (int) $q['pageSize'])];
        }
        if ($path === '/api/v1/m/pos/bill-z-mode') return in_array('billz', $this->f['err'], true) ? new WP_Error('http_503', 'x', ['status' => 503]) : ['data' => $this->f['billz']];
        return new WP_Error('NOT_FOUND', 'đường lạ ' . $path, ['status' => 404]);
    }
};
$live = function () use ($S) {
    return array_map(static function ($d) { return $d['policyKey']; }, array_values(array_filter($S::live_defs(), static function ($d) { return strpos($d['policyKey'], 'G7B-') === 0; })));
};

// ----------------------------------------------------------------------------- chỉ chạy khi có shop local
$check('chưa shop nào local: cron không chạy, không gọi kế toán', $P::cron($api) === false && !$api->calls);
TGS_POS_Site::set($SITE, 'tgs_pos_source_mode', 'local');
delete_site_transient(TGS_POS_Promo_Rest::WANTED_CACHE);
$check('có shop local: cầu nối thấy cần kéo', $P::wanted());

// ----------------------------------------------------------------------------- lượt đầu
$r = $P::cron($api);
$check('lượt đầu: nhận 3 bản (A, B, C sắp chạy), bỏ 1 bản sai khuôn', is_array($r) && $r['defs']['stat']['stored'] === 3 && $r['defs']['stat']['rejected'] === 1, $r['defs'] ?? $r);
$check('máy bán thấy A, B, C (C sắp chạy — hiệu lực từ +3 ngày)', $live() === ['G7B-A', 'G7B-B', 'G7B-C'], $live());
$paths = array_values(array_unique(array_map(static function ($c) { return $c[0]; }, $api->calls)));
sort($paths);
// tgs_pos bản cũ (chưa có hàm hạn mức lượt / bill Z) → cầu nối chỉ gọi 3 đường như trước.
$NEW = function_exists('tgs_pos_promo_store_quotas') && function_exists('tgs_pos_store_bill_z_mode');
$check('chỉ gọi đường đọc catalog:read (không /m/pos/promo/limits cần pos:sell)', $paths === ($NEW
    ? ['/api/v1/m/pos/bill-z-mode', '/api/v1/m/pos/promo/limits/log', '/api/v1/m/pos/promo/quota', '/api/v1/policies', '/api/v1/sale-programs']
    : ['/api/v1/m/pos/promo/limits/log', '/api/v1/policies', '/api/v1/sale-programs']), $paths);
if ($NEW) {
// [2026-12-30] hạn mức lượt + chế độ bill Z
$BR = function_exists('tgs_pos_promo_local_branches') ? tgs_pos_promo_local_branches() : [];
$qcalls = array_values(array_filter($api->calls, static function ($c) { return $c[0] === '/api/v1/m/pos/promo/quota' && !isset($c[1]['phone']) && !isset($c[1]['lots']); }));
$check('hỏi lượt từng shop local, mã = các chương trình đang chạy', $BR && count($qcalls) === count($BR) && $qcalls[0][1]['branch'] === $BR[0] && in_array('G7B-A', explode(',', $qcalls[0][1]['keys']), true), [$BR, $qcalls]);
$qs = $BR ? $S::quota_state($BR[0], ['G7B-A', 'G7B-B']) : [];
$check('hạn mức lượt kéo về: G7B-A 3 lượt, kế toán đã dùng 1 → còn 2; G7B-B không hạn mức', $qs === [['key' => 'G7B-A', 'quota' => 3, 'used' => 1, 'left' => 2]], $qs);
$check('chế độ bill Z BH17 kéo về: any', TGS_POS_Bill_Z::mode() === 'any' && ($r['billZ']['stat']['mode'] ?? '') === 'any', $r['billZ'] ?? null);
}
$ahead_q = array_values(array_filter($api->calls, static function ($c) { return isset($c[1]['at']); }));
$check('kéo trước chương trình sắp chạy: ?at = hôm nay + N ngày, domain=sale', $ahead_q && $ahead_q[0][1]['domain'] === 'sale' && $ahead_q[0][1]['at'] === $P::ahead_day($P::ahead_days()), $ahead_q);
$lf = array_values(array_filter($S::limits_for('G7S1'), static function ($x) { return $x['policyKey'] === 'G7B-A'; }));
$check('hạn mức kéo về: còn lại shop = min(20 − 3, 8 − 3) = 5', $lf && (float) $lf[0]['discountQty']['remaining'] === 5.0, $lf);
$S::store_defs([$def('G7B-CT', 1, ['sku' => 'SUA400', 'buyQty' => 2, 'giftSku' => 'BINH01', 'giftQty' => 1], ['ruleContract' => 'sale.program.gift@1', 'store' => 'module'])]);
$av = $S::availability_for('G7S1');
$check('hạn mức BH12 kéo về: còn 3', ($av['G7B-CT']['info']['quota']['remaining'] ?? null) == 3, $av);
$st = $P::state();
$check('trạng thái lưu: thời điểm + etag, không lỗi', ($st['defs']['etag'] ?? '') === 'e1|a1' && ($st['defs']['error'] ?? 'x') === '' && !empty($st['limits']['okAt']), $st);

// ----------------------------------------------------------------------------- etag không đổi
$api->calls = [];
$r = $P::run(['api' => $api]);
$check('etag không đổi: bỏ ghi bản', ($r['defs']['stat']['skipped'] ?? '') === 'etag', $r['defs']);

// ----------------------------------------------------------------------------- kế toán sập nửa chừng: không gỡ
$F['today']['items'] = [$A];      // kế toán đã xoá B
$F['today']['etag'] = 'e2';
$F['err'] = ['ahead'];
$r = $P::run(['api' => $api]);
$check('lần kéo thiếu nửa (mốc trước lỗi): báo lỗi ahead, không gỡ B', strpos($r['defs']['error'] ?? '', 'ahead:') === 0 && $r['defs']['stat']['removed'] === 0 && in_array('G7B-B', $live(), true), $r['defs']);
$F['err'] = ['today', 'limits', 'quota', 'billz'];
$F['billz'] = ['mode' => 'gift_only'];
$r = $P::run(['api' => $api]);
if ($NEW) $check('kế toán sập: hạn mức lượt + chế độ bill Z báo lỗi, giữ nguyên (còn 2 lượt, any)', !empty($r['quota']['error']) && !empty($r['billZ']['error'])
    && ($S::quota_state($BR[0] ?? '', ['G7B-A'])[0]['left'] ?? -1) === 2 && TGS_POS_Bill_Z::mode() === 'any', [$r['quota'] ?? null, $r['billZ'] ?? null]);
$check('kế toán sập hẳn: không ghi gì, chương trình đã có vẫn chạy', strpos($r['defs']['error'] ?? '', 'today:') === 0 && !isset($r['defs']['stat']) && in_array('G7B-B', $live(), true), $r['defs']);
$check('kế toán sập: hạn mức báo lỗi, giữ nguyên sổ (còn lại vẫn 5)', !empty($r['limits']['error']) && (float) array_values(array_filter($S::limits_for('G7S1'), static function ($x) { return $x['policyKey'] === 'G7B-A'; }))[0]['discountQty']['remaining'] === 5.0, $r['limits']);
$F['err'] = [];
$F['quota'] = [];
$r = $P::run(['api' => $api]);
if ($NEW) $check('kế toán bỏ hạn mức lượt của mã → shop xoá dòng (không giới hạn); chế độ bill Z về gift_only', $S::quota_state($BR[0] ?? '', ['G7B-A']) === [] && TGS_POS_Bill_Z::mode() === 'gift_only', [$r['quota'] ?? null]);
$check('kế toán sống lại, lần kéo trọn vẹn: gỡ B (kế toán đã xoá)', $r['defs']['stat']['removed'] >= 1 && !in_array('G7B-B', $live(), true) && in_array('G7B-A', $live(), true), [$r['defs'], $live()]);

// ----------------------------------------------------------------------------- used = max(WP, kế toán)
$wpdb->query('START TRANSACTION');
$S::consume('G7S1', [['sku' => 'SUA400', 'unitQty' => 4, 'unitRatio' => 1, 'promoDiscount' => 10000, 'policyRef' => ['key' => 'G7B-A']]], 'G7B-don-1');
$wpdb->query('COMMIT');
$P::run(['api' => $api, 'full' => true]);
$used = (float) $wpdb->get_var("SELECT used FROM " . $S::table('used') . " WHERE policy_key = 'G7B-A' AND kind = 'discountQty' AND branch_code = 'G7S1'");
$check('kéo lại khi kế toán chưa nhận đơn WP (3 < 7): giữ số WP 7', $used === 7.0, $used);
$F['limits']['items'][0]['used']['shops'][0]['discountQty'] = 9;
$P::run(['api' => $api]);
$used = (float) $wpdb->get_var("SELECT used FROM " . $S::table('used') . " WHERE policy_key = 'G7B-A' AND kind = 'discountQty' AND branch_code = 'G7S1'");
$check('kế toán cao hơn (BH10 bán lúc WP sập: 9 > 7): lấy số kế toán', $used === 9.0, $used);

// ----------------------------------------------------------------------------- quét BH10
$doc = ['branchCode' => 'G7S1', 'lines' => [
    ['lineKey' => 'l1', 'sku' => 'SUA400', 'qty' => 2, 'discount' => 20000, 'isGift' => false, 'policyRef' => ['key' => 'G7B-A', 'version' => 1, 'line' => 'discount']],
    ['lineKey' => 'l2', 'sku' => 'SUA900', 'qty' => 1, 'discount' => 0],
]];
do_action('tgs_acc_bh10_doc_applied', $SITE, 'sale', '11111111-2222-4333-8444-555555555555', $doc);
$used = (float) $wpdb->get_var("SELECT used FROM " . $S::table('used') . " WHERE policy_key = 'G7B-A' AND kind = 'discountQty' AND branch_code = 'G7S1'");
$check('phiếu BH10 quét về: trừ hạn mức (9 + 2 = 11, vượt mức shop 8 vẫn ghi — đã bán thật)', $used === 11.0, $used);
do_action('tgs_acc_bh10_doc_applied', $SITE, 'sale', '11111111-2222-4333-8444-555555555555', $doc);
$used2 = (float) $wpdb->get_var("SELECT used FROM " . $S::table('used') . " WHERE policy_key = 'G7B-A' AND kind = 'discountQty' AND branch_code = 'G7S1'");
$check('cùng phiếu quét lại: không trừ hai lần', $used2 === 11.0, $used2);
do_action('tgs_acc_bh10_doc_applied', $SITE, 'sale_return', '21111111-2222-4333-8444-555555555555', $doc);
$check('phiếu trả: không trừ', (float) $wpdb->get_var("SELECT used FROM " . $S::table('used') . " WHERE policy_key = 'G7B-A' AND kind = 'discountQty' AND branch_code = 'G7S1'") === 11.0);

// ----------------------------------------------------------------------------- [2026-12-30] mức lượt theo khách, nhóm / nhãn, lô
if (function_exists('tgs_pos_promo_store_customer_quota') && $NEW) {
    $r = $P::run(['api' => $api]);
    $pc = array_values(array_filter($api->calls, static function ($c) { return $c[0] === '/api/v1/m/pos/promo/quota' && isset($c[1]['phone']); }));
    $check('mức lượt theo khách: hỏi bằng SĐT không thuộc khách nào (000000000), mã = chương trình đang chạy', $pc && $pc[0][1]['phone'] === $P::NO_PHONE && in_array('G7B-A', explode(',', $pc[0][1]['keys']), true), $pc);
    $check('mức lượt theo khách ghi vào mức chung: G7B-A (không ghi số đã dùng của SĐT giả)', $S::customer_keys(['G7B-A', 'G7B-B']) === ['G7B-A']
        && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $S::table('cust_quota') . " WHERE phone = '000000000'") === 0 && empty($r['custDef']['error']), $r['custDef'] ?? null);
    $F['custdef'] = [];
    $P::run(['api' => $api]);
    $check('kế toán bỏ hạn mức theo khách của G7B-A → xoá mức chung', $S::customer_keys(['G7B-A']) === []);
    $F['custdef'] = [['key' => 'G7B-A', 'quota' => 2, 'used' => 0, 'left' => 2]];
    $F['err'] = ['old'];
    $r = $P::run(['api' => $api]);
    $check('kế toán bản cũ (không trả customer): báo unsupported, không ghi', ($r['custDef']['error'] ?? '') === 'unsupported' && $S::customer_keys(['G7B-A']) === [], $r['custDef'] ?? null);
    $F['err'] = [];
    $api->calls = [];
    $r = $P::run(['api' => $api]);
    $paths = array_values(array_unique(array_map(static function ($c) { return $c[0]; }, $api->calls)));
    $check('chưa có chương trình nhóm / nhãn / lô: không kéo nhóm, mặt hàng, lô', !in_array('/api/v1/item-classes/group', $paths, true) && !in_array('/api/v1/products', $paths, true)
        && !array_filter($api->calls, static function ($c) { return isset($c[1]['lots']); }) && !isset($r['classes']) && !isset($r['lots']), $paths);
    // Chương trình phạm vi nhóm G7B-SUA + chương trình lọc HSD.
    $G = $def('G7B-G', 1, ['priority' => 0, 'exclusive' => false, 'legalCapPct' => 50, 'basis' => 'qty', 'scope' => ['groupCodes' => ['G7B-SUA']], 'lines' => [['sku' => 'SUA400', 'pct' => 10]]]);
    $L = $def('G7B-L', 1, ['priority' => 0, 'exclusive' => false, 'legalCapPct' => 50, 'basis' => 'qty', 'lines' => [['sku' => 'SUA400', 'pct' => 5, 'lotFilter' => ['expWithinDays' => 60]]]]);
    $F['today']['items'] = [$A, $G, $L];
    $F['today']['etag'] = 'e-ctx';
    $F['products'] = [];
    for ($i = 1; $i <= 250; $i++) $F['products'][] = ['sku' => sprintf('G7B-P%03d', $i), 'groupCode' => $i % 2 ? 'G7B-SUA-BOT' : null, 'brandCode' => $i % 3 ? null : 'G7B-NH'];
    $F['products'][] = ['sku' => 'SUA400', 'groupCode' => 'G7B-SUA-BOT', 'brandCode' => 'VNM'];
    $api->calls = [];
    $r = $P::run(['api' => $api]);
    $needs = tgs_pos_promo_context_needs();
    $pp = array_values(array_filter($api->calls, static function ($c) { return $c[0] === '/api/v1/products'; }));
    $check('có chương trình nhóm + lọc HSD: cần nhóm / nhãn và lô', $needs === ['classes' => true, 'lots' => true], $needs);
    $check('kéo nhóm + mặt hàng lật trang 200 mã (2 trang cho 251 mã), ghi trọn bộ', count($pp) === 2 && $pp[0][1]['pageSize'] === $P::PRODUCTS_PAGE && ($r['classes']['stat']['items'] ?? 0) === 251
        && ($r['classes']['stat']['groups'] ?? 0) === 2, [$r['classes'] ?? null, count($pp)]);
    $ctx = $S::context_for($BR[0] ?? 'G7S1', $S::live_defs(), ['SUA400', 'G7B-P002']);
    $check('bảng tra của đơn: SUA400 nhóm SUA-BOT kèm cha SUA; mã không thuộc nhóm phạm vi không có trong bảng', ($ctx['classes']['SUA400'] ?? null) === ['g' => ['G7B-SUA-BOT', 'G7B-SUA'], 'b' => 'VNM']
        && !isset($ctx['classes']['G7B-P002']), $ctx['classes']);
    $lc = array_values(array_filter($api->calls, static function ($c) { return isset($c[1]['lots']); }));
    $check('kéo lô từng shop local (?lots=1), ghi theo thứ tự kế toán', $needs['lots'] ? (count($lc) === count($BR) && ($r['lots']['stat']['lots'] ?? 0) === 2 * count($BR)
        && array_column((array) $ctx['lots'], 'lotNo') === ['L1', 'L2']) : true, [$r['lots'] ?? null, $ctx['lots']]);
    $api->calls = [];
    $r = $P::run(['api' => $api]);
    $check('lượt kế (5 phút sau): chưa tới hạn kéo lại nhóm (1 giờ) / lô (15 phút)', !isset($r['classes']) && !isset($r['lots']), array_keys($r));
    $F['err'] = ['products'];
    $F['products'][0]['groupCode'] = 'G7B-SUA';
    $r = $P::run(['api' => $api, 'full' => true]);
    $check('kéo mặt hàng lỗi giữa chừng: báo lỗi, giữ bộ cũ (không ghi nửa chừng)', strpos($r['classes']['error'] ?? '', 'products:') === 0
        && $wpdb->get_var('SELECT group_code FROM ' . $S::table('cls_item') . " WHERE sku = 'G7B-P001'") === 'G7B-SUA-BOT', $r['classes'] ?? null);
    $F['err'] = ['lots'];
    $r = $P::run(['api' => $api, 'full' => true]);
    $check('kéo lô lỗi: báo lỗi, giữ lô cũ', !$needs['lots'] || (!empty($r['lots']['error']) && count((array) $S::context_for($BR[0] ?? 'G7S1', $S::live_defs(), ['SUA400'])['lots']) === 2), $r['lots'] ?? null);
    $F['err'] = [];
    $F['today']['items'] = [$A];
    $F['today']['etag'] = 'e-ctx2';
    $P::run(['api' => $api]);
}

// ----------------------------------------------------------------------------- hẹn giờ
TGS_POS_Site::del($SITE, 'tgs_pos_source_mode');
delete_site_transient(TGS_POS_Promo_Rest::WANTED_CACHE);
$check('không còn shop local: cầu nối thôi kéo', !$P::wanted() && $P::cron($api) === false);
wp_clear_scheduled_hook($P::CRON);

echo "\nKẾT QUẢ G7 cầu nối: {$ok} ĐẠT, {$fail} SAI\n";
if ($fail) exit(1);
