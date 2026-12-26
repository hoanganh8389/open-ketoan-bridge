<?php
/**
 * G4b — KÉO DỮ LIỆU CHỦ BÁN HÀNG TỪ KẾ TOÁN VỀ BẢNG WP (có phiên bản, cấp mạng). Kế hoạch: open-pos
 * docs/view-framework/KE-HOACH-DOC-LAP-KE-TOAN.md §5 dòng G4; tài liệu: docs/G4B-KEO-DINH-NGHIA-KM.md.
 *
 * CHỈ KÉO VỀ VÀ LƯU. POS chưa đọc các bảng này (G7 mới dùng), không đổi luồng bán. Bảng plugin cũ wp_global_selling_policy* KHÔNG dùng.
 *
 *   kế toán (đọc mã nguồn open-ketoan, nhánh dev 892e5f443)        →  bảng WP ({base_prefix}…)
 *   GET /api/v1/policies?domain=sale  (core.policy.list, BH18)       →  tgs_acc_md_promotion      (phiên bản = version của chính sách)
 *   GET /api/v1/sale-programs         (hạn mức từng cửa hàng, BH12)   →  tgs_acc_md_quota          (phiên bản tự tăng khi nội dung đổi)
 *   GET /api/v1/m/pos/channels        (kênh bán, NT-BH-031)           →  tgs_acc_md_channel        (phiên bản tự tăng)
 *   GET /api/v1/posting/payment-methods (hình thức thanh toán)        →  tgs_acc_md_payment_method (phiên bản tự tăng)
 *   GET /api/v1/m/pos/sale-settings (lùi: /admin/settings) + /gift-warehouse?branch= (BH17) →  tgs_acc_md_sale_setting   (theo tenant / chi nhánh, phiên bản tự tăng)
 *   mọi lần thêm / đổi / xoá mềm                                    →  tgs_acc_md_history        (giữ bản cũ)
 *
 * Mọi bảng: source = 'ketoan', source_code (mã gốc), version, content_hash, payload (JSON gốc đã chuẩn hoá), is_deleted, updated_at.
 *
 * Cổng kiểm (TGS_Acc_Master_Gate): định nghĩa hỏng → hàng chờ (không duyệt được), giữ bản cũ; phiên bản lùi / cùng bản khác nội dung →
 * chờ duyệt; một lượt làm biến mất ≥ ngưỡng "tắt bán hàng loạt" mục đang có → giữ, chờ duyệt từng mục. Kéo lại cùng dữ liệu không ghi gì.
 *
 * Lịch: chạy sau lượt kéo danh mục (cùng cron TGS_Acc_Catalog_Sync::CRON, 5 phút) khi ô "Kéo định nghĩa KM…" bật (màn Cổng kiểm,
 * hằng TGS_ACC_PULL_MASTERDATA thắng). Một loại lỗi API thì bỏ qua loại đó (bảng giữ nguyên), các loại khác vẫn chạy.
 * Tắt bridge: không ai ghi các bảng này; tsm / POS không đọc chúng nên vẫn chạy như cũ (P-0 ý 4).
 *
 * @package tgs_accounting_bridge
 */
// [2026-12-23 Nguyễn Văn Thủy] G4b — kéo định nghĩa KM BH18 / hạn mức / kênh bán / hình thức TT về bảng WP mới có phiên bản (đóng góp)

if (!defined('ABSPATH')) {
    exit;
}

class TGS_Acc_Masterdata_Sync
{
    const DB_VERSION = '4'; // 2 (23/12): promotion.upcoming; channel.used / seeded / updated_by_name; history.hold_id / actor_id / actor_login. 3: bảng sale_setting. 4 (26/12): sale_setting.bad_warehouse / bad_issue
    const DB_OPTION = 'tgs_acc_md_db';
    const STATE = 'tgs_acc_md_state';   // option mạng: [loại => ['etag', 'at', 'stat', 'error']]
    const LOCK = 'tgs_acc_md_lock';
    const HISTORY = 'tgs_acc_md_history';

    /** loại → [đường dẫn API, tham số, bảng, cột riêng (DDL)] */
    const KINDS = [
        'promotion' => [
            'path' => '/api/v1/policies', 'query' => ['domain' => 'sale'], 'table' => 'tgs_acc_md_promotion',
            'cols' => "policy_id VARCHAR(200) NOT NULL DEFAULT '',
            rule_contract VARCHAR(100) NOT NULL DEFAULT '',
            upstream_hash VARCHAR(128) NOT NULL DEFAULT '',
            effective_from DATE NULL,
            effective_to DATE NULL,
            branch_codes TEXT NULL,
            channels TEXT NULL,
            upcoming TINYINT(1) NOT NULL DEFAULT 0,",
        ],
        'quota' => [
            'path' => '/api/v1/sale-programs', 'query' => [], 'table' => 'tgs_acc_md_quota',
            'cols' => "program_code VARCHAR(64) NOT NULL DEFAULT '',
            branch_code VARCHAR(32) NOT NULL DEFAULT '',
            quota_qty DECIMAL(18,4) NOT NULL DEFAULT 0,
            used_qty DECIMAL(18,4) NOT NULL DEFAULT 0,
            program_version INT UNSIGNED NOT NULL DEFAULT 0,
            valid_from DATE NULL,
            valid_to DATE NULL,
            program_active TINYINT(1) NOT NULL DEFAULT 1,",
        ],
        'channel' => [
            'path' => '/api/v1/m/pos/channels', 'query' => [], 'table' => 'tgs_acc_md_channel',
            'cols' => "name VARCHAR(191) NOT NULL DEFAULT '',
            channel_kind VARCHAR(16) NOT NULL DEFAULT '',
            sort_order INT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            is_default TINYINT(1) NOT NULL DEFAULT 0,
            used TINYINT(1) NOT NULL DEFAULT 0,
            seeded TINYINT(1) NOT NULL DEFAULT 0,
            updated_by_name VARCHAR(191) NOT NULL DEFAULT '',
            source_updated_at VARCHAR(40) NOT NULL DEFAULT '',",
        ],
        'payment_method' => [
            'path' => '/api/v1/posting/payment-methods', 'query' => [], 'table' => 'tgs_acc_md_payment_method',
            'cols' => "name VARCHAR(191) NOT NULL DEFAULT '',
            account_code VARCHAR(32) NOT NULL DEFAULT '',
            is_receivable TINYINT(1) NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            sort_order INT NULL,
            discount_rate DECIMAL(9,4) NULL,",
        ],
        // [2026-12-23 Nguyễn Văn Thủy] G4b (chốt 23/12) — cài đặt bán hàng BH17 (website chỉ đọc): một dòng cả tenant + một dòng mỗi chi nhánh (đóng góp)
        //   <tenant>|pos          ← GET /api/v1/m/pos/sale-settings (pos.settings.read, quyền hẹp pos:settings-read — đề xuất 23/12, chưa lên kế toán);
        //                           kế toán trả 403 / 404 (bản cũ) → lùi về GET /api/v1/m/pos/admin/settings (pos.admin.settings, quyền pos:report): hạn trả, trả khác shop, công tắc tính năng
        //   <tenant>|gift:<chi nhánh> ← GET /api/v1/m/pos/gift-warehouse?branch= (pos.gift-warehouse.get, quyền catalog:read): kho bán / kho quà (KKM)
        //                           + kho hàng lỗi (KTL) khi kế toán trả trường mới (26/12, chưa lên kế toán thì cột bad_* để trống)
        'sale_setting' => [
            'path' => '', 'query' => [], 'table' => 'tgs_acc_md_sale_setting',
            'cols' => "tenant_ref VARCHAR(64) NOT NULL DEFAULT '',
            scope_type VARCHAR(8) NOT NULL DEFAULT '',
            branch_code VARCHAR(32) NOT NULL DEFAULT '',
            setting_group VARCHAR(32) NOT NULL DEFAULT '',
            return_days INT NULL,
            return_cross_shop TINYINT(1) NULL,
            features TEXT NULL,
            sale_warehouse VARCHAR(32) NULL,
            gift_warehouse VARCHAR(32) NULL,
            gift_issue VARCHAR(255) NULL,
            bad_warehouse VARCHAR(32) NULL,
            bad_issue VARCHAR(255) NULL,",
        ],
    ];

    // [2026-12-23 Nguyễn Văn Thủy] G4b — đọc cài đặt bán hàng bằng lệnh hẹp của kế toán trước, 403 / 404 thì lùi admin/settings; chỉ giữ khoá an toàn (đóng góp)
    /** Lệnh đọc hẹp cho cầu nối (pos.settings.read, quyền pos:settings-read trong phạm vi khoá documents:write) — đường đề xuất, chờ kế toán chốt. */
    const SETTINGS_READ_PATH = '/api/v1/m/pos/sale-settings';
    /** Đường cũ (pos.admin.settings, quyền pos:report) — chỉ dùng khi lệnh hẹp trả 403 / 404 (kế toán chưa lên bản có lệnh hẹp). */
    const SETTINGS_PATH = '/api/v1/m/pos/admin/settings';
    const GIFT_PATH = '/api/v1/m/pos/gift-warehouse';
    const TENANT_PATH = '/api/v1/tenant';
    /** Công tắc máy bán ở BH17 (khoá bizcity.pos.feature_*, modules/pos/api/settings.ts) → tên trong cột features. */
    const FEATURES = ['featureCustomerEdit' => 'customerEdit', 'featureStockOthers' => 'stockOthers', 'featureManualPromoAll' => 'manualPromoAll',
        'featureSellOnCredit' => 'sellOnCredit', 'featureOnlineOrders' => 'onlineOrders', 'featureInvoiceHold' => 'invoiceHold', 'featureShipCollect' => 'shipCollect'];
    /** Khoá cài đặt website giữ (ngoài FEATURES): hạn trả, hạn riêng từng shop, trả khác shop, shop không nhận. Khoá khác (lý do két, kho, chế độ ghi sổ…) bỏ — hai đường cho cùng một băm. */
    const SAFE_VALUES = ['returnDays', 'returnDaysByShop', 'returnCrossShop', 'returnCrossShopOffShops'];

    /** @var bool */
    private $dry = false;
    /** @var TGS_Acc_Master_Gate */
    private $gate;

    // ------------------------------------------------------------------------------------------------ khởi động / bảng

    public static function init()
    {
        add_action('admin_init', [__CLASS__, 'maybe_install']);
        add_action(TGS_Acc_Catalog_Sync::CRON, [__CLASS__, 'cron'], 20); // sau lượt kéo danh mục (ưu tiên 10)
        add_action('tgs_acc_hold_approved', [__CLASS__, 'on_approved']);  // câu 3 (23/12): duyệt hàng chờ → thêm dòng lịch sử
    }

    /**
     * Câu 3 (chốt 23/12): duyệt một dòng hàng chờ (định nghĩa G4b và cả giá / thuế / ĐVT / trạng thái bán G4a — chung đường duyệt) →
     * thêm một dòng lịch sử change_type = approve: ai duyệt, lúc nào, mã dòng chờ, cũ → mới. Dòng chờ vẫn giữ decided_by / decided_at.
     */
    public static function on_approved($e)
    {
        if (!is_array($e) || empty($e['hold_id'])) {
            return;
        }
        self::maybe_install();
        global $wpdb;
        $after = (array) ($e['after'] ?? []);
        $where = (array) ($e['where'] ?? []);
        $code = (string) ($where['source_code'] ?? ($e['ref_key'] ?? ''));
        $version = isset($after['version']) ? (int) $after['version'] : 0;
        $hash = (string) ($after['content_hash'] ?? '');
        $kind = array_search((string) ($e['table'] ?? ''), array_column(self::KINDS, 'table', null), true);
        $kinds = array_keys(self::KINDS);
        if ($kind !== false && isset($where['source_code'])) {
            // Bảng định nghĩa: lấy phiên bản / băm đang có sau khi duyệt (vd duyệt xoá hàng loạt không đổi phiên bản).
            $cur = $wpdb->get_row($wpdb->prepare('SELECT version, content_hash FROM ' . self::table($kinds[$kind]) . ' WHERE source = %s AND source_code = %s', 'ketoan', $code), ARRAY_A);
            if ($cur) {
                $version = $version ?: (int) $cur['version'];
                $hash = $hash !== '' ? $hash : (string) $cur['content_hash'];
            }
        }
        $u = !empty($e['user_id']) ? get_userdata((int) $e['user_id']) : null;
        $wpdb->insert(self::table('history'), [
            'kind' => (string) ($e['kind'] ?? ''), 'source' => 'ketoan', 'source_code' => substr($code, 0, 191), 'version' => $version, 'content_hash' => $hash,
            'change_type' => 'approve',
            'payload' => wp_json_encode(['holdId' => (int) $e['hold_id'], 'rule' => $e['rule'] ?? '', 'field' => $e['field'] ?? '', 'table' => $e['table'] ?? '',
                'where' => $where, 'old' => $e['before'] ?? null, 'new' => $after], JSON_UNESCAPED_UNICODE),
            'hold_id' => (int) $e['hold_id'], 'actor_id' => (int) ($e['user_id'] ?? 0), 'actor_login' => $u ? substr((string) $u->user_login, 0, 60) : '',
            'created_at' => (string) ($e['at'] ?? current_time('mysql')),
        ]);
    }

    public static function enabled()
    {
        return class_exists('TGS_Acc_Master_Gate') && (bool) TGS_Acc_Master_Gate::setting('pull_masterdata');
    }

    /** Lượt theo lịch. $api chỉ để test (do_action không truyền gì → ''). @return array|WP_Error|false false = không chạy */
    public static function cron($api = null)
    {
        $api = is_object($api) ? $api : null;
        if (!self::enabled() || (!$api && !TGS_Acc_Config::ready())) {
            return false;
        }
        return (new self())->run($api ? ['api' => $api] : []);
    }

    public static function table($kind)
    {
        global $wpdb;
        return $wpdb->base_prefix . ($kind === 'history' ? self::HISTORY : self::KINDS[$kind]['table']);
    }

    /** Tạo / nâng bảng (dbDelta — chạy lại không mất dữ liệu). */
    public static function maybe_install()
    {
        if (get_site_option(self::DB_OPTION) === self::DB_VERSION) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $cs = $wpdb->get_charset_collate();
        foreach (self::KINDS as $kind => $k) {
            $t = self::table($kind);
            dbDelta("CREATE TABLE {$t} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            source VARCHAR(16) NOT NULL DEFAULT 'ketoan',
            source_code VARCHAR(191) NOT NULL,
            version INT UNSIGNED NOT NULL DEFAULT 1,
            content_hash CHAR(64) NOT NULL DEFAULT '',
            {$k['cols']}
            payload LONGTEXT NULL,
            is_deleted TINYINT(1) NOT NULL DEFAULT 0,
            deleted_at DATETIME NULL,
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            pulled_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY source_code (source, source_code),
            KEY is_deleted (is_deleted)
        ) {$cs};");
        }
        $h = self::table('history');
        dbDelta("CREATE TABLE {$h} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            kind VARCHAR(32) NOT NULL,
            source VARCHAR(16) NOT NULL DEFAULT 'ketoan',
            source_code VARCHAR(191) NOT NULL,
            version INT UNSIGNED NOT NULL DEFAULT 1,
            content_hash CHAR(64) NOT NULL DEFAULT '',
            change_type VARCHAR(16) NOT NULL DEFAULT '',
            payload LONGTEXT NULL,
            hold_id BIGINT UNSIGNED NULL,
            actor_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            actor_login VARCHAR(60) NOT NULL DEFAULT '',
            created_at DATETIME NULL,
            PRIMARY KEY  (id),
            KEY kind_code (kind, source_code),
            KEY hold_id (hold_id)
        ) {$cs};");
        update_site_option(self::DB_OPTION, self::DB_VERSION);
    }

    public static function state()
    {
        $s = get_site_option(self::STATE, []);
        return is_array($s) ? $s : [];
    }

    // ------------------------------------------------------------------------------------------------ chạy

    /**
     * Kéo mọi loại (hoặc $o['kinds']). $o: api (client khác cấu hình), dry (chỉ đếm), full (bỏ qua etag).
     * @return array|WP_Error [loại => ['insert', 'update', 'delete', 'same', 'held', 'skipped'?, 'error'?]]
     */
    public function run(array $o = [])
    {
        $this->dry = !empty($o['dry']);
        $this->gate = new TGS_Acc_Master_Gate($this->dry);
        $api = $o['api'] ?? new TGS_Acc_Api_Client();
        if (!$api->ready()) {
            return new WP_Error('tgs_acc_not_ready', 'Chưa cấu hình kết nối phần mềm kế toán.');
        }
        if (!$this->dry) {
            $lock = (int) get_site_option(self::LOCK, 0);
            if ($lock && time() - $lock < 600) {
                return new WP_Error('tgs_acc_busy', 'Đang có lượt kéo dữ liệu chủ khác chạy.');
            }
            update_site_option(self::LOCK, time());
            self::maybe_install();
        }
        $state = self::state();
        $out = [];
        try {
            foreach (array_keys(self::KINDS) as $kind) {
                if (!empty($o['kinds']) && !in_array($kind, (array) $o['kinds'], true)) {
                    continue;
                }
                $out[$kind] = $this->pull($api, $kind, $state[$kind] ?? [], !empty($o['full']));
                if (!$this->dry) {
                    $state[$kind] = ['at' => current_time('mysql'), 'etag' => $out[$kind]['etag'] ?? ($state[$kind]['etag'] ?? ''), 'stat' => array_diff_key($out[$kind], ['etag' => 1]),
                        'error' => $out[$kind]['error'] ?? ''];
                }
            }
        } finally {
            if (!$this->dry) {
                update_site_option(self::STATE, $state);
                delete_site_option(self::LOCK);
            }
        }
        return $out;
    }

    private function pull($api, $kind, array $prev, $full)
    {
        $k = self::KINDS[$kind];
        $stat = ['insert' => 0, 'update' => 0, 'delete' => 0, 'same' => 0, 'held' => 0];
        $prefix = '';  // chỉ so / xoá mềm các dòng có source_code bắt đầu bằng chuỗi này (bảng cài đặt: đúng tenant đang kéo)
        $keep = [];    // tiền tố source_code của nhóm đọc lỗi lượt này → không coi là biến mất
        if ($kind === 'sale_setting') {
            $f = $this->sale_setting_records($api);
            if (is_wp_error($f)) {
                return $stat + ['error' => $f->get_error_code()];
            }
            [$records, $prefix, $keep] = [$f['records'], $f['prefix'], $f['keep']];
            if ($f['partial']) {
                $stat['partial'] = $f['partial'];
            }
            $stat['settings_via'] = $f['via'];
            return $this->apply($kind, $k, $records, $prefix, $keep, $stat);
        }
        $res = $api->get($k['path'], $k['query']);
        if (is_wp_error($res)) {
            return $stat + ['error' => $res->get_error_code()]; // bảng giữ nguyên, lượt sau thử lại
        }
        $data = $res['data'] ?? null;
        if ($kind === 'promotion') {
            $etag = is_array($data) ? (string) ($data['etag'] ?? '') : '';
            // Câu 1 (chốt 23/12): kéo trước KM sắp chạy — gọi thêm core.policy.list tại ?at = hôm nay + N ngày (tham số `at` có trong
            // mã nguồn open-ketoan policy.routes.ts), gộp: mã có ở hôm nay lấy bản hôm nay; mã chỉ có ở mốc trước → upcoming = 1.
            $days = (int) TGS_Acc_Master_Gate::setting('promo_lookahead_days');
            if ($days > 0 && is_array($data) && isset($data['items']) && is_array($data['items'])) {
                $res2 = $api->get($k['path'], $k['query'] + ['at' => self::ahead_day($days)]);
                if (is_wp_error($res2)) {
                    return $stat + ['error' => 'ahead:' . $res2->get_error_code()]; // thiếu nửa danh sách → không đụng bảng (tránh xoá mềm nhầm KM sắp chạy)
                }
                $ahead = $res2['data'] ?? null;
                if (!is_array($ahead) || !isset($ahead['items']) || !is_array($ahead['items'])) {
                    return $stat + ['error' => 'shape'];
                }
                $etag .= '|' . (string) ($ahead['etag'] ?? '');
                $data['items'] = self::merge_ahead($data['items'], $ahead['items']);
            }
            if (!$full && $etag !== '' && $etag === (string) ($prev['etag'] ?? '')) {
                return $stat + ['skipped' => 'etag', 'etag' => $etag];
            }
            $stat['etag'] = $etag;
        }
        $records = $this->records($kind, $data);
        if ($records === null) {
            return $stat + ['error' => 'shape']; // khuôn trả về sai hẳn (không phải danh sách) → không đụng bảng
        }
        return $this->apply($kind, $k, $records, $prefix, $keep, $stat);
    }

    /** Ghi danh sách bản ghi đã chuẩn hoá vào bảng của loại: thêm / đổi / giữ (cổng kiểm) / xoá mềm. */
    private function apply($kind, array $k, array $records, $prefix, array $keep, array $stat)
    {
        global $wpdb;
        $T = self::table($kind);
        $cur = [];
        if (get_site_option(self::DB_OPTION) === self::DB_VERSION) {
            foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT * FROM {$T} WHERE source = %s", 'ketoan'), ARRAY_A) as $r) {
                if ($prefix === '' || strpos((string) $r['source_code'], $prefix) === 0) {
                    $cur[(string) $r['source_code']] = $r;
                }
            }
        }
        $now = current_time('mysql');
        $seen = [];
        foreach ($records as $rec) {
            $code = (string) $rec['code'];
            if ($code !== '') {
                $seen[$code] = true;
            }
            $old = $cur[$code] ?? null;
            if (!empty($rec['invalid'])) {
                $this->gate->hold($kind, $code !== '' ? $code : '(không mã)', $code, 'definition', TGS_Acc_Master_Gate::R_DEF_INVALID,
                    $old ? json_decode((string) $old['payload'], true) : null, $rec['raw'], ['table' => $k['table'], 'where' => ['source' => 'ketoan', 'source_code' => $code], 'set' => []]);
                $stat['held']++;
                continue;
            }
            $row = $rec['cols'] + ['content_hash' => $rec['hash'], 'payload' => wp_json_encode($rec['payload'], JSON_UNESCAPED_UNICODE), 'pulled_at' => $now];
            if (!$old) {
                $row += ['source' => 'ketoan', 'source_code' => $code, 'version' => $rec['version'] ?? 1, 'is_deleted' => 0, 'created_at' => $now, 'updated_at' => $now];
                $this->write('insert', $kind, $T, null, $row, $stat);
                $this->gate->clear($kind, $code, 'definition');
                continue;
            }
            if ($old['content_hash'] === $rec['hash']) {
                $fix = [];
                if ((int) $old['is_deleted']) {
                    $fix = ['is_deleted' => 0, 'deleted_at' => null]; // mục quay lại (vd chương trình được bật lại) — cùng nội dung, cùng phiên bản
                }
                foreach ($rec['volatile'] ?? [] as $c => $v) {
                    $same = is_numeric($old[$c]) && is_numeric($v) ? abs((float) $old[$c] - (float) $v) < 0.00005 : (string) $old[$c] === (string) $v;
                    if (!$same) {
                        $fix[$c] = $v; // số / cờ vận hành (đã dùng của hạn mức, KM sắp chạy, kênh đã dùng…): cập nhật, không lên phiên bản
                    }
                }
                if ($fix) {
                    if (!$this->dry) {
                        $wpdb->update($T, $fix + ['updated_at' => $now], ['id' => (int) $old['id']]);
                    }
                    if (isset($fix['is_deleted'])) {
                        $this->history($kind, $code, (int) $old['version'], $rec['hash'], 'restore', $rec['payload']);
                    }
                    $stat['update']++;
                } else {
                    $stat['same']++;
                }
                $this->gate->clear($kind, $code, 'definition');
                continue;
            }
            // Nội dung đổi.
            $version = (int) $old['version'] + 1;
            if ($rec['version'] !== null) {
                $version = (int) $rec['version'];
                $rule = $version < (int) $old['version'] ? TGS_Acc_Master_Gate::R_VERSION_BACK : ($version === (int) $old['version'] ? TGS_Acc_Master_Gate::R_VERSION_REUSE : null);
                if ($rule) {
                    $set = $row + ['version' => $version, 'is_deleted' => 0];
                    if ($this->gate->hold($kind, $code, $code, 'definition', $rule, ['version' => (int) $old['version'], 'hash' => $old['content_hash']],
                        ['version' => $version, 'hash' => $rec['hash']], ['table' => $k['table'], 'where' => ['source' => 'ketoan', 'source_code' => $code], 'set' => $set])) {
                        $stat['held']++;
                        continue;
                    }
                }
            }
            $this->write('update', $kind, $T, $old, $row + ['version' => $version, 'is_deleted' => 0, 'deleted_at' => null, 'updated_at' => $now], $stat);
            $this->gate->clear($kind, $code, 'definition');
        }
        // Mục không còn ở kế toán → xoá mềm. Biến mất hàng loạt → giữ, chờ duyệt từng mục.
        $gone = array_filter($cur, static function ($r, $c) use ($seen, $keep) {
            foreach ($keep as $kp) {
                if (strpos((string) $c, $kp) === 0) {
                    return false; // nhóm đọc lỗi lượt này: giữ nguyên
                }
            }
            return !(int) $r['is_deleted'] && !isset($seen[$c]);
        }, ARRAY_FILTER_USE_BOTH);
        $mass = count($gone) >= TGS_Acc_Master_Gate::mass_stop_sale();
        foreach ($gone as $code => $r) {
            if ($mass && $this->gate->hold($kind, (string) $code, (string) $code, 'definition', TGS_Acc_Master_Gate::R_MASS_DELETE, ['is_deleted' => 0], ['is_deleted' => 1],
                ['table' => $k['table'], 'where' => ['source' => 'ketoan', 'source_code' => (string) $code], 'set' => ['is_deleted' => 1, 'deleted_at' => $now]])) {
                $stat['held']++;
                continue;
            }
            if (!$this->dry) {
                $wpdb->update($T, ['is_deleted' => 1, 'deleted_at' => $now, 'updated_at' => $now], ['id' => (int) $r['id']]);
            }
            $this->history($kind, (string) $code, (int) $r['version'], (string) $r['content_hash'], 'delete', json_decode((string) $r['payload'], true));
            $stat['delete']++;
        }
        return $stat;
    }

    private function write($op, $kind, $T, $old, array $row, array &$stat)
    {
        global $wpdb;
        if (!$this->dry) {
            $op === 'insert' ? $wpdb->insert($T, $row) : $wpdb->update($T, $row, ['id' => (int) $old['id']]);
        }
        $this->history($kind, (string) ($row['source_code'] ?? $old['source_code']), (int) $row['version'], (string) $row['content_hash'], $op, json_decode((string) $row['payload'], true));
        $stat[$op]++;
    }

    private function history($kind, $code, $version, $hash, $change, $payload)
    {
        if ($this->dry) {
            return;
        }
        global $wpdb;
        $wpdb->insert(self::table('history'), ['kind' => $kind, 'source' => 'ketoan', 'source_code' => $code, 'version' => $version, 'content_hash' => $hash,
            'change_type' => $change, 'payload' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE), 'created_at' => current_time('mysql')]);
    }

    // ------------------------------------------------------------------------------------------------ chuẩn hoá theo khuôn API

    // ------------------------------------------------------------------------------------------------ cài đặt bán hàng (BH17)

    /**
     * Chi nhánh cần đọc kho quà: mã chi nhánh của các blog trong mạng (TGS_Acc_Source::branch_of_blog), không trùng.
     * Bộ lọc `tgs_acc_md_branches` cho phép đổi danh sách (test / mạng đặc biệt).
     */
    public static function branches()
    {
        $out = [];
        foreach (TGS_Acc_Site::blogs() as $bid) {
            $b = class_exists('TGS_Acc_Source') ? trim((string) TGS_Acc_Source::branch_of_blog((int) $bid)) : '';
            if ($b !== '') {
                $out[$b] = true;
            }
        }
        return array_values(array_unique(array_map('strval', (array) apply_filters('tgs_acc_md_branches', array_keys($out)))));
    }

    /**
     * Đọc cài đặt bán hàng: mã tenant (GET /api/v1/tenant) → dòng cả tenant (admin/settings) + mỗi chi nhánh một dòng kho quà.
     * Một nhóm đọc lỗi → bỏ nhóm đó (giữ dòng cũ, không xoá mềm), nhóm khác vẫn ghi. Đọc mã tenant lỗi / tất cả lỗi → WP_Error.
     * @return array|WP_Error ['records', 'prefix', 'keep', 'partial', 'via' => sale-settings | admin/settings]
     */
    private function sale_setting_records($api)
    {
        $t = $api->get(self::TENANT_PATH, []);
        if (is_wp_error($t)) {
            return new WP_Error('tenant:' . $t->get_error_code(), 'Không đọc được mã tenant.');
        }
        $tenant = is_array($t['data'] ?? null) && is_string($t['data']['code'] ?? null) ? trim($t['data']['code']) : '';
        if ($tenant === '' || strlen($tenant) > 60 || strpos($tenant, '|') !== false) {
            return new WP_Error('tenant:shape', 'Kế toán không báo mã tenant.');
        }
        $records = [];
        $keep = [];
        $partial = [];
        $ok = 0;
        $via = 'sale-settings';
        $res = $api->get(self::SETTINGS_READ_PATH, []);
        if (is_wp_error($res) && in_array(self::http_status($res), [403, 404], true)) {
            $via = 'admin/settings'; // kế toán chưa có lệnh hẹp (404) hoặc khoá chưa được cấp quyền hẹp (403) → đường cũ
            $res = $api->get(self::SETTINGS_PATH, []);
        }
        if (is_wp_error($res)) {
            $keep[] = $tenant . '|pos';
            $partial['pos'] = $res->get_error_code();
        } else {
            $records[] = self::pos_setting_row($tenant, $res['data'] ?? null);
            $ok++;
        }
        $branches = self::branches();
        foreach ($branches as $b) {
            $r = $api->get(self::GIFT_PATH, ['branch' => $b]);
            if (is_wp_error($r)) {
                $keep[] = $tenant . '|gift:' . $b;
                $partial['gift:' . $b] = $r->get_error_code();
                continue;
            }
            $records[] = self::gift_row($tenant, $b, $r['data'] ?? null);
            $ok++;
        }
        if (!$ok) {
            return new WP_Error($partial['pos'] ?? 'error', 'Không đọc được cài đặt bán hàng.');
        }
        if (!$branches) {
            $keep[] = $tenant . '|gift:'; // chưa biết chi nhánh nào → không xoá mềm dòng kho quà cũ
        }
        return ['records' => $records, 'prefix' => $tenant . '|', 'keep' => $keep, 'partial' => $partial, 'via' => $via];
    }

    /** Mã HTTP của lỗi API: data.status (TGS_Acc_API_Client), hoặc mã dạng http_NNN, hoặc mã lỗi chuẩn FORBIDDEN / NOT_FOUND / UNAUTHORIZED; không rõ → 0. */
    private static function http_status($e)
    {
        $d = $e->get_error_data();
        if (is_array($d) && isset($d['status']) && (int) $d['status'] > 0) {
            return (int) $d['status'];
        }
        $c = (string) $e->get_error_code();
        if (preg_match('/^http_(\d{3})$/', $c, $m)) {
            return (int) $m[1];
        }
        return ['FORBIDDEN' => 403, 'NOT_FOUND' => 404, 'UNAUTHORIZED' => 401][$c] ?? 0;
    }

    /** Khoá danh sách "<cửa hàng>=<giá trị>" (parseWarehouseMap của module pos): mảng chuỗi, mỗi chuỗi có '=' ở giữa. */
    private static function pair_list($v)
    {
        if (!is_array($v)) {
            return null;
        }
        foreach ($v as $x) {
            if (!is_string($x) || strpos($x, '=') < 1) {
                return null;
            }
        }
        return array_values($v);
    }

    private static function pos_setting_row($tenant, $data)
    {
        $code = $tenant . '|pos';
        $v = is_array($data) && is_array($data['values'] ?? null) ? $data['values'] : null;
        $days = $v['returnDays'] ?? null;
        $byShop = self::pair_list($v['returnDaysByShop'] ?? []);
        $off = $v['returnCrossShopOffShops'] ?? [];
        $bad = $v === null || !is_int($days) || $days < 0 || $days > 60 || !is_bool($v['returnCrossShop'] ?? null) || $byShop === null
            || !is_array($off) || array_filter($off, static function ($x) { return !is_string($x); });
        foreach (array_keys(self::FEATURES) as $fk) {
            if (array_key_exists($fk, (array) $v) && !is_bool($v[$fk])) {
                $bad = true;
            }
        }
        if ($bad) {
            return self::invalid($code, $data);
        }
        $feat = [];
        foreach (self::FEATURES as $fk => $name) {
            $feat[$name] = ($v[$fk] ?? false) === true;
        }
        $allow = array_flip(array_merge(self::SAFE_VALUES, array_keys(self::FEATURES)));
        $v = array_intersect_key($v, $allow); // chỉ khoá an toàn: lệnh hẹp và admin/settings cho cùng một băm
        ksort($v);
        $keys = is_array($data['keys'] ?? null) ? array_intersect_key($data['keys'], $allow) : [];
        ksort($keys);
        $content = ['tenant' => $tenant, 'scope' => 'tenant', 'values' => $v];
        return [
            'code' => $code, 'version' => null, 'hash' => self::hash($content), 'payload' => $content + ['keys' => $keys],
            'cols' => ['tenant_ref' => $tenant, 'scope_type' => 'tenant', 'branch_code' => '', 'setting_group' => 'pos', 'return_days' => $days,
                'return_cross_shop' => $v['returnCrossShop'] ? 1 : 0, 'features' => wp_json_encode($feat), 'sale_warehouse' => null, 'gift_warehouse' => null, 'gift_issue' => null,
                'bad_warehouse' => null, 'bad_issue' => null],
        ];
    }

    private static function gift_row($tenant, $branch, $data)
    {
        $code = $tenant . '|gift:' . $branch;
        $d = is_array($data) ? $data : [];
        $sale = $d['saleWarehouse'] ?? null;
        $gift = $d['giftWarehouse'] ?? null;
        $issue = $d['issue'] ?? null;
        if (($d['branch'] ?? null) !== $branch || !is_string($sale) || trim($sale) === '' || strlen($sale) > 32 || ($gift !== null && (!is_string($gift) || trim($gift) === '' || strlen($gift) > 32))
            || ($issue !== null && !is_string($issue))) {
            return self::invalid($code, $data);
        }
        $content = ['tenant' => $tenant, 'scope' => 'branch', 'branch' => $branch, 'saleWarehouse' => $sale, 'giftWarehouse' => $gift, 'issue' => $issue];
        $bad = self::bad_warehouse_of($d, $sale);
        if ($bad['present']) {
            $content['badWarehouse'] = $bad['code'];
            $content['badWarehouseIssue'] = $bad['issue'];
        }
        // [2026-12-26 Võ Hoàng] NT-BH-149: cảnh báo chi nhánh từ 2 kho đang dùng mà chưa có kho mặc định (tồn bán chưa lọc theo kho); có trường mới thì ghi, không có thì như cũ (đóng góp)
        if (array_key_exists('saleWarehouseIssue', $d)) {
            $si = $d['saleWarehouseIssue'];
            $content['saleWarehouseIssue'] = is_string($si) && trim($si) !== '' ? mb_substr(trim($si), 0, 500) : null;
        }
        return [
            'code' => $code, 'version' => null, 'hash' => self::hash($content), 'payload' => $content,
            'cols' => ['tenant_ref' => $tenant, 'scope_type' => 'branch', 'branch_code' => $branch, 'setting_group' => 'gift_warehouse', 'return_days' => null,
                'return_cross_shop' => null, 'features' => null, 'sale_warehouse' => $sale, 'gift_warehouse' => $gift, 'gift_issue' => $issue === null ? null : mb_substr($issue, 0, 255),
                'bad_warehouse' => $bad['code'], 'bad_issue' => $bad['issue'] === null ? null : mb_substr($bad['issue'], 0, 255)],
        ];
    }

    /**
     * Tên trường kho hàng lỗi (KTL) ở /m/pos/gift-warehouse — kế toán chốt ở NT-BH-149 (26/12): badWarehouse / badWarehouseIssue (tên thật,
     * đứng đầu); các tên khác giữ để đọc khoan dung (tên đầu tiên có mặt).
     */
    const BAD_KEYS = ['badWarehouse', 'returnBadWarehouse', 'defectWarehouse'];
    const BAD_ISSUE_KEYS = ['badWarehouseIssue', 'badIssue', 'returnBadIssue'];

    /**
     * [2026-12-26 Võ Hoàng] Kho hàng lỗi (KTL) của chi nhánh từ phản hồi /m/pos/gift-warehouse — trường MỚI của kế toán (tuỳ chọn; mã kho hoặc
     * null kèm lý do khi khai sai). Đọc khoan dung: KHÔNG có trường → present=false (giữ như cũ: cột trống, băm nội dung không đổi → không
     * sinh thay đổi giả); sai khuôn / dài quá / trùng kho bán → null + lý do, KHÔNG làm hỏng cả dòng (kho bán / kho quà vẫn nhận) (đóng góp)
     * @return array{present: bool, code: string|null, issue: string|null}
     */
    public static function bad_warehouse_of(array $d, $sale)
    {
        $key = null;
        foreach (self::BAD_KEYS as $k) {
            if (array_key_exists($k, $d)) {
                $key = $k;
                break;
            }
        }
        if ($key === null) {
            return ['present' => false, 'code' => null, 'issue' => null];
        }
        $issue = null;
        foreach (self::BAD_ISSUE_KEYS as $k) {
            if (array_key_exists($k, $d)) {
                $issue = is_string($d[$k]) && trim($d[$k]) !== '' ? trim($d[$k]) : null;
                break;
            }
        }
        $v = $d[$key];
        if ($v === null) {
            return ['present' => true, 'code' => null, 'issue' => $issue];
        }
        if (!is_string($v) || trim($v) === '' || strlen(trim($v)) > 32) {
            return ['present' => true, 'code' => null, 'issue' => 'Kho hàng lỗi kế toán trả sai khuôn'];
        }
        $v = trim($v);
        if (is_string($sale) && strcasecmp($v, trim($sale)) === 0) {
            return ['present' => true, 'code' => null, 'issue' => 'Kho hàng lỗi ' . $v . ' trùng kho bán'];
        }
        return ['present' => true, 'code' => $v, 'issue' => null];
    }

    /**
     * Kho hàng lỗi (KTL) đã kéo của một chi nhánh (đọc cho máy bán / tgs_pos): ['code' => mã | null, 'issue' => lý do | null, 'pulled' => bool]
     * — pulled=false khi chưa kéo được trường này (kế toán chưa có / bảng chưa nâng). Chỉ đọc bảng.
     */
    public static function bad_warehouse($branch, $tenant = null)
    {
        global $wpdb;
        if (get_site_option(self::DB_OPTION) !== self::DB_VERSION) {
            return ['code' => null, 'issue' => null, 'pulled' => false];
        }
        $T = self::table('sale_setting');
        $sql = "SELECT bad_warehouse, bad_issue, payload FROM {$T} WHERE source = 'ketoan' AND setting_group = 'gift_warehouse' AND branch_code = %s AND is_deleted = 0";
        $r = $tenant !== null ? $wpdb->get_row($wpdb->prepare($sql . ' AND tenant_ref = %s', (string) $branch, (string) $tenant), ARRAY_A)
            : $wpdb->get_row($wpdb->prepare($sql . ' ORDER BY updated_at DESC LIMIT 1', (string) $branch), ARRAY_A);
        $p = $r ? json_decode((string) $r['payload'], true) : null;
        if (!$r || !is_array($p) || !array_key_exists('badWarehouse', $p)) {
            return ['code' => null, 'issue' => null, 'pulled' => false];
        }
        $code = is_string($r['bad_warehouse']) && $r['bad_warehouse'] !== '' ? (string) $r['bad_warehouse'] : null;
        return ['code' => $code, 'issue' => is_string($r['bad_issue']) && $r['bad_issue'] !== '' ? (string) $r['bad_issue'] : null, 'pulled' => true];
    }

    /**
     * [2026-12-26 Võ Hoàng] NT-BH-149: cảnh báo kho bán đã kéo của chi nhánh (≥ 2 kho đang dùng mà kế toán chưa tích kho mặc định → tồn bán chưa
     * lọc theo kho). null = không cảnh báo hoặc kế toán chưa trả trường này. Chỉ đọc bảng (đóng góp)
     */
    public static function sale_warehouse_issue($branch, $tenant = null)
    {
        global $wpdb;
        if (get_site_option(self::DB_OPTION) !== self::DB_VERSION) {
            return null;
        }
        $T = self::table('sale_setting');
        $sql = "SELECT payload FROM {$T} WHERE source = 'ketoan' AND setting_group = 'gift_warehouse' AND branch_code = %s AND is_deleted = 0";
        $raw = $tenant !== null ? $wpdb->get_var($wpdb->prepare($sql . ' AND tenant_ref = %s', (string) $branch, (string) $tenant))
            : $wpdb->get_var($wpdb->prepare($sql . ' ORDER BY updated_at DESC LIMIT 1', (string) $branch));
        $p = $raw ? json_decode((string) $raw, true) : null;
        $v = is_array($p) ? ($p['saleWarehouseIssue'] ?? null) : null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    /**
     * Chính sách trả hàng của một chi nhánh, tính từ dòng cả tenant đã kéo — đúng luật module pos bootstrap-get.ts:105-108
     * (daysOf: hạn riêng của shop hoặc hạn công ty; acceptsOtherShop: công tắc chung và shop không nằm trong danh sách không nhận).
     * @return array|null ['days', 'crossShop' => same_shop|same_tax_code, 'tenant', 'version'] — null = chưa kéo
     */
    public static function return_policy($branch, $tenant = null)
    {
        global $wpdb;
        if (get_site_option(self::DB_OPTION) !== self::DB_VERSION) {
            return null;
        }
        $T = self::table('sale_setting');
        $sql = "SELECT tenant_ref, version, payload FROM {$T} WHERE source = 'ketoan' AND setting_group = 'pos' AND is_deleted = 0";
        $r = $tenant !== null ? $wpdb->get_row($wpdb->prepare($sql . ' AND tenant_ref = %s', $tenant), ARRAY_A) : $wpdb->get_row($sql . ' ORDER BY updated_at DESC LIMIT 1', ARRAY_A);
        if (!$r) {
            return null;
        }
        $v = (array) (json_decode((string) $r['payload'], true)['values'] ?? []);
        $days = (int) ($v['returnDays'] ?? 3);
        foreach ((array) ($v['returnDaysByShop'] ?? []) as $x) {
            [$b, $d] = array_map('trim', explode('=', (string) $x, 2) + [1 => '']);
            if ($b === (string) $branch && preg_match('/^\d{1,2}$/', $d) && (int) $d <= 60) {
                $days = (int) $d;
            }
        }
        $cross = !empty($v['returnCrossShop']) && !in_array((string) $branch, array_map('strval', (array) ($v['returnCrossShopOffShops'] ?? [])), true);
        return ['days' => $days, 'crossShop' => $cross ? 'same_tax_code' : 'same_shop', 'tenant' => (string) $r['tenant_ref'], 'version' => (int) $r['version']];
    }

    /** Ngày hôm nay + N ngày theo giờ của site (YYYY-MM-DD). */
    public static function ahead_day($days)
    {
        return gmdate('Y-m-d', (int) current_time('timestamp') + (int) $days * DAY_IN_SECONDS);
    }

    /** Gộp danh sách hôm nay + danh sách mốc trước: mã đã có hôm nay giữ bản hôm nay; mã chỉ có ở mốc trước đánh dấu _upcoming. */
    private static function merge_ahead(array $today, array $ahead)
    {
        $have = [];
        foreach ($today as $p) {
            $key = is_array($p) && is_string($p['policyKey'] ?? null) ? trim($p['policyKey']) : '';
            if ($key !== '') {
                $have[$key] = true;
            }
        }
        foreach ($ahead as $p) {
            $key = is_array($p) && is_string($p['policyKey'] ?? null) ? trim($p['policyKey']) : '';
            if ($key !== '' && !isset($have[$key])) {
                $have[$key] = true;
                $today[] = ['_upcoming' => true] + $p;
            }
        }
        return array_values($today);
    }

    private static function hash(array $content)
    {
        return hash('sha256', (string) wp_json_encode($content, JSON_UNESCAPED_UNICODE));
    }

    private static function day($v)
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    }

    /** Dữ liệu API → danh sách bản ghi ['code', 'version'|null, 'hash', 'cols', 'payload', 'volatile'?] hoặc ['code', 'invalid', 'raw']. null = khuôn sai hẳn. */
    private function records($kind, $data)
    {
        switch ($kind) {
            case 'promotion':
                // core.policy.list: { asOf, etag, items: [{ policyKey, policyId, version, ruleContract, ownerModule, store, scope, effectiveFrom, effectiveTo, contentHash, params, problem? }] }
                if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
                    return null;
                }
                return array_map([__CLASS__, 'promotion'], array_values($data['items']));
            case 'quota':
                // GET /sale-programs: [{ code, version, contentHash, validFrom, validTo, isActive, quotas: [{ branchCode, quotaQty, usedQty, remaining }] , … }]
                if (!is_array($data) || ($data && !isset($data[0]))) {
                    return null;
                }
                $out = [];
                foreach ($data as $p) {
                    foreach (self::quota_rows((array) $p) as $r) {
                        $out[] = $r;
                    }
                }
                return $out;
            case 'channel':
                // pos.channel.list: { defaultCode, items: [{ code, name, kind, sortOrder, active, used, seeded, updatedAt, updatedByName }] }
                if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
                    return null;
                }
                $def = (string) ($data['defaultCode'] ?? '');
                return array_map(static function ($c) use ($def) { return self::channel((array) $c, $def); }, array_values($data['items']));
            case 'payment_method':
                // GET /posting/payment-methods: [{ code, name, accountCode, bankAccountCode, isReceivable, isActive, note, sortOrder, discountRate, partnerCode }]
                if (!is_array($data) || ($data && !isset($data[0]))) {
                    return null;
                }
                return array_map(static function ($m) { return self::payment_method((array) $m); }, $data);
        }
        return null;
    }

    private static function invalid($code, $raw)
    {
        return ['code' => (string) $code, 'invalid' => true, 'raw' => $raw];
    }

    private static function promotion($p)
    {
        $p = (array) $p;
        $upcoming = !empty($p['_upcoming']) ? 1 : 0;
        unset($p['_upcoming']);
        $code = is_string($p['policyKey'] ?? null) ? trim($p['policyKey']) : '';
        $ver = $p['version'] ?? null;
        $from = self::day($p['effectiveFrom'] ?? null);
        $to = ($p['effectiveTo'] ?? null) === null ? null : self::day($p['effectiveTo']);
        $scope = is_array($p['scope'] ?? null) ? $p['scope'] : [];
        if ($code === '' || strlen($code) > 128 || !is_int($ver) || $ver < 1 || empty($p['ruleContract']) || !is_string($p['ruleContract'])
            || !empty($p['problem']) || !is_array($p['params'] ?? null) || $from === null || (($p['effectiveTo'] ?? null) !== null && ($to === null || $to < $from))) {
            return self::invalid($code, $p);
        }
        $payload = ['policyKey' => $code, 'policyId' => (string) ($p['policyId'] ?? ''), 'version' => $ver, 'ruleContract' => $p['ruleContract'],
            'ownerModule' => $p['ownerModule'] ?? null, 'store' => $p['store'] ?? null, 'scope' => $scope, 'effectiveFrom' => $from, 'effectiveTo' => $to,
            'contentHash' => (string) ($p['contentHash'] ?? ''), 'params' => $p['params']];
        return [
            'code' => $code, 'version' => $ver, 'hash' => self::hash($payload), 'payload' => $payload,
            'cols' => [
                'policy_id' => substr((string) ($p['policyId'] ?? ''), 0, 200), 'rule_contract' => substr((string) $p['ruleContract'], 0, 100),
                'upstream_hash' => substr((string) ($p['contentHash'] ?? ''), 0, 128), 'effective_from' => $from, 'effective_to' => $to,
                'branch_codes' => wp_json_encode(array_values((array) ($scope['branchCodes'] ?? []))), 'channels' => wp_json_encode(array_values((array) ($scope['channels'] ?? []))),
                'upcoming' => $upcoming,
            ],
            'volatile' => ['upcoming' => $upcoming], // KM sắp chạy tới ngày: cờ về 0, cùng bản / cùng nội dung → không lên phiên bản
        ];
    }

    private static function quota_rows(array $p)
    {
        $prog = is_string($p['code'] ?? null) ? trim($p['code']) : '';
        $out = [];
        foreach ((array) ($p['quotas'] ?? []) as $q) {
            $q = (array) $q;
            $br = is_string($q['branchCode'] ?? null) ? trim($q['branchCode']) : '';
            $code = $prog . '|' . $br;
            $qty = $q['quotaQty'] ?? null;
            $used = $q['usedQty'] ?? 0;
            if ($prog === '' || $br === '' || !is_numeric($qty) || (float) $qty < 0 || (float) $qty > 1e9 || !is_numeric($used) || (float) $used < 0
                || self::day($p['validFrom'] ?? null) === null || self::day($p['validTo'] ?? null) === null) {
                $out[] = self::invalid($code, ['program' => $prog, 'quota' => $q]);
                continue;
            }
            $content = ['programCode' => $prog, 'branchCode' => $br, 'quotaQty' => (float) $qty, 'programVersion' => (int) ($p['version'] ?? 0),
                'programHash' => (string) ($p['contentHash'] ?? ''), 'validFrom' => $p['validFrom'], 'validTo' => $p['validTo'], 'isActive' => !isset($p['isActive']) || (bool) $p['isActive']];
            $out[] = [
                'code' => $code, 'version' => null, 'hash' => self::hash($content), 'payload' => $content + ['usedQty' => (float) $used],
                'cols' => ['program_code' => $prog, 'branch_code' => $br, 'quota_qty' => (float) $qty, 'used_qty' => (float) $used, 'program_version' => (int) ($p['version'] ?? 0),
                    'valid_from' => $p['validFrom'], 'valid_to' => $p['validTo'], 'program_active' => $content['isActive'] ? 1 : 0],
                'volatile' => ['used_qty' => (float) $used],
            ];
        }
        return $out;
    }

    private static function channel(array $c, $default)
    {
        $code = is_string($c['code'] ?? null) ? trim($c['code']) : '';
        $kind = $c['kind'] ?? null;
        if ($code === '' || strlen($code) > 32 || !in_array($kind, ['online', 'offline'], true) || !is_string($c['name'] ?? null) || trim($c['name']) === '') {
            return self::invalid($code, $c);
        }
        $content = ['code' => $code, 'name' => trim($c['name']), 'kind' => $kind, 'sortOrder' => (int) ($c['sortOrder'] ?? 0), 'active' => !isset($c['active']) || (bool) $c['active'],
            'isDefault' => $code === $default];
        $ops = ['used' => !empty($c['used']) ? 1 : 0, 'seeded' => !empty($c['seeded']) ? 1 : 0,
            'updated_by_name' => is_string($c['updatedByName'] ?? null) ? mb_substr($c['updatedByName'], 0, 191) : '', 'source_updated_at' => substr((string) ($c['updatedAt'] ?? ''), 0, 40)];
        return [
            'code' => $code, 'version' => null, 'hash' => self::hash($content),
            'payload' => $content + ['used' => $ops['used'] === 1, 'seeded' => $ops['seeded'] === 1, 'updatedAt' => $ops['source_updated_at'], 'updatedByName' => $ops['updated_by_name']],
            'cols' => ['name' => $content['name'], 'channel_kind' => $kind, 'sort_order' => $content['sortOrder'], 'is_active' => $content['active'] ? 1 : 0,
                'is_default' => $content['isDefault'] ? 1 : 0] + $ops,
            'volatile' => $ops, // câu 4 (23/12): đã dùng / tạo sẵn / người sửa / lúc sửa — cột riêng, cập nhật không lên phiên bản
        ];
    }

    private static function payment_method(array $m)
    {
        $code = is_string($m['code'] ?? null) ? trim($m['code']) : '';
        $rate = $m['discountRate'] ?? null;
        if ($code === '' || strlen($code) > 64 || !is_string($m['name'] ?? null) || trim($m['name']) === '' || ($rate !== null && (!is_numeric($rate) || (float) $rate < 0 || (float) $rate > 100))) {
            return self::invalid($code, $m);
        }
        $content = ['code' => $code, 'name' => trim($m['name']), 'accountCode' => (string) ($m['accountCode'] ?? ''), 'bankAccountCode' => $m['bankAccountCode'] ?? null,
            'isReceivable' => !empty($m['isReceivable']), 'isActive' => !isset($m['isActive']) || (bool) $m['isActive'], 'note' => $m['note'] ?? null,
            'sortOrder' => isset($m['sortOrder']) && $m['sortOrder'] !== null ? (int) $m['sortOrder'] : null, 'discountRate' => $rate === null ? null : (float) $rate,
            'partnerCode' => $m['partnerCode'] ?? null];
        return [
            'code' => $code, 'version' => null, 'hash' => self::hash($content), 'payload' => $content,
            'cols' => ['name' => $content['name'], 'account_code' => substr($content['accountCode'], 0, 32), 'is_receivable' => $content['isReceivable'] ? 1 : 0,
                'is_active' => $content['isActive'] ? 1 : 0, 'sort_order' => $content['sortOrder'], 'discount_rate' => $content['discountRate']],
        ];
    }
}
