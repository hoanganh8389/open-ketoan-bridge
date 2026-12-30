<?php
/**
 * KHOÁ ĐƯỜNG KẾ TOÁN GHI NGƯỢC VÀO SỔ SHOP — phía cầu nối (G2, KE-HOACH-DOC-LAP-KE-TOAN §5; rủi ro "kế toán bị chiếm quyền bơm phiếu").
 *
 * Bảng trạng thái bản sao {prefix}tgs_pos_mirror (dùng chung với tgs_pos) cho biết ai lập chứng từ của khoá pg:<id>:
 *   nhóm `ketoan` = manual_sale / manual_return (phiếu BH10 / BH11, cầu nối ghi); nhóm `pos` = order, return, payment, cash_entry,
 *   stock_doc, fallback_order (máy bán).
 *
 * Luật LUÔN chạy (mọi shop, mọi chế độ — đường hợp lệ không bao giờ đụng: id phiếu kế toán và id đơn POS là hai dãy UUID khác nhau):
 *   cross-source     phieu-ban.* nhắm khoá pg:<id> đang thuộc chứng từ máy bán (ghi đè hoặc huỷ đơn POS bằng docId giả) → từ chối;
 *                    phiếu trả BH11 gắn "phiếu gốc" là đơn POS (originalDocKey = phieu-ban:<id đơn POS>) → từ chối.
 * Luật CHỈ ở shop `tgs_pos_source_mode = local` (option của tgs_pos, đọc thẳng — không gọi lớp của tgs_pos):
 *   branch-mismatch  phiếu mang mã chi nhánh trong thân khác chi nhánh sự kiện, hoặc cùng docId đã có bản sao ở site khác;
 *   date-window      phiếu bán MỚI có ngày cũ hơn WINDOW_DAYS ngày hoặc sau hôm nay quá FUTURE_DAYS ngày;
 *   amount-cap       tổng tiền phiếu bán > MAX_TOTAL đồng.
 *   → vào "chờ xem" (hộp nhận cầu nối, trạng thái held, giữ thân), KHÔNG ghi, chưa trừ tồn. Quản trị mạng duyệt / bỏ (REST ledger-hold).
 * Ngưỡng (chốt anh Hoàng 23/12): mặc định 3 ngày / 1 ngày / 50.000.000đ, đổi ở màn Cổng kế toán → tab "Cổng kiểm dữ liệu chủ"
 * (chỉ quản trị mạng, nonce, kiểm khoảng, nhật ký đổi); hằng wp-config TGS_ACC_LEDGER_WINDOW_DAYS / _FUTURE_DAYS / _MAX_TOTAL thắng.
 * Luật chống chéo nguồn chạy ở MỌI shop: quyết định của anh Hoàng ngày 23/12/2026.
 *
 * Nhật ký: site option `tgs_acc_ledger_guard_log` (200 dòng) + error_log + action `tgs_acc_ledger_guard_warn` — chỉ mã phiếu, id, luật,
 * tên trường; không ghi số tiền / khách. P-0: lớp này chỉ ở cầu nối; tắt cầu nối thì POS vẫn bán (không lớp dưới nào gọi lên).
 *
 * @package tgs_accounting_bridge
 */
// [2026-12-23 Nguyễn Văn Thủy] G2 — khoá đường kế toán ghi ngược: chống chéo nguồn + chờ xem phiếu BH10 bất thường (đóng góp)

if (!defined('ABSPATH')) {
    exit;
}

final class TGS_Acc_Ledger_Guard
{
    const POS_ENTITIES = ['order', 'return', 'payment', 'cash_entry', 'stock_doc', 'fallback_order'];
    const KETOAN_ENTITIES = ['manual_sale', 'manual_return', 'ketoan_transfer', 'ketoan_stock_doc']; // [2026-12-26 Võ Hoàng] + chuyển kho KHO01 nội bộ chi nhánh (đóng góp)
    // [2026-12-30 Võ Hoàng] NT-BH-150 + ketoan_stock_doc: chứng từ kho kế toán lập (TGS_Acc_Kho_Phieu_Local) (đóng góp)

    const R_CROSS = 'cross-source';
    const R_BRANCH = 'branch-mismatch';
    const R_DATE = 'date-window';
    const R_AMOUNT = 'amount-cap';

    const WINDOW_DAYS = 3;
    const FUTURE_DAYS = 1;
    const MAX_TOTAL = 50000000;
    const SETTINGS = [
        'window_days' => ['TGS_ACC_LEDGER_WINDOW_DAYS', self::WINDOW_DAYS],
        'future_days' => ['TGS_ACC_LEDGER_FUTURE_DAYS', self::FUTURE_DAYS],
        'max_total'   => ['TGS_ACC_LEDGER_MAX_TOTAL', self::MAX_TOTAL],
    ];
    const LOG = 'tgs_acc_ledger_guard_log';
    const LOG_KEEP = 200;
    const NS = 'tgs-acc/v1';

    public static function init()
    {
        add_action('rest_api_init', [__CLASS__, 'routes']);
    }

    /** Ngưỡng hiệu lực: màn Cổng kiểm (TGS_Acc_Master_Gate, option mạng, hằng wp-config thắng); thiếu lớp đó thì hằng → mặc định. */
    public static function setting($key)
    {
        if (class_exists('TGS_Acc_Master_Gate') && isset(TGS_Acc_Master_Gate::SETTINGS['ledger_' . $key])) {
            return (float) TGS_Acc_Master_Gate::setting('ledger_' . $key);
        }
        [$const, $default] = self::SETTINGS[$key];
        $v = defined($const) ? constant($const) : $default;
        return is_numeric($v) && (float) $v >= 0 ? (float) $v : (float) $default;
    }

    /** Shop ghi gốc chứng từ bán ở POS (option tgs_pos_source_mode của tgs_pos = local). Chưa đặt / tgs_pos tắt → false (như cũ). */
    public static function is_local($blog_id)
    {
        $v = TGS_Acc_Site::opt((int) $blog_id, 'tgs_pos_source_mode', ''); // MS0: hàm multisite chỉ qua TGS_Acc_Site
        return $v === 'local';
    }

    public static function group($entity)
    {
        if (in_array((string) $entity, self::POS_ENTITIES, true)) return 'pos';
        if (in_array((string) $entity, self::KETOAN_ENTITIES, true)) return 'ketoan';
        return '';
    }

    /** entity đang giữ khoá pg:<id> ở site ('' = chưa có). */
    public static function owner($blog_id, $pg_id)
    {
        global $wpdb;
        $t = $wpdb->get_blog_prefix((int) $blog_id) . 'tgs_pos_mirror';
        if ((string) $pg_id === '' || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) !== $t) return '';
        return (string) $wpdb->get_var($wpdb->prepare("SELECT entity FROM {$t} WHERE pg_id = %s ORDER BY role LIMIT 1", (string) $pg_id));
    }

    public static function warn($blog_id, $rule, $ref, $pg_id, array $fields = [], $event_id = '')
    {
        $row = [
            'at' => current_time('mysql'), 'blog' => (int) $blog_id, 'rule' => (string) $rule, 'ref' => substr((string) $ref, 0, 64),
            'pg' => substr((string) $pg_id, 0, 64), 'fields' => array_values(array_map('strval', $fields)), 'event' => substr((string) $event_id, 0, 64),
        ];
        $log = get_site_option(self::LOG, []);
        $log = is_array($log) ? $log : [];
        array_unshift($log, $row);
        update_site_option(self::LOG, array_slice($log, 0, self::LOG_KEEP));
        error_log(sprintf('[tgs_acc_ledger_guard] %s site %d %s pg:%s%s', $row['rule'], $row['blog'], $row['ref'], $row['pg'], $fields ? ' trường: ' . implode(',', $row['fields']) : ''));
        do_action('tgs_acc_ledger_guard_warn', $row);
    }

    public static function log()
    {
        $log = get_site_option(self::LOG, []);
        return is_array($log) ? $log : [];
    }

    /**
     * Luật "chờ xem" cho phiếu bán kế toán (chỉ gọi ở shop local). Trả danh sách luật vi phạm và tên trường (không giá trị).
     * @return array{rules: string[], fields: string[]}
     */
    public static function sale_issues($blog_id, array $data, array $doc)
    {
        $rules = [];
        $fields = [];
        $doc_id = (string) ($data['docId'] ?? '');
        $inner = strtoupper(trim((string) ($doc['branchCode'] ?? '')));
        if ($inner !== '' && $inner !== strtoupper(trim((string) ($data['branchCode'] ?? '')))) {
            $rules[] = self::R_BRANCH;
            $fields[] = 'doc.branchCode';
        } elseif (class_exists('TGS_Acc_Site')) {
            foreach (TGS_Acc_Site::blogs(false) as $b) {
                if ((int) $b !== (int) $blog_id && self::owner($b, $doc_id) !== '') {
                    $rules[] = self::R_BRANCH;
                    $fields[] = 'docId';
                    break;
                }
            }
        }
        $existing = self::owner($blog_id, $doc_id) === 'manual_sale';
        $date = substr((string) ($doc['docDate'] ?? ''), 0, 10);
        if (!$existing) {
            $ts = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? strtotime($date . ' 00:00:00') : false;
            $today = strtotime(current_time('Y-m-d') . ' 00:00:00');
            if ($ts === false || ($today - $ts) / DAY_IN_SECONDS > self::setting('window_days') || ($ts - $today) / DAY_IN_SECONDS > self::setting('future_days')) {
                $rules[] = self::R_DATE;
                $fields[] = 'docDate';
            }
        }
        if ((float) ($doc['totals']['total'] ?? 0) > self::setting('max_total')) {
            $rules[] = self::R_AMOUNT;
            $fields[] = 'totals.total';
        }
        return ['rules' => $rules, 'fields' => $fields];
    }

    /* ---------------- REST chờ xem (quản trị mạng) ---------------- */

    public static function routes()
    {
        register_rest_route(self::NS, '/ledger-hold', [
            ['methods' => 'GET', 'callback' => static function () {
                return rest_ensure_response(TGS_Acc_Ketoan_Events::held());
            }, 'permission_callback' => [__CLASS__, 'permission']],
            ['methods' => 'POST', 'callback' => static function (WP_REST_Request $r) {
                $res = TGS_Acc_Ketoan_Events::decide_held((string) $r->get_param('eventId'), (string) $r->get_param('action'));
                return is_wp_error($res) ? $res : rest_ensure_response($res);
            }, 'permission_callback' => [__CLASS__, 'permission']],
        ]);
    }

    /** Chỉ quản trị mạng (như hàng chờ dữ liệu chủ G4a), có nonce wp_rest. */
    public static function permission(WP_REST_Request $r)
    {
        if (!is_user_logged_in()) return new WP_Error('rest_forbidden', 'Cần đăng nhập', ['status' => 401]);
        $nonce = (string) $r->get_header('x_wp_nonce');
        if ($nonce === '' || !wp_verify_nonce($nonce, 'wp_rest')) return new WP_Error('rest_cookie_invalid_nonce', 'Thiếu hoặc sai nonce', ['status' => 403]);
        return current_user_can('manage_network') ? true : new WP_Error('rest_forbidden', 'Chỉ quản trị mạng', ['status' => 403]);
    }
}

TGS_Acc_Ledger_Guard::init();
