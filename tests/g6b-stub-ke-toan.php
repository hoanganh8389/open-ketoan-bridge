<?php
/**
 * Máy kế toán GIẢ cho bài kiểm G6b (router của php -S) — KHÔNG phải mã chạy thật.
 *   G6B_STUB_DIR=<thư mục tạm> G6B_SSO_SECRET=<khoá chung thử> php -S 127.0.0.1:<cổng> tests/g6b-stub-ke-toan.php
 * Đọc <dir>/control.json (bài kiểm ghi), ghi mỗi lượt gọi vào <dir>/calls.jsonl (đường, kiểu xác thực, khoá chống trùng, chi nhánh,
 * id đơn, số WP, codeSource, offlineCreatedAt, quyền / chi nhánh trên vé — không ghi vé, không ghi phiên, không thân đầy đủ).
 *   POST /api/v1/auth/wp-sso      kiểm chữ ký HMAC + hạn + vé dùng một lần → { token, user } (giả JWT, hạn control.token_ttl giây) +
 *                                 tiêu đề Deprecation như kế toán thật; vé gắn chi nhánh + refreshTransport → 401 (SEC-08 R4);
 *                                 control.sso = ok | e401 | e500
 *   Lệnh module (pos / phieu-ban)  CHỈ nhận Authorization: Bearer <phiên> (khoá API website → 403 như kế toán thật: khoá thiếu pos:sell);
 *                                 phiên hết hạn / bị thu (control.revoke) → 401; thiếu quyền → 403; chi nhánh khác phiên → 403
 *   POST /api/v1/m/pos/orders     control.orders[<id đơn>] = ok | dup | pending | conflict | validation | bad400 | taken | taken_wp |
 *                                 period | posting | e500 | e503 | html | auth | slow; thiếu codeSource 'wp' → đánh lại số (như kế toán cũ)
 *   GET  /api/v1/m/phieu-ban/docs  control.docs = [TradeDoc…] lọc docType / status / branchCodes / from / to, lật trang; docs_mode = ok | e500
 *   GET  /api/v1/m/phieu-ban/docs/:id  chi tiết; bản ghi khác chi nhánh phiên → 403 (control.detail_fail = [id…] → 500)
 *   GET  /api/v1/m/pos/shifts/current  control.shift = open | none | e500 | slow
 *   [2026-12-25 Võ Hoàng] G8 — danh mục đối tượng bằng KHOÁ API (X-Api-Key, như kế toán thật: catalog:read / catalog:write):
 *   GET  /api/v1/partners?search=    lọc <dir>/partners.json theo mã / SĐT; control.partners = ok | e503 | e403 | e500
 *   POST /api/v1/partners/upsert     theo mã: có thì sửa (ô trống / vắng giữ giá trị cũ — như core.partner.upsert), chưa có thì thêm;
 *                                    control.upsert = ok | e503 | e403 | bad422; ghi calls: mã + tên trường gửi (không giá trị)
 *   POST /api/v1/m/pos/orders/:id/qr/confirm  (pos:sell) control.qr[<id>] = ok | expired | cancelled | mismatch | e503 → đơn completed
 *   POST /api/v1/m/pos/orders/:id/cancel      (pos:cancel) control.cancel[<id>] = ok | completed | e503 → đơn cancelled
 *   [2026-12-25 Võ Hoàng] G8 — hoàn / đổi (pos:return):
 *   POST /api/v1/m/pos/returns        control.returns[<id phiếu>] = ok | expired | e503 | reused; expired: không approvalId → 422
 *                                     POS_RETURN_EXPIRED, có approvalId đã duyệt → nhận (yêu cầu → used); gửi lại cùng id → phiếu cũ
 *   POST /api/v1/m/pos/exchanges      như trên theo control.exchanges[<id đổi>] (kiểm approvalId ở return), trả {return, order}
 *   POST /api/v1/m/pos/return-approvals  lưu <dir>/approvals.json (pending), gửi lại cùng id → yêu cầu cũ; control.approval_post = ok | e503
 *   GET  /api/v1/m/pos/return-approvals/:id  yêu cầu đã lưu, trạng thái ghi đè bởi control.approval_set[<id>] (approved | rejected); không có → 404
 *   [2026-12-26 Võ Hoàng] Nhiều kho — phiếu chuyển kho KHO01 (kho:transfer-read, phiên):
 *   GET  /api/v1/kho/transfers        control.transfers = [TransferView…] lọc branchCodes (đầu xuất hoặc đầu nhập) / from / to theo docDate;
 *                                     control.transfers_mode = ok | e500 | slow (ngủ control.slow giây)
 *   [2026-12-30 Võ Hoàng] NT-BH-150 — sổ kho theo chứng từ (mua-hang:stock-ledger-read, phiên):
 *   GET  /api/v1/purchase/stock-ledger/docs  control.stock_docs = [PhieuSoKho…] lọc branchCodes (chi nhánh chứng từ hoặc dòng; dòng lọc theo
 *                                     chi nhánh) / from / to theo docDate / sources; control.stock_docs_mode = ok | e500 | slow
 *   [2026-12-30 Võ Hoàng] control.stock_docs_sources = [nguồn kế toán nhận] (có thì sources lạ → 400 VALIDATION như zod enum của kế toán cũ)
 *   GET  /api/v1/purchase/stock-ledger  sổ kho theo mặt hàng (MH24): control.stock_ledger[<mã kho | *>] = [{sku, closeQty}…] theo warehouseCodes
 *                                     (không có → '*'); trả {from, to, rows}; control.stock_ledger_mode = ok | e500
 *   [2026-12-30 Võ Hoàng] NT-BH-151 — lượt theo khách (catalog:read, phiên):
 *   GET  /api/v1/m/pos/promo/quota?phone=  control.cust[<SĐT chữ số>] = { code, partners, items: [{key, quota, used}] } (không có → khách chưa có,
 *                                     items = control.cust_def lọc keys, used 0); SĐT < 9 số → 400; control.cust_mode = ok | e500 | old (kế toán cũ:
 *                                     không trả khoá customer) | slow (ngủ control.slow giây)
 *   [2027-01-02 Võ Hoàng] G10 — đơn có voucher / đổi điểm (POST /api/v1/m/pos/orders có `vouchers`, `loyalty.redeem` hoặc mã control.loyalty_vouchers):
 *                                     như kế toán thật kiểm + trừ TRONG lệnh ghi đơn: voucher cần quyền voucher:use, điểm / voucher đổi điểm cần
 *                                     loyalty:read (thiếu → 422); control.vouchers[<mã>] = {issuer tgs|brand, faceValue, methodCode?}; mã đã dùng ở
 *                                     đơn khác (<dir>/g10_used.json) → 422 VOUCHER_USED; điểm: control.points[<mã khách>] − đã trừ (<dir>/g10_points.json),
 *                                     mỗi dòng đổi control.redeem_points (mặc định 200), thiếu → 422; tiền dòng tính lại (thuế control.tax_rate, mặc định 8);
 *                                     cùng id đơn → đơn cũ (Idempotent-Replayed), không trừ lần hai. Mọi đơn có khách (customer.partnerId):
 *                                     <dir>/g10_earned.json[id] = 1 (tích một lần theo id, như module loyalty entryByRef), g10_deliveries.json[id] = số lượt nhận
 *                                     control.sso_drop_perms = [quyền…] → phiên đổi vé thiếu các quyền đó (vai kế toán không có)
 */
// [2026-12-24 Nguyễn Văn Thủy] G6b — máy kế toán giả cho bài kiểm cầu nối shop nguồn local (đóng góp)
$dir = getenv('G6B_STUB_DIR') ?: sys_get_temp_dir();
$secret = (string) getenv('G6B_SSO_SECRET');
$ctl = json_decode((string) @file_get_contents($dir . '/control.json'), true) ?: [];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$body = json_decode((string) file_get_contents('php://input'), true);
$h = static function ($n) { $k = 'HTTP_' . strtoupper(str_replace('-', '_', $n)); return $_SERVER[$k] ?? ''; };
$out = static function ($status, $json) { http_response_code($status); header('Content-Type: application/json'); echo json_encode($json, JSON_UNESCAPED_UNICODE); exit; };
$err = static function ($status, $code, $msg, $details = []) use ($out) { $out($status, ['ok' => false, 'error' => ['code' => $code, 'message' => $msg] + ($details ? ['details' => $details] : [])]); };
$b64d = static function ($s) { return (string) base64_decode(strtr($s, '-_', '+/')); };
$b64e = static function ($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); };
$state = static function ($name, $val = null) use ($dir) {
    $f = $dir . '/' . $name . '.json';
    if ($val === null) return json_decode((string) @file_get_contents($f), true) ?: [];
    file_put_contents($f, json_encode($val));
    return $val;
};
$auth = $h('Authorization');
$log = ['t' => microtime(true), 'm' => $method, 'path' => $path, 'q' => $_GET, 'auth' => strpos($auth, 'Bearer ') === 0 ? 'bearer' : ($h('X-Api-Key') !== '' ? 'key' : ''),
    'idem' => $h('Idempotency-Key'), 'branch' => $h('X-Branch')];
if (is_array($body) && $path !== '/api/v1/auth/wp-sso') $log += ['id' => $body['id'] ?? null, 'reservedCode' => $body['reservedCode'] ?? null, 'codeSource' => $body['codeSource'] ?? null,
    'offlineCreatedAt' => $body['offlineCreatedAt'] ?? null, 'branchCode' => $body['branchCode'] ?? null, 'shiftId' => $body['shiftId'] ?? null, 'keys' => array_keys($body)];

/* ---------------- đổi vé ---------------- */
if ($method === 'POST' && $path === '/api/v1/auth/wp-sso') {
    $mode = $ctl['sso'] ?? 'ok';
    [$tb, $ts] = array_pad(explode('.', (string) ($body['ticket'] ?? '')), 2, '');
    $claims = json_decode($b64d($tb), true) ?: [];
    $log += ['sso' => ['perms' => $claims['perms'] ?? null, 'branch_code' => $claims['branch_code'] ?? null, 'sub' => $claims['sub'] ?? null, 'wp_user_id' => $claims['wp_user_id'] ?? null, 'aud' => $claims['aud'] ?? null,
        'tenant' => $claims['tenant'] ?? null, 'ttl' => isset($claims['exp'], $claims['iat']) ? $claims['exp'] - $claims['iat'] : null, 'refreshTransport' => isset($body['refreshTransport']),
        'key' => $h('X-Api-Key') !== '']];
    file_put_contents($dir . '/calls.jsonl', json_encode($log, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
    if ($mode === 'e500') $err(500, 'INTERNAL', 'Lỗi máy chủ');
    if ($mode === 'e401' || $secret === '' || !hash_equals($b64e(hash_hmac('sha256', $tb, $secret, true)), $ts)) $err(401, 'UNAUTHORIZED', 'Vé đăng nhập không hợp lệ');
    $now = time();
    if (!isset($claims['exp']) || $claims['exp'] <= $now || $claims['exp'] - $claims['iat'] > 300) $err(401, 'UNAUTHORIZED', 'Vé hết hạn');
    if (!empty($claims['branch_code']) && isset($body['refreshTransport'])) $err(401, 'UNAUTHORIZED', 'Vé gắn chi nhánh không lấy được phiên lõi');
    $used = $state('used');
    $hash = hash('sha256', $tb);
    if (isset($used[$hash])) $err(401, 'UNAUTHORIZED', 'Vé đăng nhập đã được dùng');
    $used[$hash] = 1;
    $state('used', $used);
    $n = count($used);
    $exp = $now + (int) ($ctl['token_ttl'] ?? 900);
    $token = $b64e('{"alg":"HS256"}') . '.' . $b64e(json_encode(['sub' => 'u' . $n, 'exp' => $exp])) . '.sig' . $n;
    $tokens = $state('tokens');
    // [2027-01-02 Võ Hoàng] G10 — control.sso_drop_perms: vai kế toán của người dùng thiếu quyền (Core giao vé ∩ vai) (đóng góp)
    $tokens[$token] = ['perms' => array_values(array_diff((array) ($claims['perms'] ?? []), (array) ($ctl['sso_drop_perms'] ?? []))), 'branch' => $claims['branch_code'] ?? '', 'exp' => $exp, 'n' => $n];
    $state('tokens', $tokens);
    header('Deprecation: true');
    $out(200, ['ok' => true, 'data' => ['token' => $token, 'user' => ['id' => 'u' . $n, 'email' => $claims['email'] ?? '', 'permissions' => $claims['perms'] ?? []]]]);
}

/* ---------------- xác thực lệnh module ---------------- */
$need = null;
if (strpos($path, '/api/v1/m/pos/') === 0) $need = preg_match('#^/api/v1/m/pos/orders/[^/]+/cancel$#', $path) ? 'pos:cancel' : 'pos:sell';
if (preg_match('#^/api/v1/m/pos/orders/([^/]+)/#', $path, $pm)) $log += ['orderId' => rawurldecode($pm[1]), 'source' => $body['source'] ?? null, 'amount' => $body['amount'] ?? null, 'reason' => $body['reason'] ?? null];
if (strpos($path, '/api/v1/m/phieu-ban/') === 0) $need = 'phieu-ban:read';
if (strpos($path, '/api/v1/kho/transfers') === 0) $need = 'kho:transfer-read';
if ($path === '/api/v1/m/pos/promo/quota') $need = 'catalog:read'; // [2026-12-30 Võ Hoàng] NT-BH-151 (đóng góp)
if (strpos($path, '/api/v1/purchase/stock-ledger') === 0) $need = 'mua-hang:stock-ledger-read'; // [2026-12-30 Võ Hoàng] NT-BH-150 (+ sổ kho theo mặt hàng) (đóng góp)
if (preg_match('#^/api/v1/m/pos/(returns|exchanges|return-approvals)(/|$)#', $path)) {
    $need = 'pos:return';
    if (is_array($body)) $log += ['approvalId' => $body['approvalId'] ?? ($body['return']['approvalId'] ?? null), 'returnId' => $body['return']['id'] ?? null,
        'orderCodeSource' => $body['order']['codeSource'] ?? null, 'orderReserved' => $body['order']['reservedCode'] ?? null, 'origOrderId' => $body['orderId'] ?? ($body['return']['orderId'] ?? null),
        'refundMethod' => $body['refundMethod'] ?? ($body['return']['refundMethod'] ?? null), 'note' => $body['note'] ?? null];
}
if ($need) {
    if (strpos($auth, 'Bearer ') !== 0) {
        file_put_contents($dir . '/calls.jsonl', json_encode($log, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
        $err($h('X-Api-Key') !== '' ? 403 : 401, $h('X-Api-Key') !== '' ? 'FORBIDDEN' : 'UNAUTHORIZED', 'Cần quyền ' . $need);
    }
    $tok = substr($auth, 7);
    $sess = $state('tokens')[$tok] ?? null;
    $log['session'] = $sess ? $sess['n'] : null;
    file_put_contents($dir . '/calls.jsonl', json_encode($log, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
    if (!$sess || $sess['exp'] <= time() || in_array($sess['n'], (array) ($ctl['revoke'] ?? []), true)) $err(401, 'UNAUTHORIZED', 'Phiên hết hạn');
    if (!in_array($need, (array) $sess['perms'], true)) $err(403, 'FORBIDDEN', 'Thiếu quyền ' . $need);
    $br = (string) ($_GET['branch'] ?? ($_GET['branchCodes'] ?? (is_array($body) ? ($body['branchCode'] ?? '') : '')));
    if ($br !== '' && strtoupper($br) !== strtoupper((string) $sess['branch'])) $err(403, 'BRANCH_OUT_OF_SCOPE', 'Ngoài phạm vi chi nhánh');
} else {
    file_put_contents($dir . '/calls.jsonl', json_encode($log, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
}

if ($method === 'POST' && $path === '/api/v1/m/pos/orders') {
    $id = (string) ($body['id'] ?? '');
    $mode = $ctl['orders'][$id] ?? 'ok';
    $wp = ($body['codeSource'] ?? '') === 'wp';
    $code = (string) ($ctl['codes'][$id] ?? ($wp ? strtoupper((string) ($body['reservedCode'] ?? '')) : 'RENUMBERED01'));
    $order = ['id' => $id, 'code' => $code, 'total' => 238000, 'customer' => ['name' => 'Khách lẻ']];
    if (!empty($body['offlineCreatedAt'])) $order['offlineReview'] = ['outcome' => $mode === 'pending' ? 'pending_approval' : 'posted', 'reasons' => []];
    $okres = ['ok' => true, 'data' => ['order' => $order, 'nextReservedCodes' => [], 'einvoiceReview' => ['required' => false, 'lines' => [], 'warnings' => []]]];
    // [2027-01-02 Võ Hoàng] G10 — voucher / đổi điểm kiểm + trừ trong lệnh ghi đơn; tích điểm một lần theo id đơn (đóng góp)
    $g10_codes = array_values(array_unique(array_map(static function ($c) { return strtoupper(trim((string) $c)); }, (array) ($body['vouchers'] ?? []))));
    $g10_redeem = (array) ($body['loyalty']['redeem'] ?? []);
    $g10_lv = [];
    foreach ((array) ($body['promotionSelections'] ?? []) as $x) {
        $c = strtoupper(trim((string) ($x['code'] ?? '')));
        if (($x['kind'] ?? '') === 'coupon' && isset($ctl['loyalty_vouchers'][$c])) $g10_lv[$c] = (int) $ctl['loyalty_vouchers'][$c];
    }
    $g10 = $g10_codes || $g10_redeem || $g10_lv;
    $cust = (string) ($body['customer']['partnerId'] ?? '');
    // Tích điểm như module loyalty (entryByRef): mỗi id đơn có khách một lần, dù gửi bao nhiêu lần (g10_deliveries đếm lượt nhận).
    if (in_array($mode, ['ok', 'pending', 'dup'], true) && $cust !== '') {
        $dl = $state('g10_deliveries'); $dl[$id] = (int) ($dl[$id] ?? 0) + 1; $state('g10_deliveries', $dl);
        $earn = $state('g10_earned'); if (!isset($earn[$id])) { $earn[$id] = 1; $state('g10_earned', $earn); }
    }
    if (in_array($mode, ['ok', 'pending', 'dup'], true) && $g10) {
        $done = $state('g10_orders');
        if (isset($done[$id])) { header('Idempotent-Replayed: true'); $out(200, ['ok' => true, 'data' => ['order' => $done[$id], 'nextReservedCodes' => [], 'einvoiceReview' => ['required' => false, 'lines' => [], 'warnings' => []]]]); }
        if ($g10_codes && !in_array('voucher:use', (array) $sess['perms'], true)) $err(422, 'VALIDATION_ERROR', 'Chưa dùng voucher được: thiếu quyền voucher:use', ['reason' => 'VOUCHER_UNAVAILABLE', 'field' => 'vouchers']);
        if (($g10_redeem || $g10_lv) && !in_array('loyalty:read', (array) $sess['perms'], true)) $err(422, 'VALIDATION_ERROR', 'Chưa đổi điểm / dùng voucher được: thiếu quyền loyalty:read', ['field' => 'loyalty']);
        if ($g10_codes && $cust === '') $err(422, 'VALIDATION_ERROR', 'Đơn dùng voucher phải chọn khách', ['reason' => 'VOUCHER_NEED_CUSTOMER', 'field' => 'customer']);
        $used = $state('g10_used');
        foreach ($g10_codes as $c) {
            if (!isset($ctl['vouchers'][$c])) $err(422, 'VALIDATION_ERROR', 'Không có voucher ' . $c, ['reason' => 'VOUCHER_NOT_FOUND', 'field' => 'vouchers', 'items' => [['code' => $c]]]);
            if (isset($used[$c]) && $used[$c] !== $id) $err(422, 'VALIDATION_ERROR', 'Voucher ' . $c . ' đã dùng ở đơn ' . $used[$c], ['reason' => 'VOUCHER_USED', 'field' => 'vouchers', 'items' => [['code' => $c, 'usedIn' => ['refCode' => $used[$c]]]]]);
        }
        $pts = $state('g10_points');
        $bal = (int) ($pts[$cust] ?? ($ctl['points'][$cust] ?? 0));
        $need_pts = count($g10_redeem) * (int) ($ctl['redeem_points'] ?? 200);
        if ($need_pts > $bal) $err(422, 'VALIDATION_ERROR', 'Không đủ điểm: cần ' . $need_pts . ', còn ' . $bal, ['field' => 'loyalty']);
        $rate = (float) ($ctl['tax_rate'] ?? 8);
        $lines = [];
        $gross = [];
        foreach ((array) ($body['lines'] ?? []) as $i => $l) {
            $gross[$i] = !empty($l['isGift']) ? 0 : (int) round((float) $l['clientUnitPrice'] * (float) $l['unitQty'] - (float) ($l['promoDiscount'] ?? 0));
        }
        $disc = array_sum(array_map(static function ($c) use ($ctl) { return ($ctl['vouchers'][$c]['issuer'] ?? 'tgs') === 'tgs' ? (int) $ctl['vouchers'][$c]['faceValue'] : 0; }, $g10_codes)) + array_sum($g10_lv);
        $disc = min($disc, array_sum($gross));
        $big = $gross ? array_search(max($gross), $gross, true) : null;
        $uses = [];
        foreach ($g10_codes as $c) if (($ctl['vouchers'][$c]['issuer'] ?? 'tgs') === 'tgs') $uses[] = ['code' => $c, 'issuer' => 'tgs', 'kind' => 'discount', 'amount' => (int) $ctl['vouchers'][$c]['faceValue']];
        foreach ((array) ($body['lines'] ?? []) as $i => $l) {
            $g = $gross[$i] - ($i === $big ? $disc : 0);
            $net = (int) round($g / (1 + $rate / 100));
            $lines[] = ['lineId' => $l['lineId'], 'sku' => $l['sku'], 'unitName' => $l['unitName'], 'unitQty' => $l['unitQty'], 'unitRatio' => 1, 'unitPrice' => $l['clientUnitPrice'],
                'taxRate' => $rate, 'amount' => $net, 'taxAmount' => $g - $net] + ($i === $big && $disc ? ['voucherDiscount' => $disc] : []) + (!empty($l['isGift']) ? ['isGift' => true] : []) + (isset($l['giftKey']) ? ['giftKey' => $l['giftKey']] : []);
        }
        $total = array_sum($gross) - $disc;
        $brand = 0;
        foreach ($g10_codes as $c) {
            $v = $ctl['vouchers'][$c];
            if (($v['issuer'] ?? 'tgs') !== 'brand') continue;
            $a = min((int) $v['faceValue'], $total - $brand);
            $uses[] = ['code' => $c, 'issuer' => 'brand', 'kind' => 'payment', 'amount' => $a, 'methodCode' => (string) ($v['methodCode'] ?? 'VCH')];
            $brand += $a;
        }
        $p = (array) ($body['payment'] ?? []);
        if (($p['mode'] ?? '') === 'cash' && (int) ($p['cashGiven'] ?? 0) < $total - $brand) $err(422, 'VALIDATION_ERROR', 'Khách đưa ' . (int) ($p['cashGiven'] ?? 0) . ', còn thiếu ' . ($total - $brand - (int) ($p['cashGiven'] ?? 0)), ['reason' => 'POS_CASH_INSUFFICIENT']);
        if (($p['mode'] ?? '') === 'cash') $p['change'] = (int) $p['cashGiven'] - ($total - $brand);
        foreach ($g10_codes as $c) $used[$c] = $id;
        $state('g10_used', $used);
        if ($need_pts) { $pts[$cust] = $bal - $need_pts; $state('g10_points', $pts); }
        $order = ['id' => $id, 'code' => $code, 'status' => 'completed', 'customer' => ['id' => $cust, 'name' => (string) ($body['customer']['name'] ?? '')], 'lines' => $lines,
            'subtotal' => array_sum(array_column($lines, 'amount')), 'taxTotal' => array_sum(array_column($lines, 'taxAmount')), 'total' => $total, 'payment' => $p]
            + ($uses ? ['voucherUses' => $uses] : []) + ($g10_lv ? ['usedVouchers' => array_keys($g10_lv)] : []) + ($cust !== '' ? ['loyalty' => ['redeemed' => $need_pts, 'balanceAfter' => $bal - $need_pts]] : []);
        if (!empty($body['offlineCreatedAt'])) $order['offlineReview'] = ['outcome' => 'posted', 'reasons' => []];
        $done[$id] = $order;
        $state('g10_orders', $done);
        $out(201, ['ok' => true, 'data' => ['order' => $order, 'nextReservedCodes' => [], 'einvoiceReview' => ['required' => false, 'lines' => [], 'warnings' => []]]]);
    }
    switch ($mode) {
        case 'ok': case 'pending': $out(201, $okres);
        case 'dup': header('Idempotent-Replayed: true'); $out(200, $okres);
        case 'conflict': $err(409, 'CONFLICT', 'Đơn đã nhận với nội dung khác', ['reason' => 'POS_ORDER_ID_REUSED', 'orderId' => $id]);
        case 'validation': $err(422, 'VALIDATION_ERROR', 'Khách Nguyễn Văn A thiếu SĐT — 238.000đ', ['field' => 'customer']);
        case 'bad400': $err(400, 'VALIDATION_ERROR', 'Mã không thuộc dãy của chi nhánh', ['field' => 'reservedCode', 'code' => $body['reservedCode'] ?? '']);
        case 'taken': $err(409, 'CONFLICT', 'Mã phiếu vừa được máy khác dùng — gửi lại đơn', ['reason' => 'POS_CODE_TAKEN']);
        case 'taken_wp': $err(409, 'CONFLICT', 'Số WP đã thuộc đơn khác', ['reason' => 'POS_CODE_TAKEN', 'codeSource' => 'wp', 'code' => $code, 'field' => 'reservedCode']);
        case 'period': $err(409, 'PERIOD_LOCKED', 'Kỳ đã khoá');
        case 'posting': $err(422, 'POSTING_FAILED', 'Định khoản lỗi');
        case 'e500': $err(500, 'INTERNAL', 'Lỗi máy chủ');
        case 'e503': $err(503, 'UNAVAILABLE', 'Bận');
        case 'html': http_response_code(502); header('Content-Type: text/html'); echo '<html>Bad gateway</html>'; exit;
        case 'auth': $err(403, 'FORBIDDEN', 'Phiên thiếu quyền');
        case 'slow': sleep((int) ($ctl['slow'] ?? 5)); $out(201, $okres);
    }
}
// [2026-12-25 Võ Hoàng] G8 — xác nhận QR / huỷ đơn chờ do WP gửi bù (đóng góp)
if ($method === 'POST' && preg_match('#^/api/v1/m/pos/orders/([^/]+)/(qr/confirm|cancel)$#', $path, $m)) {
    $id = rawurldecode($m[1]);
    $mode = $ctl[$m[2] === 'cancel' ? 'cancel' : 'qr'][$id] ?? 'ok';
    switch ($mode) {
        case 'expired': $err(409, 'CONFLICT', 'Không xác nhận tay sau ngày bán', ['reason' => 'POS_QR_EXPIRED']);
        case 'cancelled': $err(409, 'CONFLICT', 'Đơn đã huỷ', ['reason' => 'POS_ORDER_CANCELLED']);
        case 'mismatch': $err(422, 'VALIDATION_ERROR', 'Số tiền khác phần QR', ['reason' => 'POS_PAYMENT_MISMATCH']);
        case 'completed': $err(409, 'CONFLICT', 'Đơn đã thu tiền xong', ['reason' => 'POS_CANCEL_COMPLETED']);
        case 'e503': $err(503, 'UNAVAILABLE', 'Bận');
    }
    $out(200, ['ok' => true, 'data' => ['id' => $id, 'status' => $m[2] === 'cancel' ? 'cancelled' : 'completed']]);
}

if ($method === 'GET' && $path === '/api/v1/m/phieu-ban/docs') {
    if (($ctl['docs_mode'] ?? 'ok') === 'e500') $err(500, 'INTERNAL', 'Lỗi máy chủ');
    $br = array_filter(array_map('trim', explode(',', (string) ($_GET['branchCodes'] ?? ''))));
    $rows = array_values(array_filter((array) ($ctl['docs'] ?? []), static function ($d) use ($br) {
        if (($d['docType'] ?? 'sale') !== ($_GET['docType'] ?? 'sale')) return false;
        if (!empty($_GET['status']) && ($d['status'] ?? '') !== $_GET['status']) return false;
        if ($br && !in_array($d['branchCode'], $br, true)) return false;
        if (!empty($_GET['from']) && $d['docDate'] < $_GET['from']) return false;
        if (!empty($_GET['to']) && $d['docDate'] > $_GET['to']) return false;
        return true;
    }));
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $size = (int) ($_GET['pageSize'] ?? 50);
    if ($size < 1 || $size > 500) $err(400, 'VALIDATION_ERROR', 'pageSize 1–500', ['field' => 'pageSize']);
    // Danh sách: phần đầu phiếu — bỏ dòng hàng để bắt buộc đọc chi tiết.
    $list = array_map(static function ($d) { unset($d['lines'], $d['payments']); return $d; }, array_slice($rows, ($page - 1) * $size, $size));
    $out(200, ['ok' => true, 'data' => $list, 'meta' => ['total' => count($rows), 'page' => $page, 'pageSize' => $size]]);
}
if ($method === 'GET' && preg_match('#^/api/v1/m/phieu-ban/docs/([0-9a-f-]{36})$#i', $path, $m)) {
    if (in_array($m[1], (array) ($ctl['detail_fail'] ?? []), true)) $err(500, 'INTERNAL', 'Lỗi máy chủ');
    foreach ((array) ($ctl['docs'] ?? []) as $d) {
        if ($d['id'] === $m[1]) {
            // phiên gắn chi nhánh: chi nhánh của bản ghi phải là chi nhánh của phiên (như kế toán thật, nguồn 'ban-ghi')
            if (strtoupper((string) ($d['branchCode'] ?? '')) !== strtoupper((string) $sess['branch'])) $err(403, 'BRANCH_OUT_OF_SCOPE', 'Ngoài phạm vi chi nhánh');
            $out(200, ['ok' => true, 'data' => $d]);
        }
    }
    $err(404, 'NOT_FOUND', 'Không có phiếu');
}
if (in_array($path, ['/api/v1/partners', '/api/v1/partners/upsert'], true)) {
    if ($h('X-Api-Key') === '') $err(401, 'UNAUTHORIZED', 'Thiếu khoá API');
    $parts = $state('partners');
    if ($method === 'GET') {
        $m = $ctl['partners'] ?? 'ok';
        if ($m === 'e503') $err(503, 'UNAVAILABLE', 'Bận');
        if ($m === 'e500') $err(500, 'INTERNAL', 'Lỗi máy chủ');
        if ($m === 'e403') $err(403, 'FORBIDDEN', 'Khoá thiếu catalog:read');
        $q = (string) ($_GET['search'] ?? '');
        $rows = array_values(array_filter($parts, static function ($p) use ($q) { return $q === '' || strpos((string) $p['code'], $q) !== false || strpos((string) ($p['phone'] ?? ''), $q) !== false || strpos((string) ($p['mobile'] ?? ''), $q) !== false; }));
        $out(200, ['ok' => true, 'data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'pageSize' => 50]]);
    }
    if ($method === 'POST') {
        $m = $ctl['upsert'] ?? 'ok';
        if ($m === 'e503') $err(503, 'UNAVAILABLE', 'Bận');
        if ($m === 'e403') $err(403, 'FORBIDDEN', 'Khoá thiếu catalog:write');
        if ($m === 'bad422' || empty($body['code']) || empty($body['name'])) $err(422, 'VALIDATION_ERROR', 'Thiếu mã / tên', ['field' => 'name']);
        $code = (string) $body['code'];
        $cur = $parts[$code] ?? ['id' => 'p-' . (count($parts) + 1), 'code' => $code, 'kind' => 'customer', 'isActive' => true];
        foreach (['name', 'kind', 'phone', 'address', 'taxCode', 'email', 'createdBy'] as $k) {
            if (isset($body[$k]) && trim((string) $body[$k]) !== '') $cur[$k] = (string) $body[$k];
        }
        $parts[$code] = $cur;
        $state('partners', $parts);
        file_put_contents($dir . '/calls.jsonl', json_encode(['t' => microtime(true), 'm' => 'UPSERT', 'path' => $path, 'code' => $code, 'fields' => array_keys((array) $body)], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
        $out(200, ['ok' => true, 'data' => ['id' => $cur['id'], 'code' => $code]]);
    }
}
if ($method === 'GET' && $path === '/api/v1/m/pos/shifts/current') {
    $m = $ctl['shift'] ?? 'none';
    if ($m === 'e500') $err(500, 'INTERNAL', 'Lỗi máy chủ');
    if ($m === 'slow') sleep(10);
    $out(200, ['ok' => true, 'data' => $m === 'open' ? ['id' => 'ca-1', 'branchCode' => $_GET['branch'] ?? ''] : null]);
}

// [2026-12-25 Võ Hoàng] G8 — phiếu trả / đổi hàng / yêu cầu trả quá hạn do WP gửi bù (đóng góp)
$approvalOf = static function ($id) use ($state, $ctl) {
    $a = $state('approvals')[$id] ?? null;
    if ($a && isset($ctl['approval_set'][$id])) $a['status'] = $ctl['approval_set'][$id];
    if ($a && isset($state('approval_used')[$id])) $a['status'] = 'used';
    return $a;
};
if ($method === 'GET' && preg_match('#^/api/v1/m/pos/return-approvals/([^/]+)$#', $path, $m)) {
    $a = $approvalOf(rawurldecode($m[1]));
    if (!$a) $err(404, 'NOT_FOUND', 'Không có yêu cầu');
    $out(200, ['ok' => true, 'data' => $a]);
}
if ($method === 'POST' && $path === '/api/v1/m/pos/return-approvals') {
    if (($ctl['approval_post'] ?? 'ok') === 'e503') $err(503, 'UNAVAILABLE', 'Bận');
    $id = (string) ($body['id'] ?? '');
    $all = $state('approvals');
    if (!isset($all[$id])) {
        $all[$id] = ['id' => $id, 'orderId' => $body['orderId'] ?? '', 'status' => 'pending', 'lines' => $body['lines'] ?? [], 'refundMethod' => $body['refundMethod'] ?? '', 'reason' => $body['reason'] ?? '', 'note' => $body['note'] ?? ''];
        $state('approvals', $all);
    }
    $out(201, ['ok' => true, 'data' => $approvalOf($id)]);
}
if ($method === 'POST' && ($path === '/api/v1/m/pos/returns' || $path === '/api/v1/m/pos/exchanges')) {
    $ex = $path === '/api/v1/m/pos/exchanges';
    $id = (string) ($body['id'] ?? '');
    $ret = $ex ? (array) ($body['return'] ?? []) : (array) $body;
    $mode = $ctl[$ex ? 'exchanges' : 'returns'][$id] ?? 'ok';
    if ($mode === 'e503') $err(503, 'UNAVAILABLE', 'Bận');
    if ($mode === 'reused') $err(409, 'CONFLICT', 'Phiếu đã nhận với nội dung khác', ['reason' => 'POS_RETURN_ID_REUSED']);
    $done = $state('returns_done');
    $apid = (string) ($ret['approvalId'] ?? '');
    if (!isset($done[$id])) {
        if ($mode === 'expired') {
            if ($apid === '') $err(422, 'VALIDATION_ERROR', 'Quá hạn trả: gửi yêu cầu trả quá hạn', ['reason' => 'POS_RETURN_EXPIRED', 'deadline' => '2026-12-01']);
            $a = $approvalOf($apid);
            if (!$a || $a['status'] !== 'approved') $err(409, 'CONFLICT', 'Yêu cầu chưa duyệt', ['reason' => 'POS_RETURN_APPROVAL_STATE', 'status' => $a['status'] ?? 'missing']);
            $u = $state('approval_used');
            $u[$apid] = $id;
            $state('approval_used', $u);
        }
        $n = count($done) + 1;
        $done[$id] = ['id' => (string) ($ret['id'] ?? $id), 'code' => 'CNTES.B' . str_pad((string) $n, 5, '0', STR_PAD_LEFT), 'orderId' => $ret['orderId'] ?? '', 'refundTotal' => 50000]
            + ($apid !== '' ? ['approval' => ['id' => $apid, 'by' => 'Kế toán trưởng']] : []);
        $state('returns_done', $done);
    } else {
        header('Idempotent-Replayed: true');
    }
    if (!$ex) $out(201, ['ok' => true, 'data' => $done[$id]]);
    $o = (array) ($body['order'] ?? []);
    $code = ($o['codeSource'] ?? '') === 'wp' ? strtoupper((string) ($o['reservedCode'] ?? '')) : 'RENUMBERED01';
    $out(201, ['ok' => true, 'data' => ['return' => $done[$id], 'order' => ['order' => ['id' => $o['id'] ?? '', 'code' => $code], 'nextReservedCodes' => [], 'einvoiceReview' => ['required' => false]]]]);
}
// [2026-12-26 Võ Hoàng] Nhiều kho — danh sách phiếu chuyển kho KHO01 của chi nhánh (đóng góp)
if ($method === 'GET' && $path === '/api/v1/kho/transfers') {
    $mode = $ctl['transfers_mode'] ?? 'ok';
    if ($mode === 'e500') $err(500, 'INTERNAL', 'Lỗi máy chủ');
    if ($mode === 'slow') sleep((int) ($ctl['slow'] ?? 5));
    $codes = array_filter(array_map('strtoupper', array_map('trim', explode(',', (string) ($_GET['branchCodes'] ?? '')))));
    $rows = array_values(array_filter((array) ($ctl['transfers'] ?? []), static function ($t) use ($codes) {
        if ($codes && !in_array(strtoupper((string) ($t['fromBranchCode'] ?? '')), $codes, true) && !in_array(strtoupper((string) ($t['toBranchCode'] ?? '')), $codes, true)) return false;
        if (!empty($_GET['from']) && (string) ($t['docDate'] ?? '') < $_GET['from']) return false;
        if (!empty($_GET['to']) && (string) ($t['docDate'] ?? '') > $_GET['to']) return false;
        return true;
    }));
    $out(200, ['ok' => true, 'data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'pageSize' => count($rows)]]);
}
// [2026-12-30 Võ Hoàng] NT-BH-150 — sổ kho theo chứng từ của chi nhánh (như kế toán: chỉ dòng của chi nhánh hỏi; chưa ghi sổ → không dòng) (đóng góp)
if ($method === 'GET' && $path === '/api/v1/purchase/stock-ledger/docs') {
    $mode = $ctl['stock_docs_mode'] ?? 'ok';
    if ($mode === 'e500') $err(500, 'INTERNAL', 'Lỗi máy chủ');
    if ($mode === 'slow') sleep((int) ($ctl['slow'] ?? 5));
    $codes = array_filter(array_map('strtoupper', array_map('trim', explode(',', (string) ($_GET['branchCodes'] ?? '')))));
    if (!$codes || empty($_GET['from']) || empty($_GET['to'])) $err(400, 'VALIDATION', 'Cần from, to, branchCodes');
    $src = array_filter(array_map('trim', explode(',', (string) ($_GET['sources'] ?? ''))));
    if (isset($ctl['stock_docs_sources']) && array_diff($src, (array) $ctl['stock_docs_sources'])) $err(400, 'VALIDATION', 'Dữ liệu không hợp lệ', ['sources' => 'Invalid enum value']);
    $rows = [];
    foreach ((array) ($ctl['stock_docs'] ?? []) as $d) {
        $lines = array_values(array_filter((array) ($d['lines'] ?? []), static function ($l) use ($codes) { return in_array(strtoupper((string) ($l['branchCode'] ?? '')), $codes, true); }));
        if (!in_array(strtoupper((string) ($d['branchCode'] ?? '')), $codes, true) && !$lines) continue;
        if ((string) ($d['docDate'] ?? '') < $_GET['from'] || (string) ($d['docDate'] ?? '') > $_GET['to']) continue;
        if ($src && !in_array((string) ($d['source'] ?? ''), $src, true)) continue;
        $d['lines'] = ($d['status'] ?? '') === 'posted' ? $lines : [];
        $rows[] = $d;
    }
    $out(200, ['ok' => true, 'data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'pageSize' => count($rows)]]);
}
// [2026-12-30 Võ Hoàng] NT-BH-151 — lượt theo khách tra theo SĐT (đóng góp)
if ($method === 'GET' && $path === '/api/v1/m/pos/promo/quota') {
    $mode = $ctl['cust_mode'] ?? 'ok';
    if ($mode === 'slow') sleep((int) ($ctl['slow'] ?? 5));
    if ($mode === 'e500') $err(500, 'INTERNAL', 'Lỗi máy chủ');
    $keys = array_values(array_filter(array_map('trim', explode(',', (string) ($_GET['keys'] ?? '')))));
    $data = ['branch' => (string) ($_GET['branch'] ?? ''), 'items' => [], 'limits' => []];
    if (isset($_GET['phone']) && $mode !== 'old') {
        $digits = preg_replace('/\D+/', '', (string) $_GET['phone']);
        if (strlen($digits) < 9) $err(400, 'VALIDATION_ERROR', 'SĐT khách phải đủ ít nhất 9 chữ số');
        $c = $ctl['cust'][$digits] ?? null;
        $items = [];
        foreach ((array) (is_array($c) ? ($c['items'] ?? []) : ($ctl['cust_def'] ?? [])) as $it) {
            if ($keys && !in_array($it['key'], $keys, true)) continue;
            $used = is_array($c) ? (int) ($it['used'] ?? 0) : 0;
            $items[] = ['key' => $it['key'], 'quota' => (int) $it['quota'], 'used' => $used, 'left' => max(0, (int) $it['quota'] - $used)];
        }
        $data['customer'] = ['phone' => $digits, 'code' => is_array($c) ? ($c['code'] ?? null) : null, 'partners' => is_array($c) ? (array) ($c['partners'] ?? []) : [], 'items' => $items];
    }
    $out(200, ['ok' => true, 'data' => $data]);
}
// [2026-12-30 Võ Hoàng] Sổ kho theo mặt hàng (đối soát tồn theo mã × kho của shop local) (đóng góp)
if ($method === 'GET' && $path === '/api/v1/purchase/stock-ledger') {
    if (($ctl['stock_ledger_mode'] ?? 'ok') === 'e500') $err(500, 'INTERNAL', 'Lỗi máy chủ');
    if (empty($_GET['from']) || empty($_GET['to'])) $err(400, 'VALIDATION', 'Cần from, to');
    $wh = trim((string) ($_GET['warehouseCodes'] ?? ''));
    $out(200, ['ok' => true, 'data' => ['from' => $_GET['from'], 'to' => $_GET['to'], 'rows' => array_values((array) ($ctl['stock_ledger'][$wh !== '' ? $wh : '*'] ?? []))]]);
}
$err(404, 'NOT_FOUND', 'Không có đường ' . $path);
