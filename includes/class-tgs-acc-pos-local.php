<?php
/**
 * CẦU NỐI CHO SHOP NGUỒN `local` CỦA tgs_pos (G6b — kế hoạch KE-HOACH-DOC-LAP-KE-TOAN; ADR G0: POS là nơi gốc của chứng từ bán,
 * kế toán nhận qua hộp thư đi và chỉ trả biên nhận).
 *
 * tgs_pos (lớp dưới) mở ba móc; cầu nối (lớp trên) gắn vào. Cầu nối tắt / chưa nối kế toán → tgs_pos vẫn bán (P-0): hộp thư nằm chờ,
 * đối soát vẫn chạy, đổi nguồn chỉ xét ca WP. Lớp này KHÔNG gọi lớp / hàm nào của tgs_pos — chỉ nhận tham số của móc.
 *
 * XÁC THỰC (chốt anh Hoàng 24/12, NT-BH-140 §5 hướng (a)): khoá API website (documents:write) KHÔNG có pos:sell / phieu-ban:read và KHÔNG
 * được mở rộng → cả ba việc gọi bằng PHIÊN Core của cầu nối (TGS_Acc_Ketoan_Session: vé WordPress gắn chi nhánh của shop, chỉ quyền cần
 * dùng, đổi ở /api/v1/auth/wp-sso, đệm theo blog + chi nhánh, đổi lại khi 401). "Đã nối" = blog có URL + khoá kế toán VÀ mạng có khoá
 * chung đăng nhập WordPress (WP_SSO_SECRET).
 *
 * 1. Bộ lọc `tgs_pos_local_outbox_transport` → đường gửi send(): dòng hộp thư topic `pos.order` → POST /api/v1/m/pos/orders
 *    (phiên pos:sell). Thân = payload.draft NGUYÊN VẸN (số WP `reservedCode`, `offlineCreatedAt`, `branchCode`, `shiftId`) + `codeSource: "wp"`
 *    (NT-BH-140: kế toán dùng nguyên số WP, nâng bộ đếm). Header Idempotency-Key `pos-order:<id đơn>` + X-Branch. Chưa nối hoặc shop
 *    đang tạm dừng (wp tgs-acc pause) → KHÔNG gắn (dòng chờ, không tính lần thử; tgs_pos ghi NO_TRANSPORT).
 *    Kết quả (classify(), NT-BH-140 §5):
 *      2xx (đơn mới / đơn cũ khi gửi lại)               → ok + biên nhận {orderId, orderCode, outcome, docKey?, reservedCode, codeMatch, at}
 *      mất mạng / quá giờ / không phải JSON / 5xx / 401 / 403 / 408 / 425 / 429 / blog chưa nối / PERIOD_LOCKED / POSTING_FAILED /
 *      POS_CODE_TAKEN KHÔNG có codeSource                → lỗi tạm (tgs_pos thử lại có giãn cách)
 *      POS_CODE_TAKEN + codeSource 'wp' (số WP trùng đơn khác), POS_ORDER_ID_REUSED, 400 / 422 VALIDATION_ERROR, 4xx khác → lỗi hẳn (dead)
 *    Lỗi ghi vào hộp thư / nhật ký CHỈ mã lỗi, HTTP, lý do, codeSource, id dòng / id đơn — không số tiền, không khách, không thân.
 *
 * 2. Móc `tgs_pos_local_reconcile_bh10_sweep` (blog, ngày) → bh10_sweep() (cũng chạy tay: wp tgs-acc bh10-sweep --shop= --date=), phiên
 *    phieu-ban:read: GET /api/v1/m/phieu-ban/docs?docType=sale|sale_return&status=approved|cancelled&branchCodes=&from=&to=&pageSize=500
 *    (meta.total lật trang), từ con trỏ (ngày chứng từ) lùi số ngày cửa sổ G2 (TGS_Acc_Ledger_Guard window_days) tới ngày đối soát — phiếu
 *    ngày cũ duyệt muộn mang ngày cũ nên luôn quét lại vài ngày gần nhất, khử trùng theo khoá pg:<id>. Phiếu đã ghi sổ mà website chưa có
 *    bản sao → đọc chi tiết GET /docs/:id → sự kiện phieu-ban.doc.recorded (id `bh10-sweep:<docId>:approved`; phiếu trả gắn phiếu gốc theo
 *    originalDocId hoặc số phiếu gốc trong sổ shop) đi đúng đường TGS_Acc_Ketoan_Events::receive (hộp nhận, chống chéo nguồn + chờ xem G2,
 *    TGS_Acc_Ledger_Mirror); phiếu đã huỷ mà bản sao còn → phieu-ban.doc.cancelled. Bản số = ledgerVersion nếu kế toán trả, không thì 1.
 *    Phiếu đang chờ xem / đã bỏ / bị từ chối ở hộp nhận (chủ thể phieu-ban.doc:<id>) → không dựng lại. Con trỏ chỉ tiến khi đọc hết không
 *    lỗi. Kết quả lưu option của blog `tgs_acc_bh10_sweep` + action `tgs_acc_bh10_sweep_done`.
 *
 * 3. Bộ lọc `tgs_pos_source_mode_shift_open` (bool $open, blog, cũ, mới) → shift_open(): ca WP đã mở → giữ true. Không thì hỏi kế toán
 *    GET /api/v1/m/pos/shifts/current?branch= (phiên pos:sell, chờ 8 giây): data null → không có ca; có ca → true. Blog chưa nối kế toán →
 *    giữ nguyên $open. Kế toán không trả lời / lỗi / không đổi được phiên / thiếu mã chi nhánh / shop tạm dừng = "chưa biết": tgs_pos chỉ
 *    nhận bool → "chưa biết" = true (CHẶN đổi, chốt 24/12) — bộ lọc `tgs_acc_shift_open_unknown` hoặc hằng TGS_ACC_SHIFT_UNKNOWN_ALLOW=true
 *    cho đổi khi chưa biết (quản trị mạng tự chịu).
 *
 * @package tgs_accounting_bridge
 */
// [2026-12-24 Nguyễn Văn Thủy] G6b — cầu nối gắn ba móc của shop nguồn local: đường gửi hộp thư, quét BH10 hằng đêm, ca kế toán khi đổi nguồn (đóng góp)

if (!defined('ABSPATH')) {
    exit;
}

final class TGS_Acc_Pos_Local
{
    const ORDERS_PATH = '/api/v1/m/pos/orders';
    const SHIFT_PATH = '/api/v1/m/pos/shifts/current';
    const DOCS_PATH = '/api/v1/m/phieu-ban/docs';
    const SEND_TIMEOUT = 20;
    const SWEEP_TIMEOUT = 30;
    const SWEEP_PAGE = 500;
    const SWEEP_MAX_PAGES = 50;
    const SWEEP_MAX_DAYS = 31;
    const SWEEP_OPTION = 'tgs_acc_bh10_sweep';
    /** Mã lỗi / lý do kế toán coi là tạm thời (kỳ khoá, định khoản lỗi) — NT-BH-140 §5: pending + giãn cách. */
    const TEMP_CODES = ['PERIOD_LOCKED', 'POSTING_FAILED'];
    /** Quyền phiên cho từng việc (TGS_Acc_Ketoan_Session) — không mở rộng khoá website. */
    const PERMS_SELL = ['pos:sell'];
    const PERMS_BH10 = ['phieu-ban:read'];
    /** Loại phiếu quét: bán (BH10) + trả (BH11). */
    const SWEEP_KINDS = ['sale', 'sale_return'];

    public static function init()
    {
        add_filter('tgs_pos_local_outbox_transport', [__CLASS__, 'transport_filter'], 10, 1);
        add_action('tgs_pos_local_reconcile_bh10_sweep', [__CLASS__, 'bh10_sweep'], 10, 2);
        add_filter('tgs_pos_source_mode_shift_open', [__CLASS__, 'shift_open'], 10, 4);
    }

    /** Blog đã nối kế toán (URL + khoá) VÀ có khoá chung đăng nhập WordPress để đổi vé lấy phiên (TGS_Acc_Ketoan_Session). */
    private static function connected($blog_id)
    {
        return class_exists('TGS_Acc_Config') && class_exists('TGS_Acc_Ketoan_Session') && TGS_Acc_Config::ready_for((int) $blog_id)
            && (string) TGS_Acc_Config::sso_secret() !== '';
    }

    private static function branch_of($blog_id)
    {
        return class_exists('TGS_Acc_Source') ? strtoupper(trim((string) TGS_Acc_Source::shop_code((int) $blog_id))) : '';
    }

    private static function paused($blog_id)
    {
        return class_exists('TGS_Acc_Events') && TGS_Acc_Events::paused((int) $blog_id);
    }

    /* ------------------------------------------------------------------ */
    /* 1. Đường gửi hộp thư đi                                             */
    /* ------------------------------------------------------------------ */

    /** @param mixed $current đường gửi đang có (null nếu chưa ai gắn) */
    public static function transport_filter($current)
    {
        if (is_callable($current)) return $current;
        $blog = (int) get_current_blog_id();
        if (!self::connected($blog) || self::paused($blog)) return $current;
        return [__CLASS__, 'send'];
    }

    /**
     * Gửi một dòng hộp thư. @return array{ok:bool, receipt?:array, permanent?:bool, error?:string}
     */
    public static function send($topic, array $payload, array $row)
    {
        $oid = (int) ($row['outbox_id'] ?? 0);
        if ((string) $topic !== 'pos.order') {
            return self::fail($oid, '', ['ok' => false, 'permanent' => true, 'error' => 'POS_OUTBOX_TOPIC: cầu nối chưa gửi loại ' . substr((string) $topic, 0, 40)]);
        }
        $draft = is_array($payload['draft'] ?? null) ? $payload['draft'] : [];
        $id = (string) ($draft['id'] ?? '');
        if ($id === '' || !preg_match('/^[A-Za-z0-9._:-]{8,64}$/', $id)) {
            return self::fail($oid, $id, ['ok' => false, 'permanent' => true, 'error' => 'POS_OUTBOX_PAYLOAD: thiếu id đơn']);
        }
        $blog = (int) get_current_blog_id();
        if (!self::connected($blog)) {
            return self::fail($oid, $id, ['ok' => false, 'error' => 'KETOAN_NOT_CONFIGURED: blog chưa có URL / khoá kế toán / khoá đăng nhập WordPress']);
        }
        $branch = strtoupper(trim((string) ($draft['branchCode'] ?? ''))) ?: self::branch_of($blog);
        // NT-BH-140: thân = payload.draft nguyên vẹn + codeSource "wp" (kế toán dùng nguyên số WP, nâng bộ đếm; vắng trường = đánh lại số).
        $body = $draft;
        $body['codeSource'] = 'wp';
        $headers = ['Idempotency-Key' => 'pos-order:' . $id];
        if ($branch !== '') $headers['X-Branch'] = $branch;
        $keep = TGS_Acc_Api_Client::$request_timeout;
        TGS_Acc_Api_Client::$request_timeout = max(1, (int) apply_filters('tgs_acc_pos_local_send_timeout', self::SEND_TIMEOUT));
        try {
            $res = TGS_Acc_Ketoan_Session::call($blog, $branch, self::PERMS_SELL, static function (TGS_Acc_Api_Client $c) use ($headers, $body) {
                return $c->with_headers($headers)->post_json(self::ORDERS_PATH, $body);
            });
        } finally {
            TGS_Acc_Api_Client::$request_timeout = $keep;
        }
        if (is_wp_error($res)) {
            return self::fail($oid, $id, self::classify($res));
        }
        return ['ok' => true, 'receipt' => self::receipt($res, $draft)];
    }

    /**
     * Biên nhận từ data của POST /pos/orders (201 đơn mới hoặc đơn cũ khi gửi lại) — NT-BH-140 §5: orderCode = order.code, outcome =
     * order.offlineReview.outcome (posted | pending_approval), docKey nếu có. Chỉ id / số / trạng thái, không tiền, không khách.
     */
    public static function receipt(array $data, array $draft)
    {
        $order = is_array($data['order'] ?? null) ? $data['order'] : [];
        $code = (string) ($order['code'] ?? '');
        $reserved = strtoupper(trim((string) ($draft['reservedCode'] ?? '')));
        $review = is_array($order['offlineReview'] ?? null) ? $order['offlineReview'] : [];
        $r = [
            'status' => 'accepted',
            'orderId' => (string) ($order['id'] ?? ($draft['id'] ?? '')),
            'orderCode' => $code,
            'code' => $code,
            'reservedCode' => $reserved,
            'codeMatch' => $reserved !== '' && strtoupper($code) === $reserved,
            'outcome' => isset($review['outcome']) ? preg_replace('/[^a-z_]/', '', (string) $review['outcome']) : null,
            'at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        $doc_key = (string) ($order['docKey'] ?? ($data['docKey'] ?? ''));
        if ($doc_key !== '') $r['docKey'] = substr($doc_key, 0, 120);
        return $r;
    }

    /**
     * Lỗi gọi kế toán → kết quả cho hộp thư (hàm thuần). Chỉ mã, HTTP, lý do — không lấy thông điệp (có thể mang tên khách / số liệu).
     * @return array{ok:false, permanent?:true, error:string}
     */
    public static function classify(WP_Error $e)
    {
        $data = $e->get_error_data();
        $http = is_array($data) ? (int) ($data['status'] ?? 0) : 0;
        $reason = is_array($data) ? (string) ($data['reason'] ?? '') : '';
        $code = (string) $e->get_error_code();
        $source = is_array($data) ? (string) ($data['code_source'] ?? '') : '';
        $not_linked = class_exists('TGS_Acc_Install') && defined('TGS_Acc_Install::NOT_LINKED') && in_array($reason, (array) TGS_Acc_Install::NOT_LINKED, true);
        // NT-BH-140 §5: POS_CODE_TAKEN + codeSource 'wp' = số WP trùng đơn khác ở kế toán → hẳn; không có codeSource = va chạm đồng thời → gửi lại.
        $taken_temp = $reason === 'POS_CODE_TAKEN' && $source !== 'wp';
        $temp = $http === 0 || $http >= 500 || in_array($http, [401, 403, 408, 425, 429], true) || $not_linked || $taken_temp
            || in_array($code, self::TEMP_CODES, true) || in_array($reason, self::TEMP_CODES, true);
        $msg = preg_replace('/[^A-Za-z0-9_.:-]/', '', $code) . ($http ? ' HTTP ' . $http : '') . ($reason !== '' ? ' ' . preg_replace('/[^A-Za-z0-9_.:-]/', '', $reason) : '')
            . ($source !== '' ? ' codeSource=' . preg_replace('/[^a-z]/', '', $source) : '');
        if ($http === 0) $msg .= $code === 'ketoan_bad_response' ? ' (kế toán trả không phải JSON)' : ' (không tới được kế toán)';
        $out = ['ok' => false, 'error' => trim($msg)];
        if (!$temp) $out['permanent'] = true;
        return $out;
    }

    private static function fail($outbox_id, $order_id, array $res)
    {
        error_log(sprintf('[tgs_acc_pos_local] gửi hộp thư dòng %d đơn %s: %s — %s', (int) $outbox_id, substr((string) $order_id, 0, 64),
            empty($res['permanent']) ? 'lỗi tạm' : 'lỗi hẳn', (string) ($res['error'] ?? '')));
        return $res;
    }

    /* ------------------------------------------------------------------ */
    /* 2. Quét BH10 hằng đêm                                               */
    /* ------------------------------------------------------------------ */

    /** Trạng thái quét của blog: {cursor, at, last}. */
    public static function sweep_state($blog_id)
    {
        $s = TGS_Acc_Site::opt((int) $blog_id, self::SWEEP_OPTION, []);
        return is_array($s) ? $s : [];
    }

    /** Khoảng ngày cần đọc (hàm thuần): từ (con trỏ hoặc ngày) lùi $window ngày, không quá SWEEP_MAX_DAYS ngày trước $date. */
    public static function sweep_range($date, $cursor, $window)
    {
        $to = $date;
        $base = (is_string($cursor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $cursor) && $cursor < $date) ? $cursor : $date;
        $from = gmdate('Y-m-d', strtotime($base . ' -' . max(0, (int) ceil((float) $window)) . ' days'));
        $floor = gmdate('Y-m-d', strtotime($date . ' -' . self::SWEEP_MAX_DAYS . ' days'));
        return [$from < $floor ? $floor : $from, $to];
    }

    /**
     * @param int    $blog_id shop (móc của tgs_pos truyền get_current_blog_id())
     * @param string $date    ngày đối soát Y-m-d
     * @return array tóm tắt (cũng lưu ở option của blog)
     */
    public static function bh10_sweep($blog_id = 0, $date = '')
    {
        $blog = (int) $blog_id ?: (int) get_current_blog_id();
        $date = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : current_time('Y-m-d');
        $sum = ['date' => $date, 'blog' => $blog, 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'ok' => false, 'fetched' => 0, 'present' => 0, 'held' => 0,
            'applied' => 0, 'returns' => 0, 'cancelled' => 0, 'skipped' => 0, 'refused' => 0, 'failed' => 0, 'errors' => []];
        if (!self::connected($blog) || self::paused($blog)) {
            $sum['skipped_reason'] = self::paused($blog) ? 'paused' : 'not_connected';
            return self::sweep_save($blog, $sum, null);
        }
        $branch = self::branch_of($blog);
        if ($branch === '') {
            $sum['skipped_reason'] = 'no_branch';
            return self::sweep_save($blog, $sum, null);
        }
        $state = self::sweep_state($blog);
        $window = class_exists('TGS_Acc_Ledger_Guard') ? TGS_Acc_Ledger_Guard::setting('window_days') : 3;
        [$from, $to] = self::sweep_range($date, $state['cursor'] ?? '', $window);
        $sum += ['from' => $from, 'to' => $to, 'branch' => $branch];
        $complete = true;
        $keep = TGS_Acc_Api_Client::$request_timeout;
        TGS_Acc_Api_Client::$request_timeout = self::SWEEP_TIMEOUT;
        try {
            // NT-BH-140 §5: lọc status=approved (+ một lượt status=cancelled để huỷ bản sao còn sót), pageSize ≤ 500, meta.total lật trang,
            // chi tiết từng phiếu qua /docs/:id; cả phiếu bán (sale, BH10) lẫn phiếu trả (sale_return, BH11).
            foreach (self::SWEEP_KINDS as $kind) {
                foreach (['approved', 'cancelled'] as $status) {
                    if (!self::sweep_list($blog, $branch, $kind, $status, $from, $to, $sum)) {
                        $complete = false;
                        break 2;
                    }
                }
            }
        } finally {
            TGS_Acc_Api_Client::$request_timeout = $keep;
        }
        $sum['ok'] = $complete && $sum['failed'] === 0;
        return self::sweep_save($blog, $sum, $complete ? max($date, (string) ($state['cursor'] ?? '')) : null);
    }

    /** Một danh sách (loại × trạng thái), lật hết trang. @return bool đọc hết không lỗi */
    private static function sweep_list($blog, $branch, $kind, $status, $from, $to, array &$sum)
    {
        for ($page = 1; $page <= self::SWEEP_MAX_PAGES; $page++) {
            $q = ['docType' => $kind, 'status' => $status, 'branchCodes' => $branch, 'from' => $from, 'to' => $to, 'page' => $page, 'pageSize' => self::SWEEP_PAGE];
            $res = TGS_Acc_Ketoan_Session::call($blog, $branch, self::PERMS_BH10, static function (TGS_Acc_Api_Client $c) use ($q) {
                return $c->get(self::DOCS_PATH, $q);
            });
            if (is_wp_error($res)) {
                $sum['errors'][] = $kind . '/' . $status . ' ' . self::classify($res)['error'];
                return false;
            }
            $rows = array_values(array_filter((array) $res['data'], 'is_array'));
            foreach ($rows as $doc) {
                $sum['fetched']++;
                if (!self::sweep_one($blog, $branch, $kind, $doc, $sum)) return false;
            }
            $total = (int) ($res['meta']['total'] ?? 0);
            if (count($rows) < self::SWEEP_PAGE || ($total > 0 && $page * self::SWEEP_PAGE >= $total)) return true;
        }
        $sum['errors'][] = 'SWEEP_TOO_MANY_PAGES';
        return false;
    }

    /** Id phiếu bán gốc của phiếu trả: originalDocId (nếu kế toán trả) → tra số phiếu gốc trong sổ shop (bản sao khoá pg:<id>). */
    public static function original_id($blog, array $doc)
    {
        $id = (string) ($doc['originalDocId'] ?? '');
        if (preg_match('/^[0-9a-f-]{36}$/i', $id)) return $id;
        $no = trim((string) ($doc['originalDocNo'] ?? ''));
        if ($no === '') return '';
        global $wpdb;
        $p = $wpdb->get_blog_prefix((int) $blog);
        $src = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT local_ledger_source_id FROM {$p}local_ledger WHERE local_ledger_code = %s AND local_ledger_type = 10 AND (is_deleted = 0 OR is_deleted IS NULL) AND local_ledger_source_id LIKE %s",
            $no, 'pg:%'
        ));
        return count($src) === 1 ? substr((string) $src[0], 3) : '';
    }

    /** @return bool false = lỗi đọc chi tiết (dừng lượt, con trỏ giữ nguyên) */
    private static function sweep_one($blog, $branch, $kind, array $row, array &$sum)
    {
        $id = (string) ($row['id'] ?? '');
        $status = (string) ($row['status'] ?? '');
        if (!preg_match('/^[0-9a-f-]{36}$/i', $id) || strtoupper((string) ($row['branchCode'] ?? $branch)) !== strtoupper($branch)) {
            $sum['skipped']++;
            return true;
        }
        $subject = 'phieu-ban.doc:' . $id;
        $mirrored = TGS_Acc_Ledger_Mirror::has_mirror($blog, $id);
        $role = $kind === 'sale_return' ? 'return' : 'sale';
        $actor = ['type' => 'system', 'id' => 'tgs-acc-bh10-sweep'];
        if ($status === 'approved') {
            if ($mirrored) { $sum['present']++; return true; }
            if (array_intersect(TGS_Acc_Ketoan_Events::subject_statuses($subject), ['held', 'ignored', 'refused'])) { $sum['held']++; return true; }
            $doc = TGS_Acc_Ketoan_Session::call($blog, $branch, self::PERMS_BH10, static function (TGS_Acc_Api_Client $c) use ($id) {
                return $c->get(self::DOCS_PATH . '/' . rawurlencode($id));
            });
            if (is_wp_error($doc)) {
                $sum['errors'][] = substr($id, 0, 36) . ' ' . self::classify($doc)['error'];
                return false;
            }
            $doc = is_array($doc['data'] ?? null) ? $doc['data'] : [];
            $version = (int) ($doc['ledgerVersion'] ?? ($row['ledgerVersion'] ?? 1));
            $data = ['docId' => $id, 'docKey' => 'phieu-ban:' . $id, 'version' => max(1, $version), 'kind' => $kind, 'branchCode' => $branch,
                'cashier' => ['name' => ''], 'doc' => $doc];
            if ($kind === 'sale_return') {
                $orig = self::original_id($blog, $doc);
                if ($orig !== '') $data += ['originalDocKey' => 'phieu-ban:' . $orig, 'originalDocId' => $orig];
            }
            $evt = ['id' => 'bh10-sweep:' . $id . ':approved', 'type' => 'phieu-ban.doc.recorded', 'version' => 1, 'subject' => $subject,
                'occurredAt' => gmdate('Y-m-d\TH:i:s\Z'), 'actor' => $actor, 'data' => $data];
        } elseif ($status === 'cancelled') {
            if (!$mirrored || TGS_Acc_Ledger_Mirror::ledger_id_of($blog, $id, $role) <= 0) { $sum['present']++; return true; }
            $evt = ['id' => 'bh10-sweep:' . $id . ':cancelled', 'type' => 'phieu-ban.doc.cancelled', 'version' => 1, 'subject' => $subject,
                'occurredAt' => gmdate('Y-m-d\TH:i:s\Z'), 'actor' => $actor,
                'data' => ['docId' => $id, 'docKey' => 'phieu-ban:' . $id, 'version' => max(1, (int) ($row['ledgerVersion'] ?? 1)), 'kind' => $kind, 'branchCode' => $branch, 'docNo' => (string) ($row['docNo'] ?? '')]];
        } else {
            $sum['skipped']++; // nháp: chưa ghi sổ
            return true;
        }
        $r = TGS_Acc_Ketoan_Events::receive($evt);
        if (is_wp_error($r)) {
            $sum['failed']++;
            if (count($sum['errors']) < 20) $sum['errors'][] = substr($id, 0, 36) . ' ' . preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) $r->get_error_code());
            return true;
        }
        $st = (string) ($r['status'] ?? '');
        if ($st === 'applied') $sum[$status === 'cancelled' ? 'cancelled' : ($kind === 'sale_return' ? 'returns' : 'applied')]++;
        elseif ($st === 'held' || $st === 'ignored') $sum['held']++;
        elseif ($st === 'refused') $sum['refused']++;
        else $sum['skipped']++;
        return true;
    }

    private static function sweep_save($blog, array $sum, $cursor)
    {
        $state = self::sweep_state($blog);
        if ($cursor !== null) $state['cursor'] = $cursor;
        $state['at'] = $sum['at'];
        $state['last'] = $sum;
        TGS_Acc_Site::set((int) $blog, self::SWEEP_OPTION, $state);
        error_log(sprintf('[tgs_acc_pos_local] quét BH10 site %d ngày %s: %s đọc %d, có sẵn %d, ghi %d (+%d phiếu trả), huỷ %d, chờ xem %d, từ chối %d, lỗi %d%s',
            (int) $blog, $sum['date'], $sum['ok'] ? 'xong' : 'chưa xong', $sum['fetched'], $sum['present'], $sum['applied'], $sum['returns'], $sum['cancelled'],
            $sum['held'], $sum['refused'], $sum['failed'], isset($sum['skipped_reason']) ? ' (bỏ qua: ' . $sum['skipped_reason'] . ')' : ''));
        do_action('tgs_acc_bh10_sweep_done', (int) $blog, $sum);
        return $sum;
    }

    /* ------------------------------------------------------------------ */
    /* 3. Ca kế toán khi đổi nguồn                                         */
    /* ------------------------------------------------------------------ */

    /** Ca kế toán của shop: true | false | null (chưa biết). Blog chưa nối kế toán → false. */
    public static function accounting_shift_open($blog_id)
    {
        $blog = (int) $blog_id;
        if (!TGS_Acc_Config::ready_for($blog)) return false; // chưa nối kế toán: không có ca kế toán
        if (!self::connected($blog) || self::paused($blog)) return null; // nối mà không đổi được phiên / tạm dừng: chưa biết
        $branch = self::branch_of($blog);
        if ($branch === '') return null;
        $res = TGS_Acc_Ketoan_Session::call($blog, $branch, self::PERMS_SELL, static function (TGS_Acc_Api_Client $c) use ($branch) {
            return $c->quick_get(self::SHIFT_PATH, ['branch' => $branch]);
        });
        if (is_wp_error($res)) {
            error_log(sprintf('[tgs_acc_pos_local] hỏi ca kế toán site %d: %s', $blog, self::classify($res)['error']));
            return null;
        }
        return !empty($res['data']);
    }

    /** @param bool $open ca WP (tgs_pos đã xét) */
    public static function shift_open($open, $blog_id = 0, $prev = '', $mode = '')
    {
        if ($open) return true;
        $blog = (int) $blog_id ?: (int) get_current_blog_id();
        $acc = self::accounting_shift_open($blog);
        if ($acc !== null) return $acc;
        $allow = defined('TGS_ACC_SHIFT_UNKNOWN_ALLOW') && TGS_ACC_SHIFT_UNKNOWN_ALLOW;
        $block = (bool) apply_filters('tgs_acc_shift_open_unknown', !$allow, $blog, (string) $prev, (string) $mode);
        error_log(sprintf('[tgs_acc_pos_local] site %d đổi nguồn %s → %s: chưa biết ca kế toán — %s', $blog, (string) $prev, (string) $mode, $block ? 'chặn' : 'cho đổi'));
        return $block;
    }
}

TGS_Acc_Pos_Local::init();
