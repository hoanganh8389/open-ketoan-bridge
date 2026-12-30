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
 *   - Chưa làm (chờ chốt, NT-BH-150): cân tồn đầu kỳ (khoi-dau:can-ton) và ghép mã hàng mua (mua-hang.ghep-ma) không kéo.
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
    const PREFIXES = ['kho:nk:', 'kho:xk:', 'erp:kk:', 'xuat-dieu-chinh:', 'mh:'];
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
        foreach (self::PREFIXES as $p) {
            if (strpos((string) $doc_key, $p) === 0) return true;
        }
        return false;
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
        $sum = ['blog' => $blog, 'ok' => false, 'dry' => !empty($o['dry']), 'fetched' => 0, 'foreign' => 0, 'applied' => 0, 'unchanged' => 0, 'removed' => 0, 'failed' => 0, 'errors' => []];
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
        foreach ($rows as $d) {
            if (!is_array($d)) continue;
            $sum['fetched']++;
            $key = trim((string) ($d['docKey'] ?? ''));
            if ($key === '' || !self::allowed($key)) {
                $sum['foreign']++; // tiền tố không thuộc lớp này (btsoft:, erp:ck:, phieu-ban:…): đã có đường khác → không chép
                continue;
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
        return self::finish($blog, $sum);
    }

    /** Sổ kho theo chứng từ của chi nhánh bằng phiên thu ngân (mua-hang:stock-ledger-read). @return array|WP_Error */
    private static function fetch($blog, $branch, $from, $to, $user, $quick)
    {
        $user = $user > 0 ? $user : (class_exists('TGS_Acc_Pos_Local') ? (int) TGS_Acc_Pos_Local::last_shift_cashier($blog) : 0);
        if ($user <= 0) return new WP_Error('KETOAN_SESSION_NO_USER', 'Không có thu ngân để đổi phiên', ['status' => 0]);
        $keep = TGS_Acc_Api_Client::$request_timeout;
        TGS_Acc_Api_Client::$request_timeout = $quick ? self::QUICK_TIMEOUT : self::SLOW_TIMEOUT;
        try {
            $res = TGS_Acc_Ketoan_Session::call($blog, $user, self::PERMS, static function (TGS_Acc_Api_Client $c, $sess_branch) use ($branch, $from, $to) {
                return $c->with_headers(['X-Branch' => $sess_branch ?: $branch])->get(self::PATH, ['branchCodes' => $branch, 'from' => $from, 'to' => $to, 'sources' => self::SOURCES]);
            }, false);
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
