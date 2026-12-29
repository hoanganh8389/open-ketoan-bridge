<?php
/**
 * PHÁT HÀNH HOÁ ĐƠN ĐIỆN TỬ PHIẾU BÁN KẾ TOÁN LẬP (BH10) — open-ketoan NT-BH-130 P3 (chốt 16/12: "nút Phát hành ở BH10, website phát hành bản sao,
 * báo số về phiếu"). Cùng khuôn hoá đơn chờ của máy bán (tgs_pos TGS_POS_Ketoan_Events::einvoice_requested, NT-BH-110):
 *
 *   phieu-ban.einvoice.requested { docId, docNo, branchCode, version, buyer?, excludedLineKeys[] }
 *     → bản sao phiếu ở local_ledger (khoá pg:<docId>, vai trò 'sale', phải đã ghi tới bản số ≥ data.version; chưa → 409 để Core phát lại)
 *     → đã có hoá đơn thì chỉ báo lại số; chưa thì TGS_Viettel_Invoice_Pos_Service::issue (người mua = data.buyer, rỗng = khách lẻ)
 *     → báo kết quả POST /api/v1/m/phieu-ban/docs/{docId}/einvoice-result { version, ok, invoiceNo?, message? }.
 *   Lỗi mạng / plugin chưa sẵn → 503 (Core phát lại; phát hành lại an toàn vì đã có hoá đơn thì chỉ báo số). 409 details.stale → bỏ qua.
 *
 * @package tgs_accounting_bridge
 */
// [2026-12-17 12:30 PM Võ Hoàng] NGHIEM-THU — NT-BH-130 P3: website phát hành hoá đơn phiếu bán BH10 (đóng góp)

if (!defined('ABSPATH')) {
    exit;
}

final class TGS_Acc_Einvoice_BH10
{
    /** @return array|WP_Error */
    public static function process(array $data, $blog_id)
    {
        $doc_id = (string) ($data['docId'] ?? '');
        $version = (int) ($data['version'] ?? 0);
        if (!preg_match('/^[0-9a-f-]{8,64}$/i', $doc_id) || $version <= 0) {
            return new WP_Error('tgs_ketoan_bad_body', 'Sự kiện phát hành hoá đơn phiếu bán thiếu docId / version', ['status' => 422]);
        }
        global $wpdb;
        TGS_Acc_Site::switch_to((int) $blog_id);
        $lock = 'tgs_acc_einv_bh10_' . md5($blog_id . ':' . $doc_id);
        try {
            if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, 10)) !== 1) {
                return new WP_Error('tgs_ketoan_einvoice_busy', 'Phiếu đang được phát hành ở một yêu cầu khác — phát lại sau', ['status' => 409]);
            }
            try {
                $res = self::issue_locked($doc_id, $version, $data);
            } finally {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        } finally {
            TGS_Acc_Site::restore();
        }
        if (is_wp_error($res)) return $res;
        return $res + ['blog_id' => (int) $blog_id];
    }

    /** Chạy trong blog của shop, đã giữ khoá phiếu. @return array|WP_Error */
    private static function issue_locked($doc_id, $version, array $data)
    {
        global $wpdb;
        $state = $wpdb->prefix . 'tgs_pos_mirror';
        $rows = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $state)) === $state
            ? (array) $wpdb->get_results($wpdb->prepare("SELECT role, ledger_id, version FROM {$state} WHERE pg_id = %s", $doc_id))
            : [];
        $sale = 0;
        $mirror_version = 0;
        foreach ($rows as $r) {
            if ((string) $r->role === 'sale') $sale = (int) $r->ledger_id;
            $mirror_version = max($mirror_version, (int) $r->version);
        }
        $no = (string) ($data['docNo'] ?? $doc_id);
        if ($sale <= 0 || $mirror_version < $version) {
            return new WP_Error('tgs_ketoan_mirror_not_ready', sprintf(
                'Bản sao phiếu %s chưa tới bản số %d (website đang có %s) — chờ phieu-ban.doc.recorded rồi phát lại',
                $no, $version, $sale > 0 ? 'bản ' . $mirror_version : 'chưa có'
            ), ['status' => 409]);
        }
        $deleted = (int) $wpdb->get_var($wpdb->prepare("SELECT is_deleted FROM {$wpdb->prefix}local_ledger WHERE local_ledger_id = %d", $sale));
        if ($deleted) {
            return self::report($doc_id, $version, ['ok' => false, 'message' => 'Phiếu ' . $no . ' đã huỷ ở website — không phát hành hoá đơn.']);
        }
        $issued = self::issued_no($sale);
        if ($issued !== '') {
            return self::report($doc_id, $version, ['ok' => true, 'invoiceNo' => $issued]);
        }
        if (!class_exists('TGS_Viettel_Invoice_Pos_Service') || !method_exists('TGS_Viettel_Invoice_Pos_Service', 'issue')) {
            return self::report($doc_id, $version, ['ok' => false, 'message' => 'Website chưa bật plugin hoá đơn điện tử Viettel (tgs-viettel-invoice) — chưa phát hành được.']);
        }
        // Lõi Viettel đòi người dùng máy bán: chạy dưới tên người ghi bản sao, không có thì quản trị shop.
        $prev_user = get_current_user_id();
        $actor = self::actor($sale);
        if ($actor <= 0) {
            return self::report($doc_id, $version, ['ok' => false, 'message' => 'Website không có người dùng nào của cửa hàng để phát hành hoá đơn.']);
        }
        wp_set_current_user($actor);
        try {
            $opts = ['customer_override' => self::buyer((array) ($data['buyer'] ?? [])), 'excluded_item_ids' => [], 'force_under24' => true];
            $res = TGS_Viettel_Invoice_Pos_Service::issue($sale, $opts);
            if (is_wp_error($res) && !empty(((array) $res->get_error_data())['details']['requires_retry']) && method_exists('TGS_Viettel_Invoice_Pos_Service', 'retry')) {
                $res = TGS_Viettel_Invoice_Pos_Service::retry($sale, ['customer_override' => $opts['customer_override'], 'excluded_item_ids' => []]);
            }
            if (!is_wp_error($res) && self::issued_no($sale) === '' && method_exists('TGS_Viettel_Invoice_Pos_Service', 'recover_invoice_no')) {
                TGS_Viettel_Invoice_Pos_Service::recover_invoice_no($sale);
            }
        } finally {
            wp_set_current_user($prev_user);
        }
        if (is_wp_error($res)) {
            if ($res->get_error_code() !== 'tgs_viettel_invoice_failed') {
                return new WP_Error($res->get_error_code(), $res->get_error_message(), ['status' => 503]);
            }
            return self::report($doc_id, $version, ['ok' => false, 'message' => $res->get_error_message()]);
        }
        if (!empty($res['nothing_to_send'])) {
            return self::report($doc_id, $version, ['ok' => false, 'message' => (string) ($res['message'] ?? 'Phiếu không có dòng nào phải gửi thuế — không phát hành hoá đơn.')]);
        }
        $no_hd = self::issued_no($sale) ?: (string) ($res['invoice_no'] ?? '');
        if ($no_hd === '') {
            return new WP_Error('tgs_ketoan_einvoice_no_number', 'Đã phát hành nhưng Viettel chưa trả số hoá đơn — phát lại sau để báo số', ['status' => 503]);
        }
        return self::report($doc_id, $version, ['ok' => true, 'invoiceNo' => $no_hd]);
    }

    /** Số hoá đơn đã phát hành của bản sao phiếu ('' = chưa). Đọc qua cổng hoá đơn của tgs_pos nếu có, không thì bảng của plugin Viettel. */
    private static function issued_no($sale_ledger_id)
    {
        if (class_exists('TGS_POS_Einvoice_Gateway') && method_exists('TGS_POS_Einvoice_Gateway', 'sale_invoice')) {
            $inv = TGS_POS_Einvoice_Gateway::sale_invoice((int) $sale_ledger_id);
            return $inv && $inv['invoiceNo'] !== '' && ($inv['issued'] || $inv['state'] === 'done') ? (string) $inv['invoiceNo'] : '';
        }
        return '';
    }

    /** Người mua kế toán khai (domain/nguoi-mua.ts) → customer_override của plugin; rỗng = khách lẻ như ở quầy. */
    private static function buyer(array $b)
    {
        $out = [];
        $name = trim((string) ($b['name'] ?? ''));
        $company = trim((string) ($b['companyName'] ?? ''));
        $tax = trim((string) ($b['taxCode'] ?? ''));
        if ($name !== '') $out['customer_name'] = $name;
        if ($tax !== '') {
            $out['customer_tax_code'] = $tax;
            $out['customer_company_name'] = $company !== '' ? $company : $name;
            if ($name === '') $out['customer_name'] = $out['customer_company_name'];
        } elseif ($company !== '') {
            $out['customer_company_name'] = $company;
        }
        foreach (['address' => 'customer_address', 'phone' => 'customer_phone', 'email' => 'customer_email'] as $k => $f) {
            if (trim((string) ($b[$k] ?? '')) !== '') $out[$f] = trim((string) $b[$k]);
        }
        return $out;
    }

    /** Người chạy lõi Viettel: người ghi bản sao (còn thuộc shop), không thì quản trị shop, không nữa thì quản trị mạng. */
    private static function actor($sale_ledger_id)
    {
        global $wpdb;
        $blog = get_current_blog_id();
        $uid = (int) $wpdb->get_var($wpdb->prepare("SELECT user_id FROM {$wpdb->prefix}local_ledger WHERE local_ledger_id = %d", (int) $sale_ledger_id));
        if ($uid > 0 && get_userdata($uid) && (!is_multisite() || is_user_member_of_blog($uid, $blog))) return $uid;
        $admins = get_users(['blog_id' => $blog, 'role' => 'administrator', 'fields' => 'ID', 'number' => 1, 'orderby' => 'ID']);
        if ($admins) return (int) $admins[0];
        if (is_multisite()) {
            foreach (get_super_admins() as $login) {
                $u = get_user_by('login', $login);
                if ($u) return (int) $u->ID;
            }
        }
        return 0;
    }

    /** Báo kết quả về open-ketoan. Lỗi mạng → 503 (Core phát lại). 409 details.stale → bỏ qua (đã có yêu cầu mới hơn). @return array|WP_Error */
    private static function report($doc_id, $version, array $result)
    {
        $client = method_exists('TGS_Acc_Api_Client', 'for_blog') ? TGS_Acc_Api_Client::for_blog(get_current_blog_id()) : new TGS_Acc_Api_Client();
        $body = ['version' => (int) $version, 'ok' => !empty($result['ok'])];
        if (!empty($result['ok'])) $body['invoiceNo'] = substr((string) $result['invoiceNo'], 0, 64);
        else $body['message'] = mb_substr((string) ($result['message'] ?? 'Website báo lỗi phát hành'), 0, 1000);
        $res = $client->post_json('/api/v1/m/phieu-ban/docs/' . rawurlencode($doc_id) . '/einvoice-result', $body);
        $what = !empty($result['ok']) ? 'đã phát hành số ' . $body['invoiceNo'] : 'lỗi phát hành: ' . $body['message'];
        if (is_wp_error($res)) {
            $err = (array) $res->get_error_data();
            if ((int) ($err['status'] ?? 0) === 409 && strpos($res->get_error_message(), '"stale":true') !== false) {
                error_log('[open-ketoan-bridge] NT-BH-130 bỏ kết quả cũ phiếu ' . $doc_id . ' bản ' . $version . ': ' . $res->get_error_message());
                return ['status' => 'skipped', 'reason' => 'Kế toán đã có yêu cầu phát hành mới hơn — bỏ kết quả bản ' . $version . ' (' . $what . ')'];
            }
            return new WP_Error('tgs_ketoan_einvoice_report', 'Chưa báo được kết quả phát hành (' . $what . ') về phần mềm kế toán: ' . $res->get_error_message(), ['status' => 503]);
        }
        return ['status' => 'applied', 'reason' => 'Phiếu ' . $doc_id . ' ' . $what];
    }
}
