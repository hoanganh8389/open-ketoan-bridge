<?php
/**
 * TÀI KHOẢN NHÂN VIÊN TỪ HỒ SƠ NHÂN SỰ (open-ketoan PHASE-044 B12 §9.4b, NT-NS-018). Tài khoản WordPress là gốc tài khoản; HR bấm tạo ở
 * hồ sơ open-ketoan, cầu nối làm ở WordPress rồi báo lại. P-0 ý 4: open-ketoan không gọi vào WordPress — cầu nối KÉO yêu cầu về.
 *
 *   1. KÉO: cron mỗi phút, từng blog có khoá: GET /api/v1/m/nhan-su/tai-khoan-wp/yeu-cau.
 *   2. LÀM: sync = tạo người dùng nếu chưa có (theo wp:<ID>, rồi theo email), đặt BẢN BĂM mật khẩu tạm open-ketoan gửi (WordPress tự kiểm,
 *      mật khẩu thật không đi qua đây), đánh dấu bắt buộc đổi mật khẩu; gán vai trò POS ở site các cửa hàng nơi làm việc, bỏ vai đó ở cửa
 *      hàng khác của cùng đơn vị (chỉ các mã đơn vị gửi kèm — không đụng site của đơn vị khác); mở khoá.
 *      reset = đặt bản băm mới + bắt đổi + đăng xuất. lock = bỏ vai ở mọi cửa hàng của đơn vị, khoá đăng nhập, đăng xuất; không xoá.
 *      Email đã có tài khoản từ trước: chỉ gán vai, không đổi mật khẩu (báo existed).
 *   3. BÁO: POST /api/v1/m/nhan-su/tai-khoan-wp/ket-qua (wp:<ID> hoặc mã lỗi). Bên kế toán idempotent, gửi lặp vô hại.
 *   4. BẮT ĐỔI MẬT KHẨU lần đầu: tài khoản còn dấu thì mọi trang (trước / sau, AJAX, REST) chuyển về Hồ sơ của tôi để đổi; đổi xong xoá dấu.
 *
 * Kế toán tắt / lỗi mạng: không làm gì, lần cron sau kéo lại. Tắt hẳn: define('TGS_ACC_STAFF_ACCOUNTS', false).
 * Không ghi log mật khẩu, bản băm, email (R-LOG-4) — chỉ mã yêu cầu, mã lỗi.
 */
// [2026-12-24 02:00 PM khanhtd] PHASE-044 — B12 §9.4b: tạo / đặt lại mật khẩu / khoá tài khoản WordPress từ hồ sơ nhân sự, bắt đổi mật khẩu lần đầu (đóng góp)

if (!defined('ABSPATH')) {
    exit;
}

class TGS_Acc_Staff_Accounts
{
    const PULL = '/api/v1/m/nhan-su/tai-khoan-wp/yeu-cau';
    const REPORT = '/api/v1/m/nhan-su/tai-khoan-wp/ket-qua';
    const CRON_HOOK = 'tgs_acc_staff_accounts_pull';
    const META_MUST_CHANGE = 'tgs_acc_must_change_password';
    const META_LOCKED = 'tgs_acc_locked';
    const QUERY_FLAG = 'tgs_acc_doi_mk';

    public static function init()
    {
        add_action(self::CRON_HOOK, [__CLASS__, 'pull_all']);
        add_action('init', [__CLASS__, 'schedule']);
        // Khoá đăng nhập + bắt đổi mật khẩu
        add_filter('authenticate', [__CLASS__, 'block_locked'], 40, 1);
        add_action('admin_init', [__CLASS__, 'guard_admin'], 1);
        add_action('template_redirect', [__CLASS__, 'guard_front'], 1);
        add_filter('rest_authentication_errors', [__CLASS__, 'guard_rest'], 99);
        add_action('admin_notices', [__CLASS__, 'notice']);
        add_action('profile_update', [__CLASS__, 'on_profile_update'], 10, 2);
        add_action('after_password_reset', [__CLASS__, 'on_password_reset'], 10, 1);
    }

    public static function enabled()
    {
        $on = !defined('TGS_ACC_STAFF_ACCOUNTS') || TGS_ACC_STAFF_ACCOUNTS;
        return (bool) apply_filters('tgs_acc_staff_accounts_enabled', $on);
    }

    public static function schedule()
    {
        if (self::enabled() && !wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, 'tgs_acc_minute', self::CRON_HOOK);
        }
    }

    /* ═══════════════════════════ KÉO – LÀM – BÁO ═══════════════════════════ */

    /** Kéo yêu cầu qua khoá của từng blog. Nhiều blog cùng một đơn vị: blog đầu làm xong, blog sau không còn yêu cầu. */
    public static function pull_all()
    {
        if (!self::enabled()) {
            return ['done' => 0];
        }
        $seen = [];
        $n = 0;
        foreach (TGS_Acc_Site::blogs() as $blog_id) {
            try {
                $n += self::pull_blog((int) $blog_id, $seen);
            } catch (\Throwable $e) {
                error_log('[tgs-acc] tài khoản nhân viên: kéo yêu cầu của blog ' . (int) $blog_id . ' lỗi (' . get_class($e) . ')'); // nuot-loi: lần cron sau kéo lại
            }
        }
        return ['done' => $n];
    }

    private static function pull_blog($blog_id, array &$seen)
    {
        $client = TGS_Acc_Api_Client::for_blog($blog_id);
        if (is_wp_error($client) || !$client) {
            return 0;
        }
        $res = $client->get(self::PULL, ['limit' => 50]);
        if (is_wp_error($res)) {
            return 0; // kế toán tắt / chưa khai khoá / chưa có module: lần sau kéo lại
        }
        $items = isset($res['data']['items']) && is_array($res['data']['items']) ? $res['data']['items'] : [];
        $results = [];
        foreach ($items as $req) {
            $id = isset($req['id']) ? (string) $req['id'] : '';
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $results[] = self::apply($req);
        }
        if (!$results) {
            return 0;
        }
        $body = ['results' => $results];
        $sent = $client->with_headers(['Idempotency-Key' => 'staffacc-' . md5(wp_json_encode($body))])->post_json(self::REPORT, $body);
        if (is_wp_error($sent)) {
            error_log('[tgs-acc] tài khoản nhân viên: báo ' . count($results) . ' kết quả lỗi (' . $sent->get_error_code() . ') — lần sau kéo lại');
        }
        return count($results);
    }

    /** Mã chi nhánh → các blog có mã đó (TGS_Acc_Branch_Sync). */
    private static function blogs_by_code()
    {
        $map = [];
        foreach (TGS_Acc_Site::blogs() as $b) {
            $code = (string) TGS_Acc_Branch_Sync::code_of((int) $b);
            if ($code !== '') {
                $map[$code][] = (int) $b;
            }
        }
        return $map;
    }

    /** Làm một yêu cầu. @return array kết quả cho bên kế toán */
    public static function apply(array $req)
    {
        $id = (string) $req['id'];
        $fail = function ($code) use ($id) {
            return ['id' => $id, 'ok' => false, 'error' => $code];
        };
        $kind = isset($req['kind']) ? (string) $req['kind'] : '';
        $email = sanitize_email(isset($req['email']) ? (string) $req['email'] : '');
        $sub = isset($req['wpSub']) ? (string) $req['wpSub'] : '';
        $hash = isset($req['passHash']) ? (string) $req['passHash'] : '';
        $role = isset($req['posRole']) ? sanitize_key((string) $req['posRole']) : '';
        $codes = array_map('strval', isset($req['branchCodes']) ? (array) $req['branchCodes'] : []);
        $tenant_codes = array_map('strval', isset($req['tenantBranches']) ? (array) $req['tenantBranches'] : []);
        if ($hash !== '' && !preg_match('/^\$P\$[.\/0-9A-Za-z]{31}$/', $hash)) {
            return $fail('WP_BAD_HASH');
        }

        $user = null;
        if (preg_match('/^wp:(\d+)$/', $sub, $m)) {
            $user = get_userdata((int) $m[1]);
            if (!$user) {
                return $fail('WP_USER_GONE');
            }
        }
        $existed = false;
        if (!$user && $email !== '') {
            $user = get_user_by('email', $email) ?: null;
            $existed = (bool) $user;
        }
        $by_code = self::blogs_by_code();
        $tenant_blogs = [];
        foreach ($tenant_codes as $c) {
            foreach (isset($by_code[$c]) ? $by_code[$c] : [] as $b) {
                $tenant_blogs[$b] = $c;
            }
        }

        if ($kind === 'lock' || $kind === 'reset') {
            if (!$user) {
                return $fail('WP_USER_GONE');
            }
            if ($kind === 'reset') {
                if ($hash === '') {
                    return $fail('WP_NO_PASSWORD');
                }
                self::set_hash($user->ID, $hash);
            } else {
                foreach ($tenant_blogs as $b => $c) {
                    TGS_Acc_Site::in_blog($b, function () use ($user) {
                        $u = new WP_User($user->ID);
                        $u->remove_all_caps();
                    });
                }
                update_user_meta($user->ID, self::META_LOCKED, 1);
            }
            self::logout($user->ID);
            return ['id' => $id, 'ok' => true, 'wpSub' => 'wp:' . $user->ID, 'existed' => false];
        }
        if ($kind !== 'sync') {
            return $fail('WP_BAD_KIND');
        }
        if ($role === '' || !get_role($role)) {
            return $fail('WP_ROLE_UNKNOWN');
        }
        $target = [];
        foreach ($codes as $c) {
            foreach (isset($by_code[$c]) ? $by_code[$c] : [] as $b) {
                $target[$b] = $c;
            }
        }
        if (!$target) {
            return $fail('WP_NO_SITE');
        }
        if (!$user) {
            if ($hash === '') {
                return $fail('WP_NO_PASSWORD');
            }
            $uid = wp_insert_user([
                'user_login' => self::login_from($email),
                'user_email' => $email,
                'display_name' => sanitize_text_field(isset($req['fullName']) ? (string) $req['fullName'] : ''),
                'user_pass' => wp_generate_password(32, true, true), // thay ngay bằng bản băm mật khẩu tạm
                'role' => '',
            ]);
            if (is_wp_error($uid)) {
                return $fail($uid->get_error_code() === 'existing_user_email' ? 'WP_EMAIL_TAKEN' : 'WP_CREATE_FAILED');
            }
            $user = get_userdata((int) $uid);
            self::set_hash($user->ID, $hash);
        }
        delete_user_meta($user->ID, self::META_LOCKED);
        foreach ($target as $b => $c) {
            TGS_Acc_Site::in_blog($b, function () use ($user, $role) {
                $u = new WP_User($user->ID);
                if (!in_array($role, (array) $u->roles, true)) {
                    $u->add_role($role);
                }
            });
        }
        foreach ($tenant_blogs as $b => $c) {
            if (isset($target[$b])) {
                continue;
            }
            TGS_Acc_Site::in_blog($b, function () use ($user, $role) {
                $u = new WP_User($user->ID);
                if (in_array($role, (array) $u->roles, true)) {
                    $u->remove_role($role);
                    if (!$u->roles) {
                        $u->remove_all_caps();
                    }
                }
            });
        }
        return ['id' => $id, 'ok' => true, 'wpSub' => 'wp:' . $user->ID, 'existed' => $existed];
    }

    /** Đặt thẳng bản băm (WordPress tự kiểm `$P$` và băm lại kiểu mới ở lần đăng nhập đầu) + bắt đổi mật khẩu. */
    private static function set_hash($user_id, $hash)
    {
        global $wpdb;
        $wpdb->update($wpdb->users, ['user_pass' => $hash, 'user_activation_key' => ''], ['ID' => (int) $user_id]);
        clean_user_cache((int) $user_id);
        update_user_meta((int) $user_id, self::META_MUST_CHANGE, 1);
    }

    private static function logout($user_id)
    {
        if (class_exists('WP_Session_Tokens')) {
            WP_Session_Tokens::get_instance((int) $user_id)->destroy_all();
        }
    }

    /** Tên đăng nhập từ phần trước @ của email, thêm số nếu trùng. */
    private static function login_from($email)
    {
        $base = sanitize_user(strstr($email, '@', true) ?: 'nhanvien', true);
        $base = $base !== '' ? substr($base, 0, 50) : 'nhanvien';
        $login = $base;
        for ($i = 2; username_exists($login); $i++) {
            $login = $base . $i;
        }
        return $login;
    }

    /* ═══════════════════════════ KHOÁ + BẮT ĐỔI MẬT KHẨU ═══════════════════════════ */

    public static function must_change($user_id = 0)
    {
        $user_id = $user_id ?: get_current_user_id();
        return $user_id && (bool) get_user_meta($user_id, self::META_MUST_CHANGE, true);
    }

    public static function block_locked($user)
    {
        if ($user instanceof WP_User && get_user_meta($user->ID, self::META_LOCKED, true)) {
            return new WP_Error('tgs_acc_locked', 'Tài khoản đã bị khoá (nghỉ việc / ngừng dùng). Liên hệ quản lý cửa hàng.');
        }
        return $user;
    }

    /**
     * Trang đổi mật khẩu: form đặt lại mật khẩu có sẵn của WordPress (wp-login.php?action=rp), không phải profile.php —
     * open-pos-backend chặn nhân viên không phải quản trị vào mọi trang wp-admin. Mỗi lần gọi sinh khoá đặt lại mới
     * (khoá cũ hết hiệu lực); đổi xong, after_password_reset xoá dấu "phải đổi".
     */
    private static function change_url()
    {
        $user = wp_get_current_user();
        $key = $user && $user->exists() ? get_password_reset_key($user) : null;
        if (!$user || !$user->exists() || is_wp_error($key)) {
            return add_query_arg(self::QUERY_FLAG, 1, wp_login_url());
        }
        return add_query_arg([
            'action' => 'rp',
            'key' => $key,
            'login' => rawurlencode($user->user_login),
            self::QUERY_FLAG => 1,
        ], site_url('wp-login.php', 'login'));
    }

    public static function guard_admin()
    {
        if (!self::must_change()) {
            return;
        }
        if (wp_doing_ajax()) {
            wp_send_json_error(['code' => 'tgs_acc_must_change_password', 'message' => 'Bạn phải đổi mật khẩu tạm trước khi dùng POS.'], 403);
        }
        global $pagenow;
        if ($pagenow === 'profile.php') {
            return;
        }
        wp_safe_redirect(self::change_url());
        exit;
    }

    public static function guard_front()
    {
        if (self::must_change()) {
            wp_safe_redirect(self::change_url());
            exit;
        }
    }

    public static function guard_rest($result)
    {
        if (!empty($result) || !self::must_change()) {
            return $result;
        }
        return new WP_Error('tgs_acc_must_change_password', 'Bạn phải đổi mật khẩu tạm trước khi dùng POS.', ['status' => 403]);
    }

    public static function notice()
    {
        if (self::must_change()) {
            echo '<div class="notice notice-warning"><p><strong>' . esc_html('Bạn đang dùng mật khẩu tạm.') . '</strong> '
                . esc_html('Đặt mật khẩu mới trước — đổi xong mới bán hàng, chấm công được.') . '</p></div>';
        }
    }

    public static function on_profile_update($user_id, $old)
    {
        $now = get_userdata($user_id);
        if ($now && $old instanceof WP_User && $now->user_pass !== $old->user_pass) {
            delete_user_meta($user_id, self::META_MUST_CHANGE);
        }
    }

    public static function on_password_reset($user)
    {
        if ($user instanceof WP_User) {
            delete_user_meta($user->ID, self::META_MUST_CHANGE);
        }
    }
}
