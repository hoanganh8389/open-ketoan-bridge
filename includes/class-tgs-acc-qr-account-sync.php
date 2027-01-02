<?php
/**
 * NT-BH-154 — KÉO TÀI KHOẢN NHẬN QR MÁY BÁN TỪ KẾ TOÁN VỀ BẢNG MẠNG (theo chi nhánh, có phiên bản).
 *
 *   kế toán: GET /api/v1/bank-accounts/pos-qr?branchCode=<chi nhánh>   (tài khoản ngân hàng DM09 bật cờ "Dùng cho QR máy bán")
 *     → { branchCode, account: { code, bankName, bin, accountNo, holder, currency, scope: branch|shared } | null }
 *   WP:     {base_prefix}tgs_acc_md_bank_account — một dòng / shop (source_code = blog id, branch_code = chi nhánh của shop); account null ⇒ is_deleted = 1.
 *           Khoá theo blog, không theo mã chi nhánh: mô hình bizcity mỗi blog là một tenant, hai tenant có thể trùng mã chi nhánh (P-0).
 *           mọi lần thêm / đổi / xoá mềm → tgs_acc_md_history (kind = bank_account), giữ bản cũ.
 *
 * GỌI BẰNG VÉ THU NGÂN, KHÔNG MỞ RỘNG KHOÁ WEBSITE (cùng đường G6b, TGS_Acc_Ketoan_Session): phiên đổi từ vé của MỘT thu ngân của
 * shop, thu hẹp về đúng ['pos:sell'] (quyền gác của lệnh đọc), gắn chi nhánh của shop. Thu ngân nào: người vừa mở máy bán ở shop đó
 * (tgs_pos ký vé → bộ lọc tgs_pos_react_ticket_perms → ghi nhớ blog → người dùng). Shop chưa ai mở máy bán kể từ khi bật ⇒ chưa kéo
 * (trạng thái no_user), máy bán vẫn dùng nguồn cũ.
 *
 * CHỮ KÝ: plugin TTCK cố ý khoá tài khoản nhận vào tệp (sửa CSDL không đổi được tiền chảy về đâu). Bảng này bù lại bằng cột sig =
 * HMAC-SHA256(blog|chi nhánh|BIN|số TK|chủ TK, khoá suy từ muối wp-config): ai chỉ sửa được CSDL (vd chèn SQL) không ký lại được ⇒ for_blog
 * trả null ⇒ máy bán lùi nguồn cũ, không quét vào tài khoản lạ.
 *
 * Lịch: chạy sau lượt kéo danh mục (cùng cron TGS_Acc_Catalog_Sync::CRON, 5 phút). Tắt khẩn: define('TGS_ACC_PULL_QR_ACCOUNT', false).
 * Kế toán chưa có lệnh (404) / lỗi mạng / vé lỗi ⇒ giữ nguyên dòng cũ, lượt sau thử lại. Bảng chỉ để tgs_pos đọc
 * (TGS_Acc_Qr_Account_Sync::for_blog); tắt bridge thì không ai ghi, tgs_pos lùi về nguồn cũ (P-0 ý 4).
 *
 * @package tgs_accounting_bridge
 */
// [2027-01-03 Võ Hoàng] NT-BH-154 — kéo tài khoản nhận QR máy bán theo chi nhánh bằng vé thu ngân (đóng góp)

if (!defined('ABSPATH')) {
    exit;
}

final class TGS_Acc_Qr_Account_Sync
{
    const DB_VERSION = '2';
    const DB_OPTION = 'tgs_acc_md_bank_account_db';
    const TABLE = 'tgs_acc_md_bank_account';
    const PATH = '/api/v1/bank-accounts/pos-qr';
    /** Quyền xin trên vé (lệnh đọc của kế toán gác bằng pos:sell — NT-BH-154 §2). */
    const WANT = ['pos:sell'];
    /** site option: blog → ['user' => id, 'at' => giây] — thu ngân vừa mở máy bán ở shop. */
    const USER_OPTION = 'tgs_acc_qr_pull_user';
    /** site option: [blog => ['at', 'state', 'branch', 'error']] — kết quả lượt gần nhất (màn / CLI đọc). */
    const STATE = 'tgs_acc_qr_pull_state';
    const LOCK = 'tgs_acc_qr_pull_lock';

    public static function init()
    {
        add_action('admin_init', [__CLASS__, 'maybe_install']);
        add_action(TGS_Acc_Catalog_Sync::CRON, [__CLASS__, 'cron'], 25);
        add_filter('tgs_pos_react_ticket_perms', [__CLASS__, 'remember_user'], 1, 2);
    }

    public static function enabled()
    {
        return !(defined('TGS_ACC_PULL_QR_ACCOUNT') && !TGS_ACC_PULL_QR_ACCOUNT);
    }

    public static function table()
    {
        global $wpdb;
        return $wpdb->base_prefix . self::TABLE;
    }

    public static function maybe_install()
    {
        if (get_site_option(self::DB_OPTION) === self::DB_VERSION) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $T = self::table();
        $c = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$T} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            source VARCHAR(16) NOT NULL DEFAULT 'ketoan',
            source_code VARCHAR(64) NOT NULL DEFAULT '',
            branch_code VARCHAR(32) NOT NULL DEFAULT '',
            scope VARCHAR(8) NOT NULL DEFAULT '',
            bank_code VARCHAR(64) NOT NULL DEFAULT '',
            bank_name VARCHAR(255) NOT NULL DEFAULT '',
            bin VARCHAR(8) NOT NULL DEFAULT '',
            account_no VARCHAR(64) NOT NULL DEFAULT '',
            holder VARCHAR(255) NOT NULL DEFAULT '',
            currency VARCHAR(3) NOT NULL DEFAULT 'VND',
            version INT UNSIGNED NOT NULL DEFAULT 1,
            content_hash VARCHAR(64) NOT NULL DEFAULT '',
            sig VARCHAR(64) NOT NULL DEFAULT '',
            payload LONGTEXT NULL,
            is_deleted TINYINT(1) NOT NULL DEFAULT 0,
            pulled_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            deleted_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY src (source, source_code),
            KEY branch (branch_code)
        ) {$c};");
        update_site_option(self::DB_OPTION, self::DB_VERSION);
    }

    // ------------------------------------------------------------------------------------------------ thu ngân của shop

    /**
     * Bộ lọc tgs_pos_react_ticket_perms (tgs_pos ký vé thu ngân): nhớ blog → người dùng khi vé có pos:sell. Không đổi quyền của vé.
     * Ghi khi đổi người hoặc bản nhớ cũ hơn một ngày (không ghi mỗi lần mở máy bán).
     */
    public static function remember_user($perms, $u = null)
    {
        $uid = is_object($u) && isset($u->ID) ? (int) $u->ID : (int) get_current_user_id();
        if ($uid > 0 && in_array('pos:sell', (array) $perms, true)) {
            $blog = (int) get_current_blog_id();
            $map = self::users();
            $cur = $map[$blog] ?? null;
            if (!$cur || (int) $cur['user'] !== $uid || time() - (int) $cur['at'] > DAY_IN_SECONDS) {
                $map[$blog] = ['user' => $uid, 'at' => time()];
                update_site_option(self::USER_OPTION, $map);
            }
        }
        return $perms;
    }

    public static function users()
    {
        $m = get_site_option(self::USER_OPTION, []);
        return is_array($m) ? $m : [];
    }

    // ------------------------------------------------------------------------------------------------ đọc (tgs_pos)

    /**
     * Tài khoản nhận QR đã kéo của shop. @return array|null ['branch_code', 'scope', 'bank_code', 'bank_name', 'bin', 'account_no',
     * 'holder', 'currency', 'version', 'pulled_at'] — null khi chưa kéo, kế toán chưa khai, hoặc dữ liệu thiếu (máy bán lùi nguồn cũ).
     */
    public static function for_blog($blog)
    {
        $blog = (int) $blog;
        if ($blog <= 0 || get_site_option(self::DB_OPTION) !== self::DB_VERSION) {
            return null;
        }
        global $wpdb;
        $r = $wpdb->get_row($wpdb->prepare('SELECT sig, branch_code, scope, bank_code, bank_name, bin, account_no, holder, currency, version, pulled_at FROM '
            . self::table() . " WHERE source = 'ketoan' AND source_code = %s AND is_deleted = 0", (string) $blog), ARRAY_A);
        if (!$r || !preg_match('/^\d{6}$/', (string) $r['bin']) || trim((string) $r['account_no']) === '' || strtoupper((string) $r['currency']) !== 'VND') {
            return null;
        }
        if (!hash_equals(self::sign($blog, $r['branch_code'], $r['bin'], $r['account_no'], $r['holder']), (string) $r['sig'])) {
            error_log(sprintf('[tgs_acc_qr] shop %d: chữ ký tài khoản nhận QR không khớp — bỏ qua, máy bán dùng nguồn cũ', $blog));
            return null;
        }
        unset($r['sig']);
        return $r;
    }

    /** HMAC của các trường quyết định tiền chảy về đâu. Khoá suy từ muối wp-config (không nằm trong CSDL). */
    public static function sign($blog, $branch, $bin, $account_no, $holder)
    {
        $key = hash_hmac('sha256', 'tgs_acc_qr_account', wp_salt('auth'));
        return hash_hmac('sha256', implode('|', [(int) $blog, (string) $branch, (string) $bin, (string) $account_no, (string) $holder]), $key);
    }

    /** Mọi dòng (đối chiếu / CLI). */
    public static function rows()
    {
        if (get_site_option(self::DB_OPTION) !== self::DB_VERSION) {
            return [];
        }
        global $wpdb;
        return (array) $wpdb->get_results('SELECT * FROM ' . self::table() . " WHERE source = 'ketoan' ORDER BY CAST(source_code AS UNSIGNED)", ARRAY_A);
    }

    public static function state()
    {
        $s = get_site_option(self::STATE, []);
        return is_array($s) ? $s : [];
    }

    // ------------------------------------------------------------------------------------------------ kéo

    /** Lượt theo lịch (do_action không truyền gì). @return array|false */
    public static function cron()
    {
        if (!self::enabled() || !TGS_Acc_Config::ready() || !TGS_Acc_Ketoan_Session::available()) {
            return false;
        }
        return self::run();
    }

    /**
     * Kéo mọi shop của mạng (hoặc $o['blogs']), mỗi shop bằng vé thu ngân của chính shop đó. $o['fetch'] = callable($blog, $user, $branch) → array|WP_Error (test / môi trường
     * khác thay đường gọi kế toán). @return array [blog => ['state' => insert|update|same|delete|no_user|no_branch|error…, 'branch', 'error'?]]
     */
    public static function run(array $o = [])
    {
        $lock = (int) get_site_option(self::LOCK, 0);
        if ($lock && time() - $lock < 300 && empty($o['force'])) {
            return ['_' => ['state' => 'busy']];
        }
        update_site_option(self::LOCK, time());
        self::maybe_install();
        $fetch = isset($o['fetch']) && is_callable($o['fetch']) ? $o['fetch'] : [__CLASS__, 'fetch'];
        $users = self::users();
        $state = self::state();
        $out = [];
        try {
            $blogs = isset($o['blogs']) ? array_map('intval', (array) $o['blogs']) : array_map('intval', (array) TGS_Acc_Site::blogs());
            foreach ($blogs as $blog) {
                if ($blog <= 0) {
                    continue;
                }
                $branch = class_exists('TGS_Acc_Source') ? strtoupper(trim((string) TGS_Acc_Source::branch_of_blog($blog))) : '';
                $user = (int) ($users[$blog]['user'] ?? 0);
                if ($branch === '') {
                    $st = ['state' => 'no_branch']; // shop chưa có mã chi nhánh: kế toán không biết tài khoản của chi nhánh nào
                } elseif ($user <= 0) {
                    $st = ['state' => 'no_user'];
                } else {
                    $res = call_user_func($fetch, $blog, $user, $branch);
                    $st = is_wp_error($res) ? ['state' => 'error', 'error' => self::err_code($res)] : self::apply($blog, $branch, $res);
                }
                $out[$blog] = $st + ['branch' => $branch];
                $state[$blog] = ['at' => current_time('mysql'), 'state' => $st['state'], 'branch' => $branch, 'error' => $st['error'] ?? ''];
            }
        } finally {
            update_site_option(self::STATE, $state);
            delete_site_option(self::LOCK);
        }
        return $out;
    }

    /** Gọi kế toán bằng phiên vé thu ngân (thu hẹp về pos:sell, gắn chi nhánh). @return array|WP_Error data của API */
    public static function fetch($blog, $user, $branch)
    {
        $r = TGS_Acc_Ketoan_Session::call($blog, $user, self::WANT, static function ($api, $session_branch) use ($branch) {
            if ($session_branch !== '' && strtoupper($session_branch) !== $branch) {
                return new WP_Error('QR_BRANCH_MISMATCH', 'Vé thu ngân gắn chi nhánh ' . $session_branch . ', không phải ' . $branch, ['status' => 0]);
            }
            return $api->get(self::PATH, ['branchCode' => $branch]);
        }, false);
        if (is_wp_error($r)) {
            return $r;
        }
        return is_array($r) && array_key_exists('data', $r) ? $r['data'] : $r;
    }

    private static function err_code($e)
    {
        $d = $e->get_error_data();
        $http = is_array($d) && !empty($d['status']) ? ' HTTP ' . (int) $d['status'] : '';
        return preg_replace('/[^A-Za-z0-9_.: -]/', '', (string) $e->get_error_code()) . $http;
    }

    /**
     * Ghi kết quả của một chi nhánh. Khuôn sai ⇒ không đụng bảng (state = shape). account null ⇒ xoá mềm (máy bán lùi nguồn cũ).
     * @return array ['state' => insert|update|same|delete|restore|shape]
     */
    public static function apply($blog, $branch, $data)
    {
        global $wpdb;
        $T = self::table();
        $key = (string) (int) $blog;
        if (!is_array($data) || !array_key_exists('account', $data) || ($data['branchCode'] ?? $branch) !== $branch) {
            return ['state' => 'shape', 'error' => 'shape'];
        }
        $now = current_time('mysql');
        $old = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$T} WHERE source = 'ketoan' AND source_code = %s", $key), ARRAY_A);
        $a = $data['account'];
        if ($a === null) {
            if ($old && !(int) $old['is_deleted']) {
                $wpdb->update($T, ['is_deleted' => 1, 'deleted_at' => $now, 'updated_at' => $now, 'pulled_at' => $now], ['id' => (int) $old['id']]);
                self::history($key, (int) $old['version'], (string) $old['content_hash'], 'delete', json_decode((string) $old['payload'], true));
                return ['state' => 'delete'];
            }
            if ($old) {
                $wpdb->update($T, ['pulled_at' => $now], ['id' => (int) $old['id']]);
            }
            return ['state' => 'none'];
        }
        if (!is_array($a)) {
            return ['state' => 'shape', 'error' => 'shape'];
        }
        $content = [
            'branchCode' => $branch,
            'scope' => in_array($a['scope'] ?? '', ['branch', 'shared'], true) ? $a['scope'] : '',
            'code' => substr(trim((string) ($a['code'] ?? '')), 0, 64),
            'bankName' => substr(trim((string) ($a['bankName'] ?? '')), 0, 255),
            'bin' => trim((string) ($a['bin'] ?? '')),
            'accountNo' => trim((string) ($a['accountNo'] ?? '')),
            'holder' => substr(trim((string) ($a['holder'] ?? '')), 0, 255),
            'currency' => strtoupper(trim((string) ($a['currency'] ?? 'VND'))),
        ];
        if (!preg_match('/^\d{6}$/', $content['bin']) || !preg_match('/^[0-9A-Za-z]{4,64}$/', $content['accountNo']) || $content['currency'] !== 'VND') {
            return ['state' => 'shape', 'error' => 'account'];
        }
        $hash = hash('sha256', wp_json_encode($content, JSON_UNESCAPED_UNICODE));
        $cols = ['branch_code' => $branch, 'scope' => $content['scope'], 'bank_code' => $content['code'], 'bank_name' => $content['bankName'], 'bin' => $content['bin'],
            'account_no' => $content['accountNo'], 'holder' => $content['holder'], 'currency' => 'VND', 'content_hash' => $hash,
            'sig' => self::sign($key, $branch, $content['bin'], $content['accountNo'], $content['holder']),
            'payload' => wp_json_encode($content, JSON_UNESCAPED_UNICODE), 'pulled_at' => $now];
        if (!$old) {
            $wpdb->insert($T, $cols + ['source' => 'ketoan', 'source_code' => $key, 'version' => 1, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now]);
            self::history($key, 1, $hash, 'insert', $content);
            return ['state' => 'insert'];
        }
        if ($old['content_hash'] === $hash) {
            $fix = $cols; // ghi lại đủ cột: ai sửa số TK trong CSDL mà để nguyên content_hash thì lượt sau trả về đúng bản kế toán
            $state = 'same';
            if ((int) $old['is_deleted']) {
                $fix += ['is_deleted' => 0, 'deleted_at' => null, 'updated_at' => $now];
                self::history($key, (int) $old['version'], $hash, 'restore', $content);
                $state = 'restore';
            }
            $wpdb->update($T, $fix, ['id' => (int) $old['id']]);
            return ['state' => $state];
        }
        $version = (int) $old['version'] + 1;
        $wpdb->update($T, $cols + ['version' => $version, 'is_deleted' => 0, 'deleted_at' => null, 'updated_at' => $now], ['id' => (int) $old['id']]);
        self::history($key, $version, $hash, 'update', $content);
        return ['state' => 'update'];
    }

    private static function history($key, $version, $hash, $change, $payload)
    {
        if (!class_exists('TGS_Acc_Masterdata_Sync')) {
            return;
        }
        TGS_Acc_Masterdata_Sync::maybe_install();
        global $wpdb;
        $wpdb->insert(TGS_Acc_Masterdata_Sync::table('history'), ['kind' => 'bank_account', 'source' => 'ketoan', 'source_code' => (string) $key, 'version' => (int) $version,
            'content_hash' => (string) $hash, 'change_type' => $change, 'payload' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE), 'created_at' => current_time('mysql')]);
    }
}
