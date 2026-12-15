# Chặn tấn công theo từng Website (4.13)

Trang: `site_attack_blocker.php` · Logic: `SiteAttackBlocker.php` · Test: `tests/SiteAttackBlockerTest.php`

Chặn IP tấn công cho **từng website** trên VPS aaPanel ngay trong nginx, không dùng Fail2ban hay ufw.
Chặn được cả website chạy sau Cloudflare.

## Cách dùng
1. Đặt biến môi trường `VPS_DNS_TOOL_PASSWORD` (≥ 16 ký tự). Công cụ dùng chung mật khẩu này với Quản lý Cron Job.
2. Tick một hoặc nhiều VPS (lấy từ `vps.json`; có ô lọc, Chọn tất cả, và số VPS quét song song), bấm
   **Quét các VPS đã chọn**. Kết quả gộp vào một bảng: mỗi website kèm VPS, số request, số lần dò mật khẩu
   (`POST wp-login.php`/`xmlrpc.php`) và số lần quét file nhạy cảm trong 2 giờ gần nhất. VPS lỗi SSH được liệt kê riêng,
   không làm dừng các VPS khác. Lựa chọn VPS được nhớ trong trình duyệt.
3. Bấm **Phân tích** ở website bị tấn công (mở tab mới để giữ bảng tổng hợp): thống kê từng IP (request, đỉnh request/phút, dò mật khẩu, quét file, 404).
   Các IP vượt ngưỡng được đánh dấu và chọn sẵn.
4. Bấm **Chặn IP đã chọn**. Lần đầu sẽ bật bảo vệ cho website đó. Có thể thêm IP/CIDR thủ công; gỡ chặn từng mục
   hoặc tắt bảo vệ hẳn.

Ngưỡng đề xuất chặn: ≥ 10 lần dò mật khẩu, ≥ 5 lần quét file, ≥ 120 request/phút, hoặc ≥ 200 lỗi 404.

## Những gì được tạo trên VPS
| File | Vai trò |
|---|---|
| `/www/server/panel/vhost/nginx/0.site-blocker-core.conf` | Lấy IP thật: request đến từ dải Cloudflare thì dùng `CF-Connecting-IP`, ngược lại dùng `$remote_addr` (gửi thẳng header giả sẽ không lách được) |
| `/www/server/panel/vhost/nginx/0.site-blocker-<hash>.conf` | `geo` tra danh sách chặn của website |
| `/www/server/panel/vhost/nginx/site-blocker/<site>.list` | Danh sách IP/CIDR đang chặn |
| `/www/server/panel/vhost/nginx/site-blocker/<site>.server.conf` | Trả 403 cho IP bị chặn và ghi log IP thật vào `/www/wwwlogs/site-blocker/<site>.log` |
| Dòng `include ...; # site-blocker-hook` trong vhost của website | Nạp file trên vào mọi `server {}` của website |
| `/etc/logrotate.d/site-blocker` | Xoay vòng log IP thật (giữ 3 ngày, tối đa 50 MB) |

## An toàn
- Mỗi lần áp dụng đều sao lưu file cũ, chạy `nginx -t`, chỉ reload khi hợp lệ; nếu lỗi thì tự khôi phục.
- Không bao giờ chặn: dải Cloudflare, IP nội bộ/loopback, IP của chính VPS, `ignoreip` của Fail2ban trên VPS,
  và các IP/CIDR trong biến `SITE_BLOCKER_WHITELIST` (phân cách bằng dấu cách hoặc dấu phẩy).
- CIDR rộng nhất cho phép: IPv4 `/16`, IPv6 `/32`.
- Nếu sửa website trong aaPanel làm vhost bị viết lại, hook sẽ mất. Danh sách quét sẽ báo **Mất hook**;
  bấm **Chặn IP đã chọn** để cài lại.
