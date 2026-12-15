# Cập nhật DNS theo VPS domain map

Công cụ đọc `vps_domains_map.json` và làm việc với Cloudflare bằng cấu hình hiện có trong `../config.php`.

## Giao diện AJAX

Giao diện web nằm ở `update_vps_domains_dns_ajax.php`. Nó xử lý preview theo lô 20 domain và cập nhật theo lô 10 record, hiển thị tiến độ, và cho phép tải lại trang rồi tiếp tục job đang chạy.

Do dự án không có đăng nhập quản trị dùng chung, giao diện yêu cầu mật khẩu qua biến môi trường `VPS_DNS_TOOL_PASSWORD` (ít nhất 16 ký tự). Không đặt mật khẩu trong mã nguồn. Chỉ truy cập từ máy khác qua HTTPS.

Chạy thử cục bộ từ PowerShell:

```powershell
$env:VPS_DNS_TOOL_PASSWORD = '<mật-khẩu-ngẫu-nhiên-dài>'
php -S 127.0.0.1:8080 -t .
```

Mở `http://127.0.0.1:8080/update_vps_domains_dns_ajax.php`. Đăng nhập, chọn **Tạo dry-run / tiếp tục**, kiểm tra kết quả rồi bấm **Áp dụng DNS** và nhập đúng `UPDATE <số bản ghi>` để xác nhận. AJAX giúp tránh một request kéo dài; nó không bỏ qua giới hạn tốc độ Cloudflare.

## CLI

Chạy từ thư mục `IDNPunycodeConverter`:

```powershell
php .\update_vps_domains_dns.php --validate-map
php .\update_vps_domains_dns.php --dry-run
php .\update_vps_domains_dns.php --dry-run --verbose
php .\update_vps_domains_dns.php --apply
```

`--validate-map` chỉ kiểm tra dữ liệu cục bộ. CLI mặc định là dry-run; `--apply` yêu cầu nhập chính xác `UPDATE <số bản ghi>` trước khi thay đổi DNS.

Cả hai giao diện chỉ cập nhật A records hiện có tại tên domain chính xác trong map. Không tạo record thiếu, không thay đổi subdomain hoặc các loại record khác, và giữ lại TTL, proxy cùng metadata. Domain gán cho nhiều IP khác nhau, không hợp lệ, không có zone hoặc có nhiều zone trùng tên sẽ bị bỏ qua và báo riêng. Nếu Cloudflare lỗi khi đang áp dụng, công cụ dừng tại record lỗi; chạy preview lại để kiểm tra trước khi tiếp tục.

Yêu cầu PHP CLI với cURL và Cloudflare API credentials hợp lệ trong cấu hình dự án.
