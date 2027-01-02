<?php
/**
 * CẦU NỐI CHO SHOP NGUỒN `local` CỦA tgs_pos (G6b — kế hoạch KE-HOACH-DOC-LAP-KE-TOAN; ADR G0: POS là nơi gốc của chứng từ bán,
 * kế toán nhận qua hộp thư đi và chỉ trả biên nhận).
 *
 * tgs_pos (lớp dưới) mở ba móc; cầu nối (lớp trên) gắn vào. Cầu nối tắt / chưa nối kế toán → tgs_pos vẫn bán (P-0): hộp thư nằm chờ,
 * đối soát vẫn chạy, đổi nguồn chỉ xét ca WP. Lớp này chỉ dùng tgs_pos qua tham số của móc, bảng tgs_pos_local_orders (đọc thu ngân của
 * đơn) và vé thu ngân TGS_POS_React_Shell::ticket() (qua TGS_Acc_Ketoan_Session, có class_exists / method_exists).
 *
 * XÁC THỰC (chốt anh Hoàng 24/12, NT-BH-140 §5 hướng (a); luồng máy chủ kế toán xác nhận 24/12): khoá API website (documents:write) KHÔNG có
 * pos:sell / phieu-ban:read và KHÔNG được mở rộng.
 *   - Gửi đơn + hỏi ca: PHIÊN của thu ngân (TGS_Acc_Ketoan_Session: vé thu ngân của tgs_pos thu hẹp về pos:sell, gắn chi nhánh của shop,
 *     đổi ở /api/v1/auth/wp-sso, đệm theo blog + người dùng, đổi lại khi 401). Gửi đơn: thu ngân = người ghi đơn (tgs_pos_local_orders.
 *     user_id, hoặc order.cashierId `user:<id>`). Hỏi ca: người đang đổi nguồn (quản trị mạng).
 *   - Quét BH10 (chốt 24/12, phương án (1)): vé RIÊNG của tài khoản kỹ thuật theo shop do tgs_pos ký (TGS_POS_Sweep_Ticket — quyền đúng
 *     ['phieu-ban:read'], gắn chi nhánh, 60 giây, một lần; quản trị mạng bật: wp tgs-pos sweep-account enable --shop=<blog>) → wp-sso →
 *     Bearer. Cầu nối gắn client này vào bộ lọc `tgs_acc_bh10_client` (bh10_session_client); không bao giờ dùng khoá website cho quét.
 *     Shop chưa bật tài khoản quét → bỏ qua (`no_sweep_account`), con trỏ giữ nguyên.
 * "Đã nối" (gắn đường gửi) = blog có URL + khoá kế toán VÀ có khoá chung ký vé (TGS_POS_SSO_SECRET / WP_SSO_SECRET của cầu nối) VÀ tgs_pos
 * có hàm ký vé thu ngân.
 *
 * 1. Bộ lọc `tgs_pos_local_outbox_transport` → đường gửi send(): dòng hộp thư topic `pos.order` → POST /api/v1/m/pos/orders
 *    (phiên thu ngân, pos:sell). Thân = payload.draft NGUYÊN VẸN (số WP `reservedCode`, `offlineCreatedAt`, `branchCode`, `shiftId`) + `codeSource: "wp"`
 *    (NT-BH-140: kế toán dùng nguyên số WP, nâng bộ đếm). Header Idempotency-Key `pos-order:<id đơn>` + X-Branch. Chưa nối hoặc shop
 *    đang tạm dừng (wp tgs-acc pause) → KHÔNG gắn (dòng chờ, không tính lần thử; tgs_pos ghi NO_TRANSPORT).
 *    [2026-12-25 Võ Hoàng] G8: topic `pos.customer` (khách tạo / sửa ở WP) → send_customer(): POST /api/v1/partners/upsert bằng khoá cổng kế
 *    toán của blog (kênh NT-BH-035 / 106 đang dùng, catalog:read + catalog:write — không mở rộng), gộp theo SĐT, chỉ trường WP đổi.
 *    [2026-12-25 Võ Hoàng] G8: topic `pos.qr` (WP xác nhận đơn QR đã nhận tiền) → send_order_action(): POST /api/v1/m/pos/orders/:id/qr/confirm
 *    (phiên thu ngân, pos:sell, Idempotency-Key `qr-confirm-<id>` — đúng khoá máy bán dùng); topic `pos.cancel` (huỷ đơn chờ) → POST
 *    /orders/:id/cancel (phiên thu ngân thu hẹp về pos:cancel — vé thu ngân vốn có). Dòng `pos.order` cùng đơn chưa gửi xong → chờ
 *    (unreachable WAIT_ORDER, không tính lần thử). Xác nhận tay tới kế toán sau ngày bán → kế toán trả POS_QR_EXPIRED → lỗi hẳn (đối soát báo).
 *    [2026-12-25 Võ Hoàng] G8: topic `pos.return` (phiếu trả ở WP) → send_return(): POST /api/v1/m/pos/returns; `pos.exchange` (đổi hàng ở WP:
 *    phiếu trả + đơn mới) → POST /api/v1/m/pos/exchanges {id, return, order(codeSource wp)} — phiên thu ngân thu hẹp về pos:return (vé
 *    thu ngân vốn có), thu ngân = payload.userId. Đơn gốc chưa tới kế toán → chờ (WAIT_ORDER). Kế toán tính hạn trả theo NGÀY GỬI: quá hạn
 *    ở kế toán (POS_RETURN_EXPIRED — kể cả phiếu đã được người được giao ở WP duyệt) → gửi yêu cầu trả quá hạn id cố định
 *    `wpa-<băm id phiếu>` (POST /return-approvals, lý do + ghi chú kèm người duyệt ở WP), chờ (WAIT_APPROVAL, không tính lần thử) tới khi
 *    kế toán duyệt rồi gửi lại kèm approvalId; bị từ chối → lỗi hẳn (đối soát báo). Lần sau thấy yêu cầu đó đã có (GET /return-approvals/:id)
 *    thì đi thẳng đường có duyệt (khoá Idempotency-Key riêng `...:<approvalId>`).
 *    Kết quả (classify(), NT-BH-140 §5):
 *      2xx (đơn mới / đơn cũ khi gửi lại)               → ok + biên nhận {orderId, orderCode, outcome, docKey?, reservedCode, codeMatch, at}
 *      mất mạng / quá giờ / không phải JSON / 5xx / 401 / 403 / 408 / 425 / 429 / blog chưa nối / PERIOD_LOCKED / POSTING_FAILED /
 *      POS_CODE_TAKEN KHÔNG có codeSource / không lấy được vé thu ngân (SEC-07, + cảnh báo quản trị mạng) → lỗi tạm (thử lại có giãn cách)
 *      POS_CODE_TAKEN + codeSource 'wp' (số WP trùng đơn khác), POS_ORDER_ID_REUSED, 400 / 422 VALIDATION_ERROR, 4xx khác → lỗi hẳn (dead)
 *    Lỗi ghi vào hộp thư / nhật ký CHỈ mã lỗi, HTTP, lý do, codeSource, id dòng / id đơn — không số tiền, không khách, không thân.
 *
 * 2. Móc `tgs_pos_local_reconcile_bh10_sweep` (blog, ngày) → bh10_sweep() (cũng chạy tay: wp tgs-acc bh10-sweep --shop= --date=), cần
 *    phieu-ban:read (xem XÁC THỰC): GET /api/v1/m/phieu-ban/docs?docType=sale|sale_return&status=approved|cancelled&branchCodes=&from=&to=&pageSize=500
 *    (meta.total lật trang), từ con trỏ (ngày chứng từ) lùi số ngày cửa sổ G2 (TGS_Acc_Ledger_Guard window_days) tới ngày đối soát — phiếu
 *    ngày cũ duyệt muộn mang ngày cũ nên luôn quét lại vài ngày gần nhất, khử trùng theo khoá pg:<id>. Phiếu đã ghi sổ mà website chưa có
 *    bản sao → đọc chi tiết GET /docs/:id → sự kiện phieu-ban.doc.recorded (id `bh10-sweep:<docId>:approved`; phiếu trả gắn phiếu gốc theo
 *    originalDocId hoặc số phiếu gốc trong sổ shop) đi đúng đường TGS_Acc_Ketoan_Events::receive (hộp nhận, chống chéo nguồn + chờ xem G2,
 *    TGS_Acc_Ledger_Mirror); phiếu đã huỷ mà bản sao còn → phieu-ban.doc.cancelled. Bản số = ledgerVersion nếu kế toán trả, không thì 1.
 *    Phiếu đang chờ xem / đã bỏ / bị từ chối ở hộp nhận (chủ thể phieu-ban.doc:<id>) → không dựng lại. Con trỏ chỉ tiến khi đọc hết không
 *    lỗi. Kết quả lưu option của blog `tgs_acc_bh10_sweep` + action `tgs_acc_bh10_sweep_done`.
 *
 * 3. Bộ lọc `tgs_pos_source_mode_shift_open` (bool $open, blog, cũ, mới) → shift_open(): ca WP đã mở → giữ true. Không thì hỏi kế toán
 *    GET /api/v1/m/pos/shifts/current?branch= (phiên pos:sell của người đang đổi nguồn; người đó không lấy được vé ở shop → thu ngân của
 *    ca gần nhất ở shop; chờ 8 giây): data null → không có ca; có ca → true. Blog chưa nối kế toán →
 *    giữ nguyên $open. Kế toán không trả lời / lỗi / không đổi được phiên / thiếu mã chi nhánh / shop tạm dừng = "chưa biết": tgs_pos chỉ
 *    nhận bool → "chưa biết" = true (CHẶN đổi, chốt 24/12) — bộ lọc `tgs_acc_shift_open_unknown` hoặc hằng TGS_ACC_SHIFT_UNKNOWN_ALLOW=true
 *    cho đổi khi chưa biết (quản trị mạng tự chịu).
 *
 * 4. [2027-01-02 Võ Hoàng] G10 — bộ lọc `tgs_pos_local_ketoan_order` (null, thân đơn, thu ngân) → ketoan_order(): đơn có voucher / đổi điểm
 *    của shop local gửi NGAY lúc bán (không qua hộp thư) POST /api/v1/m/pos/orders, thân + Idempotency-Key `pos-order:<id>` + X-Branch y như
 *    send() (dòng hộp thư ghi `sent` nên không gửi lại). Phiên thu ngân thu hẹp về PERMS_VOUCHER (pos:sell, catalog:read, loyalty:read,
 *    voucher:use — vé thu ngân vốn có; không mở rộng khoá website). Chờ tối đa VOUCHER_TIMEOUT giây (bộ lọc tgs_acc_pos_local_voucher_timeout).
 *    Bộ lọc `tgs_pos_local_ketoan_ready` → ketoan_ready(): đã nối + không tạm dừng (không → tgs_pos chặn trước khi giữ số phiếu).
 *    Kế toán kiểm + trừ voucher / điểm trong lệnh ghi đơn như hôm nay. Trả {ok, order, receipt} hoặc {ok:false, unreachable, status, code, reason,
 *    message, details}: không tới được / quá giờ / 5xx / 408 / 425 / 429 / chưa nối / tạm dừng = unreachable (tgs_pos chặn voucher / điểm);
 *    4xx khác = kế toán từ chối (giữ lý do + câu kế toán để thu ngân biết voucher nào, vì sao).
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
    /** Quyền phiên thu ngân cho gửi đơn / hỏi ca (TGS_Acc_Ketoan_Session thu hẹp vé về đúng bộ này) — không mở rộng khoá website.
     *  [2026-12-30] Thêm catalog:read (chỉ đọc, vé thu ngân của máy bán vốn có — TGS_POS_React_Shell::ticket_perms): kế toán nhận đơn đọc
     *  core.policy.list (kiểm lại KM đơn mất mạng, mã bỏ tích Xuất VAT, TK hạch toán của chương trình); thiếu quyền thì kế toán nuốt lỗi,
     *  đơn WP vào sổ mà không được kiểm như đơn máy bán gửi thẳng (diễn tập UAT với kế toán thật 30/12). */
    const PERMS_SELL = ['pos:sell', 'catalog:read'];
    /** [2027-01-02 Võ Hoàng] G10 — quyền phiên cho đơn voucher / đổi điểm gửi ngay lúc bán: PERMS_SELL + loyalty:read + voucher:use — cả hai
     *  VÉ THU NGÂN CỦA MÁY BÁN VỐN CÓ (TGS_POS_React_Shell::default_perms), kế toán cần để kiểm voucher (voucher.order.quote) / điểm
     *  (loyalty.redeem.quote) trong giao dịch ghi đơn. Không mở rộng khoá website (đóng góp) */
    const PERMS_VOUCHER = ['pos:sell', 'catalog:read', 'loyalty:read', 'voucher:use'];
    /** G10: chờ kế toán tối đa (giây) — thu ngân đang đứng chờ ở quầy; bộ lọc tgs_acc_pos_local_voucher_timeout. */
    const VOUCHER_TIMEOUT = 10;
    /** Loại phiếu quét: bán (BH10) + trả (BH11). */
    const SWEEP_KINDS = ['sale', 'sale_return'];

    /** Chi nhánh trên vé của phiên quét đang gắn (bh10_session_client đặt). */
    private static $sweep_branch = '';

    public static function init()
    {
        add_filter('tgs_acc_bh10_client', [__CLASS__, 'bh10_session_client'], 10, 2);
        add_filter('tgs_pos_local_outbox_transport', [__CLASS__, 'transport_filter'], 10, 1);
        add_action('tgs_pos_local_reconcile_bh10_sweep', [__CLASS__, 'bh10_sweep'], 10, 2);
        add_filter('tgs_pos_source_mode_shift_open', [__CLASS__, 'shift_open'], 10, 4);
        add_filter('tgs_pos_local_ketoan_order', [__CLASS__, 'ketoan_order'], 10, 3); // [2027-01-02 Võ Hoàng] G10 (đóng góp)
        add_filter('tgs_pos_local_ketoan_ready', [__CLASS__, 'ketoan_ready'], 10, 2);
    }

    /** Blog đã nối kế toán (URL + khoá) VÀ ký được vé thu ngân để đổi phiên (khoá chung SSO + hàm vé của tgs_pos). */
    private static function connected($blog_id)
    {
        $secret = (defined('TGS_POS_SSO_SECRET') && (string) TGS_POS_SSO_SECRET !== '') || (string) TGS_Acc_Config::sso_secret() !== '';
        return class_exists('TGS_Acc_Config') && class_exists('TGS_Acc_Ketoan_Session') && TGS_Acc_Ketoan_Session::available()
            && TGS_Acc_Config::ready_for((int) $blog_id) && $secret;
    }

    /** Thu ngân của đơn: tgs_pos_local_orders.user_id → order.cashierId `user:<id>` → 0. */
    public static function cashier_of($blog, $order_id, array $payload = [])
    {
        global $wpdb;
        $t = $wpdb->get_blog_prefix((int) $blog) . 'tgs_pos_local_orders';
        if ((string) $order_id !== '' && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) === $t) {
            $u = (int) $wpdb->get_var($wpdb->prepare("SELECT user_id FROM {$t} WHERE order_id = %s", (string) $order_id));
            if ($u > 0) return $u;
        }
        $cid = (string) ($payload['order']['cashierId'] ?? '');
        return preg_match('/^user:(\d+)$/', $cid, $m) ? (int) $m[1] : 0;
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
        // [2026-12-25 Võ Hoàng] G8: khách tạo / sửa ở WP của shop nguồn local (đóng góp)
        if ((string) $topic === 'pos.customer') return self::send_customer($payload, $oid);
        if (isset(self::ORDER_ACTIONS[(string) $topic])) return self::send_order_action((string) $topic, $payload, $oid);
        // [2026-12-25 Võ Hoàng] G8: phiếu trả / đổi hàng ở WP của shop nguồn local (đóng góp)
        if ((string) $topic === 'pos.return' || (string) $topic === 'pos.exchange') return self::send_return((string) $topic, $payload, $oid);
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
        $user = self::cashier_of($blog, $id, $payload);
        // NT-BH-140: thân = payload.draft nguyên vẹn + codeSource "wp" (kế toán dùng nguyên số WP, nâng bộ đếm; vắng trường = đánh lại số).
        $body = $draft;
        $body['codeSource'] = 'wp';
        $keep = TGS_Acc_Api_Client::$request_timeout;
        TGS_Acc_Api_Client::$request_timeout = max(1, (int) apply_filters('tgs_acc_pos_local_send_timeout', self::SEND_TIMEOUT));
        try {
            // Phiên thu ngân khoá theo chi nhánh của vé → X-Branch = chi nhánh trên vé (chi nhánh khác → 403 BRANCH_OUT_OF_SCOPE).
            $res = TGS_Acc_Ketoan_Session::call($blog, $user, self::PERMS_SELL, static function (TGS_Acc_Api_Client $c, $branch) use ($id, $body) {
                return $c->with_headers(['Idempotency-Key' => 'pos-order:' . $id, 'X-Branch' => $branch])->post_json(self::ORDERS_PATH, $body);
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
     * [2027-01-02 Võ Hoàng] G10 — bộ lọc `tgs_pos_local_ketoan_order` (tgs_pos TGS_POS_Local_Voucher::send): đơn có voucher / đổi điểm của shop
     * nguồn `local` gửi NGAY POST /api/v1/m/pos/orders bằng phiên thu ngân của người đang bán (PERMS_VOUCHER), cùng thân + Idempotency-Key
     * `pos-order:<id>` như dòng hộp thư đi (send) — kế toán kiểm + trừ voucher / điểm trong giao dịch ghi đơn (khoá theo mã), gửi lại cùng id
     * trả đơn cũ (không trừ hai lần). Chờ tối đa VOUCHER_TIMEOUT giây.
     * @param mixed $current kết quả lớp khác đã gắn (mảng thì giữ)
     * @param array $body thân đơn (tgs_pos dựng như dòng hộp thư: số WP, chi nhánh, ca, offlineCreatedAt, codeSource wp)
     * @return array ['ok' => true, 'order', 'receipt'] | ['ok' => false, 'unreachable' => bool, 'status' => HTTP (0 = không tới được), 'code', 'reason', 'message', 'details'] (đóng góp)
     */
    /** [2027-01-02 Võ Hoàng] G10 — bộ lọc tgs_pos_local_ketoan_ready: blog đã nối (URL + khoá + khoá ký vé) và không tạm dừng gửi (đóng góp) */
    public static function ketoan_ready($current, $blog = 0)
    {
        $blog = (int) ($blog ?: get_current_blog_id());
        return (bool) $current || (self::connected($blog) && !self::paused($blog));
    }

    public static function ketoan_order($current, $body, $user = 0)
    {
        if (is_array($current)) return $current;
        $body = is_array($body) ? $body : [];
        $id = (string) ($body['id'] ?? '');
        $no = static function ($code, $msg, $unreachable = true, $status = 0) {
            return ['ok' => false, 'unreachable' => $unreachable, 'status' => $status, 'code' => $code, 'reason' => '', 'message' => $msg, 'details' => null];
        };
        if ($id === '' || !preg_match('/^[A-Za-z0-9._:-]{8,64}$/', $id)) return $no('VALIDATION_ERROR', 'Thiếu id đơn', false, 400);
        $blog = (int) get_current_blog_id();
        if (!self::connected($blog)) return $no('KETOAN_NOT_CONFIGURED', 'Blog chưa có URL / khoá kế toán / khoá đăng nhập WordPress');
        if (self::paused($blog)) return $no('KETOAN_PAUSED', 'Shop đang tạm dừng gửi kế toán (wp tgs-acc pause)');
        $user = (int) $user ?: (int) get_current_user_id();
        $body['codeSource'] = 'wp';
        $keep = TGS_Acc_Api_Client::$request_timeout;
        TGS_Acc_Api_Client::$request_timeout = max(1, (int) apply_filters('tgs_acc_pos_local_voucher_timeout', self::VOUCHER_TIMEOUT));
        try {
            $res = TGS_Acc_Ketoan_Session::call($blog, $user, self::PERMS_VOUCHER, static function (TGS_Acc_Api_Client $c, $branch) use ($id, $body) {
                return $c->with_headers(['Idempotency-Key' => 'pos-order:' . $id, 'X-Branch' => $branch])->post_json(self::ORDERS_PATH, $body);
            });
        } finally {
            TGS_Acc_Api_Client::$request_timeout = $keep;
        }
        if (!is_wp_error($res)) {
            $res = (array) $res;
            return ['ok' => true, 'order' => is_array($res['order'] ?? null) ? $res['order'] : [], 'receipt' => self::receipt($res, $body)];
        }
        $d = $res->get_error_data();
        $http = is_array($d) ? (int) ($d['status'] ?? 0) : 0;
        $reason = is_array($d) ? (string) ($d['reason'] ?? '') : '';
        $msg = (string) $res->get_error_message();
        // Chi tiết lỗi kế toán (TGS_Acc_Api_Client nối JSON details sau " — ") → trả lại để máy bán báo đúng (voucher nào, đã dùng ở đơn nào).
        $details = null;
        $p = strpos($msg, ' — {');
        if ($p !== false) {
            $j = json_decode(substr($msg, $p + strlen(' — ')), true);
            if (is_array($j)) $details = $j;
            $msg = substr($msg, 0, $p);
        }
        $c = self::classify($res);
        // Không tới được / quá giờ / 5xx / 408 / 425 / 429 / chưa nối = kế toán không trả lời → tgs_pos chặn voucher / điểm.
        $unreachable = $http === 0 || $http >= 500 || in_array($http, [408, 425, 429], true) || (empty($c['permanent']) && !in_array($http, [401, 403], true));
        error_log(sprintf('[tgs_acc_pos_local] G10 đơn %s gửi ngay kế toán: %s', substr($id, 0, 64), (string) ($c['error'] ?? '')));
        return ['ok' => false, 'unreachable' => $unreachable, 'status' => $http, 'code' => (string) $res->get_error_code(), 'reason' => $reason, 'message' => $msg, 'details' => $details];
    }

    /** [2026-12-25 Võ Hoàng] G8 — topic hộp thư → [đường kế toán (sau /orders/<id>), quyền phiên, tiền tố Idempotency-Key, trường thân] (đóng góp) */
    const ORDER_ACTIONS = [
        'pos.qr' => ['/qr/confirm', ['pos:sell'], 'qr-confirm-', ['source', 'amount', 'paymentRef', 'paidAt', 'note']],
        'pos.cancel' => ['/cancel', ['pos:cancel'], 'pos-cancel:', ['reason']],
    ];

    /**
     * [2026-12-25 Võ Hoàng] G8 — dòng hộp thư `pos.qr` / `pos.cancel` của shop nguồn `local` (tgs_pos TGS_POS_Local_Qr) → kế toán, bằng
     * phiên thu ngân của đơn (như máy bán gọi khi kế toán sống). Đơn phải tới kế toán trước: dòng `pos.order` cùng id chưa `sent` → chờ.
     * Kết quả như đơn (classify). Biên nhận {orderId, status, at}.
     */
    public static function send_order_action($topic, array $payload, $oid = 0)
    {
        [$suffix, $perms, $key, $fields] = self::ORDER_ACTIONS[$topic];
        $id = (string) ($payload['orderId'] ?? '');
        if ($id === '' || !preg_match('/^[A-Za-z0-9._:-]{8,64}$/', $id)) {
            return self::fail($oid, $id, ['ok' => false, 'permanent' => true, 'error' => 'POS_OUTBOX_PAYLOAD: thiếu id đơn']);
        }
        $blog = (int) get_current_blog_id();
        if (!self::connected($blog)) {
            return self::fail($oid, $id, ['ok' => false, 'error' => 'KETOAN_NOT_CONFIGURED: blog chưa có URL / khoá kế toán / khoá đăng nhập WordPress']);
        }
        $order_state = self::order_row_state($id);
        if ($order_state !== 'sent') {
            return ['ok' => false, 'unreachable' => true, 'error' => 'WAIT_ORDER: đơn chưa tới kế toán (' . ($order_state === '' ? 'không có dòng pos.order' : $order_state) . ')'];
        }
        $body = [];
        foreach ($fields as $f) {
            if (isset($payload[$f]) && $payload[$f] !== '') $body[$f] = $payload[$f];
        }
        if ($topic === 'pos.cancel' && empty($body['reason'])) $body['reason'] = 'Huỷ đơn chờ thanh toán ở website (kế toán sập)';
        $user = self::cashier_of($blog, $id, $payload);
        $keep = TGS_Acc_Api_Client::$request_timeout;
        TGS_Acc_Api_Client::$request_timeout = max(1, (int) apply_filters('tgs_acc_pos_local_send_timeout', self::SEND_TIMEOUT));
        try {
            $res = TGS_Acc_Ketoan_Session::call($blog, $user, $perms, static function (TGS_Acc_Api_Client $c, $branch) use ($id, $body, $suffix, $key) {
                return $c->with_headers(['Idempotency-Key' => $key . $id, 'X-Branch' => $branch])->post_json(self::ORDERS_PATH . '/' . rawurlencode($id) . $suffix, $body);
            });
        } finally {
            TGS_Acc_Api_Client::$request_timeout = $keep;
        }
        if (is_wp_error($res)) return self::fail($oid, $id, self::classify($res));
        return ['ok' => true, 'receipt' => ['orderId' => $id, 'status' => (string) (((array) $res)['status'] ?? ''), 'at' => gmdate('c')]];
    }

    /** Trạng thái dòng hộp thư ghi đơn (`pos.order`, hoặc `pos.exchange` — đơn mới của đổi hàng) ở blog đang đứng ('' = không có). */
    private static function order_row_state($order_id)
    {
        global $wpdb;
        $t = $wpdb->prefix . 'tgs_pos_outbox';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) !== $t) return '';
        return (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$t} WHERE topic IN ('pos.order', 'pos.exchange') AND ref_id = %s ORDER BY outbox_id DESC LIMIT 1", (string) $order_id));
    }

    const RETURNS_PATH = '/api/v1/m/pos/returns';
    const EXCHANGES_PATH = '/api/v1/m/pos/exchanges';
    const APPROVALS_PATH = '/api/v1/m/pos/return-approvals';
    /** Quyền phiên cho phiếu trả / đổi / yêu cầu trả quá hạn (vé thu ngân vốn có pos:return).
     *  [2026-12-30] Thêm catalog:read (vé thu ngân vốn có): kế toán trả hàng có quà đọc core.policy.list (return-service, quà vượt suất);
     *  thiếu thì 403 → dòng hộp thư `pos.return` chờ mãi (403 tính là chưa tới được kế toán) — diễn tập UAT với kế toán thật 30/12. */
    const PERMS_RETURN = ['pos:return', 'catalog:read'];

    /** Id yêu cầu trả quá hạn cầu nối gửi kế toán cho một phiếu WP (cố định → gửi lại không tạo yêu cầu mới). */
    public static function approval_id($return_id)
    {
        return 'wpa-' . substr(hash('sha256', (string) $return_id), 0, 32);
    }

    /**
     * [2026-12-25 Võ Hoàng] G8 — dòng hộp thư `pos.return` / `pos.exchange` (tgs_pos TGS_POS_Local_Returns) → kế toán, phiên thu ngân của phiếu.
     * Biên nhận {returnId, returnCode, orderId?, orderCode?, approvalId?, at}. Lỗi như đơn (classify); quá hạn → xin duyệt ở kế toán, chờ.
     */
    public static function send_return($topic, array $payload, $oid = 0)
    {
        $exchange = $topic === 'pos.exchange';
        $ret = $exchange ? (is_array($payload['return'] ?? null) ? $payload['return'] : []) : (is_array($payload['draft'] ?? null) ? $payload['draft'] : []);
        $order = $exchange && is_array($payload['draft'] ?? null) ? $payload['draft'] : [];
        $rid = (string) ($ret['id'] ?? '');
        $orig = (string) ($ret['orderId'] ?? '');
        $xid = $exchange ? (string) ($payload['exchangeId'] ?? $rid) : $rid;
        $ok_id = static function ($v) { return $v !== '' && preg_match('/^[A-Za-z0-9._:-]{8,64}$/', $v); };
        if (!$ok_id($rid) || !$ok_id($xid) || $orig === '' || ($exchange && !$ok_id((string) ($order['id'] ?? '')))) {
            return self::fail($oid, $rid, ['ok' => false, 'permanent' => true, 'error' => 'POS_OUTBOX_PAYLOAD: thiếu id phiếu trả / đơn gốc / đơn mới']);
        }
        $blog = (int) get_current_blog_id();
        if (!self::connected($blog)) {
            return self::fail($oid, $rid, ['ok' => false, 'error' => 'KETOAN_NOT_CONFIGURED: blog chưa có URL / khoá kế toán / khoá đăng nhập WordPress']);
        }
        $state = self::order_row_state($orig);
        if ($state !== 'sent') {
            return ['ok' => false, 'unreachable' => true, 'error' => 'WAIT_ORDER: đơn gốc chưa tới kế toán (' . ($state === '' ? 'không có dòng đơn' : $state) . ')'];
        }
        $user = (int) ($payload['userId'] ?? 0) ?: self::cashier_of($blog, $orig, []);
        if ($exchange) $order['codeSource'] = 'wp';
        $apid = self::approval_id($rid);
        $post = static function (TGS_Acc_Api_Client $c, $branch, $approval) use ($exchange, $ret, $order, $xid, $rid) {
            $r = $ret;
            $key = ($exchange ? 'pos-exchange:' . $xid : 'pos-return:' . $rid) . ($approval !== '' ? ':' . $approval : '');
            if ($approval !== '') $r['approvalId'] = $approval;
            $c = $c->with_headers(['Idempotency-Key' => $key, 'X-Branch' => $branch]);
            return $exchange ? $c->post_json(self::EXCHANGES_PATH, ['id' => $xid, 'return' => $r, 'order' => $order]) : $c->post_json(self::RETURNS_PATH, $r);
        };
        $keep = TGS_Acc_Api_Client::$request_timeout;
        TGS_Acc_Api_Client::$request_timeout = max(1, (int) apply_filters('tgs_acc_pos_local_send_timeout', self::SEND_TIMEOUT));
        try {
            $res = TGS_Acc_Ketoan_Session::call($blog, $user, self::PERMS_RETURN, static function (TGS_Acc_Api_Client $c, $branch) use ($post, $apid, $ret, $payload) {
                // 1. Đã xin duyệt ở lần trước → đi thẳng đường có duyệt.
                $ap = $c->get(self::APPROVALS_PATH . '/' . rawurlencode($apid));
                if (is_wp_error($ap) && self::http_of($ap) !== 404) return $ap;
                if (!is_wp_error($ap)) return self::after_approval((array) ($ap['data'] ?? $ap), $c, $branch, $post, $apid);
                // 2. Gửi thường; kế toán báo quá hạn (tính theo ngày gửi) → xin duyệt.
                $res = $post($c, $branch, '');
                if (!is_wp_error($res) || (string) (($res->get_error_data() ?: [])['reason'] ?? '') !== 'POS_RETURN_EXPIRED') return $res;
                $note = self::approval_note($payload);
                $ap = $c->with_headers(['Idempotency-Key' => 'pos-return-approval:' . $apid, 'X-Branch' => $branch])->post_json(self::APPROVALS_PATH, array_filter([
                    'id' => $apid, 'orderId' => (string) $ret['orderId'], 'branchCode' => (string) ($ret['branchCode'] ?? $branch) ?: $branch,
                    'lines' => array_map(static function ($l) { return array_filter(['lineId' => (string) ($l['lineId'] ?? ''), 'qty' => $l['qty'] ?? 0, 'condition' => $l['condition'] ?? null], static function ($v) { return $v !== null; }); }, (array) ($ret['lines'] ?? [])),
                    'refundMethod' => (string) ($ret['refundMethod'] ?? ''), 'reason' => (string) ($ret['reason'] ?? '') ?: 'Trả hàng ở website lúc kế toán sập',
                    'note' => $note,
                ], static function ($v) { return $v !== '' && $v !== null; }));
                if (is_wp_error($ap)) return $ap;
                return self::after_approval((array) $ap, $c, $branch, $post, $apid);
            });
        } finally {
            TGS_Acc_Api_Client::$request_timeout = $keep;
        }
        if (is_array($res) && isset($res['__wait'])) return $res['__wait'];
        if (is_wp_error($res)) return self::fail($oid, $rid, self::classify($res));
        $r = $exchange ? (array) ($res['return'] ?? []) : (array) $res;
        $o = $exchange ? (array) (($res['order'] ?? [])['order'] ?? []) : [];
        $receipt = ['returnId' => $rid, 'returnCode' => (string) ($r['code'] ?? ''), 'at' => gmdate('Y-m-d\TH:i:s\Z')];
        if (!empty($r['approval']['id'])) $receipt['approvalId'] = (string) $r['approval']['id'];
        if ($exchange) $receipt += ['orderId' => (string) ($o['id'] ?? ($order['id'] ?? '')), 'orderCode' => (string) ($o['code'] ?? ''),
            'reservedCode' => (string) ($order['reservedCode'] ?? ''), 'codeMatch' => (string) ($order['reservedCode'] ?? '') !== '' && strtoupper((string) ($o['code'] ?? '')) === strtoupper((string) $order['reservedCode'])];
        return ['ok' => true, 'receipt' => $receipt];
    }

    /** Yêu cầu trả quá hạn ở kế toán → gửi phiếu kèm approvalId (đã duyệt / đã dùng), chờ (đang chờ), lỗi hẳn (bị từ chối). */
    private static function after_approval(array $ap, TGS_Acc_Api_Client $c, $branch, callable $post, $apid)
    {
        $st = (string) ($ap['status'] ?? '');
        if ($st === 'approved' || $st === 'used') return $post($c, $branch, $apid);
        if ($st === 'rejected') {
            return ['__wait' => ['ok' => false, 'permanent' => true, 'error' => 'POS_RETURN_APPROVAL_REJECTED: kế toán từ chối yêu cầu trả quá hạn ' . $apid]];
        }
        return ['__wait' => ['ok' => false, 'unreachable' => true, 'error' => 'WAIT_APPROVAL: chờ kế toán duyệt yêu cầu trả quá hạn ' . $apid . ' (kế toán tính hạn theo ngày nhận)']];
    }

    /** Ghi chú yêu cầu trả quá hạn: phiếu WP + người duyệt ở WP (nếu có). Không tiền, không khách. */
    public static function approval_note(array $payload)
    {
        $code = (string) (($payload['return']['code'] ?? '') ?: ($payload['returnSnapshot']['code'] ?? ''));
        $n = 'Phiếu trả lập ở website lúc kế toán sập' . ($code !== '' ? ' (số WP ' . $code . ')' : '') . '; kế toán nhận sau hạn trả.';
        $la = is_array($payload['localApproval'] ?? null) ? $payload['localApproval'] : null;
        if ($la) {
            $n .= ' Đã được ' . ((string) ($la['decidedByName'] ?? '') ?: 'người được giao') . ' duyệt trả quá hạn ở website' . (!empty($la['decidedAt']) ? ' lúc ' . (string) $la['decidedAt'] : '') . '.';
        }
        return mb_substr($n, 0, 1000);
    }

    /** HTTP của lỗi gọi kế toán (0 = không tới được). */
    private static function http_of(WP_Error $e)
    {
        $d = $e->get_error_data();
        return is_array($d) ? (int) ($d['status'] ?? 0) : 0;
    }

    /** Trường khách gửi kế toán (tên trường core.partner.upsert). */
    const CUSTOMER_FIELDS = ['name', 'address', 'taxCode', 'email'];

    /**
     * [2026-12-25 Võ Hoàng] G8 — dòng hộp thư `pos.customer` (tgs_pos TGS_POS_Local_Customers): khách tạo / sửa ở WP của shop nguồn `local`
     * → POST /api/v1/partners/upsert (core.partner.upsert), GỘP THEO SĐT. Danh tính: khoá cổng kế toán của blog (TGS_Acc_Api_Client::for_blog —
     * đúng kênh cổng thêm khách NT-BH-035 / sửa khách NT-BH-106 đang dùng, catalog:read + catalog:write); KHÔNG mở rộng khoá, không dùng
     * phiên thu ngân. Bước:
     *   1. Tra đối tượng theo SĐT (find_partner_by_phone). Có mà khoá / không phải khách → lỗi hẳn PARTNER_UNUSABLE (kế toán phải mở lại).
     *   2. Mã gửi = mã đối tượng có sẵn (gộp theo SĐT), không có thì SĐT. Chỉ gửi các trường WP đổi (ô khác kế toán giữ nguyên); khách
     *      chưa có ở kế toán thì gửi kèm SĐT + createdBy.
     *   3. Bản sửa sau thắng theo trường: kế toán đang có giá trị khác cả `base` (giá trị WP biết trước khi sửa) lẫn giá trị WP mới = hai bên
     *      cùng sửa khi kế toán sập; kế toán không trả giờ sửa → bản WP (sửa sau cùng bên gửi biết) được ghi, biên nhận liệt kê `conflicts`.
     * Biên nhận: { status: created | updated | unchanged, partnerCode, conflicts: [{field, ketoan, wp}], at }.
     * Lỗi: như đơn (classify — 5xx / 401 / 403 / mất mạng = chờ; 4xx khác = hẳn). Nhật ký lỗi chỉ mã lỗi, không SĐT / tên.
     */
    public static function send_customer(array $payload, $oid = 0)
    {
        $phone = TGS_Acc_Api_Client::phone_digits((string) ($payload['phone'] ?? ''));
        if (strlen($phone) === 11 && strpos($phone, '84') === 0) $phone = '0' . substr($phone, 2);
        if (!preg_match('/^0\d{9}$/', $phone)) {
            return self::fail($oid, '', ['ok' => false, 'permanent' => true, 'error' => 'POS_OUTBOX_PAYLOAD: thiếu SĐT khách']);
        }
        $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : [];
        $client = TGS_Acc_Api_Client::for_blog((int) get_current_blog_id());
        if (!$client->ready()) {
            return self::fail($oid, '', ['ok' => false, 'error' => 'KETOAN_NOT_CONFIGURED: blog chưa có URL / khoá kế toán']);
        }
        $keep = TGS_Acc_Api_Client::$request_timeout;
        TGS_Acc_Api_Client::$request_timeout = max(1, (int) apply_filters('tgs_acc_pos_local_send_timeout', self::SEND_TIMEOUT));
        try {
            $found = $client->find_partner_by_phone($phone);
            if (is_wp_error($found)) return self::fail($oid, 'customer', self::classify($found));
            if ($found && !TGS_Acc_Api_Client::is_active_customer((array) $found)) {
                return self::fail($oid, 'customer', ['ok' => false, 'permanent' => true, 'error' => 'PARTNER_UNUSABLE: SĐT thuộc đối tượng đang khoá hoặc không phải khách hàng bên kế toán']);
            }
            $found = $found ? (array) $found : null;
            $plan = self::customer_plan($phone, $fields, $found, (string) ($payload['name'] ?? ''), (string) ($payload['createdBy'] ?? ''));
            if ($plan['body'] === null) {
                return ['ok' => true, 'receipt' => ['status' => 'unchanged', 'partnerCode' => $plan['code'], 'conflicts' => [], 'at' => gmdate('c')]];
            }
            $res = $client->post_json('/api/v1/partners/upsert', $plan['body']);
        } finally {
            TGS_Acc_Api_Client::$request_timeout = $keep;
        }
        if (is_wp_error($res)) return self::fail($oid, 'customer', self::classify($res));
        $code = (string) ($res['code'] ?? '') ?: $plan['code'];
        return ['ok' => true, 'receipt' => ['status' => $found ? 'updated' : 'created', 'partnerCode' => $code, 'conflicts' => $plan['conflicts'], 'at' => gmdate('c')]];
    }

    /**
     * Thân upsert + xung đột (hàm thuần). @param array|null $found đối tượng kế toán có SĐT này
     * @return array{code:string, body:array|null, conflicts:array}  body null = không có gì phải gửi
     */
    public static function customer_plan($phone, array $fields, $found, $name = '', $created_by = '')
    {
        $code = $found ? ((string) ($found['code'] ?? '') ?: $phone) : $phone;
        $send = [];
        $conflicts = [];
        foreach (self::CUSTOMER_FIELDS as $f) {
            if (!isset($fields[$f]) || !is_array($fields[$f])) continue;
            $v = trim((string) ($fields[$f]['value'] ?? ''));
            if ($v === '') continue;
            $acct = $found ? trim((string) ($found[$f] ?? '')) : '';
            if ($found && $acct === $v) continue;
            $base = trim((string) ($fields[$f]['base'] ?? ''));
            if ($found && $acct !== '' && $acct !== $base) $conflicts[] = ['field' => $f, 'ketoan' => $acct, 'wp' => $v];
            $send[$f] = $v;
        }
        if (!$send && $found) return ['code' => $code, 'body' => null, 'conflicts' => []];
        $nm = $send['name'] ?? ($found ? (string) ($found['name'] ?? '') : '');
        if ($nm === '') $nm = trim((string) $name) !== '' ? trim((string) $name) : $phone;
        $kind = $found && in_array((string) ($found['kind'] ?? ''), ['customer', 'supplier', 'other'], true) ? (string) $found['kind'] : 'customer';
        $body = ['code' => $code, 'name' => $nm, 'kind' => $kind];
        foreach (['address', 'taxCode', 'email'] as $f) {
            if (isset($send[$f])) $body[$f] = $send[$f];
        }
        if (!$found) {
            $body['phone'] = $phone;
            $by = trim((string) $created_by);
            if ($by !== '') $body['createdBy'] = mb_substr($by, 0, 120);
        }
        return ['code' => $code, 'body' => $body, 'conflicts' => $conflicts];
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
            'applied' => 0, 'returns' => 0, 'cancelled' => 0, 'skipped' => 0, 'refused' => 0, 'failed' => 0, 'oversold' => 0, 'errors' => []];
        if (!TGS_Acc_Config::ready_for($blog) || self::paused($blog)) {
            $sum['skipped_reason'] = self::paused($blog) ? 'paused' : 'not_connected';
            return self::sweep_save($blog, $sum, null);
        }
        $ctx = ['blog' => $blog, 'retried' => false];
        $cl = self::sweep_client($blog, false);
        if (is_wp_error($cl)) {
            if (in_array($cl->get_error_code(), ['KETOAN_SWEEP_NO_TICKET', 'KETOAN_SWEEP_NO_POS'], true)) {
                $sum['skipped_reason'] = 'no_sweep_account';
                $sum['hint'] = 'Quản trị mạng chưa bật tài khoản quét BH10 cho shop: wp tgs-pos sweep-account enable --shop=' . $blog . ' (hoặc shop chưa có mã chi nhánh / khoá chung SSO)';
            } else {
                $sum['errors'][] = 'sweep-session ' . self::classify($cl)['error'];
            }
            return self::sweep_save($blog, $sum, null);
        }
        [$ctx['client'], $branch] = $cl;
        if ($branch === '') {
            $sum['skipped_reason'] = 'no_branch';
            return self::sweep_save($blog, $sum, null);
        }
        $own = self::branch_of($blog);
        if ($own !== '' && $own !== $branch) $sum['branch_mismatch'] = $own; // SC-13 báo; quét theo chi nhánh trên vé (phiên khoá theo đó)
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
                    if (!self::sweep_list($ctx, $branch, $kind, $status, $from, $to, $sum)) {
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

    /**
     * Bộ lọc `tgs_acc_bh10_client` của chính cầu nối: client phiên quét BH10 (vé tài khoản kỹ thuật của tgs_pos → wp-sso → Bearer).
     * Đã có client khác gắn trước (vd bài kiểm) → giữ nguyên. @return TGS_Acc_Api_Client|WP_Error
     */
    public static function bh10_session_client($current, $blog_id = 0, $fresh = false)
    {
        if ($current instanceof TGS_Acc_Api_Client) return $current;
        $blog = (int) $blog_id ?: (int) get_current_blog_id();
        $s = TGS_Acc_Ketoan_Session::sweep_token($blog, (bool) $fresh);
        if (is_wp_error($s)) return $s;
        self::$sweep_branch = (string) $s['branch'];
        return TGS_Acc_Api_Client::session(TGS_Acc_Config::url_for($blog), $s['token']);
    }

    /** Client đọc BH10 + chi nhánh của phiên. KHÔNG lùi về khoá website. @return array{0:TGS_Acc_Api_Client, 1:string}|WP_Error */
    private static function sweep_client($blog, $fresh)
    {
        self::$sweep_branch = '';
        if ($fresh) TGS_Acc_Ketoan_Session::forget_sweep($blog);
        $c = apply_filters('tgs_acc_bh10_client', null, (int) $blog);
        if (is_wp_error($c)) return $c;
        if (!$c instanceof TGS_Acc_Api_Client) return new WP_Error('KETOAN_SWEEP_NO_CLIENT', 'Không có client đọc BH10', ['status' => 0]);
        return [$c, self::$sweep_branch !== '' ? self::$sweep_branch : self::branch_of($blog)];
    }

    /** GET bằng client quét; 401 → bỏ phiên, lấy phiên mới, thử lại MỘT lần trong lượt. */
    private static function sweep_get(array &$ctx, $path, array $q = [])
    {
        $res = $ctx['client']->get($path, $q);
        $d = is_wp_error($res) ? $res->get_error_data() : null;
        if (is_array($d) && (int) ($d['status'] ?? 0) === 401 && !$ctx['retried']) {
            $ctx['retried'] = true;
            $cl = self::sweep_client($ctx['blog'], true);
            if (is_wp_error($cl)) return $cl;
            $ctx['client'] = $cl[0];
            $res = $ctx['client']->get($path, $q);
        }
        return $res;
    }

    /** Một danh sách (loại × trạng thái), lật hết trang. @return bool đọc hết không lỗi */
    private static function sweep_list(array &$ctx, $branch, $kind, $status, $from, $to, array &$sum)
    {
        for ($page = 1; $page <= self::SWEEP_MAX_PAGES; $page++) {
            $q = ['docType' => $kind, 'status' => $status, 'branchCodes' => $branch, 'from' => $from, 'to' => $to, 'page' => $page, 'pageSize' => self::SWEEP_PAGE];
            $res = self::sweep_get($ctx, self::DOCS_PATH, $q);
            if (is_wp_error($res)) {
                $sum['errors'][] = $kind . '/' . $status . ' ' . self::classify($res)['error'];
                return false;
            }
            $rows = array_values(array_filter((array) $res['data'], 'is_array'));
            foreach ($rows as $doc) {
                $sum['fetched']++;
                if (!self::sweep_one($ctx, $branch, $kind, $doc, $sum)) return false;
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
    private static function sweep_one(array &$ctx, $branch, $kind, array $row, array &$sum)
    {
        $blog = (int) $ctx['blog'];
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
            $doc = self::sweep_get($ctx, self::DOCS_PATH . '/' . rawurlencode($id));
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
        // [2026-12-25 Võ Hoàng] G7 — phiếu bán vừa ghi về sổ shop: trừ hạn mức khuyến mãi tại chỗ (TGS_Acc_Promo_Local::on_bh10_doc) (đóng góp)
        if ($st === 'applied' && $status === 'approved') do_action('tgs_acc_bh10_doc_applied', $blog, $kind, $id, ($evt['data']['doc'] ?? []) + ['branchCode' => $branch]);
        if ($st === 'applied') $sum[$status === 'cancelled' ? 'cancelled' : ($kind === 'sale_return' ? 'returns' : 'applied')]++;
        // [2026-12-31 Võ Hoàng] G6b — phiếu bán vừa ghi mà quá tồn website: đếm số mã hàng vào hàng chờ xem (TGS_Acc_Bh10_Oversold) (đóng góp)
        if ($st === 'applied' && $status === 'approved' && $kind === 'sale' && class_exists('TGS_Acc_Bh10_Oversold')) $sum['oversold'] += TGS_Acc_Bh10_Oversold::pending_of($blog, $id);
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
        error_log(sprintf('[tgs_acc_pos_local] quét BH10 site %d ngày %s: %s đọc %d, có sẵn %d, ghi %d (+%d phiếu trả), huỷ %d, chờ xem %d, quá tồn %d, từ chối %d, lỗi %d%s',
            (int) $blog, $sum['date'], $sum['ok'] ? 'xong' : 'chưa xong', $sum['fetched'], $sum['present'], $sum['applied'], $sum['returns'], $sum['cancelled'],
            $sum['held'], (int) ($sum['oversold'] ?? 0), $sum['refused'], $sum['failed'], isset($sum['skipped_reason']) ? ' (bỏ qua: ' . $sum['skipped_reason'] . ')' : ''));
        do_action('tgs_acc_bh10_sweep_done', (int) $blog, $sum);
        return $sum;
    }

    /* ------------------------------------------------------------------ */
    /* 3. Ca kế toán khi đổi nguồn                                         */
    /* ------------------------------------------------------------------ */

    /** Thu ngân của ca gần nhất ở shop (bảng ca WP của tgs_pos); 0 nếu chưa có ca nào. */
    public static function last_shift_cashier($blog)
    {
        global $wpdb;
        $t = $wpdb->get_blog_prefix((int) $blog) . 'tgs_pos_shifts';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) !== $t) return 0;
        return (int) $wpdb->get_var("SELECT user_id FROM {$t} WHERE user_id > 0 ORDER BY opened_at DESC LIMIT 1");
    }

    /**
     * Ca kế toán của shop: true | false | null (chưa biết). Blog chưa nối kế toán → false. Hỏi bằng phiên của người đang đổi nguồn
     * ($user, mặc định người dùng hiện tại); không có người dùng / người đó không lấy được vé ở shop → hỏi bằng thu ngân của ca gần nhất
     * ở shop (chốt 24/12, Q3); không có ca nào / người đó cũng không lấy được vé → chưa biết.
     */
    public static function accounting_shift_open($blog_id, $user = null)
    {
        $blog = (int) $blog_id;
        if (!TGS_Acc_Config::ready_for($blog)) return false; // chưa nối kế toán: không có ca kế toán
        if (!self::connected($blog) || self::paused($blog)) return null; // nối mà không đổi được phiên / tạm dừng: chưa biết
        $user = $user === null ? (int) get_current_user_id() : (int) $user;
        $ask = static function ($u) use ($blog) {
            return TGS_Acc_Ketoan_Session::call($blog, $u, self::PERMS_SELL, static function (TGS_Acc_Api_Client $c, $branch) {
                return $c->with_headers(['X-Branch' => $branch])->quick_get(self::SHIFT_PATH, ['branch' => $branch]);
            }, false);
        };
        $res = $user > 0 ? $ask($user) : new WP_Error('KETOAN_SESSION_NO_USER', 'Không có người dùng hiện tại', ['status' => 0]);
        if (is_wp_error($res) && in_array($res->get_error_code(), ['KETOAN_SESSION_NO_USER', 'KETOAN_SESSION_NO_TICKET', 'KETOAN_SESSION_NO_PERM'], true)) {
            $last = self::last_shift_cashier($blog);
            if ($last > 0 && $last !== $user) $res = $ask($last);
        }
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
