# Tạo website WordPress mới

Trang: `site_create.php` (menu 4.22). Đăng nhập bằng `VPS_DNS_TOOL_PASSWORD`.

## Cách dùng

1. Nhập tên miền, **mỗi dòng một website**, tối đa 50 dòng. Tên trùng được bỏ.
2. Nhập mật khẩu quản trị, dùng chung cho mọi website trong danh sách.
3. Bấm **Kiểm tra**. Bước này chỉ đọc. Tên miền lỗi bị bỏ qua và có lý do riêng, các tên còn lại vẫn tạo được.
4. Bấm **Tạo website**. Trang hiện tên miền, tài khoản và mật khẩu của từng website để sao chép.

Các website được tạo lần lượt. Cả danh sách đặt trên cùng một VPS trống nhiều nhất. Một website lỗi không làm dừng các website sau. Giữ trang mở đến khi xong.

Mỗi website có tài khoản quản trị riêng, tự tạo, dạng `admin_` cộng 6 ký tự ngẫu nhiên. Mật khẩu dài 8 đến 72 ký tự, không dấu tiếng Việt, không có khoảng trắng, dấu nháy hoặc dấu `\`.

## Các bước

| Bước | Việc | Dừng khi |
|---|---|---|
| Kiểm tra active | Tên miền phải active trên Cloudflare, SSL ở chế độ Full hoặc Full (strict) | Chưa active: trang hiện nameserver cần đổi |
| Tìm VPS | Đọc mọi VPS trong `vps.json`, chọn máy còn nhiều ổ đĩa trống nhất | Tên miền đã có trên một VPS, hoặc DNS đang trỏ nơi khác |
| Tạo website | Tải WordPress, tạo site và database trên aaPanel, cài WordPress, đặt mật khẩu | aaPanel, nginx hoặc WP-CLI báo lỗi |
| SSL | Chứng chỉ Cloudflare Origin, lưu qua aaPanel, bật Force HTTPS | Trang không trả 200 trên VPS |
| DNS | Tạo bản ghi A có bật proxy | Đã có DNS khác |
| Thử từ Internet | Chờ trang trả HTTP 200, tối đa khoảng 5 phút | Cloudflare chưa cấp xong chứng chỉ |

## VPS bị loại khi

- Ổ đĩa còn dưới 5 GB hoặc RAM còn dưới 700 MB.
- Tải trung bình 5 phút vượt 1,2 lần số nhân CPU.
- Không có PHP 8.1 trở lên, MySQL, WP-CLI, hoặc cấu hình nginx đang lỗi.

VPS không kết nối được cũng bị bỏ qua và hiện trong bảng "Các VPS đã kiểm tra". Công cụ không biết tên miền đã có trên những VPS đó hay chưa.

## Khi lỗi giữa chừng

- Bấm **Tạo website** lần nữa để làm tiếp, chỉ các website chưa xong được chạy. Trong 24 giờ, website công cụ vừa tạo được nhận ra và không bị tạo lại; tài khoản đó được đặt lại theo mật khẩu đang nhập.
- Nếu trang báo site đang dở dang: xóa site trong aaPanel, kèm thư mục và database, rồi chạy lại.

## Giới hạn

- Chỉ cấu hình tên miền đã nhập, không tự thêm `www`.
- Email quản trị là `admin@` cộng tên miền. Hãy đổi trong WordPress để dùng được chức năng quên mật khẩu.
- Chỉ bản băm của mật khẩu được gửi lên VPS. Trang không lưu mật khẩu, hãy sao chép trước khi đóng.

## File

- `site_create.php`: trang và các bước.
- `SiteCreator.php`: script chạy trên VPS, điều kiện chọn VPS.
- `SiteCloner301.php`, `SiteCloneCloudflare.php`: dùng chung phần SSL và Cloudflare.
- `tests/SiteCreatorTest.php`
