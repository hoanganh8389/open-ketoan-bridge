<?php
/**
 * PHIẾU CHUYỂN KHO KHO01 (kế toán lập) — NỘI BỘ CHI NHÁNH + GIỮA HAI CHI NHÁNH (26/12) → SỔ WP ĐÚNG KHO, CHỈ SHOP NGUỒN `local` (chốt anh Hoàng 26/12/2026 — "ghi đúng kho khi
 * nhập và chuyển kho"; kế hoạch tgs_pos docs/view-framework/KE-HOACH-DOC-LAP-KE-TOAN.md Q13).
 *
 * Vì sao: chi nhánh nhiều kho (kho bán, kho quà KKM, kho lỗi KTL, kho phụ). Shop `local` tính tồn ở WP theo kho của dòng sổ
 * (local_ledger_item_warehouse_zone, open-pos #285). Hàng vào KKM / kho phụ trong chi nhánh đi bằng phiếu chuyển kho KHO01 lập THẲNG ở kế toán
 * (hộp "Chuyển sang kho quà" của máy bán, thủ kho lập ở KHO01) — WP không thấy, nên tồn quà KKM ở WP chỉ có phần trừ khi tặng (âm / 0), kho bán
 * không giảm. Lớp này chép các phiếu đó về sổ WP: đầu XUẤT (dòng loại 2, kho xuất) + đầu NHẬN (dòng loại 1, kho nhập, SL thực nhận).
 *
 *   - Phiếu CÙNG chi nhánh (fromBranchCode = toBranchCode = mã chi nhánh của shop): tổng cả shop không đổi, chỉ dời tồn giữa các kho.
 *   - [2026-12-26 Võ Hoàng] Phiếu GIỮA HAI chi nhánh (chốt anh Hoàng 26/12/2026): mỗi shop chỉ ghi ĐẦU CỦA MÌNH — shop là chi nhánh xuất ghi đầu
 *     xuất (kho xuất) khi phiếu đã duyệt xuất (shipped / receiving / received, đúng lúc kế toán ghi chứng từ đầu xuất); shop là chi nhánh nhập ghi
 *     đầu nhận (kho nhập) theo SL THỰC NHẬN các lần nhận. Phần đang đi đường (đã xuất, chưa nhận) không nằm ở shop nào — như tài khoản hàng đang
 *     chuyển của kế toán. Biên bản chênh lệch "bên xuất giao thiếu / hàng quay về kho xuất" làm giảm đầu xuất (kế toán ghi lại đầu xuất); "mất /
 *     quy trách nhiệm / hao hụt" ở kho nhận là nhận vào rồi giảm cùng ngày → ròng 0, không chép. Shop kia là `ketoan` thì tồn của nó do kế toán trả.
 *     Đổi tổng tồn cả shop. Shop `ketoan` không đổi gì (bỏ qua).
 *   - KHÔNG TRÙNG với chuyển kho mạng tsm (TGS_Global_Transfer): phiếu tsm lập ở website đi sang kế toán thành chứng từ "transfer" một đầu khoá
 *     btsoft:<blog>:gt-out|gt-in:<id> (TGS_Acc_Mapper::global_transfer) — KHÔNG vào bảng stock_transfer_docs của KHO01; KHO01 chỉ lập ở kế toán
 *     (màn KHO01, hộp chuyển sang kho quà, đề nghị điều chuyển, chuyển kho từ đơn bán). Hai nguồn rời nhau theo cách lập: tsm đếm ở bảng chuyển kho
 *     mạng (transfer_net), KHO01 đếm ở sổ local_ledger (bản sao pg:0c01-<id>) — một lần chuyển chỉ ở một bên.
 *   - Phiếu đang ĐIỀU CHỈNH (adjust chưa duyệt): dòng trên phiếu là bản nháp điều chỉnh, sổ kế toán vẫn giữ bản đã duyệt → giữ nguyên bản sao,
 *     chép lại sau khi duyệt.
 *   - Đọc GET /api/v1/kho/transfers?branchCodes=&from=&to= bằng PHIÊN của thu ngân (vé TGS_POS_React_Shell thu hẹp về đúng kho:transfer-read —
 *     quyền vé đã mang cho hộp chuyển sang kho quà; TGS_Acc_Ketoan_Session). KHÔNG dùng / mở rộng khoá website.
 *   - Kho kế toán → phân kho WP qua bảng phân kho đã chép (TGS_Acc_Trade_Mapper::zone_of, như #62): mã trống = kho mặc định (kho bán) → dòng không
 *     ghi kho; mã lạ → không ghi kho + nhật ký.
 *   - Bản sao qua TGS_Acc_Ledger_Mirror::apply, entity `ketoan_transfer` (nhóm ketoan), khoá pg:0c01-<id 12 số>, nguồn pg: → cầu nối không gửi
 *     ngược về kế toán. Nội dung đổi (nhận thêm, điều chỉnh) → bản số mới ghi đè tại chỗ; phiếu huỷ / từ chối / về nháp → xoá mềm bản sao.
 *
 * Khi nào kéo:
 *   1. `tgs_pos_local_pull_stock_docs` (blog, người dùng) — tgs_pos bắn khi máy bán đọc tồn ở shop local nhiều kho (máy bán đọc lại tồn ngay sau
 *      hộp chuyển sang kho quà). Kéo nhanh: cửa sổ 3 ngày, chờ tối đa 3 giây, giãn cách 15 giây / shop, lỗi thì nghỉ 2 phút (kế toán sập không
 *      làm chậm màn bán).
 *   2. Lịch mỗi giờ: mọi shop local đã nối (thu ngân ca gần nhất).
 *   3. Đối soát hằng đêm của tgs_pos (`tgs_pos_local_reconcile_bh10_sweep`): cửa sổ 31 ngày (bắt điều chỉnh phiếu cũ).
 *   4. Tay / chép bù lịch sử: wp tgs-acc kho-transfer-pull --shop=<id> [--from=] [--to=] [--apply] (mặc định chạy thử, chỉ đếm).
 *
 * @package tgs_accounting_bridge
 */
// [2026-12-26 Võ Hoàng] Nhiều kho — chuyển kho nội bộ chi nhánh của kế toán về sổ WP đúng kho cho shop local (đóng góp)
// [2026-12-26 Võ Hoàng] + KHO01 giữa hai chi nhánh: mỗi shop local ghi đầu của mình (xuất khi duyệt xuất, nhận theo SL thực nhận) (đóng góp)

if (!defined('ABSPATH')) {
    exit;
}

final class TGS_Acc_Kho_Chuyen_Local
{
    const PATH = '/api/v1/kho/transfers';
    /** Quyền phiên (vé thu ngân đã mang — GIFT_TRANSFER_PERMS của tgs_pos). */
    const PERMS = ['kho:transfer-read'];
    const ENTITY = 'ketoan_transfer';
    const STATE = 'tgs_acc_kho_transfer_pull';
    const CRON = 'tgs_acc_kho_transfer_pull';
    const THROTTLE = 15;
    const BACKOFF = 120;
    const QUICK_TIMEOUT = 3;
    const SLOW_TIMEOUT = 30;
    const QUICK_DAYS = 3;
    const NIGHT_DAYS = 31;
    const MAX_DAYS = 366;
    /** Trạng thái phiếu KHO01 đã trừ kho xuất / đã cộng kho nhập. */
    const OUT_STATUSES = ['shipped', 'receiving', 'received'];
    const IN_STATUSES = ['receiving', 'received'];
    /** [2026-12-26 Võ Hoàng] Phiếu còn đổi được số (đang chờ nhận) — kéo lại dù ngày chứng từ đã ra ngoài cửa sổ 3 ngày (đóng góp) */
    const OPEN_STATUSES = ['shipped', 'receiving'];
    /** Nguyên nhân biên bản chênh lệch làm giảm ĐẦU XUẤT (kế toán: VE_KHO_XUAT). */
    const SENDER_CAUSES = ['sender_short', 'returned'];

    public static function init()
    {
        add_action('tgs_pos_local_pull_stock_docs', [__CLASS__, 'on_stock_read'], 10, 2);
        add_action('tgs_pos_local_reconcile_bh10_sweep', [__CLASS__, 'nightly'], 20, 2);
        add_action(self::CRON, [__CLASS__, 'hourly']);
        add_action('init', static function () {
            if (!wp_next_scheduled(self::CRON)) {
                wp_schedule_event(time() + 600, 'hourly', self::CRON);
            }
        });
    }

    /** Khoá bản sao của phiếu KHO01 (id số của kế toán) — khớp khuôn pg:<id> của TGS_Acc_Ledger_Mirror (chữ hex + gạch). */
    public static function pg_id($id)
    {
        $id = trim((string) $id);
        return ctype_digit($id) && strlen($id) <= 12 ? '0c01-' . str_pad($id, 12, '0', STR_PAD_LEFT) : '0c01-' . substr(md5($id), 0, 24);
    }

    private static function branch_of($blog)
    {
        return class_exists('TGS_Acc_Source') ? strtoupper(trim((string) TGS_Acc_Source::shop_code((int) $blog))) : '';
    }

    /** Shop local, đã nối kế toán, đổi được phiên, không tạm dừng. @return string '' = được; khác = lý do bỏ qua */
    private static function not_ready($blog)
    {
        if (!class_exists('TGS_Acc_Ledger_Guard') || !TGS_Acc_Ledger_Guard::is_local($blog)) return 'not_local';
        if (!TGS_Acc_Config::ready_for($blog)) return 'not_connected';
        if (!class_exists('TGS_Acc_Ketoan_Session') || !TGS_Acc_Ketoan_Session::available()) return 'no_session';
        if (class_exists('TGS_Acc_Events') && TGS_Acc_Events::paused($blog)) return 'paused';
        if (self::branch_of($blog) === '') return 'no_branch';
        return '';
    }

    /* ------------------------------------------------------------------ */
    /* Móc                                                                 */
    /* ------------------------------------------------------------------ */

    /** Máy bán đọc tồn ở shop local nhiều kho: kéo nhanh (giãn cách + nghỉ khi lỗi). */
    public static function on_stock_read($blog_id = 0, $user = 0)
    {
        $blog = (int) $blog_id ?: (int) get_current_blog_id();
        if (self::not_ready($blog) !== '') return null;
        $st = self::state($blog);
        $now = time();
        if ($now - (int) ($st['try_at'] ?? 0) < self::THROTTLE || $now < (int) ($st['fail_until'] ?? 0)) return null;
        self::save_state($blog, ['try_at' => $now] + $st);
        $to = current_time('Y-m-d');
        return self::pull($blog, ['from' => gmdate('Y-m-d', strtotime($to . ' -' . self::QUICK_DAYS . ' days')), 'to' => $to, 'user' => (int) $user ?: (int) get_current_user_id(), 'quick' => true]);
    }

    /** Lịch mỗi giờ: mọi shop local đã nối, cửa sổ 3 ngày. */
    public static function hourly()
    {
        $out = [];
        foreach (TGS_Acc_Site::blogs(false) as $b) {
            $b = (int) $b;
            if (self::not_ready($b) !== '') continue;
            $to = current_time('Y-m-d');
            $out[$b] = TGS_Acc_Site::in_blog($b, static function () use ($b, $to) {
                return self::pull($b, ['from' => gmdate('Y-m-d', strtotime($to . ' -' . self::QUICK_DAYS . ' days')), 'to' => $to]);
            });
        }
        return $out;
    }

    /** Đối soát hằng đêm của tgs_pos: cửa sổ 31 ngày tới ngày đối soát. */
    public static function nightly($blog_id = 0, $date = '')
    {
        $blog = (int) $blog_id ?: (int) get_current_blog_id();
        if (self::not_ready($blog) !== '') return null;
        $date = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : current_time('Y-m-d');
        return self::pull($blog, ['from' => gmdate('Y-m-d', strtotime($date . ' -' . self::NIGHT_DAYS . ' days')), 'to' => $date]);
    }

    /* ------------------------------------------------------------------ */
    /* Kéo                                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * Kéo phiếu KHO01 của chi nhánh trong [from, to] rồi chép về sổ WP: phiếu nội bộ chi nhánh hai đầu, phiếu giữa hai chi nhánh đúng đầu của shop.
     * Cửa sổ mở rộng về ngày của phiếu còn chờ nhận đã thấy lần trước (state.open) để bắt lần nhận / biên bản tới muộn.
     * $o: from, to (Y-m-d), user (người đổi phiên; 0 → thu ngân ca gần nhất), quick (chờ 3 giây + nghỉ 2 phút khi lỗi), dry (chỉ đếm),
     *     rows (bài kiểm: danh sách phiếu thay cho lượt gọi kế toán).
     * @return array tóm tắt {ok, fetched, internal, cross (= cross_out + cross_in), cross_out, cross_in, foreign, held, applied, unchanged, removed,
     *               failed, errors[], skipped_reason?}
     */
    public static function pull($blog_id, array $o = [])
    {
        $blog = (int) $blog_id;
        $sum = ['blog' => $blog, 'ok' => false, 'dry' => !empty($o['dry']), 'fetched' => 0, 'internal' => 0, 'cross' => 0, 'cross_out' => 0, 'cross_in' => 0,
            'foreign' => 0, 'held' => 0, 'applied' => 0, 'unchanged' => 0, 'removed' => 0, 'failed' => 0, 'errors' => []];
        $why = self::not_ready($blog);
        if ($why !== '') return $sum + ['skipped_reason' => $why];
        $branch = self::branch_of($blog);
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($o['to'] ?? '')) ? (string) $o['to'] : current_time('Y-m-d');
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($o['from'] ?? '')) ? (string) $o['from'] : gmdate('Y-m-d', strtotime($to . ' -' . self::QUICK_DAYS . ' days'));
        $floor = gmdate('Y-m-d', strtotime($to . ' -' . self::MAX_DAYS . ' days'));
        // Phiếu còn chờ nhận đã thấy lần trước: kéo từ ngày của phiếu cũ nhất (lần nhận / biên bản tới sau ngày chứng từ).
        foreach ((array) (self::state($blog)['open'] ?? []) as $d) {
            if (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && $d < $from) $from = $d;
        }
        if ($from < $floor) $from = $floor;
        $sum += ['branch' => $branch, 'from' => $from, 'to' => $to];

        if (isset($o['rows']) && is_array($o['rows'])) {
            $rows = $o['rows'];
        } else {
            $rows = self::fetch($blog, $branch, $from, $to, (int) ($o['user'] ?? 0), !empty($o['quick']));
            if (is_wp_error($rows)) {
                $d = $rows->get_error_data();
                $http = is_array($d) ? (int) ($d['status'] ?? 0) : 0;
                $sum['errors'][] = $rows->get_error_code() . ($http ? ' HTTP ' . $http : '');
                if (!empty($o['quick'])) self::save_state($blog, ['fail_until' => time() + self::BACKOFF] + self::state($blog));
                error_log(sprintf('[tgs_acc_kho_chuyen] site %d kéo chuyển kho %s..%s: %s', $blog, $from, $to, $sum['errors'][0]));
                return self::finish($blog, $sum);
            }
        }
        $zones = class_exists('TGS_Acc_Trade_Mapper') ? TGS_Acc_Trade_Mapper::zones($blog) : [];
        $returning = self::returning($rows);
        $open = [];
        foreach ($rows as $t) {
            if (!is_array($t)) continue;
            $sum['fetched']++;
            $sides = [];
            if (strtoupper(trim((string) ($t['fromBranchCode'] ?? ''))) === $branch) $sides[] = 'out';
            if (strtoupper(trim((string) ($t['toBranchCode'] ?? ''))) === $branch) $sides[] = 'in';
            if (count($sides) === 2) {
                $sum['internal']++;
            } elseif ($sides === ['out']) {
                $sum['cross_out']++;
            } elseif ($sides === ['in']) {
                $sum['cross_in']++;
            } else {
                $sum['foreign']++; // điều chỉnh đã đổi chi nhánh khỏi shop: bản sao cũ (nếu có) xoá mềm
            }
            $id = trim((string) ($t['id'] ?? ''));
            if ($id !== '' && $sides && (in_array((string) ($t['status'] ?? ''), self::OPEN_STATUSES, true) || !empty($t['adjust']))) {
                $open[$id] = (string) ($t['docDate'] ?? '');
            }
            if ($sides && !empty($t['adjust'])) {
                $sum['held']++; // đang điều chỉnh: sổ kế toán giữ bản đã duyệt → giữ bản sao
                $sum['unchanged']++;
                continue;
            }
            $r = self::apply_one($blog, $t, $zones, !empty($o['dry']), $sides, $returning[$id] ?? []);
            if (is_wp_error($r)) {
                $sum['failed']++;
                $sum['errors'][] = (string) ($t['docNo'] ?? $t['id'] ?? '?') . ': ' . $r->get_error_code();
                continue;
            }
            $sum[$r]++;
        }
        $sum['cross'] = $sum['cross_out'] + $sum['cross_in'];
        $sum['ok'] = $sum['failed'] === 0;
        if (empty($o['dry'])) {
            // Phiếu chờ cũ nằm trong cửa sổ lần này mà không còn chờ → bỏ; ngoài cửa sổ (chạy tay --to lùi, quá 366 ngày) → giữ.
            foreach ((array) (self::state($blog)['open'] ?? []) as $oid => $d) {
                if (!isset($open[$oid]) && is_string($d) && ($d < $from || $d > $to)) $open[(string) $oid] = $d;
            }
            self::save_state($blog, ['open' => array_slice($open, 0, 500, true)] + self::state($blog));
        }
        return self::finish($blog, $sum);
    }

    /**
     * Phiếu NHẬN MỘT LẦN kiểu cũ (NT-KHO-014, trước 19/12/2026): bên nhận nhập ĐỦ số xuất, phần thiếu đi bằng phiếu trả (returnOfId) — kế toán hiển
     * thị số nhận = số xuất − số đang trả nhưng sổ ghi đủ. Trả [id phiếu gốc => [lineKey gốc => SL đang trả]] (phiếu trả chưa huỷ / từ chối) để cộng lại.
     */
    private static function returning(array $rows)
    {
        $out = [];
        foreach ($rows as $t) {
            if (!is_array($t) || trim((string) ($t['returnOfId'] ?? '')) === '' || in_array((string) ($t['status'] ?? ''), ['cancelled', 'rejected'], true)) continue;
            foreach ((array) ($t['lines'] ?? []) as $l) {
                if (!is_array($l)) continue;
                $k = (string) ($l['lineKey'] ?? '');
                $p = strrpos($k, '~');
                if ($p === false) continue;
                $g = substr($k, 0, $p);
                $out[(string) $t['returnOfId']][$g] = ($out[(string) $t['returnOfId']][$g] ?? 0) + (float) ($l['qty'] ?? 0);
            }
        }
        return $out;
    }

    /** Danh sách KHO01 của chi nhánh bằng phiên thu ngân (kho:transfer-read). @return array|WP_Error */
    private static function fetch($blog, $branch, $from, $to, $user, $quick)
    {
        $user = $user > 0 ? $user : (class_exists('TGS_Acc_Pos_Local') ? (int) TGS_Acc_Pos_Local::last_shift_cashier($blog) : 0);
        if ($user <= 0) return new WP_Error('KETOAN_SESSION_NO_USER', 'Không có thu ngân để đổi phiên', ['status' => 0]);
        $keep = TGS_Acc_Api_Client::$request_timeout;
        TGS_Acc_Api_Client::$request_timeout = $quick ? self::QUICK_TIMEOUT : self::SLOW_TIMEOUT;
        try {
            $res = TGS_Acc_Ketoan_Session::call($blog, $user, self::PERMS, static function (TGS_Acc_Api_Client $c, $sess_branch) use ($branch, $from, $to) {
                return $c->with_headers(['X-Branch' => $sess_branch ?: $branch])->get(self::PATH, ['branchCodes' => $branch, 'from' => $from, 'to' => $to]);
            }, false);
        } finally {
            TGS_Acc_Api_Client::$request_timeout = $keep;
        }
        if (is_wp_error($res)) return $res;
        return array_values(array_filter((array) ($res['data'] ?? []), 'is_array'));
    }

    /**
     * Bản sao một phiếu (hàm gần thuần, đọc danh mục + bảng phân kho đã truyền). @return array|null thân TGS_Acc_Ledger_Mirror::apply
     * (null = phiếu chưa / không còn trừ kho ở đầu của shop: nháp, huỷ, từ chối; đầu nhận chưa nhận). Kho trống = kho mặc định kế toán (kho bán)
     * → dòng không ghi kho. $sides: đầu của shop (['out','in'] nội bộ; ['out'] shop xuất; ['in'] shop nhận — phiếu giữa hai chi nhánh).
     * $returning: [lineKey => SL] phiếu trả kiểu cũ (returning()) cộng lại vào đầu nhận của phiếu nhận một lần kiểu cũ.
     *   Đầu xuất = SL xuất − biên bản "giao thiếu / quay về kho xuất"; đầu nhận = SL thực nhận (receivedQty; đã nhận đủ mà trống = SL xuất).
     */
    public static function to_mirror($blog, array $t, array $zones, array $sides = ['out', 'in'], array $returning = [])
    {
        $id = trim((string) ($t['id'] ?? ''));
        $status = (string) ($t['status'] ?? '');
        if ($id === '') return null;
        $no = (string) ($t['docNo'] ?? $id);
        $fz = self::zone((string) ($t['fromWarehouse'] ?? ''), $zones, $no);
        $tz = self::zone((string) ($t['toWarehouse'] ?? ''), $zones, $no);
        $lines = array_values(array_filter((array) ($t['lines'] ?? []), static function ($l) { return is_array($l) && trim((string) ($l['sku'] ?? '')) !== ''; }));
        $cat = self::catalog(array_map(static function ($l) { return trim((string) $l['sku']); }, $lines));
        $out = in_array('out', $sides, true) && in_array($status, self::OUT_STATUSES, true);
        $in = in_array('in', $sides, true) && in_array($status, self::IN_STATUSES, true);
        $receipts = array_values(array_filter((array) ($t['receipts'] ?? []), 'is_array'));
        $back = [];
        foreach ($receipts as $rc) {
            if ((string) ($rc['kind'] ?? '') !== 'settle') continue;
            foreach ((array) ($rc['lines'] ?? []) as $x) {
                if (is_array($x) && in_array((string) ($x['cause'] ?? ''), self::SENDER_CAUSES, true)) {
                    $back[(string) ($x['lineKey'] ?? '')] = ($back[(string) ($x['lineKey'] ?? '')] ?? 0) + (float) ($x['qty'] ?? 0);
                }
            }
        }
        $items = [];
        foreach ($lines as $l) {
            $sku = trim((string) $l['sku']);
            $key = (string) ($l['lineKey'] ?? '');
            $qty = round((float) ($l['qty'] ?? 0) - ($back[$key] ?? 0), 4);
            $got = isset($l['receivedQty']) && is_numeric($l['receivedQty']) ? (float) $l['receivedQty'] : ($status === 'received' ? (float) ($l['qty'] ?? 0) : 0.0);
            if (!$receipts && $status === 'received') $got = round($got + (float) ($returning[$key] ?? 0), 4);
            if ($out && $qty > 0) $items[] = self::item('out', $sku, $qty, '2', $fz, $cat, $l);
            if ($in && $got > 0) $items[] = self::item('in', $sku, $got, '1', $tz, $cat, $l);
        }
        $roles = array_values(array_unique(array_column($items, 'ledger_role')));
        if (!$roles) return null;
        $meta = ['source' => self::ENTITY, 'transferId' => $id, 'docNo' => $no, 'status' => $status, 'fromWarehouse' => (string) ($t['fromWarehouse'] ?? ''),
            'toWarehouse' => (string) ($t['toWarehouse'] ?? ''), 'fromZone' => $fz, 'toZone' => $tz];
        $fb = strtoupper(trim((string) ($t['fromBranchCode'] ?? '')));
        $tb = strtoupper(trim((string) ($t['toBranchCode'] ?? '')));
        if ($fb !== $tb) {
            $meta += ['fromBranchCode' => $fb, 'toBranchCode' => $tb, 'side' => implode('+', $sides)];
        }
        $meta['hash'] = md5((string) wp_json_encode([$meta, array_map(static function ($i) { return [$i['ledger_role'], $i['local_product_sku'], $i['quantity'], $i['local_ledger_item_warehouse_zone']]; }, $items)]));
        $note = $fb !== $tb
            ? sprintf('Chuyển kho %s từ kế toán: %s kho %s → %s kho %s', $no, $fb, (string) ($t['fromWarehouse'] ?? '') ?: '(mặc định)', $tb, (string) ($t['toWarehouse'] ?? '') ?: '(mặc định)')
            : sprintf('Chuyển kho %s từ kế toán: kho %s → kho %s', $no, (string) ($t['fromWarehouse'] ?? '') ?: '(mặc định)', (string) ($t['toWarehouse'] ?? '') ?: '(mặc định)');
        $ledger = [];
        foreach ($roles as $role) {
            $day = $role === 'in' ? (string) ($t['receivedDate'] ?? '') : '';
            $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? $day : (string) ($t['docDate'] ?? '');
            $ledger[] = [
                'role' => $role,
                'local_ledger_code' => mb_substr($no, 0, 100),
                'local_ledger_type' => 4, // phiếu chuyển kho
                'local_ledger_source' => 0,
                'local_ledger_status' => 1,
                'local_ledger_approver_status' => 1,
                'local_ledger_note' => $note,
                'created_at' => (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? $day : current_time('Y-m-d')) . ' 00:00:00',
                'meta' => $meta,
            ];
        }
        return ['blog_id' => (int) $blog, 'entity' => self::ENTITY, 'id' => self::pg_id($id), 'version' => 1, 'deleted' => false, 'rows' => ['ledger' => $ledger, 'items' => $items, 'person' => null]];
    }

    /** @return string applied | unchanged | removed — hoặc WP_Error */
    private static function apply_one($blog, array $t, array $zones, $dry, array $sides = ['out', 'in'], array $returning = [])
    {
        $pg = self::pg_id((string) ($t['id'] ?? ''));
        [$version, $hash, $deleted] = self::stored($blog, $pg);
        $body = $sides ? self::to_mirror($blog, $t, $zones, $sides, $returning) : null;
        if ($body === null) {
            if ($version === 0 || $deleted) return 'unchanged';
            if ($dry) return 'removed';
            // Không còn trừ kho ở đầu của shop (huỷ / từ chối / về nháp / bỏ nhận / điều chỉnh đổi chi nhánh khỏi shop): xoá mềm bản sao, giữ dòng trạng thái để bản sau ghi đè đúng phiếu cũ.
            $old = self::stored_body($blog, $pg);
            if (!$old) return 'unchanged';
            $old['version'] = $version + 1;
            $old['deleted'] = true;
            $r = TGS_Acc_Ledger_Mirror::apply($old);
            return is_wp_error($r) ? $r : 'removed';
        }
        $new_hash = (string) $body['rows']['ledger'][0]['meta']['hash'];
        if ($version > 0 && !$deleted && $hash === $new_hash) return 'unchanged';
        if ($dry) return 'applied';
        $body['version'] = $version + 1;
        $r = TGS_Acc_Ledger_Mirror::apply($body);
        return is_wp_error($r) ? $r : 'applied';
    }

    /** [số bản, băm nội dung, đã xoá mềm] của bản sao đã ghi; chưa có → [0, '', false]. */
    private static function stored($blog, $pg)
    {
        global $wpdb;
        $p = $wpdb->get_blog_prefix((int) $blog);
        $state = $p . 'tgs_pos_mirror';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $state)) !== $state) return [0, '', false];
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT s.version, l.is_deleted, m.local_ledger_meta_value AS meta FROM {$state} s JOIN {$p}local_ledger l ON l.local_ledger_id = s.ledger_id
              LEFT JOIN {$p}local_ledger_meta m ON m.local_ledger_meta_id = l.local_ledger_meta_id WHERE s.pg_id = %s ORDER BY s.role LIMIT 1", $pg
        ));
        if (!$row) return [0, '', false];
        $m = json_decode((string) $row->meta, true);
        return [(int) $row->version, is_array($m) ? (string) ($m['hash'] ?? '') : '', (int) $row->is_deleted === 1];
    }

    /** Thân bản sao đang có (để xoá mềm cùng các vai trò). */
    private static function stored_body($blog, $pg)
    {
        global $wpdb;
        $p = $wpdb->get_blog_prefix((int) $blog);
        $roles = (array) $wpdb->get_col($wpdb->prepare("SELECT role FROM {$p}tgs_pos_mirror WHERE pg_id = %s", $pg));
        if (!$roles) return null;
        $ledger = array_map(static function ($r) { return ['role' => (string) $r, 'local_ledger_source' => 0]; }, $roles);
        return ['blog_id' => (int) $blog, 'entity' => self::ENTITY, 'id' => $pg, 'version' => 1, 'deleted' => true, 'rows' => ['ledger' => $ledger, 'items' => [], 'person' => null]];
    }

    private static function zone($code, array $zones, $doc_no)
    {
        $code = trim((string) $code);
        if ($code === '' || !class_exists('TGS_Acc_Trade_Mapper')) return null;
        return TGS_Acc_Trade_Mapper::zone_of(['warehouseCode' => $code, 'sku' => ''], [], $zones, $doc_no);
    }

    private static function item($role, $sku, $qty, $type, $zone, array $cat, array $l)
    {
        $c = $cat[$sku] ?? null;
        return [
            'ledger_role' => $role,
            'local_product_name_id' => $c ? (int) $c->global_product_name_id : 0,
            'global_product_name_id' => $c ? (int) $c->global_product_name_id : 0,
            'local_product_sku' => $sku,
            'quantity' => $qty,
            'price' => 0,
            'local_ledger_item_unit_quantity' => $qty,
            'local_ledger_item_unit_ratio' => 1,
            'local_ledger_item_unit_name' => (string) ($l['unit'] ?? ''),
            'local_ledger_item_note' => '',
            'local_ledger_item_meta' => wp_json_encode(['sku' => $sku, 'source' => self::ENTITY, 'lineKey' => (string) ($l['lineKey'] ?? ''), 'is_gift' => !empty($l['isGift'])], JSON_UNESCAPED_UNICODE),
            'local_ledger_item_type' => $type,
            'local_ledger_item_warehouse_zone' => $zone,
            'is_tracking' => $c ? (int) ($c->global_product_is_tracking ?? 1) : 1,
            'user_id' => 0,
            'is_deleted' => 0,
        ];
    }

    private static function catalog(array $skus)
    {
        global $wpdb;
        $skus = array_values(array_unique(array_filter($skus)));
        if (!$skus) return [];
        $t = defined('TGS_TABLE_GLOBAL_PRODUCT_NAME') ? TGS_TABLE_GLOBAL_PRODUCT_NAME : $wpdb->base_prefix . 'global_product_name';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) !== $t) return [];
        $ph = implode(',', array_fill(0, count($skus), '%s'));
        $out = [];
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT global_product_name_id, global_product_sku, global_product_is_tracking FROM {$t} WHERE global_product_sku IN ({$ph})", $skus)) as $r) {
            $out[(string) $r->global_product_sku] = $r;
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Trạng thái                                                          */
    /* ------------------------------------------------------------------ */

    public static function state($blog)
    {
        $s = TGS_Acc_Site::opt((int) $blog, self::STATE, []);
        return is_array($s) ? $s : [];
    }

    private static function save_state($blog, array $s)
    {
        TGS_Acc_Site::set((int) $blog, self::STATE, $s);
    }

    private static function finish($blog, array $sum)
    {
        if (empty($sum['dry'])) {
            $st = self::state($blog);
            $st['last'] = array_diff_key($sum, ['errors' => 1]) + ['errors' => array_slice((array) $sum['errors'], 0, 5), 'at' => gmdate('Y-m-d\TH:i:s\Z')];
            if ($sum['ok']) unset($st['fail_until']);
            self::save_state($blog, $st);
        }
        return $sum;
    }
}

TGS_Acc_Kho_Chuyen_Local::init();
