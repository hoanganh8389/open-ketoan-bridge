<?php
/**
 * CỜ QUÁ TỒN CHO PHIẾU BÁN BH10 CHÉP VỀ SHOP NGUỒN `local` (G6b, KE-HOACH-DOC-LAP-KE-TOAN §4.3 "tồn âm sau khi kéo vẫn ghi, gắn cờ quá tồn do
 * kế toán bán"; UAT 6.4 — diễn tập 30/12/2026: bán 10 khi tồn 3 → tồn −7 mà không có cờ). Anh Hoàng duyệt làm sau UAT 31/12/2026.
 *
 * Kế toán là nơi gốc của phiếu BH10 (hàng đã giao), nên bản sao VẪN GHI và tồn website được phép âm. Lớp này chỉ ĐÁNH DẤU:
 *   - dòng xuất (loại 2) của bản sao mang cờ `oversold` trong local_ledger_item_meta: {available, sold, warehouse};
 *   - phiếu bán (loại 10) mang `oversold` trong meta: {code: bh10_oversold, lines, at};
 *   - mỗi (phiếu, mã hàng, kho) một dòng "chờ xem" ở bảng {prefix}tgs_pos_stock_review (kind = bh10_oversold, status = pending): mã phiếu,
 *     mã hàng, kho, số bán, số còn trước khi ghi, tồn sau khi ghi. tgs_pos (lớp dưới) đọc bảng này ở đối soát đêm (mã `bh10_oversold`) và màn
 *     quản lý; người xem bấm "đã xem" (status = seen) ở tgs_pos. Bảng do cầu nối tạo (CREATE TABLE IF NOT EXISTS); tgs_pos chỉ đọc + đổi status.
 *
 * Gọi từ TGS_Acc_Ledger_Mirror::write (trong giao dịch, đang đứng ở site của shop) cho entity manual_sale, nên cả hai đường về — sự kiện
 * phieu-ban.doc.recorded và bộ quét bù BH10 — cùng đi qua đây. Chỉ ở shop `tgs_pos_source_mode = local` (TGS_Acc_Ledger_Guard::is_local);
 * shop `ketoan` như cũ (không ghi cờ, không tạo bảng).
 *
 * Tồn "lúc đó" = tồn website theo kho NGAY SAU khi ghi phiếu (đã trừ phiếu này) — cùng công thức tồn bán của tgs_pos
 * (TGS_POS_Doc_Lap_Rest::stock_rows: phiếu đã duyệt loại 1 / 2 / 3 / 21, tách kho bán / kho quà ở shop nhiều kho, cộng chuyển kho mạng).
 * Dòng ghi kho khác kho bán / kho quà (kho lỗi, kho phụ) hoặc tgs_pos không có hàm đó → cộng thẳng sổ theo đúng mã kho của dòng (dòng không
 * kho = cả shop). Quá tồn khi tồn sau ghi < 0; số còn trước khi ghi = tồn sau + số bán của phiếu (cùng mã hàng, cùng kho).
 *
 * Idempotent: quét lại / gửi lại cùng bản → Mirror bỏ qua, không tới đây. Kế toán tăng số bản (vd xuất hoá đơn) → Mirror ghi đè meta: lớp này
 * KHÔNG tính lại (tồn lúc đó đã qua), chỉ gắn lại cờ theo các dòng chờ xem đã có. Dòng chờ xem khoá (kind, pg_id, sku, warehouse) — INSERT IGNORE.
 * Phiếu bị huỷ (xoá mềm) → tgs_pos không báo dòng chờ xem của phiếu đó nữa (đọc kèm phiếu chưa xoá).
 *
 * P-0: lớp này chỉ ở cầu nối; tgs_pos không gọi lên đây. Không ghi số tiền / khách vào nhật ký.
 *
 * @package tgs_accounting_bridge
 */
// [2026-12-31 Võ Hoàng] G6b — cờ quá tồn + hàng "chờ xem" khi phiếu BH10 chép về shop local bán quá tồn website (UAT 6.4) (đóng góp)

if (!defined('ABSPATH')) {
    exit;
}

final class TGS_Acc_Bh10_Oversold
{
    const KIND = 'bh10_oversold';
    /** Bảng dùng chung với tgs_pos ({prefix}tgs_pos_stock_review): cầu nối ghi, tgs_pos đọc + đánh dấu đã xem. */
    const TABLE = 'tgs_pos_stock_review';
    const TABLE_FLAG = 'tgs_pos_stock_review_table';
    const EPS = 0.000001;

    public static function table()
    {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    /** Tạo bảng chờ xem của site đang đứng nếu chưa có. */
    public static function ensure_table()
    {
        global $wpdb;
        $t = self::table();
        if (get_option(self::TABLE_FLAG) === '1' && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) === $t) {
            return;
        }
        $wpdb->query("CREATE TABLE IF NOT EXISTS {$t} (
            review_id bigint unsigned NOT NULL AUTO_INCREMENT,
            kind varchar(32) NOT NULL,
            pg_id varchar(64) NOT NULL,
            doc_code varchar(64) NOT NULL DEFAULT '',
            ledger_id bigint unsigned NOT NULL DEFAULT 0,
            sku varchar(100) NOT NULL,
            warehouse varchar(64) NOT NULL DEFAULT '',
            qty_sold decimal(18,4) NOT NULL DEFAULT 0,
            qty_available decimal(18,4) NOT NULL DEFAULT 0,
            stock_after decimal(18,4) NOT NULL DEFAULT 0,
            status varchar(16) NOT NULL DEFAULT 'pending',
            detected_at datetime NOT NULL,
            seen_at datetime NULL,
            seen_by bigint unsigned NULL,
            PRIMARY KEY (review_id),
            UNIQUE KEY uq_review (kind, pg_id, sku, warehouse),
            KEY status_kind (status, kind)
        ) {$wpdb->get_charset_collate()}");
        update_option(self::TABLE_FLAG, '1', true);
    }

    /**
     * Đánh dấu quá tồn cho bản sao một phiếu BH10 vừa ghi (gọi trong giao dịch của Mirror, đang ở site của shop).
     *
     * @param string $pg_id    id phiếu kế toán (khoá pg:<id>)
     * @param array  $ids      vai trò → local_ledger_id (sale, export, receipt_N)
     * @param array  $item_ids vai trò → [local_ledger_item_id] vừa ghi
     * @param bool   $fresh    lần ghi đầu của chứng từ (chưa có bản sao) — chỉ lần này mới tính tồn
     * @return int|WP_Error số dòng hàng quá tồn đã gắn cờ
     */
    public static function mark($pg_id, array $ids, array $item_ids, $fresh)
    {
        global $wpdb;
        $blog = (int) get_current_blog_id();
        if (!class_exists('TGS_Acc_Ledger_Guard') || !TGS_Acc_Ledger_Guard::is_local($blog)) {
            return 0;
        }
        $export = (int) ($ids['export'] ?? 0);
        $sale = (int) ($ids['sale'] ?? 0);
        $list = array_values(array_filter(array_map('intval', (array) ($item_ids['export'] ?? []))));
        if ($export <= 0 || !$list) {
            return 0;
        }
        $item_t = $wpdb->prefix . 'local_ledger_item';
        $ph = implode(',', array_fill(0, count($list), '%d'));
        $lines = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT local_ledger_item_id AS id, local_product_sku AS sku, local_ledger_item_warehouse_zone AS zone, quantity, local_ledger_item_meta AS meta
               FROM {$item_t} WHERE local_ledger_item_id IN ({$ph}) ORDER BY local_ledger_item_id", ...$list
        ), ARRAY_A);
        if (!$lines) {
            return 0;
        }
        $t = self::table();
        $has_table = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) === $t;
        $known = [];
        if ($has_table) {
            foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT sku, warehouse, qty_sold, qty_available FROM {$t} WHERE kind = %s AND pg_id = %s", self::KIND, (string) $pg_id), ARRAY_A) as $r) {
                $known[self::key((string) $r['sku'], (string) $r['warehouse'])] = ['sold' => (float) $r['qty_sold'], 'available' => (float) $r['qty_available']];
            }
        }
        if (!$fresh && !$known) {
            return 0; // ghi lại bản mới của phiếu đã có, lần đầu không quá tồn: không tính lại tồn (đã qua lúc đó)
        }

        $scope = self::warehouse_scope($blog);
        // Gom theo (mã hàng, kho tính tồn): nhiều dòng cùng mã cùng kho (vd hàng bán + hàng tặng cùng kho) cộng số bán.
        $groups = [];
        foreach ($lines as $l) {
            $sku = trim((string) $l['sku']);
            if ($sku === '') continue;
            [$wh_scope, $label] = self::scope_of((string) ($l['zone'] ?? ''), $scope);
            $k = self::key($sku, $label);
            if (!isset($groups[$k])) $groups[$k] = ['sku' => $sku, 'label' => $label, 'scope' => $wh_scope, 'zone' => (string) ($l['zone'] ?? ''), 'sold' => 0.0, 'items' => []];
            $groups[$k]['sold'] += (float) $l['quantity'];
            $groups[$k]['items'][] = $l;
        }

        $over = [];
        foreach ($groups as $k => $g) {
            if (!$fresh || isset($known[$k])) {
                if (isset($known[$k])) $over[$k] = ['sold' => $known[$k]['sold'], 'available' => $known[$k]['available'], 'after' => $known[$k]['available'] - $known[$k]['sold']];
                continue;
            }
            $after = self::stock_after($g['sku'], $g['scope'], $g['zone'], $blog);
            if ($after < -self::EPS) {
                $over[$k] = ['sold' => round($g['sold'], 4), 'available' => round($after + $g['sold'], 4), 'after' => round($after, 4)];
            }
        }
        if (!$over) {
            return 0;
        }

        $now = current_time('mysql');
        $code = $sale ? (string) $wpdb->get_var($wpdb->prepare("SELECT local_ledger_code FROM {$wpdb->prefix}local_ledger WHERE local_ledger_id = %d", $sale)) : '';
        if (!$has_table) self::ensure_table();
        $n = 0;
        foreach ($over as $k => $o) {
            $g = $groups[$k];
            foreach ($g['items'] as $l) {
                $m = json_decode((string) $l['meta'], true);
                $m = is_array($m) ? $m : [];
                $m['oversold'] = ['available' => $o['available'], 'sold' => $o['sold'], 'warehouse' => $g['label']];
                if ($wpdb->update($item_t, ['local_ledger_item_meta' => wp_json_encode($m, JSON_UNESCAPED_UNICODE)], ['local_ledger_item_id' => (int) $l['id']]) === false) {
                    return new WP_Error('tgs_mirror_db', 'Gắn cờ quá tồn dòng hàng: ' . ($wpdb->last_error ?: 'lỗi DB'), ['status' => 500]);
                }
                $n++;
            }
            $ok = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$t} (kind, pg_id, doc_code, ledger_id, sku, warehouse, qty_sold, qty_available, stock_after, status, detected_at)
                 VALUES (%s, %s, %s, %d, %s, %s, %f, %f, %f, 'pending', %s)",
                self::KIND, (string) $pg_id, substr($code, 0, 64), $sale, substr($g['sku'], 0, 100), substr($g['label'], 0, 64), $o['sold'], $o['available'], $o['after'], $now
            ));
            if ($ok === false) {
                return new WP_Error('tgs_mirror_db', 'Ghi hàng chờ xem quá tồn: ' . ($wpdb->last_error ?: 'lỗi DB'), ['status' => 500]);
            }
        }
        if ($sale) {
            $err = self::flag_sale($sale, count($over), $now);
            if (is_wp_error($err)) return $err;
        }
        if ($fresh) {
            error_log(sprintf('[tgs_acc_bh10_oversold] site %d phiếu %s pg:%s: %d mã hàng quá tồn website (%s) — vẫn ghi, vào hàng chờ xem',
                $blog, $code, (string) $pg_id, count($over), implode(', ', array_map(static function ($o, $k) use ($groups) {
                    return $groups[$k]['sku'] . ($groups[$k]['label'] !== '' ? '@' . $groups[$k]['label'] : '');
                }, $over, array_keys($over)))));
        }
        return $n;
    }

    /** Gắn `oversold` vào meta của phiếu bán (local_ledger_meta), giữ phần còn lại của meta. */
    private static function flag_sale($sale_id, $lines, $now)
    {
        global $wpdb;
        $mt = $wpdb->prefix . 'local_ledger_meta';
        $meta_id = (int) $wpdb->get_var($wpdb->prepare("SELECT local_ledger_meta_id FROM {$wpdb->prefix}local_ledger WHERE local_ledger_id = %d", (int) $sale_id));
        if ($meta_id <= 0) return true;
        $v = json_decode((string) $wpdb->get_var($wpdb->prepare("SELECT local_ledger_meta_value FROM {$mt} WHERE local_ledger_meta_id = %d", $meta_id)), true);
        $v = is_array($v) ? $v : [];
        $v['oversold'] = ['code' => self::KIND, 'lines' => (int) $lines, 'at' => (string) ($v['oversold']['at'] ?? $now)];
        if ($wpdb->update($mt, ['local_ledger_meta_value' => wp_json_encode($v, JSON_UNESCAPED_UNICODE)], ['local_ledger_meta_id' => $meta_id]) === false) {
            return new WP_Error('tgs_mirror_db', 'Gắn cờ quá tồn phiếu bán: ' . ($wpdb->last_error ?: 'lỗi DB'), ['status' => 500]);
        }
        return true;
    }

    private static function key($sku, $warehouse)
    {
        return strtoupper($sku) . '|' . strtoupper($warehouse);
    }

    /** Kho của shop theo tgs_pos (null = shop một kho / không biết → cả shop). Có đường lùi khi tgs_pos tắt. */
    private static function warehouse_scope($blog)
    {
        if (class_exists('TGS_POS_Doc_Lap_Rest') && method_exists('TGS_POS_Doc_Lap_Rest', 'warehouse_scope')) {
            $w = TGS_POS_Doc_Lap_Rest::warehouse_scope($blog);
            return is_array($w) && !empty($w['sale']) ? $w : null;
        }
        return null;
    }

    /**
     * Kho tính tồn của một dòng: ['sale' | 'gift' | 'zone', nhãn kho hiển thị].
     * Shop một kho (scope null): cả shop — nhãn = mã kho của dòng nếu có. Shop nhiều kho: dòng không kho / kho bán → tồn bán; kho quà → tồn quà;
     * kho khác → đúng kho đó.
     */
    private static function scope_of($zone, $scope)
    {
        $zone = trim((string) $zone);
        if (!$scope) {
            return ['sale', $zone];
        }
        if ($zone === '' || strcasecmp($zone, (string) $scope['sale']) === 0) {
            return ['sale', (string) $scope['sale']];
        }
        if (!empty($scope['gift']) && strcasecmp($zone, (string) $scope['gift']) === 0) {
            return ['gift', (string) $scope['gift']];
        }
        return ['zone', $zone];
    }

    /** Tồn website của mã hàng sau khi ghi phiếu (đã trừ phiếu này). */
    public static function stock_after($sku, $scope, $zone, $blog)
    {
        if ($scope !== 'zone' && class_exists('TGS_POS_Doc_Lap_Rest') && method_exists('TGS_POS_Doc_Lap_Rest', 'stock_rows')) {
            $rows = TGS_POS_Doc_Lap_Rest::stock_rows([(string) $sku], (int) $blog, $scope === 'gift' ? 'gift' : 'sale');
            foreach ((array) $rows as $r) {
                if (is_array($r) && (string) ($r['sku'] ?? '') === (string) $sku) return (float) ($r['available'] ?? 0);
            }
        }
        return self::ledger_stock((string) $sku, $scope === 'zone' ? (string) $zone : '');
    }

    /** Tồn theo sổ (phiếu đã duyệt loại 1 / 2 / 3 / 21 — cùng công thức tgs_pos), lọc đúng kho nếu có. Đường lùi khi tgs_pos tắt. */
    private static function ledger_stock($sku, $zone)
    {
        global $wpdb;
        $p = $wpdb->prefix;
        $zone_sql = $zone !== '' ? $wpdb->prepare(' AND li.local_ledger_item_warehouse_zone = %s', $zone) : '';
        return (float) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(CASE WHEN li.local_ledger_item_type = 1 THEN li.quantity WHEN li.local_ledger_item_type = 2 THEN -li.quantity
                                      WHEN li.local_ledger_item_type = 3 THEN li.quantity WHEN li.local_ledger_item_type = 21 THEN li.quantity ELSE 0 END), 0)
               FROM {$p}local_ledger_item li INNER JOIN {$p}local_ledger l ON l.local_ledger_id = li.local_ledger_id
              WHERE l.local_ledger_approver_status = 1 AND (li.is_deleted = 0 OR li.is_deleted IS NULL) AND (l.is_deleted = 0 OR l.is_deleted IS NULL)
                AND li.local_ledger_item_type IN (1, 2, 3, 21) AND li.local_product_sku = %s{$zone_sql}", $sku
        ));
    }

    /** Số dòng chờ xem (pending) của một phiếu — cho tóm tắt quét BH10. */
    public static function pending_of($blog_id, $pg_id)
    {
        global $wpdb;
        $t = $wpdb->get_blog_prefix((int) $blog_id) . self::TABLE;
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) !== $t) return 0;
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE kind = %s AND pg_id = %s AND status = 'pending'", self::KIND, (string) $pg_id));
    }
}
