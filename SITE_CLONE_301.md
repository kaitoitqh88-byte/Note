# Clone site + chuyển 301

Trang: `site_clone_301.php` (menu **4.21**). Chép một site WordPress sang tên miền mới, trên cùng VPS aaPanel hoặc VPS khác, sau đó chuyển 301 các tên miền cũ về site mới.

## Danh sách đầu vào

```
site-cu-1.com
site-cu-2.com
m.site-nguon.com (src)
301
m.site-moi.com
```

- `(src)` đánh dấu site nguồn. Phải có đúng một site nguồn.
- Tên miền dưới dòng `301` là site mới. Mỗi lần chỉ một site mới.
- Mọi tên miền còn lại, gồm cả site nguồn, được chuyển 301 về site mới. Tên trùng được bỏ tự động.
- Dòng không phải tên miền bị bỏ qua và được liệt kê trong kế hoạch.

## Các bước đã làm với m.ultrabet472.com → m.noktabet588.com (29/12/2026)

1. Đọc danh sách. 10 tên miền cũ đang 301 về `m.ultrabet472.com`; `m.noktabet588.com` chưa có site và DNS.
2. Tạo site, database riêng trên aaPanel của `160.25.147.35`.
3. Chép mã nguồn (bỏ các bản backup và cache), tạo `wp-config.php` với database và khóa bảo mật mới, chép database.
4. Đổi tên miền trong toàn bộ database, sitemap; chép luật rewrite và cấu hình nginx phụ.
5. Cấp chứng chỉ Cloudflare Origin, lưu SSL và bật Force HTTPS bằng chức năng của aaPanel để panel hiện đúng.
6. Tạo bản ghi A có bật proxy, thử site mới từ Internet.
7. Lưu luật cũ, đổi 301 của 11 tên miền, thử từng tên miền.

## Công cụ làm gì

| Bước | Việc | Dừng khi |
|---|---|---|
| Xem kế hoạch | Chỉ đọc VPS, DNS, luật 301 | - |
| Kiểm tra active | Tên miền mới phải active trên Cloudflare. Chưa active thì trang hiện nameserver cần đổi, nameserver hiện tại và nút **Kiểm tra lại Cloudflare** | Tên miền chưa có trong Cloudflare, chưa đổi nameserver, hoặc đang Paused |
| Clone | Các bước 2 đến 4, chạy nền trên VPS nên đóng trang vẫn chạy tiếp | Site mới đã tồn tại, nginx đang lỗi, thiếu ổ đĩa, nguồn không phải WordPress |
| Đổi mật khẩu | Chỉ chạy khi bạn nhập mật khẩu mới. Làm trước khi trỏ DNS | Không tìm thấy tài khoản quản trị |
| SSL | Bước 5. Khóa riêng chỉ nằm trên VPS. Lỗi thì trả lại cấu hình cũ | aaPanel không lưu được, trang không trả 200 |
| DNS | Tạo bản ghi A | Đã có DNS khác, SSL trên Cloudflare không phải Full hoặc Full (strict) |
| Thử site mới | Cần HTTP 200 và canonical đúng tên miền | Chưa đạt sau khoảng 2 phút |
| 301 | Đổi từng tên miền, site nguồn đổi sau cùng | Có luật chuyển hướng phức tạp, hoặc có tên miền lỗi thì không chuyển site nguồn |

Lỗi ở đâu thì dừng ở đó. Bấm **Bắt đầu** lại sẽ bỏ qua các bước đã xong. Nếu clone lỗi giữa chừng, xóa site mới trong aaPanel rồi chạy lại; công cụ không tự xóa.

## Đổi mật khẩu quản trị

Nhập mật khẩu ở ô **Mật khẩu quản trị mới cho site mới** (hiện sau khi xem kế hoạch). Xong bước này, trang hiện tên miền, tài khoản và mật khẩu, kèm nút **Sao chép**.

- Đổi cho tài khoản quản trị có ID nhỏ nhất. Tài khoản quản trị khác giữ nguyên và được liệt kê.
- Mật khẩu dài 8 đến 72 ký tự, không dấu tiếng Việt, không có khoảng trắng, dấu nháy hoặc dấu `\`.
- Mật khẩu được băm trên máy chạy công cụ; VPS chỉ nhận bản băm. Công cụ không lưu mật khẩu, tải lại trang là mất.
- Site nguồn không bị đổi. Site mới dùng chung database với site nguồn thì công cụ từ chối.
- Site mới đã clone từ trước: chạy lại cùng danh sách, các bước đã xong được bỏ qua.

## Chỉ clone code

Chọn **Chỉ clone code** trước khi bấm **Xem kế hoạch**. Công cụ clone đầy đủ như bình thường: tạo site, chép mã nguồn và database, đổi mật khẩu (nếu nhập), lưu SSL, tạo DNS, thử site mới. Chỉ bỏ bước chuyển 301.

Muốn chuyển 301 sau đó: bỏ chọn ô này rồi chạy lại cùng danh sách, các bước đã xong được bỏ qua.

## Clone sang VPS khác

Chọn VPS ở ô **VPS đặt site mới**. SSL và DNS của site mới cũng được làm trên VPS đó.

Dữ liệu đi thẳng từ VPS nguồn sang VPS đích qua SSH, không qua máy bạn:

1. VPS đích tạo một khóa SSH mới.
2. Công cụ thêm khóa đó vào `/root/.ssh/authorized_keys` của VPS nguồn, với giới hạn: chỉ từ IP của VPS đích, chỉ chạy được lệnh gửi đúng site này, hết hạn sau 6 giờ.
3. VPS đích kéo mã nguồn và database, có kiểm tra khóa máy chủ của VPS nguồn.
4. Clone xong hoặc lỗi thì khóa được gỡ ở cả hai VPS.

VPS đích cần: cùng phiên bản PHP với site nguồn, WP-CLI, đủ ổ đĩa, và kết nối được cổng SSH của VPS nguồn. Bước **Xem kế hoạch** kiểm tra các điều này.

- Hai VPS khác loại MySQL/MariaDB: collation mà VPS đích không có được đổi sang `utf8mb4_unicode_520_ci`.
- Cấu hình nginx phụ không chạy được ở VPS đích thì bị bỏ ra và ghi trong nhật ký.
- Nếu tiến trình bị tắt đột ngột, khóa tạm có thể còn trong `authorized_keys` (dòng kết thúc bằng `site-clone-301:<site mới>`). Khóa đó tự hết hạn; xóa dòng này là sạch.

## Hoàn tác

Luật cũ được lưu ở `data/site_clone_301/<mã lượt>_<site mới>.json` trước khi đổi. Nút **Hoàn tác** trả lại các luật đó, bỏ qua luật đã bị người khác sửa. Nút này chỉ dùng được khi chưa tải lại trang. Site mới và DNS của nó được giữ nguyên.

## Giới hạn

- Chỉ clone WordPress.
- Không nhập mật khẩu mới thì tài khoản quản trị WordPress giống hệt site nguồn.
- Tên miền `www` của các site cũ không được chuyển nếu luật 301 chưa bao gồm.
- Token Cloudflare (`token.txt`) cần quyền DNS, Origin Certificate, Single Redirect và đọc cài đặt zone.

## File

- `SiteCloner301.php`: đọc danh sách, script chạy trên VPS. `SiteCloneCloudflare.php`: DNS, chứng chỉ, luật 301.
- `tests/SiteCloner301Test.php`: test tự động.
- Trên VPS: `/root/site-clone-301/<site mới>/` chứa nhật ký `out.log`.
