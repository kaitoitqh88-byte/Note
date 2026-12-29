# Chặn tấn công theo từng Website (4.13)

Trang: `site_attack_blocker.php` · Logic: `SiteAttackBlocker.php` · Lịch sử: `SiteAttackHistory.php` · Khung chi tiết: `includes/site_attack_detail.php` · Tiến trình trên VPS: `site_blocker_agent.py` · Test: `tests/SiteAttackBlockerTest.php`

Chặn IP tấn công cho **từng website** trên VPS aaPanel ngay trong nginx, không dùng Fail2ban hay ufw.
Chặn được cả website chạy sau Cloudflare.

## Cách dùng
1. Đặt biến môi trường `VPS_DNS_TOOL_PASSWORD` (≥ 16 ký tự). Công cụ dùng chung mật khẩu này với Quản lý Cron Job.
2. Tick một hoặc nhiều VPS (lấy từ `vps.json`; có ô lọc, Chọn tất cả, và số VPS quét song song), bấm
   **Quét các VPS đã chọn**. Kết quả gộp vào một bảng: mỗi website kèm VPS, số request, số lần dò mật khẩu
   (`POST wp-login.php`/`xmlrpc.php`) và số lần quét file nhạy cảm trong 2 giờ gần nhất. VPS lỗi SSH được liệt kê riêng,
   không làm dừng các VPS khác. Lựa chọn VPS được nhớ trong trình duyệt.
3. Bấm **Phân tích** ở website bị tấn công (mở ngay dưới bảng, không tải lại trang): thống kê từng IP (request, đỉnh request/phút, dò mật khẩu, quét file, 404).
   Các IP vượt ngưỡng được đánh dấu và chọn sẵn.
4. Bấm **Chặn IP đã chọn**. Lần đầu sẽ bật bảo vệ cho website đó. Có thể thêm IP/CIDR thủ công; gỡ chặn từng mục
   hoặc tắt bảo vệ hẳn.

Ngưỡng đề xuất chặn: ≥ 10 lần dò mật khẩu, ≥ 5 lần quét file, ≥ 120 request/phút, hoặc ≥ 200 lỗi 404.

Số request/phút không tính file tĩnh (ảnh, CSS, JS, font, video) tải thành công (200, 206, 304). Nhờ vậy người quản trị mở
trang nhiều ảnh, ví dụ sửa bài bằng UX Builder, không bị chặn nhầm. File tĩnh lỗi (403, 404...) vẫn được tính.

## Quét xong tự chặn
Ô **Quét xong thì tự phân tích và chặn cho website bị tấn công** được tick sẵn. Quét xong VPS nào, công cụ xử lý ngay VPS đó:
1. Chọn website có từ 10 lần dò mật khẩu hoặc quét file, hoặc có một IP gửi từ 120 request/phút, trong 2 giờ gần nhất.
2. Bật tự động cho các website đó với số phút **Tự gỡ sau** và ngưỡng mặc định. IP hiện tại của bạn được đưa vào whitelist.
3. Mỗi VPS chỉ `nginx -t` và reload một lần. Nếu lỗi thì khôi phục toàn bộ thay đổi trên VPS đó và báo ở cột **Kết quả**.
4. Chạy tiến trình tự động ngay. Website vừa bật mới bắt đầu ghi IP thật, nên trang tự cập nhật số IP bị chặn sau 90 giây.

Website đã bật từ trước giữ nguyên cấu hình. Website mất hook được cài lại với cấu hình cũ. Website bạn đã lưu ở trạng thái tắt tự động thì bỏ qua;
riêng nút **Tắt bảo vệ website này** xóa luôn cấu hình, nên lần quét sau có thể bật lại nếu website bị tấn công.
Bỏ tick thì chỉ quét, không thay đổi gì trên VPS.

## Ưu tiên website từng bị tấn công
Website bị tấn công được lưu vào `data/site_attack_blocker/history.json` trên máy chạy công cụ (không commit, chặn tải qua web).
- Lần quét sau, công cụ kiểm tra các website này trước trên mọi VPS đã chọn, bắt đầu từ VPS bị tấn công gần đây nhất, rồi mới quét phần còn lại.
- **Kiểm tra nhanh site ưu tiên** chỉ kiểm tra các website đã lưu, bỏ qua phần còn lại.
- Bảng hiện nhãn **Ưu tiên** kèm số đợt. Các lần quét cách nhau dưới 2 giờ tính là một đợt.
- Website tự ra khỏi danh sách sau 30 ngày không bị tấn công, hoặc khi không còn trên VPS.

## Ajax
- Quét và bật chặn dùng chung một kết nối SSH cho mỗi lượt; các VPS chạy song song theo số đã chọn.
- Phân tích, chặn, gỡ chặn, lưu tự động, tắt bảo vệ đều gửi ajax và chỉ thay khung chi tiết. Bảng tổng hợp giữ nguyên và tự cập nhật dòng tương ứng.
- Log được nén trên VPS trước khi gửi về.
- VPS lỗi SSH ở lượt ưu tiên thì không thử đăng nhập lại trong lần quét đó.

## Tự động phân tích, chặn và gỡ chặn
Bấm **Phân tích** ở một website, tới khung **Tự động phân tích và chặn**, tick **Bật tự động**, đặt số phút rồi lưu.

| Cấu hình | Mặc định | Ý nghĩa |
|---|---|---|
| Tự gỡ chặn sau | 60 phút | IP bị chặn được gỡ sau thời gian này (1 đến 43.200 phút) |
| Phân tích log trong | 10 phút | Chỉ đếm request trong khoảng gần nhất này (1 đến 60 phút) |
| Các ngưỡng | 10 / 5 / 120 / 200 | Dò mật khẩu, quét file, request trong 1 phút, lỗi 404. Đặt 0 để tắt một ngưỡng |
| Không bao giờ chặn | IP của bạn lúc mở trang | Danh sách riêng của website, cộng với các dải được bảo vệ ở mục An toàn |

Cron trên VPS chạy `site_blocker_agent.py` mỗi phút, không phụ thuộc máy tính của bạn. Mỗi lần chạy, với từng website:
1. Gỡ các mục đã hết hạn.
2. Đọc phần log IP thật trong khoảng phân tích, chặn tạm thời các IP đạt ngưỡng.
3. IP hết hạn nhưng vẫn tấn công trong lúc bị chặn thì bị chặn tiếp một chu kỳ.
4. Nếu danh sách IP có thay đổi: `nginx -t`, reload một lần cho tất cả website. Lỗi thì khôi phục danh sách cũ và báo trên trang.

Các quy tắc khác:
- Mục chặn **vĩnh viễn** không bao giờ bị tiến trình tự động gỡ. Khi chặn tay cũng chọn được thời hạn.
- IP bạn gỡ tay không bị chặn lại vì log cũ, chỉ bị chặn khi tấn công tiếp.
- IP tự xưng Googlebot, Bingbot, Yandex, Baidu, Applebot, Cốc Cốc được kiểm tra bằng DNS ngược và xuôi. Bot thật không bị chặn;
  chưa kiểm tra được thì để lại phút sau.
- Tắt tự động thì ngừng chặn mới, các mục tạm thời đang có vẫn được gỡ khi hết hạn.
- Whitelist trong `.env` và `ignoreip` được chép sang VPS lúc bấm lưu. Khi đổi các danh sách này, hãy lưu lại cấu hình tự động.
- Mỗi lần chạy đọc tối đa 32 MB cuối log và chặn tối đa 200 IP mới cho một website; phần còn lại xử lý ở phút sau.
- Không chặn được tấn công phân tán mà mỗi IP chỉ gửi vài request. Trường hợp đó cần Cloudflare (Under Attack, rate limit).

Ghi chú của mục tạm thời bắt đầu bằng `exp=<epoch>`, đó là thời điểm hết hạn theo đồng hồ của VPS.

## Những gì được tạo trên VPS
| File | Vai trò |
|---|---|
| `/www/server/panel/vhost/nginx/0.site-blocker-core.conf` | Lấy IP thật: request đến từ dải Cloudflare thì dùng `CF-Connecting-IP`, ngược lại dùng `$remote_addr` (gửi thẳng header giả sẽ không lách được) |
| `/www/server/panel/vhost/nginx/0.site-blocker-<hash>.conf` | `geo` tra danh sách chặn của website |
| `/www/server/panel/vhost/nginx/site-blocker/<site>.list` | Danh sách IP/CIDR đang chặn |
| `/www/server/panel/vhost/nginx/site-blocker/<site>.server.conf` | Trả 403 cho IP bị chặn và ghi log IP thật vào `/www/wwwlogs/site-blocker/<site>.log` |
| Dòng `include ...; # site-blocker-hook` trong vhost của website | Nạp file trên vào mọi `server {}` của website |
| `/www/server/panel/vhost/nginx/site-blocker/<site>.auto.json`, `<site>.state.json` | Cấu hình tự động và trạng thái lần chạy gần nhất |
| `/usr/local/lib/site-blocker/agent.py`, `site-blocker/agent.json` | Tiến trình tự động và các mẫu nhận diện dùng chung |
| `/etc/cron.d/site-blocker` | Chạy tiến trình mỗi phút |
| `/www/wwwlogs/site-blocker/_auto.log` | Lịch sử chặn, chặn tiếp, gỡ chặn |
| `/etc/logrotate.d/site-blocker` | Xoay vòng log IP thật (giữ 3 ngày, tối đa 50 MB) |

## An toàn
- Mỗi lần áp dụng đều sao lưu file cũ, chạy `nginx -t`, chỉ reload khi hợp lệ; nếu lỗi thì tự khôi phục.
- Không bao giờ chặn: dải Cloudflare, IP nội bộ/loopback, IP của chính VPS, `ignoreip` của Fail2ban trên VPS,
  và các IP/CIDR trong biến `SITE_BLOCKER_WHITELIST` (phân cách bằng dấu cách hoặc dấu phẩy).
- CIDR rộng nhất cho phép: IPv4 `/16`, IPv6 `/32`.
- Nếu sửa website trong aaPanel làm vhost bị viết lại, hook sẽ mất. Danh sách quét sẽ báo **Mất hook**;
  bấm **Chặn IP đã chọn** để cài lại.

## Gỡ hẳn tiến trình tự động khỏi một VPS
**Tắt bảo vệ website này** chỉ xóa cấu hình của website đó. Cron vẫn còn cho các website khác. Muốn gỡ hẳn, tắt tự động ở mọi website,
gỡ các mục tạm thời, rồi chạy trên VPS: `rm -rf /etc/cron.d/site-blocker /usr/local/lib/site-blocker`.
Xóa cron khi còn mục tạm thời thì các IP đó sẽ bị chặn mãi.
