<?php
/**
 * Nhiều kho — CHỨNG TỪ KHO kế toán lập (phiếu nhập / xuất kho, kiểm kê, xuất điều chỉnh, mua hàng) về sổ WP đúng kho cho shop nguồn LOCAL
 * (open-ketoan NT-BH-150, chốt anh Hoàng 26/12 + 30/12/2026).
 *
 * Shop local ghi gốc tồn ở WP (sổ local_ledger). Chứng từ kho lập ở kế toán trước đây không về WP → tồn WP lệch tồn kế toán theo từng kho
 * (nhập vào kho bán, xuất từ kho phụ, kiểm kê KKM…). Lớp này kéo sổ kho theo chứng từ của chi nhánh và chép thành bản sao chỉ số lượng:
 *
 *   - Kéo GET /api/v1/purchase/stock-ledger/docs?branchCodes=<chi nhánh shop>&from&to&sources=kho,kiem-ke,xuat-dieu-chinh,mua-hang bằng
 *     PHIÊN thu ngân (mua-hang:stock-ledger-read — quyền vé thu ngân đã mang; TGS_Acc_Ketoan_Session). KHÔNG dùng / mở rộng khoá website.
 *   - Kế toán chỉ trả tiền tố kho:nk:, kho:xk:, erp:kk:, xuat-dieu-chinh:, mh: (dòng = inventory_movements của chi nhánh, SL đơn vị nhỏ nhất, có
 *     dấu). Cầu nối lọc lại đúng các tiền tố đó: KHÔNG chép btsoft: (chứng từ WP gửi lên — đã có ở WP), erp:ck: (KHO01 — TGS_Acc_Kho_Chuyen_Local),
 *     phieu-ban: / pos: (bán — bản sao manual_sale / máy bán) → không đếm hai lần.
 *   - Dòng SL dương → phiếu vai 'in' (dòng loại 1); SL âm → vai 'out' (dòng loại 2, SL trị tuyệt đối). Phiếu chuyển (kiểm kê chuyển hàng lỗi
 *     sang kho cách ly) → loại 4; còn lại nhập 1 / xuất 2. Kho kế toán → phân kho WP qua TGS_Acc_Trade_Mapper::zone_of (mã trống = kho mặc
 *     định → dòng không ghi kho; mã lạ → không ghi kho + nhật ký).
 *   - Bản sao qua TGS_Acc_Ledger_Mirror::apply, entity `ketoan_stock_doc` (nhóm ketoan), khoá pg:0c0d-<md5 docKey>, nguồn pg: → cầu nối không
 *     gửi ngược. Chứng từ sửa (bản số mới, dòng đổi) → ghi đè tại chỗ; huỷ / đảo / không còn dòng ở chi nhánh → xoá mềm bản sao.
 *   - [2026-12-30] Cân tồn đầu kỳ (khoi-dau:can-ton) KHÔNG BAO GIỜ chép: WP giữ tồn của chính nó. Kế toán có trả (phòng xa) cũng bỏ, đếm
 *     `opening`. Lệch tồn WP ↔ kế toán do cân tồn (và mọi nguyên nhân khác) hiện ở đối soát tồn theo mã × kho hằng đêm — stock_gap().
 *   - [2026-12-30] Ghép mã hàng mua (mua-hang.ghep-ma:<id>-<n>, phiếu điều chỉnh hai chiều: mã cũ −, mã mới + cùng kho): xin thêm nguồn
 *     `ghep-ma` (opt-in của kế toán). Chỉ chép khi danh mục WP (tgs_catalog_table('product')) có CẢ HAI mã; thiếu mã → bỏ, ghi nhật ký,
 *     giữ mục đối soát (state ghep_skipped) tới khi chép được. Kế toán cũ chưa có nguồn này (400 VALIDATION) → kéo lại không có nó, nghỉ
 *     xin 6 giờ (ghep_off_until). Ghép mã KHÔNG gộp mặt hàng ở kế toán (mã cũ vẫn là mặt hàng riêng); gộp / đổi mã ở danh mục (0069) chỉ
 *     là khung nhìn báo cáo, không sinh dòng kho → không có hai đường chép cho cùng một lần chuyển tồn.
 *
 * Khi nào kéo (như TGS_Acc_Kho_Chuyen_Local): máy bán đọc tồn (tgs_pos_local_pull_stock_docs — cửa sổ 3 ngày, chờ ≤ 3 giây, giãn 15 giây,
 * lỗi nghỉ 2 phút; KHO01 vừa lỗi trong lượt đọc đó thì không gọi thêm), lịch mỗi giờ, đối soát hằng đêm (31 ngày), chép bù bằng
 * wp tgs-acc kho-phieu-pull --shop=<id> [--from=] [--to=] [--apply] (mặc định chạy thử, chỉ đếm).
 *
 * @package tgs_accounting_bridge
 */
// [2026-12-30 Võ Hoàng] NT-BH-150 — chứng từ kho kế toán lập về sổ WP đúng kho cho shop local (đóng góp)

if (!defined('ABSPATH')) {
    exit;
}

final class TGS_Acc_Kho_Phieu_Local
{
    const PATH = '/api/v1/purchase/stock-ledger/docs';
    /** Quyền phiên (vé thu ngân đã mang — STOCK_LEDGER_PERMS của tgs_pos). */
    const PERMS = ['mua-hang:stock-ledger-read'];
    const SOURCES = 'kho,kiem-ke,xuat-dieu-chinh,mua-hang';
    /** Tiền tố được chép (khớp NGUON_SO_KHO của kế toán). Khác → bỏ (chống đếm hai lần). */
    const PREFIXES = ['kho:nk:', 'kho:xk:', 'erp:kk:', 'xuat-dieu-chinh:', 'mh:', 'mua-hang.ghep-ma:'];
    /** [2026-12-30] Ghép mã hàng mua: nguồn opt-in của kế toán + tiền tố khoá chứng từ. */
    const GHEP_SOURCE = 'ghep-ma';
    const GHEP_PREFIX = 'mua-hang.ghep-ma:';
    const GHEP_OFF = 21600;
    const GHEP_KEEP = 200;
    /** [2026-12-30] Cân tồn đầu kỳ: KHÔNG BAO GIỜ chép (WP giữ tồn của mình). */
    const NEVER = ['khoi-dau:'];
    /** [2026-12-30] Đối soát tồn theo mã × kho hằng đêm: sổ kho theo mặt hàng (MH24, cùng quyền phiên). */
    const LEDGER_PATH = '/api/v1/purchase/stock-ledger';
    const GAP_KEEP = 200;
    const ENTITY = 'ketoan_stock_doc';
    const STATE = 'tgs_acc_kho_phieu_pull';
    const CRON = 'tgs_acc_kho_phieu_pull';
    const THROTTLE = 15;
    const BACKOFF = 120;
    const QUICK_TIMEOUT = 3;
    const SLOW_TIMEOUT = 30;
    const QUICK_DAYS = 3;
    const NIGHT_DAYS = 31;
    const MAX_DAYS = 366;

    public static function init()
    {
        add_action('tgs_pos_local_pull_stock_docs', [__CLASS__, 'on_stock_read'], 11, 2);
        add_action('tgs_pos_local_reconcile_bh10_sweep', [__CLASS__, 'nightly'], 21, 2);
        add_action('tgs_pos_local_reconcile_bh10_sweep', [__CLASS__, 'stock_gap'], 30, 2);
        add_action(self::CRON, [__CLASS__, 'hourly']);
        add_action('init', static function () {
            if (!wp_next_scheduled(self::CRON)) {
                wp_schedule_event(time() + 900, 'hourly', self::CRON);
            }
        });
    }

    /** Khoá bản sao theo docKey của kế toán (khuôn chữ hex + gạch của TGS_Acc_Ledger_Mirror). */
    public static function pg_id($doc_key)
    {
        return '0c0d-' . md5(trim((string) $doc_key));
    }

    public static function allowed($doc_key)
    {
        if (self::never($doc_key)) return false;
        foreach (self::PREFIXES as $p) {
            if (strpos((string) $doc_key, $p) === 0) return true;
        }
        return false;
    }

    /** Cân tồn đầu kỳ (khoi-dau:): không bao giờ chép. */
    public static function never($doc_key)
    {
        foreach (self::NEVER as $p) {
            if (strpos((string) $doc_key, $p) === 0) return true;
        }
        return false;
    }

    public static function is_ghep($doc_key)
    {
        return strpos((string) $doc_key, self::GHEP_PREFIX) === 0;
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

    /** Máy bán đọc tồn ở shop local: kéo nhanh (giãn cách + nghỉ khi lỗi; KHO01 vừa lỗi → không gọi thêm, màn bán không chờ hai lần). */
    public static function on_stock_read($blog_id = 0, $user = 0)
    {
        $blog = (int) $blog_id ?: (int) get_current_blog_id();
        if (self::not_ready($blog) !== '') return null;
        $now = time();
        if (class_exists('TGS_Acc_Kho_Chuyen_Local') && $now < (int) (TGS_Acc_Kho_Chuyen_Local::state($blog)['fail_until'] ?? 0)) return null;
        $st = self::state($blog);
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

    /** Đối soát hằng đêm của tgs_pos: cửa sổ 31 ngày tới ngày đối soát (bắt sửa / huỷ chứng từ cũ). */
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
     * Kéo chứng từ kho của chi nhánh trong [from, to] rồi chép về sổ WP.
     * $o: from, to (Y-m-d), user (0 → thu ngân ca gần nhất), quick (chờ 3 giây + nghỉ 2 phút khi lỗi), dry (chỉ đếm),
     *     rows (bài kiểm: danh sách chứng từ thay cho lượt gọi kế toán).
     * @return array {ok, fetched, foreign, applied, unchanged, removed, failed, errors[], skipped_reason?}
     */
    public static function pull($blog_id, array $o = [])
    {
        $blog = (int) $blog_id;
        $sum = ['blog' => $blog, 'ok' => false, 'dry' => !empty($o['dry']), 'fetched' => 0, 'foreign' => 0, 'opening' => 0, 'applied' => 0, 'unchanged' => 0, 'removed' => 0,
            'ghep_skipped' => 0, 'failed' => 0, 'errors' => []];
        $why = self::not_ready($blog);
        if ($why !== '') return $sum + ['skipped_reason' => $why];
        $branch = self::branch_of($blog);
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($o['to'] ?? '')) ? (string) $o['to'] : current_time('Y-m-d');
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($o['from'] ?? '')) ? (string) $o['from'] : gmdate('Y-m-d', strtotime($to . ' -' . self::QUICK_DAYS . ' days'));
        $floor = gmdate('Y-m-d', strtotime($to . ' -' . (self::MAX_DAYS - 1) . ' days'));
        if ($from < $floor) $from = $floor;
        if ($from > $to) $from = $to;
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
                error_log(sprintf('[tgs_acc_kho_phieu] site %d kéo chứng từ kho %s..%s: %s', $blog, $from, $to, $sum['errors'][0]));
                return self::finish($blog, $sum);
            }
        }
        $zones = class_exists('TGS_Acc_Trade_Mapper') ? TGS_Acc_Trade_Mapper::zones($blog) : [];
        $skipped = [];
        $mirrored_ghep = [];
        foreach ($rows as $d) {
            if (!is_array($d)) continue;
            $sum['fetched']++;
            $key = trim((string) ($d['docKey'] ?? ''));
            if (self::never($key)) {
                $sum['opening']++; // cân tồn đầu kỳ: WP giữ tồn của mình, lệch hiện ở đối soát tồn
                continue;
            }
            if ($key === '' || !self::allowed($key)) {
                $sum['foreign']++; // tiền tố không thuộc lớp này (btsoft:, erp:ck:, phieu-ban:…): đã có đường khác → không chép
                continue;
            }
            if (self::is_ghep($key)) {
                $miss = self::ghep_missing($blog, $d, $branch);
                if ($miss) {
                    $sum['ghep_skipped']++;
                    $skipped[$key] = ['docKey' => $key, 'docNo' => (string) ($d['docNo'] ?? ''), 'docDate' => substr((string) ($d['docDate'] ?? ''), 0, 10), 'missing' => $miss];
                    error_log(sprintf('[tgs_acc_kho_phieu] site %d ghép mã %s: danh mục WP thiếu mã %s — không chép, chờ đối soát', $blog, (string) ($d['docNo'] ?? $key), implode(', ', $miss)));
                    continue;
                }
                $mirrored_ghep[] = $key;
            }
            $r = self::apply_one($blog, $d, $zones, $branch, !empty($o['dry']));
            if (is_wp_error($r)) {
                $sum['failed']++;
                $sum['errors'][] = (string) ($d['docNo'] ?? $key) . ': ' . $r->get_error_code();
                continue;
            }
            $sum[$r]++;
        }
        $sum['ok'] = $sum['failed'] === 0;
        if (empty($o['dry'])) self::keep_skipped($blog, $skipped, $mirrored_ghep);
        $sum['ghep_pending'] = array_values($skipped);
        return self::finish($blog, $sum);
    }

    /**
     * Ghép mã: mã (của chi nhánh) mà danh mục WP không có. [] = đủ cả hai mã → chép được. Chứng từ không còn dòng (huỷ / chờ duyệt) → []
     * (để apply_one xoá bản sao nếu có).
     */
    public static function ghep_missing($blog, array $d, $branch)
    {
        $branch = strtoupper(trim((string) $branch));
        $skus = [];
        foreach ((array) ($d['lines'] ?? []) as $l) {
            if (!is_array($l) || abs((float) ($l['qty'] ?? 0)) <= 0.00001) continue;
            if ($branch !== '' && strtoupper(trim((string) ($l['branchCode'] ?? $branch))) !== $branch) continue;
            $s = trim((string) ($l['sku'] ?? ''));
            if ($s !== '') $skus[$s] = true;
        }
        if (!$skus || (string) ($d['status'] ?? '') !== 'posted') return [];
        $known = self::known_skus($blog, array_keys($skus));
        return array_values(array_diff(array_keys($skus), $known));
    }

    /** Mã có trong danh mục hàng WP của shop (tgs_catalog_table('product') — bảng của blog hoặc bảng mạng theo cờ; dòng xoá mềm vẫn tính). */
    public static function known_skus($blog, array $skus)
    {
        global $wpdb;
        $skus = array_values(array_unique(array_filter(array_map('strval', $skus))));
        if (!$skus) return [];
        $t = function_exists('tgs_catalog_table') ? (string) tgs_catalog_table('product', (int) $blog)
            : (defined('TGS_TABLE_GLOBAL_PRODUCT_NAME') ? TGS_TABLE_GLOBAL_PRODUCT_NAME : $wpdb->base_prefix . 'global_product_name');
        if ($t === '' || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) !== $t) return [];
        $ph = implode(',', array_fill(0, count($skus), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return array_map('strval', (array) $wpdb->get_col($wpdb->prepare("SELECT DISTINCT global_product_sku FROM `{$t}` WHERE global_product_sku IN ({$ph})", $skus)));
    }

    /** Mục đối soát ghép mã chưa chép: thêm / làm mới mục bỏ lượt này, xoá mục đã chép được; giữ tối đa GHEP_KEEP mục mới nhất. */
    private static function keep_skipped($blog, array $skipped, array $done)
    {
        $st = self::state($blog);
        $list = is_array($st['ghep_skipped'] ?? null) ? $st['ghep_skipped'] : [];
        foreach ($done as $k) unset($list[$k]);
        $at = gmdate('Y-m-d\TH:i:s\Z');
        foreach ($skipped as $k => $row) {
            $list[$k] = $row + ['first_at' => (string) ($list[$k]['first_at'] ?? $at), 'at' => $at];
        }
        if (!$list && !isset($st['ghep_skipped'])) return;
        uasort($list, static function ($a, $b) { return strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')); });
        $st['ghep_skipped'] = array_slice($list, 0, self::GHEP_KEEP, true);
        self::save_state($blog, $st);
    }

    /** Danh sách ghép mã đang chờ (danh mục WP thiếu mã) — mục đối soát. */
    public static function ghep_pending($blog)
    {
        $l = self::state($blog)['ghep_skipped'] ?? [];
        return is_array($l) ? array_values($l) : [];
    }

    /** Sổ kho theo chứng từ của chi nhánh bằng phiên thu ngân (mua-hang:stock-ledger-read). @return array|WP_Error */
    private static function fetch($blog, $branch, $from, $to, $user, $quick)
    {
        $user = $user > 0 ? $user : (class_exists('TGS_Acc_Pos_Local') ? (int) TGS_Acc_Pos_Local::last_shift_cashier($blog) : 0);
        if ($user <= 0) return new WP_Error('KETOAN_SESSION_NO_USER', 'Không có thu ngân để đổi phiên', ['status' => 0]);
        $keep = TGS_Acc_Api_Client::$request_timeout;
        TGS_Acc_Api_Client::$request_timeout = $quick ? self::QUICK_TIMEOUT : self::SLOW_TIMEOUT;
        $ghep = time() >= (int) (self::state($blog)['ghep_off_until'] ?? 0);
        $get = static function ($sources) use ($blog, $user, $branch, $from, $to) {
            return TGS_Acc_Ketoan_Session::call($blog, $user, self::PERMS, static function (TGS_Acc_Api_Client $c, $sess_branch) use ($branch, $from, $to, $sources) {
                return $c->with_headers(['X-Branch' => $sess_branch ?: $branch])->get(self::PATH, ['branchCodes' => $branch, 'from' => $from, 'to' => $to, 'sources' => $sources]);
            }, false);
        };
        try {
            $res = $get(self::SOURCES . ($ghep ? ',' . self::GHEP_SOURCE : ''));
            $d = is_wp_error($res) ? $res->get_error_data() : null;
            if ($ghep && is_array($d) && (int) ($d['status'] ?? 0) === 400) {
                // Kế toán chưa có nguồn ghép mã (bản cũ — sources là danh sách đóng): nghỉ xin 6 giờ, kéo lại bốn nguồn như trước.
                self::save_state($blog, ['ghep_off_until' => time() + self::GHEP_OFF] + self::state($blog));
                $res = $get(self::SOURCES);
            }
        } finally {
            TGS_Acc_Api_Client::$request_timeout = $keep;
        }
        if (is_wp_error($res)) return $res;
        return array_values(array_filter((array) ($res['data'] ?? []), 'is_array'));
    }

    /**
     * Bản sao một chứng từ (hàm gần thuần). @return array|null thân TGS_Acc_Ledger_Mirror::apply (null = không còn dòng kho ở chi nhánh:
     * nháp, huỷ, đảo, hoặc dòng đều ở chi nhánh khác). Dòng chi nhánh khác shop bỏ qua (kế toán đã lọc; lọc lại phòng xa).
     */
    public static function to_mirror($blog, array $d, array $zones, $branch)
    {
        $key = trim((string) ($d['docKey'] ?? ''));
        if ($key === '' || !self::allowed($key) || (string) ($d['status'] ?? '') !== 'posted') return null;
        $branch = strtoupper(trim((string) $branch));
        $no = (string) ($d['docNo'] ?? '') ?: $key;
        $lines = array_values(array_filter((array) ($d['lines'] ?? []), static function ($l) use ($branch) {
            return is_array($l) && trim((string) ($l['sku'] ?? '')) !== '' && abs((float) ($l['qty'] ?? 0)) > 0.00001
                && ($branch === '' || strtoupper(trim((string) ($l['branchCode'] ?? $branch))) === $branch);
        }));
        if (!$lines) return null;
        $cat = self::catalog(array_map(static function ($l) { return trim((string) $l['sku']); }, $lines));
        $items = [];
        foreach ($lines as $l) {
            $q = round((float) $l['qty'], 4);
            $zone = self::zone((string) ($l['warehouseCode'] ?? ''), $zones, $no);
            $items[] = $q > 0 ? self::item('in', $l, $q, '1', $zone, $cat) : self::item('out', $l, -$q, '2', $zone, $cat);
        }
        // Vai 'out' trước 'in' (như KHO01): phiếu chuyển trừ kho xuất trước.
        $roles = array_values(array_intersect(['out', 'in'], array_unique(array_column($items, 'ledger_role'))));
        $type = (string) ($d['docType'] ?? '');
        $meta = ['source' => self::ENTITY, 'docKey' => $key, 'docNo' => $no, 'docType' => $type, 'origin' => (string) ($d['source'] ?? ''), 'version' => (int) ($d['version'] ?? 0)];
        $meta['hash'] = md5((string) wp_json_encode([$meta, array_map(static function ($i) {
            return [$i['ledger_role'], $i['local_product_sku'], $i['quantity'], $i['local_ledger_item_warehouse_zone']];
        }, $items)]));
        $note = sprintf('Chứng từ kho %s từ kế toán (%s)', $no, $type);
        $day = preg_match('/^\d{4}-\d{2}-\d{2}/', (string) ($d['docDate'] ?? '')) ? substr((string) $d['docDate'], 0, 10) : current_time('Y-m-d');
        $ledger = [];
        foreach ($roles as $role) {
            $ledger[] = [
                'role' => $role,
                'local_ledger_code' => mb_substr($no, 0, 100),
                'local_ledger_type' => $type === 'transfer' ? 4 : ($role === 'in' ? 1 : 2),
                'local_ledger_source' => 0,
                'local_ledger_status' => 1,
                'local_ledger_approver_status' => 1,
                'local_ledger_note' => $note,
                'created_at' => $day . ' 00:00:00',
                'meta' => $meta,
            ];
        }
        return ['blog_id' => (int) $blog, 'entity' => self::ENTITY, 'id' => self::pg_id($key), 'version' => 1, 'deleted' => false, 'rows' => ['ledger' => $ledger, 'items' => $items, 'person' => null]];
    }

    /** @return string applied | unchanged | removed — hoặc WP_Error */
    private static function apply_one($blog, array $d, array $zones, $branch, $dry)
    {
        $pg = self::pg_id((string) ($d['docKey'] ?? ''));
        [$version, $hash, $deleted, $roles] = self::stored($blog, $pg);
        $body = self::to_mirror($blog, $d, $zones, $branch);
        if ($body === null) {
            if ($version === 0 || $deleted) return 'unchanged';
            if ($dry) return 'removed';
            $old = self::empty_body($blog, $pg, $roles, $version + 1);
            $r = TGS_Acc_Ledger_Mirror::apply($old);
            return is_wp_error($r) ? $r : 'removed';
        }
        $new_hash = (string) $body['rows']['ledger'][0]['meta']['hash'];
        if ($version > 0 && !$deleted && $hash === $new_hash) return 'unchanged';
        if ($dry) return 'applied';
        // Vai cũ không còn trong bản mới (sửa từ nhập + xuất thành chỉ nhập): TGS_Acc_Ledger_Mirror tự xoá mềm phiếu vai đó.
        $body['version'] = $version + 1;
        $r = TGS_Acc_Ledger_Mirror::apply($body);
        return is_wp_error($r) ? $r : 'applied';
    }

    /** [số bản, băm nội dung, đã xoá mềm, vai đã ghi] của bản sao; chưa có → [0, '', false, []]. */
    private static function stored($blog, $pg)
    {
        global $wpdb;
        $p = $wpdb->get_blog_prefix((int) $blog);
        $state = $p . 'tgs_pos_mirror';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $state)) !== $state) return [0, '', false, []];
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT s.role, s.version, l.is_deleted, m.local_ledger_meta_value AS meta FROM {$state} s JOIN {$p}local_ledger l ON l.local_ledger_id = s.ledger_id
              LEFT JOIN {$p}local_ledger_meta m ON m.local_ledger_meta_id = l.local_ledger_meta_id WHERE s.pg_id = %s ORDER BY s.role DESC", $pg
        ));
        if (!$rows) return [0, '', false, []];
        $m = json_decode((string) $rows[0]->meta, true);
        $all_deleted = true;
        foreach ($rows as $r) {
            if ((int) $r->is_deleted !== 1) $all_deleted = false;
        }
        return [(int) $rows[0]->version, is_array($m) ? (string) ($m['hash'] ?? '') : '', $all_deleted, array_map(static function ($r) { return (string) $r->role; }, $rows)];
    }

    /** Thân xoá mềm mọi vai đang có. */
    private static function empty_body($blog, $pg, array $roles, $version)
    {
        $ledger = array_map(static function ($r) { return ['role' => (string) $r, 'local_ledger_source' => 0]; }, $roles);
        return ['blog_id' => (int) $blog, 'entity' => self::ENTITY, 'id' => $pg, 'version' => (int) $version, 'deleted' => true, 'rows' => ['ledger' => $ledger, 'items' => [], 'person' => null]];
    }

    private static function zone($code, array $zones, $doc_no)
    {
        $code = trim((string) $code);
        if ($code === '' || !class_exists('TGS_Acc_Trade_Mapper')) return null;
        return TGS_Acc_Trade_Mapper::zone_of(['warehouseCode' => $code, 'sku' => ''], [], $zones, $doc_no);
    }

    private static function item($role, array $l, $qty, $type, $zone, array $cat)
    {
        $sku = trim((string) $l['sku']);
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
            'local_ledger_item_meta' => wp_json_encode(['sku' => $sku, 'source' => self::ENTITY, 'lineKey' => (string) ($l['lineKey'] ?? ''), 'kind' => (string) ($l['kind'] ?? ''),
                'warehouseCode' => (string) ($l['warehouseCode'] ?? '')], JSON_UNESCAPED_UNICODE),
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
    /* Đối soát tồn theo mã × kho (hằng đêm)                               */
    /* ------------------------------------------------------------------ */

    /**
     * [2026-12-30 Võ Hoàng] Đối soát tồn WP ↔ kế toán theo MÃ × KHO cho shop local (chỉ đọc, chỉ báo — không sửa sổ) (đóng góp).
     * Chạy sau hai bộ kéo của đêm (móc tgs_pos_local_reconcile_bh10_sweep, ưu tiên 30). Đối soát có sẵn TGS_Acc_Reconcile dùng khoá website +
     * chứng từ btsoft: và chỉ theo mã (không theo kho) → không hợp shop local; lớp này dùng PHIÊN thu ngân (mua-hang:stock-ledger-read) đọc
     * sổ kho theo mặt hàng (GET /api/v1/purchase/stock-ledger, tồn cuối tới hết ngày đối soát).
     *
     *   - Shop nhiều kho (bảng phân kho đã chép từ kế toán + biết kho bán của shop): mỗi kho một lượt gọi warehouseCodes=<kho>; tồn WP của kho
     *     = dòng ghi đúng kho (dòng không ghi kho tính vào kho bán) + chuyển kho mạng theo phân kho.
     *   - Còn lại (một kho / chưa biết kho bán): cả chi nhánh một lượt; tồn WP = mọi dòng.
     *   - Tồn WP: phiếu đã duyệt, chưa xoá, dòng loại 1 / 3 cộng, 2 trừ, 21 theo dấu (công thức tồn của tgs_pos), lập tới hết ngày; chuyển kho
     *     mạng (TGS_Global_Transfer::movements_sql) tới hết ngày.
     *   - Lệch = WP − kế toán, khác 0 → một mục (mã, kho, WP, kế toán, lệch). Nguyên nhân thường gặp: cân tồn đầu kỳ ở kế toán (không chép về
     *     WP — chốt NT-BH-150), ghép mã chưa chép (danh mục WP thiếu mã), chứng từ chưa định khoản, mã đã gộp ở kế toán (kế toán báo dưới mã
     *     đích của chuỗi gộp — khung nhìn 0069; WP còn mã cũ).
     * Lưu: state[stock_gap] = {date, at, ok, mode, warehouses, compared, gaps, items[≤200], ghep_pending, error?}; lệch → error_log một dòng.
     * $o (bài kiểm): user, ledger (callable(warehouse|null) → [sku => qty] thay lượt gọi kế toán).
     */
    public static function stock_gap($blog_id = 0, $date = '', array $o = [])
    {
        $blog = (int) $blog_id ?: (int) get_current_blog_id();
        $why = self::not_ready($blog);
        if ($why !== '') return ['ok' => false, 'skipped_reason' => $why];
        $date = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : current_time('Y-m-d');
        $branch = self::branch_of($blog);
        $zones = class_exists('TGS_Acc_Trade_Mapper') ? array_values(TGS_Acc_Trade_Mapper::zones($blog)) : [];
        $sale = '';
        if ((int) get_current_blog_id() === $blog && class_exists('TGS_POS_Doc_Lap_Rest') && method_exists('TGS_POS_Doc_Lap_Rest', 'sale_warehouse')) {
            $sale = trim((string) TGS_POS_Doc_Lap_Rest::sale_warehouse());
        }
        $by_wh = $sale !== '' && count($zones) > 1 && in_array(strtoupper($sale), array_map('strtoupper', $zones), true);
        $whs = $by_wh ? $zones : [null];
        $rep = ['date' => $date, 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'ok' => false, 'branch' => $branch, 'mode' => $by_wh ? 'warehouse' : 'branch',
            'warehouses' => $by_wh ? $zones : [], 'compared' => 0, 'gaps' => 0, 'items' => []];
        $wp = self::wp_stock_by_zone($blog, $date, $by_wh ? $sale : null);
        $items = [];
        foreach ($whs as $wh) {
            $kt = isset($o['ledger']) && is_callable($o['ledger']) ? call_user_func($o['ledger'], $wh) : self::ketoan_stock($blog, $branch, $wh, $date, (int) ($o['user'] ?? 0));
            if (is_wp_error($kt)) {
                $d = $kt->get_error_data();
                $rep['error'] = $kt->get_error_code() . (is_array($d) && !empty($d['status']) ? ' HTTP ' . (int) $d['status'] : '') . ($wh !== null ? ' (kho ' . $wh . ')' : '');
                error_log(sprintf('[tgs_acc_kho_phieu] site %d đối soát tồn %s: %s', $blog, $date, $rep['error']));
                return self::save_gap($blog, $rep);
            }
            $key = $wh === null ? '' : strtoupper($wh);
            $mine = $wp[$key] ?? [];
            foreach (array_unique(array_merge(array_keys($mine), array_keys((array) $kt))) as $sku) {
                $sku = (string) $sku;
                $a = round((float) ($mine[$sku] ?? 0), 4);
                $b = round((float) ($kt[$sku] ?? 0), 4);
                $rep['compared']++;
                if (abs($a - $b) > 0.0001) $items[] = ['sku' => $sku, 'warehouse' => $wh === null ? '' : (string) $wh, 'wp' => $a, 'ketoan' => $b, 'gap' => round($a - $b, 4)];
            }
        }
        usort($items, static function ($x, $y) { return abs($y['gap']) <=> abs($x['gap']) ?: strcmp($x['sku'] . $x['warehouse'], $y['sku'] . $y['warehouse']); });
        $rep['gaps'] = count($items);
        $rep['items'] = array_slice($items, 0, self::GAP_KEEP);
        $rep['ok'] = true;
        if ($items) {
            error_log(sprintf('[tgs_acc_kho_phieu] site %d đối soát tồn %s: %d dòng mã × kho lệch WP ↔ kế toán (vd %s)', $blog, $date, count($items),
                implode(', ', array_map(static function ($i) { return $i['sku'] . ($i['warehouse'] !== '' ? '@' . $i['warehouse'] : '') . ' ' . $i['gap']; }, array_slice($items, 0, 3)))));
        }
        return self::save_gap($blog, $rep);
    }

    private static function save_gap($blog, array $rep)
    {
        $rep['ghep_pending'] = self::ghep_pending($blog);
        $st = self::state($blog);
        $st['stock_gap'] = $rep;
        self::save_state($blog, $st);
        return $rep;
    }

    /** Tồn kế toán theo mã (tồn cuối tới hết $date) của chi nhánh, một kho hoặc cả chi nhánh. @return array<string, float>|WP_Error */
    private static function ketoan_stock($blog, $branch, $wh, $date, $user)
    {
        $user = $user > 0 ? $user : (class_exists('TGS_Acc_Pos_Local') ? (int) TGS_Acc_Pos_Local::last_shift_cashier($blog) : 0);
        if ($user <= 0) return new WP_Error('KETOAN_SESSION_NO_USER', 'Không có thu ngân để đổi phiên', ['status' => 0]);
        $q = ['from' => $date, 'to' => $date, 'branchCodes' => $branch] + ($wh !== null ? ['warehouseCodes' => (string) $wh] : []);
        $keep = TGS_Acc_Api_Client::$request_timeout;
        TGS_Acc_Api_Client::$request_timeout = self::SLOW_TIMEOUT;
        try {
            $res = TGS_Acc_Ketoan_Session::call($blog, $user, self::PERMS, static function (TGS_Acc_Api_Client $c, $sess_branch) use ($branch, $q) {
                return $c->with_headers(['X-Branch' => $sess_branch ?: $branch])->get(self::LEDGER_PATH, $q);
            }, false);
        } finally {
            TGS_Acc_Api_Client::$request_timeout = $keep;
        }
        if (is_wp_error($res)) return $res;
        $out = [];
        foreach ((array) ($res['data']['rows'] ?? []) as $r) {
            if (!is_array($r) || trim((string) ($r['sku'] ?? '')) === '') continue;
            $out[trim((string) $r['sku'])] = (float) ($r['closeQty'] ?? 0);
        }
        return $out;
    }

    /**
     * Tồn sổ WP theo [KHO viết hoa => [mã => SL]] tới hết $date. $sale null → gom cả shop dưới khoá ''; có → dòng không ghi kho vào kho bán.
     * Công thức như TGS_POS_Doc_Lap_Rest::stock_rows (phiếu đã duyệt, chưa xoá, dòng 1 / 3 cộng, 2 trừ, 21 theo dấu) + chuyển kho mạng.
     */
    public static function wp_stock_by_zone($blog, $date, $sale = null)
    {
        global $wpdb;
        $p = $wpdb->get_blog_prefix((int) $blog);
        $end = gmdate('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00';
        $out = [];
        $put = static function ($zone, $sku, $q) use (&$out, $sale) {
            $z = $sale === null ? '' : strtoupper(trim((string) $zone) !== '' ? trim((string) $zone) : (string) $sale);
            $sku = trim((string) $sku);
            if ($sku === '') return;
            $out[$z][$sku] = ($out[$z][$sku] ?? 0.0) + (float) $q;
        };
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $p . 'local_ledger_item')) === $p . 'local_ledger_item') {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT li.local_product_sku AS sku, COALESCE(li.local_ledger_item_warehouse_zone, '') AS z,
                    SUM(CASE WHEN li.local_ledger_item_type IN (1, 3) THEN li.quantity WHEN li.local_ledger_item_type = 2 THEN -li.quantity
                             WHEN li.local_ledger_item_type = 21 THEN li.quantity ELSE 0 END) AS q
                  FROM `{$p}local_ledger_item` li JOIN `{$p}local_ledger` l ON l.local_ledger_id = li.local_ledger_id
                 WHERE l.local_ledger_approver_status = 1 AND (l.is_deleted = 0 OR l.is_deleted IS NULL) AND (li.is_deleted = 0 OR li.is_deleted IS NULL)
                   AND li.local_ledger_item_type IN (1, 2, 3, 21) AND l.created_at < %s
                 GROUP BY li.local_product_sku, z", $end));
            foreach ($rows as $r) $put($r->z, $r->sku, $r->q);
        }
        if (class_exists('TGS_Global_Transfer') && method_exists('TGS_Global_Transfer', 'movements_sql')) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            foreach ((array) $wpdb->get_results($wpdb->prepare('SELECT m.sku, COALESCE(m.zone, \'\') AS z, SUM(m.qty) AS q FROM (' . TGS_Global_Transfer::movements_sql((int) $blog)
                . ') m WHERE m.move_date <= %s GROUP BY m.sku, z', $date)) as $r) {
                $put($r->z, $r->sku, $r->q);
            }
        }
        foreach ($out as $z => $m) {
            $out[$z] = array_filter($m, static function ($q) { return abs($q) > 0.00001; });
        }
        return $out;
    }

    /** Báo cáo đối soát tồn gần nhất (đọc). */
    public static function last_gap($blog)
    {
        $r = self::state($blog)['stock_gap'] ?? null;
        return is_array($r) ? $r : null;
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

TGS_Acc_Kho_Phieu_Local::init();
