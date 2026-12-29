# G4a — Cổng kiểm dữ liệu chủ + đếm lệch thuế

Kế hoạch: open-pos `docs/view-framework/KE-HOACH-DOC-LAP-KE-TOAN.md` §5 dòng G4, §6 (rủi ro thuế lệch, kế toán đẩy dữ liệu độc), §10 điểm 7.
Phạm vi G4a: đếm lại lệch thuế, cổng kiểm + hàng chờ duyệt ở bridge. **Chưa làm G4b** (kéo định nghĩa KM BH18, hạn mức, kênh bán, hình thức TT, xem §5).
Ngày: 23/12/2026. Trạng thái: commit cục bộ, chưa đẩy.

## 1. Đếm lệch thuế (449 hay 1.021?)

### Định nghĩa "lệch"

Một mã **lệch thuế** khi có ở cả hai bên (bảng mạng `global_product_name` còn hiệu lực, và luồng mặt hàng của kế toán) mà **mã thuế đã chuẩn hoá khác nhau**. Chuẩn hoá: `KCT` (cờ không chịu thuế) / `0` / `5` / `8` / `10` / `lạ` (số ngoài tập) / `-` (chưa khai). Chia bốn nhóm:

| Nhóm | Nghĩa |
|---|---|
| `khac-muc` | hai bên đều khai, khác mức (vd WP 8, kế toán 5; WP 8, kế toán KCT) |
| `wp-chua-khai` | WP để trống, kế toán đã khai |
| `ketoan-chua-khai` | kế toán để trống, WP đã khai |
| `muc-la` | một bên có mức ngoài {KCT, 0, 5, 8, 10} |

Đếm bằng lệnh mới, **chỉ đọc** cả hai bên: `wp tgs-acc tax-diff` (hoặc `--format=json`). Điều kiện bật `SYNC_TAX` (Q5): `LỆCH 0`.

### Hai con số cũ đến từ đâu

| Số | Ngày | Nguồn | Phạm vi | Ghi chú |
|---|---|---|---|---|
| **449** | 22/10/2026 | chú thích ở `TGS_Acc_Catalog_Sync::SYNC_TAX` (có từ bản đưa vào git đầu tiên) | mã có ở luồng mặt hàng kế toán × bảng mạng lúc đó | ví dụ "quà tặng Q… bên này 0 %, bên kế toán 10 %". **Script đếm không còn** trong repo — không tái lập được số này (UNKNOWN). |
| **1.021** | 29/10/2026 | open-pos `docs/ke-hoach-react-api/15-doi-chieu-du-lieu-ke-toan.md` §6, dữ liệu `react/scripts/data/doi-chieu-ketoan-wp.json` | 7.532 mã **có giá** ở WP; WP đọc từ một bản dump cũ, kế toán đọc thẳng DB | WP lúc đó ghi 8 % cho mọi mã có giá; kế toán khai 5 % (962), 10 % (58), 0 % (1) |

**Vì sao khác nhau:** hai lần đếm dùng **hai ảnh chụp WP khác nhau** (22/10: bảng đang chạy, quà Q ở 0 %; 29/10: bản dump cũ, mọi mã có giá ở 8 %) và **hai phạm vi khác nhau** (mọi mã ở luồng kế toán vs chỉ mã có giá). Không có định nghĩa chung, không có lệnh đếm lại được → số không so được với nhau.

### Đếm lại hôm nay (23/12/2026)

Chạy **chỉ SELECT** trên CSDL WP của site Local `thegioisua` (đang chạy, MySQL cổng 10007 — đây là bản sao dev trên máy, không phải dữ liệu thật). Kế toán: Docker đang tắt, **không bật**; các bản sao lưu `ketoan-saoluu/*.dump` (15/12) chỉ là tenant thử 20 mặt hàng → **không có nguồn kế toán thật để so hôm nay**.

| Kiểm | Kết quả |
|---|---|
| 1.021 mã của D19, so thuế WP hôm nay với thuế kế toán ngày 29/10 | **1.020 khớp hẳn** (962 → 5 %, 58 → 10 %); **1 mã** WP ghi 0 % + cờ KCT trong khi tệp 29/10 ghi kế toán 0 — theo định nghĩa trên là lệch `0 → KCT` nếu kế toán đúng là 0 % (tệp cũ có thể đã gộp KCT vào 0: cần xem). Phía WP đã sửa theo kế toán (đúng D19). Ngoài 1.021 mã, so với bản dump 29/10 chỉ có thêm 1 mã đổi 0 → 8 % |
| Phân bố thuế WP (7.967 mã còn hiệu lực) | 8 %: 6.605 · 5 %: 962 · 10 %: 58 · KCT: 1 · **chưa khai: 341** |
| 341 mã chưa khai | tạo từ 27/11 đến 21/12 — là mã **bridge kéo từ kế toán về**; vì `SYNC_TAX` tắt nên bridge không bao giờ ghi thuế cho mã mới → mỗi mã mới kéo về đều "chưa khai" bên WP. 312 / 341 mã có giá bán |
| Quà `Q…` | 4 mã, WP ghi 8 % (chú thích 449 nói kế toán ghi 10 % cho quà) — cần đối chiếu: `Q00690016`, `Q00690017`, `Q00690018`, `Q00690020` (quà Abbott). **Chỉ liệt kê, không sửa** (anh Hoàng chốt 23/12) |
| Mã KCT | `161469001` (Rong biển GIM BAB GIM): WP 0 % + cờ KCT, tệp 29/10 ghi kế toán 0. **Chỉ liệt kê, không sửa** |

**Kết luận:**
- Lệch kiểu D19 (WP 8 % hết, kế toán khai khác) **đã hết** ở bản WP local.
- Lệch **hiện tại so với kế toán thật = UNKNOWN** (không đọc được kế toán khi Docker tắt). Cận dưới nhìn từ phía WP: **341 mã WP chưa khai** (nhóm `wp-chua-khai` nếu kế toán đã khai) + 1 mã KCT/0 + 4 mã quà Q cần xem.
- Lệch **tăng theo thời gian** vì `SYNC_TAX` tắt: mã mới kéo về không có thuế bên WP. Tắt cổng ghi thuế lâu ngày thì lệch không về 0 được.
- Việc tiếp: bật kế toán, chạy `wp tgs-acc tax-diff` trên bản dữ liệu thật (UAT), xử lý từng nhóm, chạy lại tới `LỆCH 0`, rồi mới bật `SYNC_TAX` (cổng thuế §2 đã sẵn).

## 2. Cổng kiểm dữ liệu chủ (bridge → bảng tsm)

Mã: `includes/class-tgs-acc-master-gate.php` (luật + hàng chờ), gọi từ `TGS_Acc_Catalog_Sync::apply_products / apply_prices / tax_into`.
Trước khi ghi đè giá / thuế / ĐVT / trạng thái bán, giá trị **đổi** đi qua luật. Không đạt → **không ghi đè, giữ bản cũ**, ghi một dòng vào hàng chờ `{base_prefix}tgs_acc_master_hold`. Nhật ký lượt kéo (`notes`, `held`) chỉ ghi mã hàng, trường, luật — không ghi giá trị.

| Luật | Khi nào | Duyệt được? |
|---|---|---|
| `price-range` | giá không phải số, âm, > 10 tỷ (trùng `MAX_VND` của G1) | Không — sửa ở kế toán, chỉ Bỏ qua |
| `price-not-integer` | giá có số lẻ (đồng nguyên, như G1) | Không |
| `price-to-zero` | giá đang > 0 về 0 / bỏ trống | Có |
| `price-jump` | giá đổi quá **±50 %** (bắt cả ×100 / ÷100) | Có |
| `tax-rate-not-allowed` | thuế ngoài {0, 5, 8, 10} (null = chưa khai thì được) — trùng `ALLOWED_TAX_RATES` của G1 | Không |
| `tax-change` | đổi thuế suất đã khai (gồm khai → bỏ khai) | Có |
| `unit-empty` | ĐVT gốc rỗng / một dòng Bảng gốc rỗng (mã đang có: giữ ĐVT + Bảng gốc cũ; mã mới: không xuống bán) | Không |
| `unit-ratio` | tỉ lệ quy đổi không phải số dương hữu hạn | Không |
| `mass-stop-sale` | một trang kéo về tắt bán (ngừng / chỉ nhập) **≥ 50 mã** đang bán | Có (từng mã) |

**Ngưỡng có màn cài đặt** (anh Hoàng chốt 23/12): trang Cổng kế toán → tab **"Cổng kiểm dữ liệu chủ"** (chỉ quản trị mạng). Lưu ở site option mạng `tgs_acc_master_gate_settings`, có nonce, kiểm khoảng; mỗi lần đổi ghi nhật ký (ai, lúc nào, cũ → mới; giữ 100 lần gần nhất, option `tgs_acc_master_gate_settings_log`). Đổi có hiệu lực từ lượt kéo kế (đọc lại mỗi lần, không đệm).

| Ô | Mặc định | Khoảng | Hằng wp-config (thắng option; màn hiện "khoá bởi wp-config") |
|---|---|---|---|
| Bật cổng | bật | – | `TGS_ACC_STRICT_MASTER` |
| Cách bắt giá đổi bất thường | theo % | `pct` / `x10` (chỉ ×10 / ÷10 trở lên) | `TGS_ACC_MASTER_PRICE_MODE` |
| Ngưỡng đổi giá | 50 % | 5–500 % | `TGS_ACC_MASTER_PRICE_JUMP_PCT` |
| Ngưỡng tắt bán hàng loạt | 50 mã / trang | 1–100.000 | `TGS_ACC_MASTER_MASS_STOP_SALE` |
| Đổi thuế đã khai phải duyệt | bật | – | `TGS_ACC_MASTER_TAX_CHANGE_HOLD` |
| Điền thuế cho mã WP chưa khai | **bật** | – | `TGS_ACC_MASTER_TAX_FILL_EMPTY` |

**Vì sao ngưỡng KHÔNG đặt ở open-ketoan:** cổng dùng để chống chính dữ liệu kế toán sai hoặc kế toán bị chiếm quyền. Nếu ngưỡng nằm ở kế toán, kẻ chiếm được kế toán nới ngưỡng rồi đẩy giá 0 / thuế lạ qua cổng. Ngưỡng vì vậy chỉ ở WP, chỉ quản trị mạng đổi.

**Điền thuế cho mã WP chưa khai** (anh Hoàng chốt 23/12, ô mặc định bật): `SYNC_TAX` chung vẫn tắt, nhưng mã WP đang trống thuế (không số, không cờ KCT) — gồm mã mới kéo về sau này — lấy thuế suất kế toán, vẫn qua cổng (thuế ngoài {0,5,8,10} → hàng chờ, không ghi). Mã đã khai không đụng. Nhắm tới 341 mã chưa khai ở §1. **Sau khi bật trên UAT phải chạy `wp tgs-acc tax-diff`** để xem nhóm `wp-chua-khai` về 0 và nhóm còn lại.

**Thuế:** cổng thuế viết sẵn + có test, nhưng `SYNC_TAX` **vẫn tắt** (Q5).

**Hàng chờ:** một dòng cho mỗi (mã, trường, giá trị mới) — kéo lại cùng phiên bản không thêm dòng, chỉ tăng `seen_count`. Giá trị bất thường khác → dòng cũ `superseded`, dòng mới `pending`. Kế toán gửi lại giá trị hợp lệ → dòng chờ tự `superseded`. Dòng đã **Bỏ qua** giữ `ignored`, kế toán gửi lại đúng giá trị đó vẫn không ghi. Bảng tạo bằng `dbDelta` lúc kích hoạt / `admin_init` / lần giữ đầu tiên — chạy lại không mất dữ liệu.

**Xem / duyệt / bỏ qua** (quyền: quản trị mạng — bảng danh mục là của cả mạng, như nút kéo danh mục):
- WP-CLI: `wp tgs-acc hold list [--status=pending|approved|ignored|superseded|logged|all] [--format=json]`, `wp tgs-acc hold approve <id>`, `wp tgs-acc hold ignore <id>`.
- AJAX (nonce `tgs_acc_bridge` + quyền): `tgs_acc_hold_list`, `tgs_acc_hold_approve`, `tgs_acc_hold_ignore`.
- REST chỉ đọc: `GET /wp-json/tgs-acc/v1/master-hold?status=pending`.
- Màn: cùng tab "Cổng kiểm dữ liệu chủ" có bảng hàng chờ (lọc theo trạng thái, nút Duyệt / Bỏ qua; dòng dữ liệu hỏng chỉ có Bỏ qua). JS `assets/cong-kiem.js`, dùng lại AJAX trên.
- Duyệt xong phát sự kiện `tgs_acc_hold_approved` với: mã dòng chờ, loại, mã, trường, luật, bảng, người duyệt, lúc duyệt, giá trị **cũ** (đúng các cột sắp ghi, đọc trước khi ghi) → **mới**. Dòng chờ vẫn giữ `decided_by` / `decided_at`. G4b nghe sự kiện này để ghi thêm vào bảng lịch sử `tgs_acc_md_history` (chốt 23/12, câu 3).

**Công tắc lùi nhanh:** bỏ ô "Bật cổng" trên màn, hoặc `define('TGS_ACC_STRICT_MASTER', false);` → cổng chỉ ghi nhật ký (dòng `logged`), vẫn ghi đè như trước G4a.

**P-0 ý 4:** cổng chỉ ở bridge. Tắt bridge → không có cổng, tsm nhập tay như cũ (test `master-gate-bridge-off-wp-test.php`).

## 3. Test

Chạy trên WP multisite thử (bản sao riêng của môi trường `pos-ci-…`, MariaDB tạm cổng riêng; dump trước/sau chỉ khác transient + AUTO_INCREMENT):

| Lệnh | Kết quả |
|---|---|
| `wp eval-file tests/master-gate-wp-test.php` (cổng bật; gồm lưu ngưỡng, ngưỡng có hiệu lực lượt kéo kế, chế độ ×10, điền thuế mã trống, AJAX cài đặt, màn, sự kiện duyệt) | ĐẠT 75/75 |
| `wp --exec="define('TGS_ACC_STRICT_MASTER', false);" eval-file tests/master-gate-wp-test.php` | ĐẠT 28/28 |
| `wp --exec="define('TGS_ACC_MASTER_PRICE_JUMP_PCT', 30); define('TGS_ACC_MASTER_TAX_FILL_EMPTY', false);" eval-file tests/master-gate-locked-wp-test.php` (wp-config thắng) | ĐẠT 5/5 |
| `wp --skip-plugins=open-ketoan-bridge eval-file tests/master-gate-bridge-off-wp-test.php` | ĐẠT 4/4 |
| sự kiện duyệt `tgs_acc_hold_approved` (strict) | đủ mã dòng chờ / người / lúc / cũ → mới; bỏ qua, duyệt hỏng, duyệt lại không phát |
| `wp tgs-acc hold list / approve / ignore` (tay) | đúng: duyệt dòng hỏng bị từ chối, duyệt dòng đổi bất thường ghi, bỏ qua không ghi |
| `tests/switch-wp-test.php` (hồi quy kéo danh mục) | 43 đạt / 3 sai — **giống hệt main** trên cùng môi trường (3 ca cần dữ liệu giá mà môi trường thử không có) |
| Các test thuần `tests/*-test.php` | đạt hết (i3 / pause-cli / sc2 / trace cần `sys_temp_dir` ghi được) |

## 4. Đã chốt (anh Hoàng, 23/12/2026)

1. Ngưỡng: có màn cài đặt (option mạng), hằng wp-config thắng — §2.
2. Người duyệt: chỉ quản trị mạng.
3. 341 mã chưa khai: bật kéo thuế riêng cho mã chưa khai (ô "Điền thuế cho mã WP chưa khai", mặc định bật).
4. 4 mã quà Q + 1 mã KCT: chỉ liệt kê (§1), không sửa.

Còn để anh xem khi thử: mặc định 50 % / 50 mã có hợp không (đổi được ngay trên màn).

## 5. Khảo sát cho G4b (chưa làm)

Bridge **đang kéo về và ghi vào bảng WP:** mặt hàng, ĐVT + tỉ lệ, bảng giá, gán bảng giá chi nhánh, giá theo ĐVT, nhóm hàng (chỉ thêm), sữa < 24 tháng, xoá mềm (`TGS_Acc_Catalog_Sync`); kho (`TGS_Acc_Warehouse_Sync`, DM12); nhà cung cấp (`TGS_Acc_Supplier_Sync`); phiếu bán BH10 qua sự kiện (`TGS_Acc_Ketoan_Events` → `TGS_Acc_Trade_Mapper`).
**Chỉ đọc để hiện / ánh xạ (bản nhớ option 10 phút, không ghi bảng tsm):** lý do, hình thức thanh toán, loại thuế, chi nhánh, kho (`TGS_Acc_Lists`, `TGS_Acc_Code_Map`).
**Chưa kéo:** định nghĩa chương trình KM BH18 (POS gọi thẳng Core `policies/evaluate`), hạn mức KM, kênh bán (khai ở kế toán NT-BH-031, chưa có bảng WP), hình thức TT như dữ liệu chủ có phiên bản. Bảng `wp_global_selling_policy*` của plugin cũ còn trong CSDL nhưng plugin đã tắt (chốt CTKM đợt E) — G4b cần chốt bảng đích mới hay dùng lại.
