<?php
/**
 * CỔNG KIỂM DỮ LIỆU CHỦ (G4a — KE-HOACH-DOC-LAP-KE-TOAN §5, rủi ro "kế toán đẩy dữ liệu chủ độc qua bridge").
 *
 * Bridge kéo giá / thuế / ĐVT / trạng thái bán từ kế toán rồi ghi vào bảng của tsm (TGS_Acc_Catalog_Sync). Trước khi ghi đè,
 * mỗi giá trị đổi đi qua luật hợp lý ở đây. Không đạt → KHÔNG ghi đè, giữ bản cũ, đưa vào HÀNG CHỜ DUYỆT
 * ({base_prefix}tgs_acc_master_hold) kèm nhật ký (mã hàng, trường, luật — không ghi giá trị vào nhật ký / ghi chú lượt kéo).
 *
 * Luật (cùng ngưỡng với G1 phía máy bán, react/src/api/inbound/rules.ts):
 *   price-range           giá không phải số, âm, hoặc > 10 tỷ đồng (MAX_VND)             → chặn, KHÔNG duyệt được (sửa ở kế toán)
 *   price-not-integer     giá có số lẻ (đồng nguyên)                                     → chặn, KHÔNG duyệt được
 *   price-to-zero         giá đang > 0 về 0 / bỏ trống                                   → chờ duyệt
 *   price-jump            giá đổi quá ±PRICE_JUMP_PCT % (bắt cả ×100 / ÷100)             → chờ duyệt
 *   tax-rate-not-allowed  thuế ngoài {0, 5, 8, 10} (null = chưa khai thì được)           → chặn, KHÔNG duyệt được
 *   tax-change            đổi thuế suất đã khai (gồm khai → bỏ khai)                     → chờ duyệt
 *   unit-empty            ĐVT rỗng (ĐVT gốc hoặc một dòng Bảng gốc)                      → chặn, KHÔNG duyệt được
 *   unit-ratio            tỉ lệ quy đổi không phải số dương hữu hạn                      → chặn, KHÔNG duyệt được
 *   mass-stop-sale        một trang kéo về tắt bán ≥ MASS_STOP_SALE mã đang bán           → chờ duyệt (từng mã)
 *
 * NGƯỠNG LÀ ĐỀ XUẤT, CHỜ ANH HOÀNG CHỐT: PRICE_JUMP_PCT = 50, MASS_STOP_SALE = 50, TAX_CHANGE_HOLD = true. Đổi không cần sửa mã:
 *   define('TGS_ACC_MASTER_PRICE_JUMP_PCT', 50);   define('TGS_ACC_MASTER_MASS_STOP_SALE', 50);
 *
 * Thuế: cổng thuế viết sẵn + có test, nhưng TGS_Acc_Catalog_Sync::SYNC_TAX VẪN TẮT (Q5: chỉ bật khi lệch thuế = 0).
 *
 * Công tắc lùi nhanh (wp-config): define('TGS_ACC_STRICT_MASTER', false) → cổng chỉ ghi nhật ký (trạng thái `logged`), vẫn ghi
 * đè như trước G4a. Không có hằng = bật cổng.
 *
 * P-0 ý 4: lớp này chỉ nằm ở bridge. Tắt bridge thì không có cổng, tsm nhập tay như cũ (không lớp dưới nào gọi lên đây).
 *
 * @package tgs_accounting_bridge
 */
// [2026-12-23 Nguyễn Văn Thủy] G4a — cổng kiểm dữ liệu chủ kéo từ kế toán + hàng chờ duyệt (đóng góp)

if (!defined('ABSPATH')) {
    exit;
}

class TGS_Acc_Master_Gate
{
    const DB_VERSION = '1';
    const DB_OPTION = 'tgs_acc_master_hold_db';
    const TABLE = 'tgs_acc_master_hold';

    /** Trần tiền một con số — trùng MAX_VND của G1 (10 tỷ đồng). */
    const MAX_VND = 10000000000;
    /** Thuế suất GTGT đầu ra được phép — trùng ALLOWED_TAX_RATES của G1. null = chưa khai. */
    const TAX_RATES = [0, 5, 8, 10];
    /** ĐỀ XUẤT, chờ anh Hoàng chốt: giá đổi quá ±50 % so với giá đang có → chờ duyệt. */
    const PRICE_JUMP_PCT = 50;
    /** ĐỀ XUẤT, chờ anh Hoàng chốt: một trang kéo về tắt bán từ 50 mã đang bán trở lên → giữ cả loạt chờ duyệt. */
    const MASS_STOP_SALE = 50;
    /** ĐỀ XUẤT, chờ anh Hoàng chốt: mọi lần đổi thuế suất đã khai đều chờ duyệt (thuế quyết định hoá đơn). */
    const TAX_CHANGE_HOLD = true;

    const R_PRICE_RANGE = 'price-range';
    const R_PRICE_INT = 'price-not-integer';
    const R_PRICE_ZERO = 'price-to-zero';
    const R_PRICE_JUMP = 'price-jump';
    const R_TAX_SET = 'tax-rate-not-allowed';
    const R_TAX_CHANGE = 'tax-change';
    const R_UNIT_EMPTY = 'unit-empty';
    const R_UNIT_RATIO = 'unit-ratio';
    const R_MASS_STOP = 'mass-stop-sale';

    /** Luật "dữ liệu hỏng": không cho duyệt (duyệt = ghi giá trị hỏng), chỉ bỏ qua; kế toán sửa rồi kéo lại. */
    const REJECT_ONLY = [self::R_PRICE_RANGE, self::R_PRICE_INT, self::R_TAX_SET, self::R_UNIT_EMPTY, self::R_UNIT_RATIO];

    const ST_PENDING = 'pending';
    const ST_APPROVED = 'approved';
    const ST_IGNORED = 'ignored';
    const ST_SUPERSEDED = 'superseded';
    const ST_LOGGED = 'logged';

    /** @var bool */
    private $dry;
    /** @var array<string,bool>|null khoá kind|ref|field đang pending (nạp một lần mỗi lượt kéo) */
    private $pending = null;
    /** @var array luật → số lần chặn / ghi nhật ký trong lượt */
    private $stat = [];
    /** @var string[] ghi chú không chứa giá trị */
    private $notes = [];

    public function __construct($dry = false)
    {
        $this->dry = (bool) $dry;
    }

    // ------------------------------------------------------------------------------------------------ cấu hình

    /** Cổng bật (chặn + hàng chờ)? Hằng TGS_ACC_STRICT_MASTER = false → chỉ ghi nhật ký. */
    public static function strict()
    {
        return !defined('TGS_ACC_STRICT_MASTER') || (bool) TGS_ACC_STRICT_MASTER;
    }

    public static function price_jump_pct()
    {
        $v = defined('TGS_ACC_MASTER_PRICE_JUMP_PCT') ? (float) TGS_ACC_MASTER_PRICE_JUMP_PCT : (float) self::PRICE_JUMP_PCT;
        return $v > 0 ? $v : (float) self::PRICE_JUMP_PCT;
    }

    public static function mass_stop_sale()
    {
        $v = defined('TGS_ACC_MASTER_MASS_STOP_SALE') ? (int) TGS_ACC_MASTER_MASS_STOP_SALE : self::MASS_STOP_SALE;
        return $v > 0 ? $v : self::MASS_STOP_SALE;
    }

    public static function table()
    {
        global $wpdb;
        return $wpdb->base_prefix . self::TABLE;
    }

    /** Tạo / nâng bảng hàng chờ (dbDelta — chạy lại không mất dữ liệu). Rẻ: chỉ so một option mạng. */
    public static function maybe_install()
    {
        if (get_site_option(self::DB_OPTION) === self::DB_VERSION) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = self::table();
        dbDelta("CREATE TABLE {$t} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            kind VARCHAR(16) NOT NULL,
            ref_key VARCHAR(191) NOT NULL,
            sku VARCHAR(64) NOT NULL DEFAULT '',
            field VARCHAR(64) NOT NULL,
            rule VARCHAR(32) NOT NULL,
            approvable TINYINT(1) NOT NULL DEFAULT 1,
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            old_value TEXT NULL,
            new_value LONGTEXT NULL,
            target LONGTEXT NULL,
            hash CHAR(32) NOT NULL,
            seen_count INT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME NULL,
            last_seen_at DATETIME NULL,
            decided_at DATETIME NULL,
            decided_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY hash (hash),
            KEY status_ref (status, kind, ref_key)
        ) {$wpdb->get_charset_collate()};");
        update_site_option(self::DB_OPTION, self::DB_VERSION);
    }

    // ------------------------------------------------------------------------------------------------ luật thuần

    /**
     * Luật giá. $old = giá đang có (null = chưa có dòng / dòng đã xoá mềm — chỉ áp luật tuyệt đối).
     * @return string|null tên luật vi phạm
     */
    public static function price_issue($new, $old = null)
    {
        $o = ($old === null || $old === '') ? null : (float) $old;
        if ($new === null || $new === '') {
            return $o !== null && $o > 0 ? self::R_PRICE_ZERO : null;
        }
        if (!is_numeric($new) || !is_finite((float) $new)) {
            return self::R_PRICE_RANGE;
        }
        $n = (float) $new;
        if ($n < 0 || $n > self::MAX_VND) {
            return self::R_PRICE_RANGE;
        }
        if (abs($n - round($n)) > 0.000001) {
            return self::R_PRICE_INT;
        }
        if ($o !== null && $o > 0) {
            if ($n == 0.0) {
                return self::R_PRICE_ZERO;
            }
            $j = self::price_jump_pct() / 100;
            $r = $n / $o;
            if ($r > 1 + $j || $r < 1 - $j) {
                return self::R_PRICE_JUMP;
            }
        }
        return null;
    }

    /** Luật thuế suất (chỉ dùng khi SYNC_TAX bật). $old null = chưa khai. */
    public static function tax_issue($new, $old = null)
    {
        $o = ($old === null || $old === '') ? null : (float) $old;
        if ($new === null || $new === '') {
            return self::TAX_CHANGE_HOLD && $o !== null ? self::R_TAX_CHANGE : null;
        }
        if (!is_numeric($new)) {
            return self::R_TAX_SET;
        }
        $n = (float) $new;
        $ok = false;
        foreach (self::TAX_RATES as $r) {
            if (abs($n - $r) < 0.0005) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            return self::R_TAX_SET;
        }
        if (self::TAX_CHANGE_HOLD && $o !== null && abs($o - $n) >= 0.0005) {
            return self::R_TAX_CHANGE;
        }
        return null;
    }

    /** Luật ĐVT: ĐVT gốc + từng dòng Bảng gốc ([['unit' => …, 'ratio' => …], …]). */
    public static function units_issue($base_unit, array $units = [])
    {
        if (trim((string) $base_unit) === '') {
            return self::R_UNIT_EMPTY;
        }
        foreach ($units as $u) {
            if (trim((string) ($u['unit'] ?? '')) === '') {
                return self::R_UNIT_EMPTY;
            }
            $r = $u['ratio'] ?? null;
            if (!is_numeric($r) || !is_finite((float) $r) || (float) $r <= 0 || (float) $r > 1e9) {
                return self::R_UNIT_RATIO;
            }
        }
        return null;
    }

    public static function approvable($rule)
    {
        return !in_array($rule, self::REJECT_ONLY, true);
    }

    // ------------------------------------------------------------------------------------------------ hàng chờ

    /**
     * Một giá trị không qua luật. Cổng bật → ghi hàng chờ (pending), trả true = NƠI GỌI KHÔNG GHI ĐÈ. Cổng tắt → ghi `logged`,
     * trả false = ghi như cũ. Idempotent: cùng mã + trường + giá trị mới chỉ một dòng (đếm số lần thấy); giá trị khác thay dòng
     * pending cũ (superseded). Dòng đã bỏ qua giữ nguyên trạng thái, vẫn không ghi.
     *
     * @param array $target ['table' => hậu tố bảng, 'where' => [cột => giá trị], 'set' => [cột => giá trị], 'insert' => [..]|null]
     */
    public function hold($kind, $ref, $sku, $field, $rule, $old, $new, array $target)
    {
        $strict = self::strict();
        $this->stat[$rule] = ($this->stat[$rule] ?? 0) + 1;
        $this->notes[] = sprintf('G4a %s %s: %s — %s', $sku, $field, $rule, $strict ? 'giữ bản cũ, vào hàng chờ duyệt' : 'cổng tắt (TGS_ACC_STRICT_MASTER), vẫn ghi');
        if ($this->dry) {
            return $strict;
        }
        self::maybe_install();
        global $wpdb;
        $T = self::table();
        $now = current_time('mysql');
        $json = wp_json_encode($new);
        $hash = md5($kind . '|' . $ref . '|' . $field . '|' . $json . '|' . ($strict ? 's' : 'l'));
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, status FROM {$T} WHERE hash = %s", $hash), ARRAY_A);
        if ($strict) {
            // Dòng pending khác của cùng mã + trường: giá trị mới thay giá trị cũ.
            $wpdb->query($wpdb->prepare(
                "UPDATE {$T} SET status = %s, last_seen_at = %s WHERE status = %s AND kind = %s AND ref_key = %s AND field = %s AND hash <> %s",
                self::ST_SUPERSEDED, $now, self::ST_PENDING, $kind, $ref, $field, $hash
            ));
            $this->pending[$kind . '|' . $ref . '|' . $field] = true;
        }
        if ($row) {
            $wpdb->query($wpdb->prepare("UPDATE {$T} SET seen_count = seen_count + 1, last_seen_at = %s WHERE id = %d", $now, (int) $row['id']));
            if ($strict && !in_array((string) $row['status'], [self::ST_PENDING, self::ST_IGNORED], true)) {
                // Đã duyệt / bị thay rồi mà kế toán lại gửi đúng giá trị đó (bản đang có đã khác) → mở lại chờ duyệt.
                $wpdb->update($T, ['status' => self::ST_PENDING, 'decided_at' => null, 'decided_by' => 0], ['id' => (int) $row['id']]);
            }
            return $strict;
        }
        $wpdb->insert($T, [
            'kind'         => (string) $kind,
            'ref_key'      => substr((string) $ref, 0, 191),
            'sku'          => substr((string) $sku, 0, 64),
            'field'        => (string) $field,
            'rule'         => (string) $rule,
            'approvable'   => self::approvable($rule) ? 1 : 0,
            'status'       => $strict ? self::ST_PENDING : self::ST_LOGGED,
            'old_value'    => wp_json_encode($old),
            'new_value'    => $json,
            'target'       => wp_json_encode($target),
            'hash'         => $hash,
            'seen_count'   => 1,
            'created_at'   => $now,
            'last_seen_at' => $now,
        ]);
        return $strict;
    }

    /** Giá trị mới đã qua luật: dòng pending cùng mã + trường (nếu có) không còn cần duyệt → superseded. */
    public function clear($kind, $ref, $field)
    {
        if ($this->dry) {
            return;
        }
        if ($this->pending === null) {
            $this->pending = [];
            global $wpdb;
            $T = self::table();
            if (get_site_option(self::DB_OPTION) === self::DB_VERSION) {
                foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT kind, ref_key, field FROM {$T} WHERE status = %s", self::ST_PENDING), ARRAY_A) as $r) {
                    $this->pending[$r['kind'] . '|' . $r['ref_key'] . '|' . $r['field']] = true;
                }
            }
        }
        $k = $kind . '|' . $ref . '|' . $field;
        if (empty($this->pending[$k])) {
            return;
        }
        global $wpdb;
        $T = self::table();
        $wpdb->query($wpdb->prepare(
            "UPDATE {$T} SET status = %s, last_seen_at = %s WHERE status = %s AND kind = %s AND ref_key = %s AND field = %s",
            self::ST_SUPERSEDED, current_time('mysql'), self::ST_PENDING, $kind, $ref, $field
        ));
        unset($this->pending[$k]);
    }

    public function stat()
    {
        return $this->stat;
    }

    public function notes()
    {
        return $this->notes;
    }

    // ------------------------------------------------------------------------------------------------ xem / duyệt / bỏ qua

    /** Danh sách hàng chờ (mới nhất trước). $status '' = mọi trạng thái. */
    public static function rows($status = self::ST_PENDING, $limit = 100, $offset = 0)
    {
        if (get_site_option(self::DB_OPTION) !== self::DB_VERSION) {
            return [];
        }
        global $wpdb;
        $T = self::table();
        $limit = max(1, min(500, (int) $limit));
        $where = $status !== '' ? $wpdb->prepare('WHERE status = %s', $status) : '';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = (array) $wpdb->get_results("SELECT id, kind, ref_key, sku, field, rule, approvable, status, old_value, new_value, seen_count, created_at, last_seen_at, decided_at, decided_by FROM {$T} {$where} ORDER BY id DESC LIMIT {$limit} OFFSET " . max(0, (int) $offset), ARRAY_A);
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['approvable'] = (bool) $r['approvable'];
            $r['old_value'] = json_decode((string) $r['old_value'], true);
            $r['new_value'] = json_decode((string) $r['new_value'], true);
        }
        return $rows;
    }

    public static function count_pending()
    {
        if (get_site_option(self::DB_OPTION) !== self::DB_VERSION) {
            return 0;
        }
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . self::table() . ' WHERE status = %s', self::ST_PENDING));
    }

    private static function load($id)
    {
        if (get_site_option(self::DB_OPTION) !== self::DB_VERSION) {
            return null;
        }
        global $wpdb;
        $r = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id), ARRAY_A);
        return $r ?: null;
    }

    /** Duyệt: ghi giá trị đang giữ vào bảng tsm. Chỉ dòng pending + luật cho duyệt. */
    public static function approve($id, $user_id = 0)
    {
        $r = self::load($id);
        if (!$r) {
            return new WP_Error('tgs_acc_hold_missing', 'Không có dòng chờ duyệt này.', ['status' => 404]);
        }
        if ($r['status'] !== self::ST_PENDING) {
            return new WP_Error('tgs_acc_hold_state', 'Dòng này không còn chờ duyệt (' . $r['status'] . ').', ['status' => 409]);
        }
        if (!(int) $r['approvable']) {
            return new WP_Error('tgs_acc_hold_reject', 'Dữ liệu hỏng (' . $r['rule'] . ') — không duyệt được, sửa ở phần mềm kế toán rồi kéo lại; hoặc bấm Bỏ qua.', ['status' => 422]);
        }
        $t = json_decode((string) $r['target'], true);
        if (!is_array($t) || empty($t['table']) || empty($t['where']) || !isset($t['set']) || !is_array($t['set'])) {
            return new WP_Error('tgs_acc_hold_target', 'Dòng chờ thiếu nơi ghi.', ['status' => 422]);
        }
        global $wpdb;
        $T = $wpdb->base_prefix . preg_replace('/[^a-z0-9_]/', '', (string) $t['table']);
        $where = (array) $t['where'];
        $cond = implode(' AND ', array_map(static function ($k) { return '`' . preg_replace('/[^a-z0-9_]/', '', $k) . '` = %s'; }, array_keys($where)));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $pk = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$T} WHERE {$cond} LIMIT 1", ...array_values($where)), ARRAY_A);
        $now = current_time('mysql');
        if ($pk) {
            $ok = $wpdb->update($T, $t['set'] + ['updated_at' => $now], $where);
        } elseif (!empty($t['insert']) && is_array($t['insert'])) {
            $ok = $wpdb->insert($T, $t['insert'] + $t['set'] + ['updated_at' => $now]);
        } else {
            return new WP_Error('tgs_acc_hold_target', 'Dòng đích không còn (đã xoá) — kéo lại danh mục.', ['status' => 409]);
        }
        if ($ok === false) {
            return new WP_Error('tgs_acc_hold_write', 'Ghi không được: ' . $wpdb->last_error, ['status' => 500]);
        }
        $wpdb->update(self::table(), ['status' => self::ST_APPROVED, 'decided_at' => $now, 'decided_by' => (int) $user_id], ['id' => (int) $id]);
        do_action('tgs_cache_table_changed', (string) $t['table']);
        if (class_exists('TGS_POS_Price_List')) {
            TGS_POS_Price_List::flush_cache();
        }
        return ['id' => (int) $id, 'status' => self::ST_APPROVED];
    }

    /** Bỏ qua: không ghi, giữ bản cũ; kế toán gửi lại đúng giá trị đó vẫn không ghi. */
    public static function ignore($id, $user_id = 0)
    {
        $r = self::load($id);
        if (!$r) {
            return new WP_Error('tgs_acc_hold_missing', 'Không có dòng chờ duyệt này.', ['status' => 404]);
        }
        if ($r['status'] !== self::ST_PENDING) {
            return new WP_Error('tgs_acc_hold_state', 'Dòng này không còn chờ duyệt (' . $r['status'] . ').', ['status' => 409]);
        }
        global $wpdb;
        $wpdb->update(self::table(), ['status' => self::ST_IGNORED, 'decided_at' => current_time('mysql'), 'decided_by' => (int) $user_id], ['id' => (int) $id]);
        return ['id' => (int) $id, 'status' => self::ST_IGNORED];
    }

    // ------------------------------------------------------------------------------------------------ cửa vào (AJAX + REST)

    public static function init()
    {
        add_action('admin_init', [__CLASS__, 'maybe_install']);
        foreach (['list', 'approve', 'ignore'] as $a) {
            add_action('wp_ajax_tgs_acc_hold_' . $a, [__CLASS__, 'ajax_' . $a]);
        }
        add_action('rest_api_init', [__CLASS__, 'routes']);
    }

    /** Quyền: bảng chờ là của cả mạng (bảng danh mục global) → quản trị mạng (như nút kéo danh mục). */
    public static function can_decide()
    {
        return class_exists('TGS_Acc_Admin') ? TGS_Acc_Admin::can_configure() : (is_super_admin() || current_user_can('manage_network_options'));
    }

    private static function guard()
    {
        check_ajax_referer(TGS_Acc_Admin::NONCE, 'nonce');
        if (!self::can_decide()) {
            wp_send_json_error(['message' => 'Chỉ quản trị mạng duyệt được dữ liệu chủ từ kế toán.'], 403);
        }
    }

    public static function ajax_list()
    {
        self::guard();
        $status = sanitize_key($_REQUEST['status'] ?? self::ST_PENDING);
        wp_send_json_success(['rows' => self::rows($status, (int) ($_REQUEST['limit'] ?? 100)), 'pending' => self::count_pending(), 'strict' => self::strict()]);
    }

    public static function ajax_approve()
    {
        self::guard();
        $r = self::approve((int) ($_POST['id'] ?? 0), get_current_user_id());
        is_wp_error($r) ? wp_send_json_error(['message' => $r->get_error_message(), 'code' => $r->get_error_code()], (int) ($r->get_error_data()['status'] ?? 400)) : wp_send_json_success($r);
    }

    public static function ajax_ignore()
    {
        self::guard();
        $r = self::ignore((int) ($_POST['id'] ?? 0), get_current_user_id());
        is_wp_error($r) ? wp_send_json_error(['message' => $r->get_error_message(), 'code' => $r->get_error_code()], (int) ($r->get_error_data()['status'] ?? 400)) : wp_send_json_success($r);
    }

    /** GET /wp-json/tgs-acc/v1/master-hold?status=pending — CHỈ ĐỌC (duyệt / bỏ qua qua AJAX có nonce hoặc WP-CLI). */
    public static function routes()
    {
        register_rest_route('tgs-acc/v1', '/master-hold', [
            'methods'             => 'GET',
            'permission_callback' => [__CLASS__, 'can_decide'],
            'callback'            => static function (WP_REST_Request $req) {
                $status = sanitize_key((string) ($req->get_param('status') ?? self::ST_PENDING));
                return ['rows' => self::rows($status, (int) ($req->get_param('limit') ?: 100)), 'pending' => self::count_pending(), 'strict' => self::strict()];
            },
        ]);
    }
}
