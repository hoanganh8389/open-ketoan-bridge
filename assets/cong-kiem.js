/**
 * [2026-12-23 Nguyễn Văn Thủy] G4a — tab "Cổng kiểm dữ liệu chủ" của trang Cổng kế toán: ngưỡng cổng (lưu option mạng) + hàng chờ
 * duyệt / bỏ qua. Chỉ quản trị mạng (PHP mới in tab + nạp tệp này). AJAX: tgs_acc_gate_settings(_save), tgs_acc_hold_list|approve|ignore.
 */
(function () {
    'use strict';
    var R = window.TaccRunner;
    var app = document.getElementById('taccApp');
    var panel = app && app.querySelector('[data-panel="gate"]');
    if (!R || !panel) { return; }
    var $ = function (sel) { return panel.querySelector(sel); };
    var esc = R.esc;
    var LABEL = {
        strict: 'Bật cổng (tắt = chỉ ghi nhật ký, vẫn ghi đè như trước)',
        price_mode: 'Cách bắt giá đổi bất thường',
        price_jump_pct: 'Ngưỡng đổi giá (%)',
        mass_stop_sale: 'Ngưỡng tắt bán hàng loạt (số mã / trang kéo)',
        tax_change_hold: 'Đổi thuế đã khai phải duyệt',
        tax_fill_empty: 'Điền thuế kế toán cho mã WP chưa khai thuế (cả mã mới)',
        // [2026-12-23 Nguyễn Văn Thủy] G2 — phiếu BH10 kế toán lập ở shop ghi gốc ở POS: vượt ngưỡng thì vào chờ xem, chưa trừ tồn
        ledger_window_days: 'Phiếu BH10: cũ hơn quá số ngày này → chờ xem',
        ledger_future_days: 'Phiếu BH10: ngày sau hôm nay quá số ngày này → chờ xem',
        ledger_max_total: 'Phiếu BH10: tổng tiền trên mức này (đồng) → chờ xem',
        pull_masterdata: 'Kéo định nghĩa KM (BH18), hạn mức, kênh bán, hình thức TT về bảng WP (theo lịch kéo danh mục)',
        promo_lookahead_days: 'Kéo trước KM sắp chạy (số ngày, 0 = chỉ KM hiệu lực hôm nay)'
    };
    var RULE = {
        'price-range': 'Giá hỏng (âm / quá 10 tỷ / không phải số)', 'price-not-integer': 'Giá có số lẻ', 'price-to-zero': 'Giá về 0',
        'price-jump': 'Giá đổi quá ngưỡng', 'tax-rate-not-allowed': 'Thuế ngoài 0-5-8-10', 'tax-change': 'Đổi thuế đã khai',
        'unit-empty': 'ĐVT rỗng', 'unit-ratio': 'Tỉ lệ ĐVT hỏng', 'mass-stop-sale': 'Tắt bán hàng loạt',
        'def-invalid': 'Định nghĩa hỏng', 'version-back': 'Phiên bản lùi', 'version-reuse': 'Cùng bản khác nội dung', 'mass-delete': 'Xoá hàng loạt'
    };
    var ST = { pending: 'Đang chờ', approved: 'Đã duyệt', ignored: 'Đã bỏ qua', superseded: 'Bị thay', logged: 'Chỉ ghi nhật ký' };
    // [2026-12-30] lý do tự đóng (cột close_reason) — trùng TGS_Acc_Master_Gate::close_reason_text
    var WHY = { 'same-as-current': 'Tự đóng: kế toán trả về đúng giá trị đang dùng', 'passed-rule': 'Tự đóng: giá trị mới qua luật, đã ghi', replaced: 'Bị thay: kế toán gửi giá trị khác' };
    var state = null;
    var note = function (id, msg, bad) { var el = $(id); el.textContent = msg || ''; el.style.color = bad ? '#b91c1c' : ''; };
    var show = function (v) { return v === null || v === undefined ? '—' : esc(typeof v === 'object' ? JSON.stringify(v) : String(v)); };

    function field(k) {
        var v = state.values[k], lock = state.locked[k], dis = lock ? ' disabled' : '';
        var lim = state.limits[k];
        var hint = lock ? '<small>Đang bị khoá bởi wp-config (' + esc(lock) + ') — sửa ở đó.</small>' : (lim ? '<small>Từ ' + lim[0] + ' đến ' + lim[1] + '.</small>' : '');
        if (k === 'price_mode') {
            return '<label>' + LABEL[k] + '<select data-k="' + k + '"' + dis + '><option value="pct"' + (v === 'pct' ? ' selected' : '') + '>Theo % (ô dưới)</option><option value="x10"' + (v === 'x10' ? ' selected' : '') + '>Chỉ ×10 / ÷10 trở lên</option></select>' + hint + '</label>';
        }
        if (typeof v === 'boolean') {
            return '<label class="tacc-check"><input type="checkbox" data-k="' + k + '"' + (v ? ' checked' : '') + dis + '> ' + LABEL[k] + hint + '</label>';
        }
        return '<label>' + LABEL[k] + '<input type="number" data-k="' + k + '" value="' + esc(String(v)) + '"' + (lim ? ' min="' + lim[0] + '" max="' + lim[1] + '"' : '') + dis + '>' + hint + '</label>';
    }

    function render() {
        $('#taccGateForm').innerHTML = Object.keys(LABEL).map(field).join('');
        $('#taccHoldCount').textContent = state.pending ? state.pending + ' đang chờ' : '';
        var log = state.log || [];
        $('#taccGateLog').innerHTML = log.length ? '<thead><tr><th>Lúc</th><th>Người đổi</th><th>Đổi</th></tr></thead><tbody>' + log.map(function (r) {
            return '<tr><td>' + esc(r.at) + '</td><td>' + esc(r.user || ('#' + r.user_id)) + '</td><td>' + Object.keys(r.changed).map(function (k) {
                return esc(LABEL[k] || k) + ': ' + show(r.changed[k][0]) + ' → ' + show(r.changed[k][1]);
            }).join('<br>') + '</td></tr>';
        }).join('') + '</tbody>' : '<tr><td class="tacc-muted">Chưa đổi lần nào.</td></tr>';
    }

    function loadSettings() {
        return R.post('tgs_acc_gate_settings', {}).then(function (d) { state = d; render(); }).catch(function (e) { note('#taccGateNote', e.message, true); });
    }

    $('#taccGateSave').addEventListener('click', function () {
        if (!state) { return; }
        var data = {};
        Array.prototype.forEach.call(panel.querySelectorAll('#taccGateForm [data-k]'), function (el) {
            if (el.disabled) { return; }
            data[el.dataset.k] = el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value;
        });
        note('#taccGateNote', 'Đang lưu…');
        R.post('tgs_acc_gate_settings_save', data).then(function (d) { note('#taccGateNote', d.message); return loadSettings(); })
            .catch(function (e) { note('#taccGateNote', e.message, true); });
    });

    function loadHold() {
        note('#taccHoldNote', 'Đang tải…');
        return R.post('tgs_acc_hold_list', { status: $('#taccHoldStatus').value, limit: 200 }).then(function (d) {
            note('#taccHoldNote', '');
            $('#taccHoldCount').textContent = d.pending ? d.pending + ' đang chờ' : '';
            var rows = d.rows || [];
            $('#taccHoldTable').innerHTML = rows.length ? '<thead><tr><th>#</th><th>Mã hàng</th><th>Trường</th><th>Luật</th><th>Đang có</th><th>Kế toán gửi</th><th class="r">Lần thấy</th><th>Lần cuối</th><th>Trạng thái</th><th></th></tr></thead><tbody>' + rows.map(function (r) {
                var act = r.status === 'pending'
                    ? (r.approvable ? '<button type="button" class="tacc-btn" data-act="approve">Duyệt</button> ' : '<span class="tacc-muted">Dữ liệu hỏng — sửa ở kế toán</span> ')
                      + '<button type="button" class="tacc-btn ghost" data-act="ignore">Bỏ qua</button>'
                    : '';
                return '<tr data-id="' + r.id + '"><td>' + r.id + '</td><td><b>' + esc(r.sku) + '</b><br><small class="tacc-muted">' + esc(r.ref_key) + '</small></td><td>' + esc(r.field) + '</td><td>' + esc(RULE[r.rule] || r.rule)
                    + '</td><td>' + show(r.old_value) + '</td><td>' + show(r.new_value) + '</td><td class="r">' + r.seen_count + '</td><td>' + esc(r.last_seen_at || '') + '</td><td>' + esc(r.close_reason && WHY[r.close_reason] ? WHY[r.close_reason] : (ST[r.status] || r.status)) + '</td><td>' + act + '</td></tr>';
            }).join('') + '</tbody>' : '<tr><td class="tacc-muted">Không có dòng nào.</td></tr>';
        }).catch(function (e) { note('#taccHoldNote', e.message, true); });
    }

    $('#taccHoldReload').addEventListener('click', loadHold);
    $('#taccHoldStatus').addEventListener('change', loadHold);
    $('#taccHoldTable').addEventListener('click', function (ev) {
        var b = ev.target.closest('button[data-act]');
        var tr = ev.target.closest('tr[data-id]');
        if (!b || !tr) { return; }
        var act = b.dataset.act;
        if (act === 'approve' && !window.confirm('Ghi giá trị kế toán gửi vào bảng mạng?')) { return; }
        b.disabled = true;
        R.post(act === 'approve' ? 'tgs_acc_hold_approve' : 'tgs_acc_hold_ignore', { id: tr.dataset.id })
            .then(function () { return loadHold(); })
            .catch(function (e) { b.disabled = false; note('#taccHoldNote', e.message, true); });
    });

    var loaded = false;
    function maybeLoad() { if (!loaded && !panel.hidden) { loaded = true; loadSettings(); loadHold(); } }
    var btn = app.querySelector('.tacc-tabs button[data-tab="gate"]');
    if (btn) { btn.addEventListener('click', function () { setTimeout(maybeLoad, 0); }); }
    maybeLoad();
}());
