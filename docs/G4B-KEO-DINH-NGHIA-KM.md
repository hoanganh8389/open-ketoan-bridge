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
| Định nghĩa KM (BH18) | `GET /api/v1/policies?domain=sale` (`core.policy.list`), gọi **2 lần**: không `at` (hôm nay) và `at=<hôm nay + N ngày>` (§4a) | `catalog:read` | `{asOf, etag, items:[{policyKey, policyId, version, ruleContract, ownerModule, store, scope{branchCodes, channels}, effectiveFrom, effectiveTo, contentHash, params, problem?}]}` | `tgs_acc_md_promotion` |
| Hạn mức (BH12, từng cửa hàng) | `GET /api/v1/sale-programs` | preHandler `catalog:read`; route-guards còn ghi `ban-hang:sales-program-read` (**UNKNOWN**, xem §6) | `[{code, name, programKind, mode, sku, …, validFrom, validTo, isActive, state, version, contentHash, quotas:[{branchCode, quotaQty, usedQty, remaining}], …, policyRef}]` | `tgs_acc_md_quota` (mỗi chương trình × cửa hàng một dòng) |
| Kênh bán | `GET /api/v1/m/pos/channels` (`pos.channel.list`) | `catalog:read` | `{defaultCode, items:[{code, name, kind online/offline, sortOrder, active, used, seeded, updatedAt, updatedByName}]}` | `tgs_acc_md_channel` |
| Cài đặt bán hàng BH17 (§3.5) | `GET /api/v1/tenant` (mã tenant), `GET /api/v1/m/pos/sale-settings` (403 / 404 → lùi `GET /api/v1/m/pos/admin/settings`), `GET /api/v1/m/pos/gift-warehouse?branch=` | tenant: đăng nhập là đọc được; sale-settings: `pos:settings-read` (đề xuất, chưa lên kế toán); admin/settings: `pos:report` (**UNKNOWN**, §6); gift-warehouse: `catalog:read` | xem §3.5 | `tgs_acc_md_sale_setting` |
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
| (chỉ có ở mốc kéo trước, chưa có hôm nay) | `upcoming` | 1 = KM sắp chạy; tới ngày → 0, không lên phiên bản (§4a) |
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
| `used` | `used` |
| `seeded` | `seeded` |
| `updatedByName` | `updated_by_name` |
| `updatedAt` | `source_updated_at` |

Phiên bản WP tự tăng khi tên / loại / thứ tự / đang dùng / mặc định đổi. `used`, `seeded`, `updated_by_name`, `source_updated_at` là cột riêng (chốt 23/12, câu 4), cập nhật mỗi lượt kéo mà **không** lên phiên bản và không ghi lịch sử.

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

### 3.5 `tgs_acc_md_sale_setting` — cài đặt bán hàng BH17 (chốt 23/12: mọi cài đặt ở open-ketoan, website chỉ đọc)

Nguồn đọc trong mã nguồn open-ketoan, nhánh `origin/dev` `f2a9b3d18`, chỉ đọc:

- `GET /api/v1/tenant` (`apps/api/src/modules/system/system.routes.ts:116-122`, `requireAuthenticated`) trả `data.code`. Đây là mã tenant, ghi vào cột `tenant_ref`.
- `GET /api/v1/m/pos/sale-settings` (lệnh hẹp `pos.settings.read`, quyền `pos:settings-read` trong phạm vi khoá `documents:write` — **đề xuất 23/12, chưa có trên kế toán**, đường và tên quyền có thể đổi khi chốt) trả `{values, keys}` cùng khuôn với admin/settings nhưng chỉ các khoá an toàn. Bridge gọi đường này trước.
- `GET /api/v1/m/pos/admin/settings` (`modules/pos/api/actions/admin-settings.ts:6-12`, quyền `pos:report`) trả `{values: posSettings, keys: POS_SETTING_KEYS}`. Bridge chỉ gọi khi lệnh hẹp trả **403 hoặc 404** (kế toán chưa lên bản mới / khoá chưa có quyền hẹp); lỗi khác (500, mạng) thì không lùi, giữ bản cũ. Kết quả lượt kéo ghi `settings_via` = `sale-settings` hoặc `admin/settings`.
  - Khuôn `values` lấy theo `modules/pos/api/settings.ts:14-50` (các khoá `bizcity.pos.*`), `:71-91` (mặc định) và `:110-157` (chuẩn hoá).
  - Các trường liên quan: `returnDays`, `returnDaysByShop` (`"<shop>=<ngày>"`), `returnCrossShop`, `returnCrossShopOffShops`, `feature*`, `giftWarehouses`…
- `GET /api/v1/m/pos/gift-warehouse?branch=` (`modules/pos/api/actions/gift-warehouse-get.ts:12-26`, quyền `catalog:read`) trả `{branch, saleWarehouse, giftWarehouse|null, issue|null}`, tức kho bán và kho quà (KKM) của cửa hàng.
- Endpoint ứng viên `GET /api/v1/m/pos/bootstrap` (`modules/pos/api/actions/bootstrap-get.ts:28-29`) có sẵn `returnPolicy` (`:49`, `:105-108`), `features` (`:72`, `:122`) và `warehouses` (`:58`, `:115`). **Không dùng**, vì:
  - nó cần quyền `pos:sell` (quyền bán hàng tại quầy);
  - nó trả theo người đăng nhập (`user`, `manualPromo`), không phải dữ liệu chủ;
  - khoá API của bridge không nên có quyền bán.

Mỗi tenant có các dòng sau (`source_code` có tiền tố mã tenant, nên khoá của tenant khác không xoá chéo dòng của nhau):

| `source_code` | `scope_type` | `branch_code` | Cột | Nguồn |
|---|---|---|---|---|
| `<tenant>\|pos` | `tenant` | `''` | `return_days` ← `values.returnDays`; `return_cross_shop` ← `values.returnCrossShop`; `features` (JSON `customerEdit, stockOthers, manualPromoAll, sellOnCredit, onlineOrders, invoiceHold, shipCollect` ← `values.feature*`); `payload.values` = **chỉ khoá an toàn**: `returnDays`, `returnDaysByShop`, `returnCrossShop`, `returnCrossShopOffShops`, `feature*` (bỏ lý do két, kho, chế độ ghi sổ, bill Z… — hai đường cho cùng một băm, đổi đường không lên phiên bản) | sale-settings, lùi admin/settings |
| `<tenant>\|gift:<chi nhánh>` | `branch` | mã chi nhánh | `sale_warehouse`, `gift_warehouse` (null = chưa khai), `gift_issue` | gift-warehouse |

- **Chính sách trả hàng theo chi nhánh**: `TGS_Acc_Masterdata_Sync::return_policy($branch, $tenant)` trả `{days, crossShop: same_shop|same_tax_code}`. Hàm tính từ dòng tenant theo đúng luật `bootstrap-get.ts:105-108`:
  - `daysOf`, `domain/returns.ts:284-293`: lấy hạn riêng của shop, không có thì lấy hạn công ty;
  - `acceptsOtherShop`, `domain/returns.ts:221-222`: theo công tắc chung, trừ các shop nằm trong danh sách không nhận.
- **Chi nhánh cần đọc** là mã chi nhánh của các blog trong mạng (`TGS_Acc_Source::branch_of_blog`); bộ lọc `tgs_acc_md_branches` đổi được danh sách này.
- **Phiên bản**: WP tự tăng khi nội dung đổi, có ghi lịch sử. Kéo lại cùng dữ liệu thì không ghi gì.
- **Cổng kiểm**: dữ liệu hỏng vào hàng chờ `def-invalid` (không duyệt được) và giữ bản cũ. Các trường hợp hỏng:
  - `returnDays` không phải số nguyên 0–60;
  - `returnCrossShop` không phải true/false;
  - danh sách `"<shop>=…"` sai khuôn;
  - công tắc tính năng không phải true/false;
  - kho bán rỗng, mã kho không phải chuỗi hoặc dài quá 32 ký tự;
  - `branch` trả về khác chi nhánh đã hỏi.
- **Lỗi từng phần**:
  - Một nhóm đọc lỗi (lệnh hẹp và admin/settings đều không đọc được, hoặc kho quà của một chi nhánh lỗi): giữ nguyên dòng của nhóm đó, không xoá mềm, CLI báo "lỗi một phần"; các nhóm khác vẫn ghi.
  - Không đọc được mã tenant: cả loại báo lỗi, bảng giữ nguyên.
  - Chi nhánh không còn trong mạng: dòng kho quà của chi nhánh đó bị xoá mềm.
- **Lịch và công tắc**: chạy chung cron kéo danh mục và chung ô "Kéo định nghĩa KM…" của G4b. CLI: `wp tgs-acc masterdata --kinds=sale_setting`.

### 3.6 Hình thức thanh toán: trước và sau G4b

- **Trước G4b**: bridge chỉ đọc `GET /api/v1/posting/payment-methods` qua `TGS_Acc_Lists::rows('payment_methods')` (`includes/class-tgs-acc-lists.php:51-53`, `:125-157`). Kết quả lưu trong site option `tgs_acc_lists_cache` 10 phút (`TTL = 600`), chỉ để hiện ở tab "Danh mục kế toán". Không có bảng, không có phiên bản, không qua cổng kiểm.
- **Sau G4b**: cùng endpoint đó được kéo theo lịch vào bảng `tgs_acc_md_payment_method` (có phiên bản, lịch sử, cổng kiểm), giống danh mục và chính sách. POS chưa đọc bảng này (G7 mới dùng).
- **Chưa thử với kế toán thật**: khuôn lấy từ mã nguồn; test dùng kế toán giả.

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
- Duyệt từ hàng chờ ghi vào dòng đích **và** thêm một dòng `tgs_acc_md_history` (chốt 23/12, câu 3): `change_type = approve`, `hold_id` (mã dòng chờ), `actor_id` / `actor_login` (ai duyệt), `created_at` (lúc duyệt), `payload = {holdId, rule, field, table, where, old, new}` (cũ → mới, đúng các cột được ghi).
  - Áp dụng cho **mọi** dòng chờ, kể cả giá / thuế / ĐVT / trạng thái bán của G4a, vì hai bên dùng chung `TGS_Acc_Master_Gate::approve()`. Với dòng G4a: `kind` = loại dòng chờ, `source_code` = mã hàng, `version` = 0.
  - Cơ chế: `approve()` (nhánh G4a) phát sự kiện `tgs_acc_hold_approved`; `TGS_Acc_Masterdata_Sync::on_approved()` nghe sự kiện đó và ghi dòng lịch sử.
  - Dòng chờ vẫn giữ `decided_by` / `decided_at`. Bỏ qua thì không ghi lịch sử.

## 4a. Kéo trước KM sắp chạy (chốt 23/12, câu 1)

- `core.policy.list` nhận tham số `at` (mã nguồn `apps/api/src/modules/system/policy.routes.ts`, input `at: YYYY-MM-DD`). Nó trả các bản chính sách phủ ngày `at`, rồi lọc theo cửa sổ thời gian trong nội dung chương trình (`coversWindow`).
- Mỗi lượt kéo gọi 2 lần: không `at` (hôm nay, theo giờ máy kế toán) và `at = hôm nay + N ngày` (theo giờ site WP).
  - N là ô "Kéo trước KM sắp chạy (số ngày)" ở tab Cổng kiểm: mặc định **30**, nhận 0–365.
  - Hằng `TGS_ACC_PROMO_LOOKAHEAD_DAYS` thắng ô trên màn. Đổi số ngày được ghi nhật ký ngưỡng.
  - N = 0 thì chỉ gọi lần hôm nay.
- Gộp hai danh sách:
  - mã có trong danh sách hôm nay lấy **bản hôm nay**;
  - mã chỉ có ở mốc trước thì thêm vào với `upcoming = 1`;
  - KM hết hạn (không có ở cả hai danh sách) bị xoá mềm;
  - KM chưa tới ngày **không** bị xoá mềm.
- Lượt gọi mốc trước lỗi, hoặc trả khuôn sai: cả loại KM báo lỗi (`ahead:<mã lỗi>`) và bảng giữ nguyên, để không xoá mềm nhầm KM sắp chạy.
- etag lưu là `etag hôm nay | etag mốc trước`; cả hai không đổi thì bỏ qua lượt đó.
- Giới hạn: một mã đang chạy hôm nay mà có bản mới hiệu lực trong 30 ngày tới thì bảng vẫn giữ bản hôm nay (mỗi mã chỉ một dòng). Bản mới về khi tới ngày.

## 5. Lịch, công tắc, tắt bridge

- **Lịch** (chốt 23/12, câu 2: giữ chung): gắn vào cron kéo danh mục sẵn có `tgs_acc_catalog_sync` (5 phút), ưu tiên 20, tức chạy sau lượt kéo danh mục. Không tạo cron mới. Tắt kéo danh mục thì lượt kéo KM theo lịch cũng dừng; vẫn chạy tay được bằng CLI.
- **Công tắc**: ô "Kéo định nghĩa KM (BH18), hạn mức, kênh bán, hình thức TT…" ở tab Cổng kiểm, mặc định **bật**. Hằng `TGS_ACC_PULL_MASTERDATA` trong wp-config thắng option. Tắt thì lịch không gọi kế toán.
- **Chạy tay**: `wp tgs-acc masterdata [--dry] [--full] [--kinds=promotion,quota,channel,payment_method]`.
- **Tắt bridge**: không ai ghi các bảng này. tsm và open-pos không đọc `tgs_acc_md_*` (đã grep `tgs_pos`, `tgs_shop_management`: 0 chỗ), nên bán hàng và nhập tay vẫn chạy (P-0 ý 4). Test `master-gate-bridge-off-wp-test.php` có kiểm thêm điểm này.

## 6. UNKNOWN (chưa kiểm được từ mã nguồn, cần thử với kế toán thật)

1. **Khoá API của bridge có đọc được `/sale-programs` không.** preHandler cần `catalog:read`, nhưng bảng route-guards còn ghi `ban-hang:sales-program-read`. Nếu bị từ chối, loại `quota` báo lỗi (`http_403`…) và bảng giữ nguyên; các loại khác không ảnh hưởng.
2. **Phạm vi tenant.** Bảng là cấp mạng (một bộ cho cả mạng). Khi chạy chế độ mỗi blog một khoá (per-blog key), cron chạy ở blog nào thì đọc của tenant đó. Nếu các blog nối vào các tenant khác nhau, định nghĩa sẽ ghi đè lẫn nhau. Với TGS (một tenant) thì không vấn đề gì.
3. **Ngày "hôm nay" hai bên.** Lần gọi không `at` dùng ngày theo cài đặt của kế toán (`settingsToday`); mốc trước tính theo giờ site WP. Nếu hai múi giờ lệch nhau thì mốc trước có thể xê dịch 1 ngày, không ảnh hưởng gì đáng kể.
4. **Khoá API của bridge đọc được `admin/settings` không.** Endpoint cần quyền `pos:report`. Các phạm vi khoá API (`packages/ketoan-legacy/src/authz-ke-toan.ts:36-44`: `documents:write`, `reports:read`, `catalog:write`, `pos:online`) đều **không** có `pos:report`, nên nhiều khả năng bị từ chối (403). Khi đó dòng `<tenant>|pos` không về: hạn trả và công tắc tính năng chưa kéo được, còn kho quà vẫn kéo (`catalog:read`). Muốn kéo được thì bên kế toán phải thêm `pos:report` vào một phạm vi khoá, hoặc mở một endpoint đọc cài đặt bằng `catalog:read`; việc này không làm ở bridge. **Cập nhật 23/12:** anh Hoàng chốt thêm lệnh đọc hẹp bên kế toán (không cấp `pos:report`); bridge đã gọi `GET /api/v1/m/pos/sale-settings` trước và lùi về admin/settings khi 403 / 404. Lệnh hẹp chưa lên kế toán (đường đề xuất), nên tới lúc đó vẫn như mô tả ở đây.
5. **Công tắc BH17 cấp công ty khác** (ví dụ các công tắc tính năng ⑦ dùng cho bản ỚC) có nằm trong `bizcity.pos.*` hay không: chưa tìm thấy endpoint đọc riêng cho chúng. Hiện chỉ kéo các khoá mà `posSettings` trả về.
6. **Lớp bọc** `{ok, data}` và `etag` của `/policies` lấy theo mã nguồn, chưa gọi thật.

## 7. Đã chốt (anh Hoàng, 23/12/2026)

1. Kéo trước KM sắp chạy 30 ngày: §4a.
2. Lịch giữ chung với lịch kéo danh mục: §5.
3. Duyệt hàng chờ ghi cả dòng lịch sử, kể cả dòng giá / thuế của G4a: §4.
4. Kênh bán thêm cột `used` / `seeded` / `updated_by_name`; bảng nâng lên bản 2 bằng dbDelta, không mất dữ liệu: §3.3.

## 8. Test

`tests/masterdata-sync-wp-test.php` dùng client kế toán giả trả đúng khuôn ở §2. Test chạy trên bản sao WP thử riêng (MariaDB riêng, không phải CSDL site) và tự dọn bảng / option.

- Kết quả: **79/79** (23/12, sau khi thêm lệnh hẹp + lùi admin/settings).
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
  - migration chạy lại;
  - **câu 1**: gọi 2 lần với `at` = hôm nay + 30; KM sắp chạy vào bảng với `upcoming = 1`; mã đang chạy giữ bản hôm nay; KM hết hạn xoá mềm, KM chưa tới ngày không xoá; tới ngày thì `upcoming` về 0 mà không lên phiên bản; lượt mốc trước lỗi → bảng giữ nguyên; số ngày 7 / 0 / ngoài khoảng (422) / có nhật ký;
  - **câu 3**: duyệt `version-back` ghi dòng `approve` (mã dòng chờ, người, lúc, bản 2 → bản 1); bỏ qua không ghi; duyệt dòng chờ G4a (tắt bán trên bảng tsm) cũng ghi;
  - **cài đặt bán hàng**: thêm 1 dòng tenant + 2 dòng chi nhánh; chính sách trả hàng theo chi nhánh; idempotent; đổi phiên bản; hỏng → hàng chờ giữ bản cũ; lỗi một phần (kho quà một chi nhánh, lệnh hẹp 404 + admin/settings 403); lệnh hẹp có → không gọi admin/settings; lệnh hẹp 404 / 403 → lùi admin/settings, không lên phiên bản; lệnh hẹp 500 → không lùi; chỉ lưu khoá an toàn; lỗi mã tenant; chi nhánh rời mạng → xoá mềm; tenant khác không xoá chéo;
  - **câu 4**: kênh có cột `used` / `seeded` / `updated_by_name`; đổi thì cập nhật mà không lên phiên bản; bảng bản 1 (chưa có cột) nâng lên bản 2 không mất dòng, lượt kéo kế điền lại từ API.
- Chạy lại toàn bộ test G4a trên cây G4b:

| Test | Kết quả |
|---|---|
| master-gate (strict) | 75/75 |
| log | 28/28 |
| locked | 5/5 |
| bridge-off | 5/5 |
| catalog-source | 2/2 |
| switch | 3 sai cũ, giống main |
| 18 test thuần | đạt |
