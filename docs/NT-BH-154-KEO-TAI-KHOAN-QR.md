# NT-BH-154 — Kéo tài khoản nhận tiền QR máy bán từ kế toán

<!-- [2027-01-03 Võ Hoàng] NT-BH-154 — tài liệu kéo tài khoản nhận QR theo chi nhánh (đóng góp) -->

Phiếu: open-ketoan `docs/nghiem-thu/ban-hang/NT-BH-154-tai-khoan-nhan-qr-theo-chi-nhanh.md` (chốt theo đề xuất, Hoàng đồng ý 03/01/2027 — đợt 2 rà soát cài đặt wp-admin, QR tối giản).

## 1. Luồng

1. Kế toán khai tài khoản nhận QR **một lần** ở DM09 Tài khoản ngân hàng: chi nhánh, BIN VietQR, bật "Dùng cho QR máy bán". Mỗi chi nhánh tối đa một tài khoản. Tài khoản không gắn chi nhánh = dùng chung.
2. Cầu nối kéo về bảng mạng `{base_prefix}tgs_acc_md_bank_account`, **một dòng / shop** (`source_code` = blog id, `branch_code` = chi nhánh của shop). Khoá theo blog vì ở mô hình bizcity mỗi blog là một tenant, hai tenant có thể trùng mã chi nhánh (P-0).
3. Máy bán (tgs_pos) đọc `TGS_Acc_Qr_Account_Sync::for_blog($blog)` để sinh VietQR. Chưa có dòng thì dùng nguồn cũ.

Thu ngân và quản lý shop không cài gì.

## 2. Gọi kế toán

- `GET /api/v1/bank-accounts/pos-qr?branchCode=<chi nhánh>` → `{ branchCode, account: { code, bankName, bin, accountNo, holder, currency, scope } | null }`.
- Gọi bằng **vé thu ngân** của chính shop (cùng đường G6b, `TGS_Acc_Ketoan_Session::call`), thu hẹp về `['pos:sell']`, phiên gắn chi nhánh của shop. **Không** dùng hay mở rộng khoá website.
- Thu ngân nào: người vừa mở máy bán ở shop (bộ lọc `tgs_pos_react_ticket_perms` ghi nhớ blog → người dùng, site option `tgs_acc_qr_pull_user`). Shop chưa ai mở máy bán kể từ khi bật ⇒ trạng thái `no_user`, máy bán vẫn dùng nguồn cũ.
- Lịch: cùng cron kéo danh mục (`TGS_Acc_Catalog_Sync::CRON`, 5 phút), ưu tiên 25.

## 3. Ghi bảng

| Kết quả kế toán | Trạng thái | Bảng |
|---|---|---|
| tài khoản mới | `insert` | thêm dòng v1 |
| giống bản đang có | `same` | chỉ cập nhật `pulled_at` |
| khác | `update` | phiên bản + 1 |
| `account: null` (kế toán gỡ cờ) | `delete` | xoá mềm ⇒ máy bán lùi nguồn cũ |
| khai lại như cũ sau khi gỡ | `restore` | bỏ xoá mềm |
| khuôn sai (BIN không 6 số, tiền khác VND, sai chi nhánh…) | `shape` | không đụng |
| lỗi mạng / vé / 404 | `error` | không đụng, lượt sau thử lại |
| shop chưa có mã chi nhánh | `no_branch` | không gọi |

Mọi thay đổi ghi `tgs_acc_md_history` (kind = `bank_account`).

**Chữ ký.** Plugin TTCK cố ý khoá tài khoản nhận vào tệp để ai sửa được CSDL cũng không đổi được tiền chảy về đâu. Bảng mới bù lại bằng cột `sig` = HMAC-SHA256(blog | chi nhánh | BIN | số TK | chủ TK), khoá suy từ muối trong wp-config. Sửa thẳng CSDL mà không ký lại ⇒ `for_blog` trả null ⇒ máy bán dùng nguồn cũ; lượt kéo sau ghi lại đúng bản kế toán. Đổi muối wp-config ⇒ chữ ký cũ hỏng đến lượt kéo kế tiếp (tối đa 5 phút, trong lúc đó dùng nguồn cũ).

## 4. Lệnh

```sh
wp tgs-acc qr-account            # xem bảng (số tài khoản che, chỉ hiện 4 số cuối) + kết quả lượt gần nhất
wp tgs-acc qr-account pull       # kéo ngay mọi shop
wp tgs-acc qr-account pull --shop=2
```

## 5. Đường lùi

- Tắt khẩn: `define('TGS_ACC_PULL_QR_ACCOUNT', false);` trong wp-config — ngừng kéo; dòng đã kéo vẫn còn.
- Máy bán bỏ nguồn mới: xem tgs_pos `docs/QR-TU-SINH-THEO-KE-TOAN.md` (`TGS_POS_QR_SOURCE = 'file'`).
- Tắt cầu nối: không ai ghi bảng; tgs_pos kiểm `class_exists` nên lùi về nguồn cũ (P-0 ý 4).

## 6. Kiểm

`tests/qr-account-sync-wp-test.php` (WordPress multisite tạm, kế toán giả): 28 ca.
