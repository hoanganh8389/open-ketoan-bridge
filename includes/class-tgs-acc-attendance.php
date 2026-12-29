<?php
/**
 * CHẤM CÔNG → NHÂN SỰ (open-ketoan PHASE-044 B12, NT-NS-018): gửi lượt chấm vào / ra của plugin tgs_time_attendance sang
 * module nhân sự của phần mềm kế toán, gần như ngay khi chấm, để nhân sự xem ở NSU06 (thẻ "Chấm công từ POS").
 *
 *   1. HỨNG: plugin chấm công bắn do_action('tgs_cc_record_changed', $record_id, $action) mỗi lần một dòng đổi (chấm vào / ra,
 *      sửa tay, tự điền, tính lại) và do_action('tgs_cc_record_deleted', $row) khi xoá. Chỉ ghi nhớ mã dòng trong request.
 *   2. GỬI: cuối request (shutdown) đọc lại đúng các dòng đó, dựng lượt chấm (danh tính wp:<ID> — tài khoản WordPress là gốc
 *      tài khoản, bizcity_identity@1), POST /api/v1/m/nhan-su/cham-cong-pos/luot theo lô ≤ 500, khoá chống gửi lặp theo nội dung.
 *      Bên kế toán idempotent theo (site, mã lượt); bản cũ hơn bản đang lưu bị bỏ qua — gửi lặp / lệch thứ tự vô hại.
 *   3. GỬI LẠI: lỗi (mạng, kế toán tắt, chưa khai khoá…) thì lượt vào hàng chờ của blog (option, lượt mới nhất đè lượt cũ cùng
 *      mã); cron mỗi phút gửi lại. Kế toán tắt thì POS vẫn chấm công bình thường (P-0 ý 4: phụ thuộc một chiều, có lối lùi).
 *
 * Tắt: define('TGS_ACC_ATTENDANCE', false) trong wp-config, hoặc filter 'tgs_acc_attendance_enabled'.
 */
// [2026-12-24 11:40 AM khanhtd] PHASE-044 — B12 / NT-NS-018: gửi lượt chấm công sang nhân sự open-ketoan (đóng góp)

if (!defined('ABSPATH')) {
    exit;
}

class TGS_Acc_Attendance
{
    const PATH = '/api/v1/m/nhan-su/cham-cong-pos/luot';
    const QUEUE_OPTION = 'tgs_acc_cc_queue';
    const CRON_HOOK = 'tgs_acc_attendance_retry';
    const BATCH = 500;
    const QUEUE_MAX = 5000;

    /** @var array<int, array<int, array|null>> blog => record_id => bản đã xoá (null = đọc lại từ bảng) */
    private static $pending = [];

    public static function init()
    {
        add_action('tgs_cc_record_changed', [__CLASS__, 'mark'], 10, 2);
        add_action('tgs_cc_record_deleted', [__CLASS__, 'mark_deleted'], 10, 1);
        add_action('shutdown', [__CLASS__, 'flush'], 9998);
        add_action(self::CRON_HOOK, [__CLASS__, 'retry']);
        add_action('init', [__CLASS__, 'schedule']);
    }

    public static function enabled($blog_id = 0)
    {
        $on = !defined('TGS_ACC_ATTENDANCE') || TGS_ACC_ATTENDANCE;
        return (bool) apply_filters('tgs_acc_attendance_enabled', $on, (int) $blog_id);
    }

    public static function schedule()
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, 'tgs_acc_minute', self::CRON_HOOK);
        }
    }

    public static function mark($record_id, $action = '')
    {
        $b = TGS_Acc_Site::current();
        if (!isset(self::$pending[$b][(int) $record_id])) {
            self::$pending[$b][(int) $record_id] = null;
        }
    }

    public static function mark_deleted($row)
    {
        if (is_array($row) && !empty($row['record_id'])) {
            self::$pending[TGS_Acc_Site::current()][(int) $row['record_id']] = $row;
        }
    }

    /** Cuối request: dựng và gửi các dòng đã đổi. Không bao giờ làm hỏng trang POS. */
    public static function flush()
    {
        if (!self::$pending) {
            return;
        }
        $all = self::$pending;
        self::$pending = [];
        foreach ($all as $blog_id => $rows) {
            try {
                if (!self::enabled($blog_id)) {
                    continue;
                }
                $punches = TGS_Acc_Site::in_blog($blog_id, function () use ($blog_id, $rows) {
                    return self::build($blog_id, $rows);
                });
                if (is_wp_error($punches)) {
                    continue;
                }
                if ($punches) {
                    self::send($blog_id, $punches);
                }
            } catch (\Throwable $e) {
                error_log('[tgs-acc] chấm công: không gửi được lượt của blog ' . (int) $blog_id . ' — ' . get_class($e) . ': ' . $e->getMessage());
            }
        }
    }

    /** Dòng chấm công → lượt chấm theo hợp đồng NT-NS-018 §9.3. Chạy trong ngữ cảnh blog. */
    public static function build($blog_id, array $rows)
    {
        if (!class_exists('TGS_CC_DB') || !class_exists('TGS_CC_Service')) {
            return [];
        }
        global $wpdb;
        $branch = class_exists('TGS_Acc_Branch_Sync') ? (string) TGS_Acc_Branch_Sync::code_of($blog_id) : '';
        if ($branch === '') {
            error_log('[tgs-acc] chấm công: blog ' . (int) $blog_id . ' chưa gắn mã chi nhánh — bỏ qua lượt chấm');
            return [];
        }
        $out = [];
        foreach ($rows as $id => $deleted) {
            $r = $deleted ?: $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . TGS_CC_DB::t('records') . ' WHERE record_id = %d', (int) $id), ARRAY_A);
            if (!$r) {
                continue; // dòng đã xoá mà không có bản trước khi xoá — bên kế toán giữ bản cũ
            }
            $out[] = self::punch($blog_id, $branch, $r, (bool) $deleted);
        }
        return $out;
    }

    private static function gmt($mysql)
    {
        if (!$mysql || $mysql === '0000-00-00 00:00:00') {
            return null;
        }
        return get_gmt_from_date($mysql, 'Y-m-d\TH:i:s\Z');
    }

    public static function punch($blog_id, $branch, array $r, $deleted)
    {
        $u = get_userdata((int) $r['user_id']);
        $shift = TGS_CC_Service::shift((int) $r['shift_id']);
        $leave = in_array($r['leave_type'], ['co_phep', 'khong_phep'], true) ? $r['leave_type'] : '';
        $updated = $deleted ? gmdate('Y-m-d\TH:i:s\Z') : (self::gmt($r['updated_at'] ?: $r['created_at']) ?: gmdate('Y-m-d\TH:i:s\Z'));
        return [
            'site' => 'blog-' . (int) $blog_id,
            'recordId' => (int) $r['record_id'],
            'wpSub' => 'wp:' . (int) $r['user_id'],
            'email' => $u ? (string) $u->user_email : '',
            'name' => $u ? (string) $u->display_name : '',
            'branchCode' => $branch,
            'workDate' => (string) $r['work_date'],
            'shiftCode' => $shift ? (string) $shift['code'] : '',
            'shiftName' => $shift ? (string) $shift['name'] : '',
            'checkInAt' => self::gmt($r['check_in_at']),
            'checkOutAt' => self::gmt($r['check_out_at']),
            'leaveType' => $leave,
            'status' => substr((string) $r['status'], 0, 30),
            'lateMinutes' => max(0, (int) $r['late_minutes']),
            'earlyMinutes' => max(0, (int) $r['early_minutes']),
            'overtimeMinutes' => max(0, (int) $r['overtime_minutes']),
            'workedMinutes' => max(0, (int) $r['worked_minutes']),
            'workValue' => (float) $r['work_value'],
            'inSource' => substr((string) $r['in_source'], 0, 20),
            'outSource' => substr((string) $r['out_source'], 0, 20),
            'deleted' => (bool) $deleted,
            'updatedAt' => $updated,
        ];
    }

    /** Gửi theo lô; lô lỗi vào hàng chờ của blog. @return int số lượt đã gửi được */
    public static function send($blog_id, array $punches)
    {
        $sent = 0;
        foreach (array_chunk($punches, self::BATCH) as $batch) {
            $body = ['punches' => array_values($batch)];
            $client = TGS_Acc_Api_Client::for_blog($blog_id)->with_headers(['Idempotency-Key' => 'ccpos-' . md5(wp_json_encode($body))]);
            $res = $client->post_json(self::PATH, $body);
            if (is_wp_error($res)) {
                error_log('[tgs-acc] chấm công: gửi ' . count($batch) . ' lượt của blog ' . (int) $blog_id . ' lỗi (' . $res->get_error_code() . ') — xếp hàng chờ gửi lại');
                self::enqueue($blog_id, $batch);
                continue;
            }
            $sent += count($batch);
        }
        return $sent;
    }

    private static function key(array $p)
    {
        return $p['site'] . '#' . $p['recordId'];
    }

    private static function enqueue($blog_id, array $batch)
    {
        $q = (array) TGS_Acc_Site::opt($blog_id, self::QUEUE_OPTION, []);
        foreach ($batch as $p) {
            $k = self::key($p);
            if (!isset($q[$k]) || strcmp((string) $q[$k]['updatedAt'], (string) $p['updatedAt']) <= 0) {
                $q[$k] = $p;
            }
        }
        if (count($q) > self::QUEUE_MAX) {
            $q = array_slice($q, -self::QUEUE_MAX, null, true);
        }
        TGS_Acc_Site::set($blog_id, self::QUEUE_OPTION, $q);
    }

    /** Cron mỗi phút: gửi lại hàng chờ của từng blog. */
    public static function retry()
    {
        $blogs = TGS_Acc_Site::blogs();
        foreach ($blogs as $blog_id) {
            $q = (array) TGS_Acc_Site::opt($blog_id, self::QUEUE_OPTION, []);
            if (!$q || !self::enabled($blog_id)) {
                continue;
            }
            TGS_Acc_Site::set($blog_id, self::QUEUE_OPTION, []);
            self::send($blog_id, array_values($q));
        }
    }
}
