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
 *   Bước 4 / 5 chỉ chạy khi tgs_pos có hàm tương ứng (bản tgs_pos cũ → bỏ qua, không lỗi).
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

    public static function init()
    {
        add_filter('cron_schedules', static function ($s) {
            if (!isset($s['tgs_acc_5min'])) $s['tgs_acc_5min'] = ['interval' => 300, 'display' => 'Mỗi 5 phút'];
            return $s;
        });
        add_action(self::CRON, [__CLASS__, 'cron']);
        add_action('init', [__CLASS__, 'ensure_scheduled'], 40);
        add_action('tgs_acc_bh10_doc_applied', [__CLASS__, 'on_bh10_doc'], 10, 4);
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
