<?php
/**
 * PHIÊN CORE CỦA CẦU NỐI CHO LỆNH MODULE (G6b — chốt anh Hoàng 24/12, hướng (a) của NT-BH-140 §5).
 *
 * Khoá API của website (phạm vi documents:write) KHÔNG có pos:sell / phieu-ban:read, và KHÔNG mở rộng khoá. Cầu nối tự ký VÉ
 * WordPress (cùng khuôn vé của TGS_Acc_Embed::ticket / vé máy bán TGS_POS_React_Shell::ticket, khoá chung WP_SSO_SECRET) rồi đổi lấy
 * phiên ở `POST /api/v1/auth/wp-sso` của kế toán:
 *   - vé mang `branch_code` = chi nhánh của shop và CHỈ các quyền lệnh cần (pos:sell cho gửi đơn / hỏi ca; phieu-ban:read cho quét
 *     BH10) — không bao giờ pos:report (quyền đó gỡ phạm vi chi nhánh, SEC-08) → phiên chỉ làm việc ở đúng chi nhánh;
 *   - vé gắn chi nhánh chỉ đổi được khuôn cũ { token } (kế toán chưa cho phiên lõi mang chi nhánh) → không gửi refreshTransport;
 *   - danh tính kỹ thuật theo shop (mặc định sub `biz:tgs-acc-bridge-b<blog>`, email `tgs-acc-bridge+b<blog>@<tên miền mạng>`) —
 *     kế toán tạo người dùng (vai viewer) lần đầu; quyền của phiên = quyền trên vé. Đổi danh tính: bộ lọc `tgs_acc_session_identity`;
 *   - đơn vị (tenant) trên vé: mã tenant quản trị đã xác nhận cho blog (tuỳ chọn tgs_acc_tenant_code, tự kiểm SC) → mã SSO của mạng.
 * Đệm phiên theo blog + chi nhánh + bộ quyền (site transient, hết trước hạn phiên 60 giây); lệnh gọi bằng phiên gặp 401 → bỏ đệm, ký vé
 * mới, thử lại MỘT lần. Đổi vé lỗi → nghỉ đổi vé của khoá đệm đó (60 giây → 15 phút, gấp đôi) để cron không đốt hạn mức "đăng nhập sai"
 * theo IP của kế toán (khoá luôn cả SSO của thu ngân cùng máy chủ).
 * Không ghi vé / phiên ra nhật ký.
 *
 * @package tgs_accounting_bridge
 */
// [2026-12-24 Nguyễn Văn Thủy] G6b — phiên Core cho cầu nối: vé WordPress gắn chi nhánh đổi qua wp-sso, đệm theo blog + chi nhánh (đóng góp)

if (!defined('ABSPATH')) {
    exit;
}

final class TGS_Acc_Ketoan_Session
{
    const SSO_PATH = '/api/v1/auth/wp-sso';
    const TICKET_TTL = 120;
    const DEFAULT_TTL = 600;
    const MAX_TTL = 1800;
    const FAIL_MIN = 60;
    const FAIL_MAX = 900;
    const CACHE_PREFIX = 'tgs_acc_ss_';
    /** Quyền không bao giờ ký lên vé của cầu nối (gỡ phạm vi chi nhánh). */
    const NEVER = ['pos:report'];

    /** Lần đổi vé thật (để test đếm). */
    public static $exchanges = 0;

    private static function b64url($s)
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function b64url_decode($s)
    {
        return (string) base64_decode(strtr((string) $s, '-_', '+/'));
    }

    /** Chi nhánh + bộ quyền chuẩn hoá. */
    private static function norm($branch, array $perms)
    {
        $perms = array_values(array_diff(array_unique(array_filter(array_map('strval', $perms))), self::NEVER));
        sort($perms);
        return [strtoupper(trim((string) $branch)), $perms];
    }

    private static function cache_key($blog, $branch, array $perms)
    {
        return self::CACHE_PREFIX . substr(md5(TGS_Acc_Config::url_for((int) $blog) . '|' . (int) $blog . '|' . $branch . '|' . implode(',', $perms)), 0, 20);
    }

    /** Danh tính kỹ thuật của cầu nối ở shop. @return array{sub:string, email:string, name:string, login:string} */
    public static function identity($blog)
    {
        $blog = (int) $blog;
        $host = strtolower((string) parse_url((string) network_site_url(), PHP_URL_HOST)) ?: 'localhost';
        $host = preg_replace('/[^a-z0-9.-]/', '', $host) ?: 'localhost';
        $id = [
            'sub' => 'biz:tgs-acc-bridge-b' . $blog,
            'email' => 'tgs-acc-bridge+b' . $blog . '@' . $host,
            'name' => 'Cầu nối kế toán · ' . (class_exists('TGS_Acc_Site') ? TGS_Acc_Site::name($blog) : ('shop ' . $blog)),
            'login' => 'tgs-acc-bridge-b' . $blog,
        ];
        $f = apply_filters('tgs_acc_session_identity', $id, $blog);
        return is_array($f) && !empty($f['email']) ? array_merge($id, $f) : $id;
    }

    /** Mã tenant ghi lên vé: tenant quản trị đã xác nhận cho blog → mã SSO của mạng → '' (kế toán dùng WP_SSO_TENANT). */
    public static function tenant($blog)
    {
        $opt = class_exists('TGS_Acc_Selfcheck') ? TGS_Acc_Selfcheck::TENANT_OPTION : 'tgs_acc_tenant_code';
        $t = trim((string) TGS_Acc_Site::opt((int) $blog, $opt, ''));
        return $t !== '' ? $t : trim((string) TGS_Acc_Config::sso_tenant());
    }

    /** Vé đổi phiên (hàm có thể kiểm thuần). '' nếu chưa đặt khoá chung SSO. */
    public static function ticket($blog, $branch, array $perms, $now = null)
    {
        $secret = (string) TGS_Acc_Config::sso_secret();
        [$branch, $perms] = self::norm($branch, $perms);
        if ($secret === '' || $branch === '' || !$perms) return '';
        $now = $now ?? time();
        $id = self::identity($blog);
        $claims = [
            'sub' => (string) $id['sub'], 'aud' => TGS_Acc_Config::sso_aud(), 'email' => strtolower((string) $id['email']), 'name' => (string) $id['name'],
            'login' => (string) $id['login'], 'perms' => $perms, 'branch_code' => $branch, 'blog_id' => (int) $blog,
            'iat' => $now, 'exp' => $now + self::TICKET_TTL, 'nonce' => bin2hex(random_bytes(8)),
        ];
        $tenant = self::tenant($blog);
        if ($tenant !== '') $claims['tenant'] = $tenant;
        $body = self::b64url((string) wp_json_encode($claims));
        return $body . '.' . self::b64url(hash_hmac('sha256', $body, $secret, true));
    }

    /** Hạn (Unix) của phiên lấy từ JWT nếu đọc được; không thì bây giờ + DEFAULT_TTL. */
    public static function token_expiry($token, $now = null)
    {
        $now = $now ?? time();
        $parts = explode('.', (string) $token);
        $p = count($parts) === 3 ? json_decode(self::b64url_decode($parts[1]), true) : null;
        $exp = is_array($p) && isset($p['exp']) && is_numeric($p['exp']) ? (int) $p['exp'] : $now + self::DEFAULT_TTL;
        return min($exp, $now + self::MAX_TTL);
    }

    /**
     * Phiên của shop cho chi nhánh + bộ quyền (đệm). @return string|WP_Error
     */
    public static function token($blog, $branch, array $perms, $fresh = false)
    {
        $blog = (int) $blog;
        [$branch, $perms] = self::norm($branch, $perms);
        if ($branch === '') return new WP_Error('KETOAN_SESSION_NO_BRANCH', 'Shop chưa có mã chi nhánh kế toán', ['status' => 0]);
        if (TGS_Acc_Config::url_for($blog) === '') return new WP_Error('KETOAN_NOT_CONFIGURED', 'Blog chưa có URL kế toán', ['status' => 0]);
        if ((string) TGS_Acc_Config::sso_secret() === '') return new WP_Error('KETOAN_SSO_NOT_CONFIGURED', 'Chưa đặt khoá đăng nhập WordPress (WP_SSO_SECRET)', ['status' => 0]);
        $key = self::cache_key($blog, $branch, $perms);
        $c = get_site_transient($key);
        $c = is_array($c) ? $c : [];
        $now = time();
        if (!$fresh && !empty($c['token']) && (int) ($c['exp'] ?? 0) > $now + 60) return (string) $c['token'];
        if ((int) ($c['fail_until'] ?? 0) > $now) {
            return new WP_Error('KETOAN_SESSION_BACKOFF', 'Đổi vé lấy phiên vừa lỗi — nghỉ tới ' . gmdate('H:i:s', (int) $c['fail_until']) . ' UTC', ['status' => 0, 'reason' => (string) ($c['fail_code'] ?? '')]);
        }
        $ticket = self::ticket($blog, $branch, $perms, $now);
        self::$exchanges++;
        $res = TGS_Acc_Api_Client::raw(TGS_Acc_Config::url_for($blog), '')->post_public(self::SSO_PATH, ['ticket' => $ticket]);
        if (is_wp_error($res)) {
            $fails = (int) ($c['fails'] ?? 0) + 1;
            $wait = min(self::FAIL_MAX, self::FAIL_MIN * (2 ** min(4, $fails - 1)));
            $d = $res->get_error_data();
            set_site_transient($key, ['fails' => $fails, 'fail_until' => $now + $wait, 'fail_code' => (string) $res->get_error_code() . (is_array($d) && !empty($d['status']) ? ' HTTP ' . (int) $d['status'] : '')], $wait + 60);
            error_log(sprintf('[tgs_acc_session] site %d chi nhánh %s: đổi vé lỗi %s — nghỉ %d giây', $blog, $branch, preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) $res->get_error_code()), $wait));
            return $res;
        }
        $token = (string) ($res['token'] ?? ($res['accessToken'] ?? ''));
        if ($token === '') {
            set_site_transient($key, ['fails' => 1, 'fail_until' => $now + self::FAIL_MIN, 'fail_code' => 'NO_TOKEN'], self::FAIL_MIN + 60);
            return new WP_Error('KETOAN_SESSION_NO_TOKEN', 'Kế toán không trả phiên', ['status' => 0]);
        }
        $exp = self::token_expiry($token, $now);
        set_site_transient($key, ['token' => $token, 'exp' => $exp], max(60, $exp - $now));
        return $token;
    }

    /** Bỏ phiên đệm (sau 401). */
    public static function forget($blog, $branch, array $perms)
    {
        [$branch, $perms] = self::norm($branch, $perms);
        delete_site_transient(self::cache_key((int) $blog, $branch, $perms));
    }

    /**
     * Gọi một lệnh bằng phiên: $fn(TGS_Acc_Api_Client $client) → kết quả của client. 401 → đổi phiên mới, thử lại một lần.
     * @return mixed|WP_Error
     */
    public static function call($blog, $branch, array $perms, callable $fn)
    {
        for ($try = 0; $try < 2; $try++) {
            $token = self::token($blog, $branch, $perms, $try > 0);
            if (is_wp_error($token)) return $token;
            $res = $fn(TGS_Acc_Api_Client::session(TGS_Acc_Config::url_for((int) $blog), $token));
            $d = is_wp_error($res) ? $res->get_error_data() : null;
            if (!(is_array($d) && (int) ($d['status'] ?? 0) === 401)) return $res;
            self::forget($blog, $branch, $perms);
        }
        return $res;
    }
}
