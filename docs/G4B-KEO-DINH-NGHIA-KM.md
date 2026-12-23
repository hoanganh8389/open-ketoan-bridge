# G4b — Kéo định nghĩa KM BH18, hạn mức, kênh bán, hình thức thanh toán về bảng WP

<!-- [2026-12-23 Nguyễn Văn Thủy] G4b — tài liệu kéo dữ liệu chủ bán hàng (đóng góp) -->

Kế hoạch: open-pos `docs/view-framework/KE-HOACH-DOC-LAP-KE-TOAN.md` §5 dòng G4 (phần b). Chốt của anh Hoàng ngày 23/12/2026: "Làm, bảng đích mới".

## 1. Phạm vi

- Chỉ **kéo về và lưu**. POS chưa đọc các bảng này, G7 mới dùng. Luồng bán không đổi.
- Bảng **mới**, cấp mạng (`{base_prefix}`), có phiên bản. **Không** dùng `wp_global_selling_policy*` của plugin cũ.
- Mọi bảng có: `source` (= `ketoan`), `source_code` (mã gốc), `version`, `content_hash`, `payload` (JSON đã chuẩn hoá), `is_deleted`, `deleted_at`, `created_at`, `updated_at`, `pulled_at`. Khoá duy nhất: (`source`, `source_code`).
- Bảng được tạo bằng `dbDelta`. Chạy lại không mất dữ liệu (option `tgs_acc_md_db`).
- Mọi lần thêm, đổi, xoá mềm hoặc khôi phục đều ghi một dòng vào `tgs_acc_md_history`, giữ nguyên bản cũ.

Mã nguồn: `includes/class-tgs-acc-masterdata-sync.php` (`TGS_Acc_Masterdata_Sync`).

## 2. Nguồn API (đọc mã nguồn open-ketoan, nhánh dev `892e5f443`, chưa gọi thật)

| Loại | Endpoint | Quyền | Khuôn trả về (trong `data`) | Bảng WP |
|---|---|---|---|---|
| Định nghĩa KM (BH18) | `GET /api/v1/policies?domain=sale` (`core.policy.list`) | `catalog:read` | `{asOf, etag, items:[{policyKey, policyId, version, ruleContract, ownerModule, store, scope{branchCodes, channels}, effectiveFrom, effectiveTo, contentHash, params, problem?}]}` | `tgs_acc_md_promotion` |
| Hạn mức (BH12, từng cửa hàng) | `GET /api/v1/sale-programs` | preHandler `catalog:read`; route-guards còn ghi `ban-hang:sales-program-read` (**UNKNOWN**, xem §6) | `[{code, name, programKind, mode, sku, …, validFrom, validTo, isActive, state, version, contentHash, quotas:[{branchCode, quotaQty, usedQty, remaining}], …, policyRef}]` | `tgs_acc_md_quota` (mỗi chương trình × cửa hàng một dòng) |
| Kênh bán | `GET /api/v1/m/pos/channels` (`pos.channel.list`) | `catalog:read` | `{defaultCode, items:[{code, name, kind online/offline, sortOrder, active, used, seeded, updatedAt, updatedByName}]}` | `tgs_acc_md_channel` |
| Hình thức thanh toán | `GET /api/v1/posting/payment-methods` (packages/kernel `posting-config.routes.ts`) | đọc | `[{code, name, accountCode, bankAccountCode, isReceivable, isActive, note, sortOrder, discountRate, partnerCode}]` (kế toán không có phiên bản) | `tgs_acc_md_payment_method` |

Bridge đọc lớp bọc `{ok, data}` qua `TGS_Acc_Api_Client::get()` như mọi lượt kéo khác.

## 3. Ánh xạ trường BH18 → bảng WP

### 3.1 `tgs_acc_md_promotion` (một dòng cho mỗi `policyKey`)

| Trường kế toán | Cột WP | Ghi chú |
|---|---|---|
| `policyKey` | `source_code` | bắt buộc, tối đa 128 ký tự |
| `version` | `version` | lấy đúng số phiên bản của kế toán, phải là số nguyên ≥ 1 |
| `policyId` | `policy_id` | |
| `ruleContract` | `rule_contract` | ví dụ `sale.promo.price_lines@2`, `buy_x_get_y@2`, `order_gift@2`, `pool_combo@2`; bắt buộc |
| `contentHash` | `upstream_hash` | băm của kế toán; `content_hash` là băm WP tự tính trên `payload` |
| `effectiveFrom` / `effectiveTo` | `effective_from` / `effective_to` | ngày `YYYY-MM-DD`; `effectiveTo` để null nghĩa là không hạn; ngày kết thúc trước ngày bắt đầu là hỏng |
| `scope.branchCodes` | `branch_codes` (JSON) | |
| `scope.channels` | `channels` (JSON) | |
| `params`, `ownerModule`, `store` và các trường trên | `payload` (JSON) | `params` phải là object hoặc mảng. Có `problem` (kế toán báo không đúng khuôn) thì là hỏng |

### 3.2 `tgs_acc_md_quota` (`source_code` = `<mã CT>|<mã cửa hàng>`)

| Trường kế toán | Cột WP |
|---|---|
| `code` | `program_code` |
| `quotas[].branchCode` | `branch_code` |
| `quotas[].quotaQty` | `quota_qty` (0 đến 1e9) |
| `quotas[].usedQty` | `used_qty` (≥ 0) |
| `version` | `program_version` |
| `validFrom` / `validTo` | `valid_from` / `valid_to` (bắt buộc) |
| `isActive` | `program_active` |

`version` của dòng là phiên bản WP, tự tăng khi hạn mức, ngày, trạng thái hoặc bản chương trình đổi. `used_qty` là số vận hành nên được cập nhật mà **không** lên phiên bản.

### 3.3 `tgs_acc_md_channel` (`source_code` = `code`, tối đa 32 ký tự)

| Trường kế toán | Cột WP |
|---|---|
| `name` | `name` |
| `kind` | `channel_kind` (chỉ `online` / `offline`) |
| `sortOrder` | `sort_order` |
| `active` | `is_active` |
| `code === defaultCode` | `is_default` |
| `updatedAt` | `source_updated_at` |

Phiên bản WP tự tăng khi nội dung đổi.

### 3.4 `tgs_acc_md_payment_method` (`source_code` = `code`)

| Trường kế toán | Cột WP |
|---|---|
| `name` | `name` |
| `accountCode` | `account_code` |
| `isReceivable` | `is_receivable` |
| `isActive` | `is_active` |
| `sortOrder` | `sort_order` |
| `discountRate` | `discount_rate` (0 đến 100 hoặc null) |
| `bankAccountCode`, `note`, `partnerCode` | `payload` |

Phiên bản WP tự tăng khi nội dung đổi.

## 4. Luật ghi và cổng kiểm (`TGS_Acc_Master_Gate`)

| Tình huống | Xử lý |
|---|---|
| Mục mới, hợp lệ | Thêm dòng, lịch sử `insert`. |
| Cùng băm | Không ghi gì. Kéo lại bao nhiêu lần cũng vậy. Chính sách: `etag` không đổi thì bỏ qua cả loại; `--full` bỏ qua etag. |
| Nội dung đổi | KM lấy `version` của kế toán; loại khác thì phiên bản WP cộng 1. Cập nhật dòng, lịch sử `update`. |
| KM phiên bản **lùi** | Giữ bản cũ, đưa vào hàng chờ `version-back` (duyệt được). |
| KM **cùng phiên bản khác nội dung** | Giữ bản cũ, đưa vào hàng chờ `version-reuse` (duyệt được). |
| Định nghĩa hỏng (thiếu mã, khuôn sai, số ngoài khoảng, ngày sai, `problem`) | Giữ bản cũ, đưa vào hàng chờ `def-invalid`. Không duyệt được: sửa ở kế toán rồi kéo lại, hoặc bấm Bỏ qua. Mục hỏng vẫn tính là "còn ở kế toán" nên không bị xoá mềm. |
| Mục không còn trong danh sách kế toán | Xoá mềm (`is_deleted = 1`, `deleted_at`), lịch sử `delete`. Quay lại với cùng nội dung thì khôi phục (lịch sử `restore`). |
| Một lượt làm biến mất ≥ ngưỡng "tắt bán hàng loạt" (màn Cổng kiểm, mặc định 50) | Không xoá. Mỗi mục vào hàng chờ `mass-delete` (duyệt = xoá mềm). |
| API một loại lỗi, hoặc khuôn sai hẳn (không phải danh sách) | Bỏ qua loại đó, bảng giữ nguyên, ghi lỗi vào `tgs_acc_md_state`. Các loại khác vẫn chạy. |

- Các dòng chờ hiện trong tab **Cổng kiểm dữ liệu chủ** (cột "Mã hàng" là mã định nghĩa, cột "Trường" là `definition`) và trong `wp tgs-acc hold list`.
- Duyệt và Bỏ qua dùng cùng AJAX hoặc CLI như G4a. Chỉ quản trị mạng được làm.
- Khi cổng tắt (`strict` = tắt), các luật trên chỉ ghi nhật ký và vẫn ghi đè như trước.
- Duyệt từ hàng chờ ghi thẳng vào dòng đích. Lần duyệt này **không** thêm dòng vào `tgs_acc_md_history`; nhật ký duyệt nằm ở hàng chờ (ai duyệt, lúc nào).

## 5. Lịch, công tắc, tắt bridge

- **Lịch**: gắn vào cron kéo danh mục sẵn có `tgs_acc_catalog_sync` (5 phút), ưu tiên 20, tức chạy sau lượt kéo danh mục. Không tạo cron mới. Cron đó chỉ được đặt lịch khi kéo danh mục đang bật.
- **Công tắc**: ô "Kéo định nghĩa KM (BH18), hạn mức, kênh bán, hình thức TT…" ở tab Cổng kiểm, mặc định **bật**. Hằng `TGS_ACC_PULL_MASTERDATA` trong wp-config thắng option. Tắt thì lịch không gọi kế toán.
- **Chạy tay**: `wp tgs-acc masterdata [--dry] [--full] [--kinds=promotion,quota,channel,payment_method]`.
- **Tắt bridge**: không ai ghi các bảng này. tsm và open-pos không đọc `tgs_acc_md_*` (đã grep `tgs_pos`, `tgs_shop_management`: 0 chỗ), nên bán hàng và nhập tay vẫn chạy (P-0 ý 4). Test `master-gate-bridge-off-wp-test.php` có kiểm thêm điểm này.

## 6. UNKNOWN (chưa kiểm được từ mã nguồn, cần thử với kế toán thật)

1. **Khoá API của bridge có đọc được `/sale-programs` không.** preHandler cần `catalog:read`, nhưng bảng route-guards còn ghi `ban-hang:sales-program-read`. Nếu bị từ chối, loại `quota` báo lỗi (`http_403`…) và bảng giữ nguyên; các loại khác không ảnh hưởng.
2. **Phạm vi tenant.** Bảng là cấp mạng (một bộ cho cả mạng). Khi chạy chế độ mỗi blog một khoá (per-blog key), cron chạy ở blog nào thì đọc của tenant đó. Nếu các blog nối vào các tenant khác nhau, định nghĩa sẽ ghi đè lẫn nhau. Với TGS (một tenant) thì không vấn đề gì.
3. **KM hết hạn hoặc chưa tới hạn.** `core.policy.list` chỉ trả các phiên bản phủ ngày `at` (mặc định hôm nay). KM hết hạn vì thế biến mất khỏi danh sách và bị **xoá mềm**; KM tương lai chưa về. Xem câu chốt 1.
4. **Lớp bọc** `{ok, data}` và `etag` của `/policies` lấy theo mã nguồn, chưa gọi thật.

## 7. Câu cần chốt

1. KM hết hạn: để xoá mềm như hiện nay, hay gọi thêm `at` (ví dụ +30 ngày) để kéo trước KM sắp chạy?
2. Kéo danh mục tắt nhưng vẫn muốn kéo định nghĩa KM: có cần cron riêng không? Hiện tại thì không có.
3. Kênh `used` / `seeded` và `updatedByName`: chưa lưu cột riêng, chỉ lưu `updatedAt`. G7 có cần không?

## 8. Test

`tests/masterdata-sync-wp-test.php` dùng client kế toán giả trả đúng khuôn ở §2. Test chạy trên bản sao WP thử riêng (MariaDB riêng, không phải CSDL site) và tự dọn bảng / option.

- Kết quả: **40/40**.
- Các ca kiểm:
  - tạo bảng;
  - ghi mới;
  - idempotent (etag, `--full`);
  - đổi phiên bản kèm lịch sử;
  - `used_qty` đổi không lên phiên bản;
  - xoá mềm và khôi phục;
  - dữ liệu hỏng vào hàng chờ, giữ bản cũ, không duyệt được;
  - phiên bản lùi / cùng bản: chờ duyệt, duyệt ghi, bỏ qua giữ nguyên;
  - biến mất hàng loạt;
  - API lỗi / khuôn sai;
  - chạy thử;
  - công tắc tắt / bật;
  - cron;
  - migration chạy lại.
- Chạy lại toàn bộ test G4a trên cây G4b:

| Test | Kết quả |
|---|---|
| master-gate (strict) | 73/73 |
| log | 28/28 |
| locked | 5/5 |
| bridge-off | 5/5 |
| catalog-source | 2/2 |
| switch | 3 sai cũ, giống main |
| 18 test thuần | đạt |
