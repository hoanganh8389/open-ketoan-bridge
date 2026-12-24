<?php
/**
 * PHIÊN KẾ TOÁN CỦA THU NGÂN CHO LỆNH MODULE POS (G6b — chốt anh Hoàng 24/12, hướng (a) của NT-BH-140 §5; luồng máy chủ bên kế toán
 * xác nhận 24/12).
 *
 * Khoá API của website (phạm vi documents:write) KHÔNG có pos:sell, và KHÔNG mở rộng khoá. Quyền của phiên = danh sách `perms` trên
 * vé WordPress (không theo vai ở kế toán), nên cầu nối dùng ĐÚNG vé thu ngân của tgs_pos:
 *   1. vào blog của shop, đặt người dùng hiện tại = thu ngân của đơn (tgs_pos_local_orders.user_id);
 *   2. gọi TGS_POS_React_Shell::ticket() (vé 60 giây, dùng một lần, mang branch_code của shop). Hàm trả null khi người đó không còn được
 *      dùng POS ở shop (SEC-07) → không gửi, dòng hộp thư nằm chờ + cảnh báo quản trị mạng. Cầu nối chỉ THU HẸP quyền trên vé về đúng
 *      quyền lệnh cần (pos:sell) và bỏ pos:report (quyền đó gỡ phạm vi chi nhánh) — không bao giờ thêm quyền;
 *   3. đổi vé ở POST /api/v1/auth/wp-sso, thân { ticket } — KHÔNG gửi refreshTransport (vé gắn chi nhánh + phiên lõi = 401, SEC-08 R4).
 *      Kế toán trả khuôn cũ { token, user } (có tiêu đề Deprecation — chủ Core cần biết trước khi gỡ khuôn này);
 *   4. gọi lệnh bằng Authorization: Bearer <token>; phiên khoá theo chi nhánh của vé (chi nhánh khác → 403 BRANCH_OUT_OF_SCOPE);
 *   5. trả lại người dùng + blog như trước khi gọi.
 * Đệm phiên theo URL kế toán + blog + người dùng (site transient, hết trước hạn phiên 60 giây); chỉ đổi lại khi gặp 401 (thử lại MỘT
 * lần). Kế toán giới hạn 30 lần đổi / 15 phút / IP → đổi vé lỗi thì nghỉ đổi vé của khoá đệm đó (60 giây → 15 phút, gấp đôi).
 * Không ghi vé / phiên ra nhật ký.
 *
 * @package tgs_accounting_bridge
 */
// [2026-12-24 Nguyễn Văn Thủy] G6b — phiên kế toán từ vé thu ngân của tgs_pos (đổi qua wp-sso), đệm theo blog + người dùng (đóng góp)

if (!defined('ABSPATH')) {
    exit;
}

final class TGS_Acc_Ketoan_Session
{
    const SSO_PATH = '/api/v1/auth/wp-sso';
    const DEFAULT_TTL = 600;
    const MAX_TTL = 1800;
    const FAIL_MIN = 60;
    const FAIL_MAX = 900;
    const CACHE_PREFIX = 'tgs_acc_ss_';
    /** Quyền không bao giờ để trên vé của cầu nối (gỡ phạm vi chi nhánh). */
    const NEVER = ['pos:report'];
    /** Cảnh báo quản trị mạng: không lấy được vé thu ngân (site option, giữ 50 dòng mới nhất, một dòng / blog + người dùng). */
    const WARN_OPTION = 'tgs_acc_session_warn';
    const WARN_KEEP = 50;

    /** Lần đổi vé thật (để test đếm). */
    public static $exchanges = 0;

    public static function init()
    {
        add_action('network_admin_notices', [__CLASS__, 'notice']);
    }

    /** tgs_pos có hàm ký vé thu ngân. */
    public static function available()
    {
        return class_exists('TGS_POS_React_Shell') && method_exists('TGS_POS_React_Shell', 'ticket');
    }

    private static function b64url_decode($s)
    {
        return (string) base64_decode(strtr((string) $s, '-_', '+/'));
    }

    /** Claims của vé (chỉ đọc branch_code / perms; không kiểm chữ ký — vé do chính site vừa ký). */
    public static function claims($ticket)
    {
        $parts = explode('.', (string) $ticket);
        $c = count($parts) === 2 ? json_decode(self::b64url_decode($parts[0]), true) : null;
        return is_array($c) ? $c : [];
    }

    private static function want(array $perms)
    {
        $perms = array_values(array_diff(array_unique(array_filter(array_map('strval', $perms))), self::NEVER));
        sort($perms);
        return $perms;
    }

    private static function cache_key($blog, $user, array $want)
    {
        return self::CACHE_PREFIX . substr(md5(TGS_Acc_Config::url_for((int) $blog) . '|' . (int) $blog . '|' . (int) $user . '|' . implode(',', $want)), 0, 20);
    }

    /**
     * Vé thu ngân của tgs_pos cho người dùng ở blog, quyền thu hẹp về $want. @return array{ticket:string, branch:string}|WP_Error
     */
    public static function mint($blog, $user, array $want)
    {
        $blog = (int) $blog;
        $user = (int) $user;
        $want = self::want($want);
        if (!self::available()) return new WP_Error('KETOAN_SESSION_NO_POS', 'tgs_pos chưa có hàm ký vé thu ngân', ['status' => 0]);
        if ($user <= 0) return new WP_Error('KETOAN_SESSION_NO_USER', 'Không biết thu ngân của đơn', ['status' => 0]);
        if (!$want) return new WP_Error('KETOAN_SESSION_NO_PERM', 'Không có quyền nào để xin', ['status' => 0]);
        $narrow = static function ($perms) use ($want) {
            return array_values(array_intersect(self::want((array) $perms), $want));
        };
        $r = TGS_Acc_Site::in_blog($blog, static function () use ($user, $narrow) {
            $prev = (int) get_current_user_id();
            add_filter('tgs_pos_react_ticket_perms', $narrow, PHP_INT_MAX, 1);
            wp_set_current_user($user);
            try {
                if (!get_userdata($user)) return new WP_Error('KETOAN_SESSION_NO_USER', 'Thu ngân #' . $user . ' không còn tài khoản', ['status' => 0]);
                $t = TGS_POS_React_Shell::ticket();
                return is_string($t) && $t !== '' ? $t
                    : new WP_Error('KETOAN_SESSION_NO_TICKET', 'Người dùng #' . $user . ' không còn được dùng POS ở shop (SEC-07)', ['status' => 0]);
            } finally {
                remove_filter('tgs_pos_react_ticket_perms', $narrow, PHP_INT_MAX);
                wp_set_current_user($prev);
            }
        });
        if (is_wp_error($r)) {
            self::warn($blog, $user, $r->get_error_code());
            return $r;
        }
        $c = self::claims($r);
        $perms = array_values(array_map('strval', (array) ($c['perms'] ?? [])));
        if (!array_intersect($perms, $want)) {
            self::warn($blog, $user, 'KETOAN_SESSION_NO_PERM');
            return new WP_Error('KETOAN_SESSION_NO_PERM', 'Vé thu ngân không có quyền ' . implode(',', $want) . ' (gốc API máy bán chưa phải module /m?)', ['status' => 0]);
        }
        $branch = strtoupper(trim((string) ($c['branch_code'] ?? '')));
        if ($branch === '') {
            self::warn($blog, $user, 'KETOAN_SESSION_NO_BRANCH');
            return new WP_Error('KETOAN_SESSION_NO_BRANCH', 'Shop chưa có mã chi nhánh kế toán', ['status' => 0]);
        }
        self::clear_warn($blog, $user);
        return ['ticket' => $r, 'branch' => $branch];
    }

    /** Hạn (Unix) của phiên lấy từ JWT nếu đọc được; không thì bây giờ + DEFAULT_TTL; tối đa MAX_TTL. */
    public static function token_expiry($token, $now = null)
    {
        $now = $now ?? time();
        $parts = explode('.', (string) $token);
        $p = count($parts) === 3 ? json_decode(self::b64url_decode($parts[1]), true) : null;
        $exp = is_array($p) && isset($p['exp']) && is_numeric($p['exp']) ? (int) $p['exp'] : $now + self::DEFAULT_TTL;
        return min($exp, $now + self::MAX_TTL);
    }

    /**
     * Phiên của người dùng ở shop (đệm). @return array{token:string, branch:string}|WP_Error
     */
    public static function token($blog, $user, array $want, $fresh = false)
    {
        $blog = (int) $blog;
        $user = (int) $user;
        $want = self::want($want);
        if (TGS_Acc_Config::url_for($blog) === '') return new WP_Error('KETOAN_NOT_CONFIGURED', 'Blog chưa có URL kế toán', ['status' => 0]);
        $key = self::cache_key($blog, $user, $want);
        $c = get_site_transient($key);
        $c = is_array($c) ? $c : [];
        $now = time();
        if (!$fresh && !empty($c['token']) && (int) ($c['exp'] ?? 0) > $now + 60) return ['token' => (string) $c['token'], 'branch' => (string) $c['branch']];
        if ((int) ($c['fail_until'] ?? 0) > $now) {
            return new WP_Error('KETOAN_SESSION_BACKOFF', 'Đổi vé lấy phiên vừa lỗi — nghỉ tới ' . gmdate('H:i:s', (int) $c['fail_until']) . ' UTC', ['status' => 0, 'reason' => (string) ($c['fail_code'] ?? '')]);
        }
        $m = self::mint($blog, $user, $want);
        if (is_wp_error($m)) return $m;
        self::$exchanges++;
        $res = TGS_Acc_Api_Client::raw(TGS_Acc_Config::url_for($blog), '')->post_public(self::SSO_PATH, ['ticket' => $m['ticket']]);
        if (is_wp_error($res)) {
            $fails = (int) ($c['fails'] ?? 0) + 1;
            $wait = min(self::FAIL_MAX, self::FAIL_MIN * (2 ** min(4, $fails - 1)));
            $d = $res->get_error_data();
            set_site_transient($key, ['fails' => $fails, 'fail_until' => $now + $wait, 'fail_code' => (string) $res->get_error_code() . (is_array($d) && !empty($d['status']) ? ' HTTP ' . (int) $d['status'] : '')], $wait + 60);
            error_log(sprintf('[tgs_acc_session] site %d người dùng %d: đổi vé lỗi %s — nghỉ %d giây', $blog, $user, preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) $res->get_error_code()), $wait));
            return $res;
        }
        $token = (string) ($res['token'] ?? '');
        if ($token === '') {
            set_site_transient($key, ['fails' => 1, 'fail_until' => $now + self::FAIL_MIN, 'fail_code' => 'NO_TOKEN'], self::FAIL_MIN + 60);
            return new WP_Error('KETOAN_SESSION_NO_TOKEN', 'Kế toán không trả phiên', ['status' => 0]);
        }
        $exp = self::token_expiry($token, $now);
        set_site_transient($key, ['token' => $token, 'exp' => $exp, 'branch' => $m['branch']], max(60, $exp - $now));
        return ['token' => $token, 'branch' => $m['branch']];
    }

    /** Bỏ phiên đệm (sau 401). */
    public static function forget($blog, $user, array $want)
    {
        delete_site_transient(self::cache_key((int) $blog, (int) $user, self::want($want)));
    }

    /**
     * Gọi một lệnh bằng phiên: $fn(TGS_Acc_Api_Client $client, string $branch) → kết quả của client. 401 → đổi phiên mới, thử lại một lần.
     * @return mixed|WP_Error
     */
    public static function call($blog, $user, array $want, callable $fn)
    {
        $res = null;
        for ($try = 0; $try < 2; $try++) {
            $s = self::token($blog, $user, $want, $try > 0);
            if (is_wp_error($s)) return $s;
            $res = $fn(TGS_Acc_Api_Client::session(TGS_Acc_Config::url_for((int) $blog), $s['token']), $s['branch']);
            $d = is_wp_error($res) ? $res->get_error_data() : null;
            if (!(is_array($d) && (int) ($d['status'] ?? 0) === 401)) return $res;
            self::forget($blog, $user, $want);
        }
        return $res;
    }

    /* ------------------------------------------------------------------ */
    /* Cảnh báo quản trị mạng                                              */
    /* ------------------------------------------------------------------ */

    public static function warnings()
    {
        $w = get_site_option(self::WARN_OPTION, []);
        return is_array($w) ? $w : [];
    }

    private static function warn($blog, $user, $code)
    {
        $code = preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) $code);
        $k = (int) $blog . ':' . (int) $user;
        $w = self::warnings();
        $known = isset($w[$k]) && ($w[$k]['code'] ?? '') === $code;
        unset($w[$k]);
        $w = [$k => ['at' => current_time('mysql'), 'blog' => (int) $blog, 'user' => (int) $user, 'code' => $code]] + $w;
        update_site_option(self::WARN_OPTION, array_slice($w, 0, self::WARN_KEEP, true));
        if (!$known) {
            error_log(sprintf('[tgs_acc_session] site %d người dùng %d: không lấy được vé thu ngân (%s) — đơn nằm chờ', (int) $blog, (int) $user, $code));
        }
        do_action('tgs_acc_session_warn', (int) $blog, (int) $user, $code);
    }

    private static function clear_warn($blog, $user)
    {
        $w = self::warnings();
        $k = (int) $blog . ':' . (int) $user;
        if (isset($w[$k])) {
            unset($w[$k]);
            update_site_option(self::WARN_OPTION, $w);
        }
    }

    public static function notice()
    {
        $w = self::warnings();
        if (!$w || !current_user_can('manage_network_options')) return;
        $rows = [];
        foreach (array_slice($w, 0, 5) as $r) {
            $rows[] = sprintf('shop #%d · người dùng #%d · %s · %s', (int) $r['blog'], (int) $r['user'], (string) $r['code'], (string) $r['at']);
        }
        echo '<div class="notice notice-warning"><p><strong>' . esc_html('Cầu nối kế toán: có đơn website chưa gửi được vì không lấy được vé thu ngân') . '</strong> '
            . esc_html('(thu ngân không còn quyền POS ở shop, hoặc shop chưa có mã chi nhánh). Đơn vẫn nằm chờ trong hộp thư đi.') . '</p><p>'
            . implode('<br>', array_map('esc_html', $rows)) . (count($w) > 5 ? '<br>' . esc_html('… và ' . (count($w) - 5) . ' dòng khác') : '') . '</p></div>';
    }
}

TGS_Acc_Ketoan_Session::init();
