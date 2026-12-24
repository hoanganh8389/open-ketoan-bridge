<?php
/**
 * Máy kế toán GIẢ cho bài kiểm G6b (router của php -S) — KHÔNG phải mã chạy thật.
 *   G6B_STUB_DIR=<thư mục tạm> php -S 127.0.0.1:<cổng> tests/g6b-stub-ke-toan.php
 * Đọc <dir>/control.json (bài kiểm ghi), ghi mỗi lượt gọi vào <dir>/calls.jsonl (đường, header khoá chống trùng / chi nhánh, id đơn,
 * số WP, offlineCreatedAt — không thân đầy đủ).
 *   POST /api/v1/m/pos/orders   control.orders[<id đơn>] = ok | dup | conflict | validation | taken | e500 | e503 | html | auth | slow
 *   GET  /api/v1/m/phieu-ban/docs  control.docs = [TradeDoc…] (lọc branchCodes, from/to theo docDate, phân trang page/pageSize);
 *                                  control.docs_mode = ok | e500
 *   GET  /api/v1/m/pos/shifts/current  control.shift = open | none | e500 | slow
 */
// [2026-12-24 Nguyễn Văn Thủy] G6b — máy kế toán giả cho bài kiểm cầu nối shop nguồn local (đóng góp)
$dir = getenv('G6B_STUB_DIR') ?: sys_get_temp_dir();
$ctl = json_decode((string) @file_get_contents($dir . '/control.json'), true) ?: [];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$body = json_decode((string) file_get_contents('php://input'), true);
$h = static function ($n) { $k = 'HTTP_' . strtoupper(str_replace('-', '_', $n)); return $_SERVER[$k] ?? ''; };
$out = static function ($status, $json) { http_response_code($status); header('Content-Type: application/json'); echo json_encode($json, JSON_UNESCAPED_UNICODE); exit; };
$err = static function ($status, $code, $msg, $details = []) use ($out) { $out($status, ['ok' => false, 'error' => ['code' => $code, 'message' => $msg] + ($details ? ['details' => $details] : [])]); };
$log = ['t' => microtime(true), 'm' => $method, 'path' => $path, 'q' => $_GET, 'key' => $h('X-Api-Key') !== '' ? 'set' : '', 'idem' => $h('Idempotency-Key'), 'branch' => $h('X-Branch')];
if (is_array($body)) $log += ['id' => $body['id'] ?? null, 'reservedCode' => $body['reservedCode'] ?? null, 'offlineCreatedAt' => $body['offlineCreatedAt'] ?? null, 'branchCode' => $body['branchCode'] ?? null, 'shiftId' => $body['shiftId'] ?? null];
file_put_contents($dir . '/calls.jsonl', json_encode($log, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);

if ($h('X-Api-Key') === '') $err(401, 'UNAUTHORIZED', 'Thiếu khoá');

if ($method === 'POST' && $path === '/api/v1/m/pos/orders') {
    $id = (string) ($body['id'] ?? '');
    $mode = $ctl['orders'][$id] ?? 'ok';
    $order = ['id' => $id, 'code' => (string) ($ctl['codes'][$id] ?? ($body['reservedCode'] ?? 'BH0000000001')), 'total' => 238000, 'customer' => ['name' => 'Khách lẻ']];
    if (!empty($body['offlineCreatedAt'])) $order['offlineReview'] = ['reasons' => []];
    switch ($mode) {
        case 'ok': $out(201, ['ok' => true, 'data' => ['order' => $order, 'nextReservedCodes' => [], 'einvoiceReview' => ['required' => false, 'lines' => [], 'warnings' => []]]]);
        case 'dup': header('Idempotent-Replayed: true'); $out(200, ['ok' => true, 'data' => ['order' => $order, 'nextReservedCodes' => [], 'einvoiceReview' => ['required' => false, 'lines' => [], 'warnings' => []]]]);
        case 'conflict': $err(409, 'CONFLICT', 'Đơn đã nhận với nội dung khác', ['reason' => 'POS_ORDER_ID_REUSED', 'orderId' => $id]);
        case 'validation': $err(422, 'VALIDATION_ERROR', 'Khách Nguyễn Văn A thiếu SĐT — 238.000đ', ['field' => 'customer']);
        case 'taken': $err(409, 'CONFLICT', 'Mã phiếu vừa được máy khác dùng — gửi lại đơn', ['reason' => 'POS_CODE_TAKEN']);
        case 'e500': $err(500, 'INTERNAL', 'Lỗi máy chủ');
        case 'e503': $err(503, 'UNAVAILABLE', 'Bận');
        case 'html': http_response_code(502); header('Content-Type: text/html'); echo '<html>Bad gateway</html>'; exit;
        case 'auth': $err(403, 'FORBIDDEN', 'Khoá không có quyền pos:sell');
        case 'slow': sleep((int) ($ctl['slow'] ?? 5)); $out(201, ['ok' => true, 'data' => ['order' => $order]]);
    }
}
if ($method === 'GET' && $path === '/api/v1/m/phieu-ban/docs') {
    if (($ctl['docs_mode'] ?? 'ok') === 'e500') $err(500, 'INTERNAL', 'Lỗi máy chủ');
    $br = array_filter(array_map('trim', explode(',', (string) ($_GET['branchCodes'] ?? ''))));
    $rows = array_values(array_filter((array) ($ctl['docs'] ?? []), static function ($d) use ($br) {
        if (($d['docType'] ?? 'sale') !== ($_GET['docType'] ?? 'sale')) return false;
        if ($br && !in_array($d['branchCode'], $br, true)) return false;
        if (!empty($_GET['from']) && $d['docDate'] < $_GET['from']) return false;
        if (!empty($_GET['to']) && $d['docDate'] > $_GET['to']) return false;
        return true;
    }));
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $size = max(1, (int) ($_GET['pageSize'] ?? 50));
    $out(200, ['ok' => true, 'data' => array_slice($rows, ($page - 1) * $size, $size), 'meta' => ['total' => count($rows), 'page' => $page, 'pageSize' => $size]]);
}
if ($method === 'GET' && $path === '/api/v1/m/pos/shifts/current') {
    $m = $ctl['shift'] ?? 'none';
    if ($m === 'e500') $err(500, 'INTERNAL', 'Lỗi máy chủ');
    if ($m === 'slow') sleep(10);
    $out(200, ['ok' => true, 'data' => $m === 'open' ? ['id' => 'ca-1', 'branchCode' => $_GET['branch'] ?? ''] : null]);
}
$err(404, 'NOT_FOUND', 'Không có đường ' . $path);
