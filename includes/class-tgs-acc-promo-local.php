<?php
/**
 * G7 — KÉO CHƯƠNG TRÌNH KHUYẾN MÃI BH18 VỀ BẢNG MẠNG CỦA tgs_pos CHO SHOP NGUỒN `local` (kế hoạch open-pos
 * docs/view-framework/KE-HOACH-DOC-LAP-KE-TOAN.md G7; quyết định anh Hoàng 25/12).
 *
 * Mỗi 5 phút (sự kiện WP-Cron riêng, chỉ ở site chính, chỉ khi tgs_pos báo có shop đang `local` — tgs_pos_promo_wanted()):
 *   1. GET /api/v1/policies?domain=sale            (hôm nay)              ┐ gộp hai danh sách (mã × bản) → tgs_pos_promo_store_defs().
 *      GET /api/v1/policies?domain=sale&at=+N ngày (chương trình sắp chạy) ┘ CẢ HAI thành công mới báo "trọn vẹn" (complete) — chỉ khi đó
 *      tgs_pos mới gỡ bản kế toán đã xoá. Một lần gọi lỗi → bản đã có giữ nguyên, chạy tới ngày kết thúc của chính nó (quyết định 2).
 *   2. GET /api/v1/m/pos/promo/limits/log          (hạn mức số lượng NT-BH-088 + số đã dùng tổng / từng shop) → tgs_pos_promo_store_limits():
 *      tgs_pos giữ số đã dùng = max(WP, kế toán) (quyết định 4).
 *   3. GET /api/v1/sale-programs                    (hạn mức chương trình bán BH12 theo shop) → tgs_pos_promo_store_programs().
 *   4. [2026-12-30] GET /api/v1/m/pos/promo/quota?branch=<shop local>&keys=<mã đang chạy, ≤ 100 / lần> (hạn mức LƯỢT NT-BH-025 + số kế toán
 *      đếm, từng shop `local`) → tgs_pos_promo_store_quotas(). Một lần gọi của shop lỗi → giữ nguyên hạn mức lượt đã có của shop đó.
 *   5. [2026-12-30] GET /api/v1/m/pos/bill-z-mode   (BH17 "bill Z nhận gì": gift_only | any) → tgs_pos_store_bill_z_mode(). Lỗi → giữ chế độ cũ.
 *   6. [2026-12-30] Lượt theo khách (hạn mức `@khach`, open-ketoan NT-BH-151): GET …/promo/quota?branch=&keys=<mã đang chạy>&phone=000000000
 *      (SĐT không có khách — chỉ để lấy MỨC lượt mỗi khách của mọi chương trình) → tgs_pos_promo_store_customer_quota() (mức chung).
 *      Số khách đã dùng hỏi LÚC BÁN: bộ lọc tgs_pos_promo_customer_refresh (tgs_pos gọi khi đơn có mã hạn mức theo khách) → phiên thu ngân
 *      (catalog:read), chờ ngắn 3 giây, đệm 60 giây; lỗi → nghỉ 60 giây, tgs_pos đếm đơn WP.
 *   7. [2026-12-30] Nhóm / nhãn (mỗi giờ, chỉ khi có chương trình phạm vi nhóm / nhãn): GET /api/v1/item-classes/group + GET /api/v1/products
 *      (trang 200 mã) → tgs_pos_promo_store_classes() (thay trọn bộ; kéo lỗi giữa chừng → giữ bộ cũ).
 *   8. [2026-12-30] Lô còn tồn (15 phút, từng shop local, chỉ khi có chương trình lọc lô / HSD): GET …/promo/quota?branch=&lots=1
 *      → tgs_pos_promo_store_lots(). Kế toán bản cũ (không trả `lots` / `customer`) → báo lỗi 'unsupported', không ghi.
 *   Bước 4 – 8 chỉ chạy khi tgs_pos có hàm tương ứng (bản tgs_pos cũ → bỏ qua, không lỗi).
 * Móc thêm: quét phiếu BH10 hằng đêm (G6b, TGS_Acc_Pos_Local) ghi được phiếu bán mới → tgs_pos_promo_consume_doc() trừ hạn mức (không chặn).
 *
 * CỔNG: nhận thẳng (quyết định 3) — cầu nối không duyệt; tgs_pos chỉ kiểm khuôn rule contract và ghi nhật ký. Khác G4b
 * (TGS_Acc_Masterdata_Sync: bảng tgs_acc_md_* + hàng chờ duyệt) — hai đường độc lập, G4b không bị đổi.
 *
 * XÁC THỰC: khoá API website hiện có. Các lệnh trên đều cần đúng catalog:read — quyền khoá website đã dùng cho G4b / danh mục / kho quà.
 * KHÔNG mở rộng phạm vi khoá, không thêm danh tính mới. Không dùng GET /m/pos/promo/limits (cần pos:sell).
 *
 * Bảng do tgs_pos sở hữu; cầu nối chỉ gọi hàm của tgs_pos (function_exists). Tắt tgs_pos / bản tgs_pos cũ → không làm gì.
 *
 * @package tgs_accounting_bridge
 */
// [2026-12-25 Võ Hoàng] G7 — cầu nối kéo chương trình KM BH18 + hạn mức về bảng mạng của tgs_pos cho shop nguồn local, trừ hạn mức khi quét BH10 (đóng góp)

if (!defined('ABSPATH')) {
    exit;
}

final class TGS_Acc_Promo_Local
{
    const CRON = 'tgs_acc_promo_local_pull';
    const STATE = 'tgs_acc_promo_local_state';
    const LOCK = 'tgs_acc_promo_local_lock';
    const POLICIES_PATH = '/api/v1/policies';
    const LIMITS_PATH = '/api/v1/m/pos/promo/limits/log';
    const PROGRAMS_PATH = '/api/v1/sale-programs';
    const QUOTA_PATH = '/api/v1/m/pos/promo/quota';
    const BILLZ_PATH = '/api/v1/m/pos/bill-z-mode';
    const QUOTA_KEYS_PER_CALL = 100;
    const AHEAD_DAYS = 7;
    const GROUPS_PATH = '/api/v1/item-classes/group';
    const PRODUCTS_PATH = '/api/v1/products';
    const PRODUCTS_PAGE = 200;
    const PRODUCTS_MAX_PAGES = 500;
    const CLASSES_EVERY = 3600;
    const LOTS_EVERY = 900;
    /** SĐT không thuộc khách nào: hỏi mức lượt mỗi khách (kế toán trả mọi chương trình `@khach`, used = 0). */
    const NO_PHONE = '000000000';
    const CUST_PERMS = ['catalog:read'];
    const CUST_TIMEOUT = 3;
    const CUST_CACHE = 60;
    const CUST_BACKOFF = 'tgs_acc_promo_cust_backoff';

    public static function init()
    {
        add_filter('cron_schedules', static function ($s) {
            if (!isset($s['tgs_acc_5min'])) $s['tgs_acc_5min'] = ['interval' => 300, 'display' => 'Mỗi 5 phút'];
            return $s;
        });
        add_action(self::CRON, [__CLASS__, 'cron']);
        add_action('init', [__CLASS__, 'ensure_scheduled'], 40);
        add_action('tgs_acc_bh10_doc_applied', [__CLASS__, 'on_bh10_doc'], 10, 4);
        add_filter('tgs_pos_promo_customer_refresh', [__CLASS__, 'refresh_customer'], 10, 4);
    }

    /** tgs_pos có đủ hàm G7 (bản cũ / tắt → false). */
    public static function available()
    {
        return function_exists('tgs_pos_promo_store_defs') && function_exists('tgs_pos_promo_store_limits')
            && function_exists('tgs_pos_promo_store_programs') && function_exists('tgs_pos_promo_wanted');
    }

    public static function wanted()
    {
        return self::available() && (bool) tgs_pos_promo_wanted();
    }

    /** Site chính: có shop local → hẹn 5 phút; không còn → bỏ hẹn. */
    public static function ensure_scheduled()
    {
        if (!is_main_site()) return;
        $next = wp_next_scheduled(self::CRON);
        if (self::wanted()) {
            if (!$next) wp_schedule_event(time() + 60, 'tgs_acc_5min', self::CRON);
        } elseif ($next) {
            wp_clear_scheduled_hook(self::CRON);
        }
    }

    /** Lượt theo lịch. $api chỉ để test. @return array|WP_Error|false false = không chạy */
    public static function cron($api = null)
    {
        $api = is_object($api) ? $api : null;
        if (!self::wanted() || (!$api && !TGS_Acc_Config::ready())) return false;
        return self::run($api ? ['api' => $api] : []);
    }

    public static function state()
    {
        $s = get_site_option(self::STATE, []);
        return is_array($s) ? $s : [];
    }

    public static function ahead_day($days)
    {
        return gmdate('Y-m-d', strtotime(current_time('Y-m-d') . ' +' . max(1, (int) $days) . ' day'));
    }

    /** Ngày kéo trước: ô "Kéo trước KM sắp chạy" của G4b nếu > 0, không thì 7. */
    public static function ahead_days()
    {
        $d = class_exists('TGS_Acc_Master_Gate') ? (int) TGS_Acc_Master_Gate::setting('promo_lookahead_days') : 0;
        return $d > 0 ? $d : self::AHEAD_DAYS;
    }

    /**
     * Một lượt kéo. $o: api (client khác cấu hình — bài kiểm), full (bỏ qua etag).
     * @return array|WP_Error ['defs' => …, 'limits' => …, 'programs' => …]
     */
    public static function run(array $o = [])
    {
        if (!self::available()) return new WP_Error('tgs_acc_no_pos_g7', 'tgs_pos chưa có bảng khuyến mãi tại chỗ (G7).');
        $api = $o['api'] ?? new TGS_Acc_Api_Client();
        if (!$api->ready()) return new WP_Error('tgs_acc_not_ready', 'Chưa cấu hình kết nối phần mềm kế toán.');
        $lock = (int) get_site_option(self::LOCK, 0);
        if ($lock && time() - $lock < 600) return new WP_Error('tgs_acc_busy', 'Đang có lượt kéo khuyến mãi tại chỗ khác chạy.');
        update_site_option(self::LOCK, time());
        $state = self::state();
        $out = [];
        try {
            $out['defs'] = self::pull_defs($api, $state['defs'] ?? [], !empty($o['full']));
            $out['limits'] = self::pull_limits($api);
            $out['programs'] = self::pull_programs($api);
            // [2026-12-30 Võ Hoàng] G7 — hạn mức lượt theo shop + chế độ bill Z BH17 cho shop local (tgs_pos bản mới mới có hàm ghi) (đóng góp)
            if (function_exists('tgs_pos_promo_store_quotas') && function_exists('tgs_pos_promo_local_branches') && function_exists('tgs_pos_promo_live_keys')) {
                $out['quota'] = self::pull_quota($api);
            }
            if (function_exists('tgs_pos_store_bill_z_mode')) $out['billZ'] = self::pull_bill_z($api);
            // [2026-12-30 Võ Hoàng] G7 — mức lượt theo khách, nhóm / nhãn, lô còn tồn cho chương trình phạm vi nhóm / nhãn / lọc lô (đóng góp)
            if (function_exists('tgs_pos_promo_store_customer_quota') && function_exists('tgs_pos_promo_local_branches') && function_exists('tgs_pos_promo_live_keys')) {
                $out['custDef'] = self::pull_cust_def($api);
            }
            $needs = function_exists('tgs_pos_promo_context_needs') ? (array) tgs_pos_promo_context_needs() : [];
            if (!empty($needs['classes']) && function_exists('tgs_pos_promo_store_classes') && (!empty($o['full']) || self::due($state['classes'] ?? [], self::CLASSES_EVERY))) {
                $out['classes'] = self::pull_classes($api);
            }
            if (!empty($needs['lots']) && function_exists('tgs_pos_promo_store_lots') && function_exists('tgs_pos_promo_local_branches') && (!empty($o['full']) || self::due($state['lots'] ?? [], self::LOTS_EVERY))) {
                $out['lots'] = self::pull_lots($api);
            }
            foreach ($out as $k => $r) {
                $state[$k] = ['at' => gmdate('Y-m-d\TH:i:s\Z'), 'etag' => $r['etag'] ?? ($state[$k]['etag'] ?? ''), 'error' => $r['error'] ?? '', 'stat' => $r['stat'] ?? null,
                    'okAt' => empty($r['error']) ? gmdate('Y-m-d\TH:i:s\Z') : ($state[$k]['okAt'] ?? null)];
            }
        } finally {
            update_site_option(self::STATE, $state);
            delete_site_option(self::LOCK);
        }
        return $out;
    }

    private static function code($e)
    {
        $d = $e->get_error_data();
        $st = is_array($d) ? (int) ($d['status'] ?? 0) : 0;
        return preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) $e->get_error_code()) . ($st ? ':' . $st : '');
    }

    private static function pull_defs($api, array $prev, $full)
    {
        $res = $api->get(self::POLICIES_PATH, ['domain' => 'sale']);
        if (is_wp_error($res)) return ['error' => 'today:' . self::code($res)];
        $data = $res['data'] ?? null;
        if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) return ['error' => 'shape'];
        $items = array_values($data['items']);
        $etag = (string) ($data['etag'] ?? '');
        $complete = true;
        $err = '';
        $res2 = $api->get(self::POLICIES_PATH, ['domain' => 'sale', 'at' => self::ahead_day(self::ahead_days())]);
        $ahead = is_wp_error($res2) ? null : ($res2['data'] ?? null);
        if (!is_array($ahead) || !isset($ahead['items']) || !is_array($ahead['items'])) {
            // Thiếu nửa danh sách: vẫn ghi bản hôm nay (thêm / sửa), KHÔNG gỡ gì.
            $complete = false;
            $err = is_wp_error($res2) ? 'ahead:' . self::code($res2) : 'ahead:shape';
        } else {
            $etag .= '|' . (string) ($ahead['etag'] ?? '');
            $seen = [];
            foreach ($items as $it) if (is_array($it)) $seen[($it['policyKey'] ?? '') . '|' . ($it['version'] ?? '')] = true;
            foreach ($ahead['items'] as $it) {
                if (!is_array($it)) continue;
                $k = ($it['policyKey'] ?? '') . '|' . ($it['version'] ?? '');
                if (!isset($seen[$k])) { $items[] = $it; $seen[$k] = true; }
            }
        }
        if ($complete && !$full && $etag !== '|' && $etag === (string) ($prev['etag'] ?? '') && empty($prev['error'])) {
            return ['etag' => $etag, 'stat' => ['skipped' => 'etag']];
        }
        $stat = tgs_pos_promo_store_defs($items, ['complete' => $complete, 'source' => 'bridge']);
        return ['etag' => $complete ? $etag : '', 'stat' => $stat] + ($err !== '' ? ['error' => $err] : []);
    }

    private static function pull_limits($api)
    {
        $res = $api->get(self::LIMITS_PATH, []);
        if (is_wp_error($res)) return ['error' => self::code($res)];
        $data = $res['data'] ?? null;
        if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) return ['error' => 'shape'];
        return ['stat' => tgs_pos_promo_store_limits(array_values($data['items']), ['complete' => true])];
    }

    private static function pull_programs($api)
    {
        $res = $api->get(self::PROGRAMS_PATH, []);
        if (is_wp_error($res)) return ['error' => self::code($res)];
        $data = $res['data'] ?? null;
        // GET /sale-programs: [{ code, isActive, quotas: [{ branchCode, quotaQty, usedQty }] … }]
        if (!is_array($data) || ($data && !isset($data[0]))) return ['error' => 'shape'];
        $rows = [];
        foreach ($data as $p) {
            if (!is_array($p) || !is_string($p['code'] ?? null)) continue;
            foreach ((array) ($p['quotas'] ?? []) as $q) {
                if (!is_array($q)) continue;
                $rows[] = ['program_code' => trim($p['code']), 'branch_code' => is_string($q['branchCode'] ?? null) ? trim($q['branchCode']) : '',
                    'quota_qty' => $q['quotaQty'] ?? null, 'used_qty' => $q['usedQty'] ?? 0, 'active' => !isset($p['isActive']) || (bool) $p['isActive']];
            }
        }
        return ['stat' => tgs_pos_promo_store_programs($rows, ['complete' => true])];
    }

    /** Hạn mức lượt của từng shop `local` cho các mã đang chạy (Core quotaState: chỉ mã có hạn mức ở shop). */
    private static function pull_quota($api)
    {
        $keys = array_values(array_filter((array) tgs_pos_promo_live_keys(), 'is_string'));
        $stat = ['branches' => 0, 'keys' => 0, 'cleared' => 0, 'rejected' => 0];
        $errs = [];
        foreach ((array) tgs_pos_promo_local_branches() as $branch) {
            if (!is_string($branch) || $branch === '') continue;
            $items = [];
            $bad = '';
            foreach ($keys ? array_chunk($keys, self::QUOTA_KEYS_PER_CALL) : [] as $chunk) {
                $res = $api->get(self::QUOTA_PATH, ['branch' => $branch, 'keys' => implode(',', $chunk)]);
                if (is_wp_error($res)) { $bad = self::code($res); break; }
                $data = $res['data'] ?? null;
                if (!is_array($data) || !isset($data['items']) || !is_array($data['items']) || (isset($data['branch']) && (string) $data['branch'] !== $branch)) { $bad = 'shape'; break; }
                foreach ($data['items'] as $it) $items[] = $it;
            }
            if ($bad !== '') { $errs[] = $branch . ':' . $bad; continue; }
            $r = tgs_pos_promo_store_quotas($branch, $items, ['keys' => $keys]);
            $stat['branches']++;
            foreach (['keys', 'cleared', 'rejected'] as $k) $stat[$k] += (int) ($r[$k] ?? 0);
        }
        return ['stat' => $stat] + ($errs ? ['error' => implode(' ', array_slice($errs, 0, 10))] : []);
    }

    /** Lần kéo thành công gần nhất cũ hơn $every giây (hoặc lần trước lỗi). */
    private static function due(array $st, $every)
    {
        $ok = isset($st['okAt']) && is_string($st['okAt']) ? strtotime($st['okAt']) : false;
        return $ok === false || !empty($st['error']) || time() - $ok >= $every;
    }

    /** Mức lượt mỗi khách (`@khach`) của các chương trình đang chạy — hỏi bằng SĐT không thuộc khách nào. */
    private static function pull_cust_def($api)
    {
        $keys = array_values(array_filter((array) tgs_pos_promo_live_keys(), 'is_string'));
        $branches = array_values(array_filter((array) tgs_pos_promo_local_branches(), 'is_string'));
        if (!$keys || !$branches) return ['stat' => ['keys' => 0, 'skipped' => !$keys ? 'no-keys' : 'no-branch']];
        $items = [];
        foreach (array_chunk($keys, self::QUOTA_KEYS_PER_CALL) as $chunk) {
            $res = $api->get(self::QUOTA_PATH, ['branch' => $branches[0], 'keys' => implode(',', $chunk), 'phone' => self::NO_PHONE]);
            if (is_wp_error($res)) return ['error' => self::code($res)];
            $c = $res['data']['customer'] ?? null;
            if (!is_array($c)) return ['error' => 'unsupported'];
            if (!isset($c['items']) || !is_array($c['items'])) return ['error' => 'shape'];
            foreach ($c['items'] as $it) $items[] = $it;
        }
        // Chỉ ghi MỨC (không SĐT): số đã dùng của SĐT giả không ghi.
        return ['stat' => tgs_pos_promo_store_customer_quota(['phone' => '', 'code' => null, 'items' => $items], ['keys' => $keys, 'complete' => true])];
    }

    /** Nhóm hàng (cây) + mã → nhóm / nhãn — trọn bộ hoặc không ghi gì. */
    private static function pull_classes($api)
    {
        $res = $api->get(self::GROUPS_PATH, []);
        if (is_wp_error($res)) return ['error' => 'group:' . self::code($res)];
        $groups = $res['data'] ?? null;
        if (!is_array($groups) || ($groups && !isset($groups[0]))) return ['error' => 'group:shape'];
        $items = [];
        for ($page = 1; $page <= self::PRODUCTS_MAX_PAGES; $page++) {
            $r = $api->get(self::PRODUCTS_PATH, ['page' => $page, 'pageSize' => self::PRODUCTS_PAGE]);
            if (is_wp_error($r)) return ['error' => 'products:' . self::code($r)];
            $rows = $r['data'] ?? null;
            if (!is_array($rows) || ($rows && !isset($rows[0]))) return ['error' => 'products:shape'];
            foreach ($rows as $p) {
                if (is_array($p) && is_string($p['sku'] ?? null)) $items[] = ['sku' => $p['sku'], 'groupCode' => $p['groupCode'] ?? null, 'brandCode' => $p['brandCode'] ?? null];
            }
            if (count($rows) < self::PRODUCTS_PAGE) return ['stat' => tgs_pos_promo_store_classes($groups, $items, ['complete' => true]) + ['pages' => $page]];
        }
        return ['error' => 'products:too-many'];
    }

    /** Lô còn tồn ở kho mặc định của từng shop local (thứ tự kế toán dự phân lô). */
    private static function pull_lots($api)
    {
        $stat = ['branches' => 0, 'lots' => 0, 'rejected' => 0];
        $errs = [];
        foreach ((array) tgs_pos_promo_local_branches() as $branch) {
            if (!is_string($branch) || $branch === '') continue;
            $res = $api->get(self::QUOTA_PATH, ['branch' => $branch, 'keys' => '', 'lots' => '1']);
            if (is_wp_error($res)) { $errs[] = $branch . ':' . self::code($res); continue; }
            $data = $res['data'] ?? null;
            if (!is_array($data) || (isset($data['branch']) && (string) $data['branch'] !== $branch)) { $errs[] = $branch . ':shape'; continue; }
            if (!isset($data['lots']) || !is_array($data['lots']) || !isset($data['lots']['items']) || !is_array($data['lots']['items'])) { $errs[] = $branch . ':unsupported'; continue; }
            $r = tgs_pos_promo_store_lots($branch, $data['lots']);
            $stat['branches']++;
            $stat['lots'] += (int) ($r['lots'] ?? 0);
            $stat['rejected'] += (int) ($r['rejected'] ?? 0);
        }
        return ['stat' => $stat] + ($errs ? ['error' => implode(' ', array_slice($errs, 0, 10))] : []);
    }

    /**
     * Bộ lọc tgs_pos_promo_customer_refresh (tgs_pos gọi lúc nhận đơn shop local có mã hạn mức theo khách, ngoài giao dịch): hỏi kế toán số
     * lượt khách đã dùng bằng phiên thu ngân đang bán (catalog:read), chờ ngắn; ghi qua tgs_pos_promo_store_customer_quota(). Đệm 60 giây theo
     * SĐT × mã; lỗi → nghỉ 60 giây (đơn kế tiếp không chờ). Không chặn bán: lỗi thì tgs_pos đếm đơn WP.
     * @return mixed $v nguyên (true khi đã ghi số mới)
     */
    public static function refresh_customer($v, $branch, $phone, $keys)
    {
        if (!function_exists('tgs_pos_promo_store_customer_quota') || !class_exists('TGS_Acc_Ketoan_Session')) return $v;
        $phone = preg_replace('/\D+/', '', (string) $phone);
        $keys = array_values(array_filter((array) $keys, static function ($k) { return is_string($k) && $k !== ''; }));
        $branch = (string) $branch;
        if (strlen($phone) < 9 || !$keys || $branch === '') return $v;
        sort($keys, SORT_STRING);
        $keys = array_slice($keys, 0, self::QUOTA_KEYS_PER_CALL);
        $cache = 'tgs_acc_promo_cust_' . md5($phone . '|' . implode(',', $keys));
        if (get_site_transient($cache)) return $v;
        if (get_site_transient(self::CUST_BACKOFF)) return $v;
        $blog = get_current_blog_id();
        $user = get_current_user_id();
        if ($user <= 0) return $v;
        $keep = TGS_Acc_Api_Client::$request_timeout;
        TGS_Acc_Api_Client::$request_timeout = self::CUST_TIMEOUT;
        try {
            $res = TGS_Acc_Ketoan_Session::call($blog, $user, self::CUST_PERMS, static function (TGS_Acc_Api_Client $c, $sess_branch) use ($branch, $phone, $keys) {
                return $c->with_headers(['X-Branch' => $sess_branch ?: $branch])->get(self::QUOTA_PATH, ['branch' => $branch, 'keys' => implode(',', $keys), 'phone' => $phone]);
            }, false);
        } finally {
            TGS_Acc_Api_Client::$request_timeout = $keep;
        }
        $c = is_wp_error($res) ? null : ($res['data']['customer'] ?? null);
        if (!is_array($c) || !isset($c['items']) || !is_array($c['items'])) {
            set_site_transient(self::CUST_BACKOFF, is_wp_error($res) ? self::code($res) : 'shape', self::CUST_CACHE);
            return $v;
        }
        $c['phone'] = $phone;
        tgs_pos_promo_store_customer_quota($c, ['keys' => $keys]);
        set_site_transient($cache, 1, self::CUST_CACHE);
        return true;
    }

    /** Chế độ bill Z của BH17 (khoá bizcity.pos.bill_z_mode). */
    private static function pull_bill_z($api)
    {
        $res = $api->get(self::BILLZ_PATH, []);
        if (is_wp_error($res)) return ['error' => self::code($res)];
        $mode = $res['data']['mode'] ?? null;
        if (!in_array($mode, ['gift_only', 'any'], true)) return ['error' => 'shape'];
        return ['stat' => ['mode' => $mode, 'stored' => (bool) tgs_pos_store_bill_z_mode($mode)]];
    }

    /**
     * Phiếu bán BH10 kế toán lập vừa được quét về sổ shop (G6b): trừ hạn mức ở sổ của tgs_pos (không chặn — đã bán thật), một phiếu một lần.
     * Dòng phiếu: { sku, qty, discount, isGift, policyRef: { key, version, line } } (modules/phieu-ban/api/domain/doc.ts).
     */
    public static function on_bh10_doc($blog, $kind, $doc_id, $doc)
    {
        if ($kind !== 'sale' || !function_exists('tgs_pos_promo_consume_doc') || !is_array($doc)) return null;
        $branch = (string) ($doc['branchCode'] ?? '');
        $lines = array_values(array_filter((array) ($doc['lines'] ?? []), static function ($l) { return is_array($l) && !empty($l['policyRef']['key']); }));
        if ($branch === '' || !$lines) return null;
        return tgs_pos_promo_consume_doc($branch, array_map(static function ($l) {
            return ['sku' => (string) ($l['sku'] ?? ''), 'qty' => (float) ($l['qty'] ?? 0), 'discount' => (float) ($l['discount'] ?? 0), 'isGift' => !empty($l['isGift']), 'policyRef' => ['key' => (string) $l['policyRef']['key']]];
        }, $lines), (string) $doc_id);
    }
}

TGS_Acc_Promo_Local::init();
