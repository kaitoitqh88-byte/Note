# Theo dõi trạng thái website (4.20)

Trang: `site_monitor.php` · Chạy định kỳ: `site_monitor_run.php` (5 phút/lần) · Logic: `SiteMonitor.php` · Test: `tests/SiteMonitorTest.php`

## Cách hoạt động
1. **Lấy danh sách site**: mỗi 60 phút SSH vào từng VPS trong `vps.json`, chỉ đọc CSDL aaPanel. Site đã dừng trong aaPanel không được kiểm tra.
   VPS không đăng nhập được thì dùng tiếp danh sách cũ và trang hiện lỗi.
2. **Kiểm tra**: gọi trang chủ từng site qua domain, như khách truy cập. Site không đạt được gọi lại thẳng vào IP VPS,
   để biết lỗi ở VPS hay ở Cloudflare/DNS/SSL.
3. **Lưu** vào `data/site_monitor/site_monitor.sqlite`: trạng thái hiện tại, số lần kiểm tra theo ngày (tính uptime), sự cố. Giữ 30 ngày.
4. **Cảnh báo Telegram**: một tin gộp cho cả lượt, dùng chung bot với theo dõi CPU
   (`CPU_MONITOR_TELEGRAM_*`, không có thì `TELEGRAM_BOT_TOKEN` / `TELEGRAM_ALLOWED_CHAT_ID`).

Máy chạy công cụ mất mạng thì lượt đó bị bỏ, không báo lỗi hàng loạt. Lượt trước chưa xong thì lượt sau bỏ qua.

## Trạng thái
| Trạng thái | Nghĩa | Tính là lỗi? |
|---|---|---|
| Hoạt động | HTTP 2xx và có nội dung | Không |
| Chuyển hướng | Chuyển sang domain khác (site 301) | Không |
| Không xác minh được | 401/403/429 hoặc Cloudflare bắt xác minh, và gọi thẳng VPS cũng không kết luận được | Không |
| Lỗi | Không kết nối được, quá thời gian, lỗi SSL, 404, 5xx, trang trắng, chuyển hướng vòng lặp | Có |
| Không có DNS | Domain không phân giải được (hết hạn, gỡ DNS) | Có |

Cảnh báo khi site **đang tốt rồi lỗi 2 lượt liền** (đổi được trong Cài đặt), hoặc khi site đang lỗi **chuyển sang lỗi khác** 2 lượt liền (ví dụ HTTP 522 → mất DNS).
Lỗi giữ nguyên thì không gửi lại. Site chạy lại không gửi tin, chỉ hiện trên trang; sau đó lỗi lần nữa thì báo như lỗi mới.
Site hỏng sẵn từ lần đầu theo dõi không gửi tin, trừ khi đổi sang lỗi khác.

## Chạy trên web
- **Kiểm tra ngay**: chạy một lượt ở nền, trang hiện thanh tiến độ 3 bước rồi tự cập nhật bảng. Đóng trang thì lượt đang chạy vẫn chạy tiếp.
- **Đọc lại danh sách site và kiểm tra**: như trên, đọc lại danh sách site trên mọi VPS trước.
- **Tự chạy từ trình duyệt mỗi 5 phút khi trang này đang mở** (mặc định bật, nhớ theo trình duyệt): không cần lịch hệ thống, nhưng đóng trang là dừng.
  Mở nhiều tab hoặc dùng cùng lịch hệ thống vẫn chỉ chạy 5 phút một lượt.

Trang chạy tiến trình nền bằng PHP dòng lệnh; nếu không tìm thấy, đặt `CPU_MONITOR_PHP=<đường dẫn php.exe>` trong `.env`.

## Ghi trạng thái vào mô tả site trong aaPanel
Bật ở **Cài đặt → Ghi trạng thái vào mô tả site trong aaPanel** (mặc định tắt). Sau mỗi lượt kiểm tra, công cụ gắn nhãn vào đầu mô tả (cột `ps`):

| Nhãn | Nghĩa |
|---|---|
| `[OK]` | Hoạt động |
| `[301]`, `[302]` | Chuyển sang domain khác (mô tả đã là `301` do công cụ 4.18 ghi thì giữ nguyên) |
| `[LỖI 522]`, `[LỖI SSL]`, `[LỖI timeout]`… | Lỗi đã xác nhận qua đủ số lượt |
| `[MẤT DNS]` | Domain không phân giải được |
| `[CHƯA RÕ 403]` | Không xác minh được |

- Mô tả cũ giữ nguyên sau nhãn, ví dụ `[OK] Created by WpToolkitBulkInstaller`. Chỉ đổi cột `ps`, không đụng cấu hình site.
- Chỉ SSH vào VPS có site đổi trạng thái, tối đa 300 site mỗi VPS mỗi lượt.
- Trước khi gắn nhãn lần đầu, mô tả gốc được sao lưu trên VPS ở `/www/server/panel/data/site_monitor/ps-<ngày-giờ>.json`.
- Bỏ tick: nhãn được gỡ ở lượt kiểm tra kế tiếp (theo dõi phải đang bật).

## Tự xoá site mất DNS
Bật ở **Cài đặt → Tự xoá site mất DNS** (mặc định tắt). Sau mỗi lượt kiểm tra, `site_dns_cleanup.php` chạy nền và xoá site (kèm thư mục, database, FTP) khi **đủ mọi** điều kiện:
- mất DNS liên tục đủ số ngày đã đặt (mặc định 3), có đủ số lần kiểm tra trong thời gian đó;
- mọi domain gắn với site đều không còn tồn tại (NXDOMAIN) ở cả Google và Cloudflare DNS. Domain còn đăng ký, chỉ thiếu bản ghi, hoặc DNS đang lỗi thì **giữ lại**;
- không nằm trong danh sách "không kiểm tra, không tự xoá" và `SITE_DECOMMISSION_PROTECTED`;
- không phải site con, không có site con, thư mục nằm trong `/www/wwwroot`;
- đã nén file và dump đủ database vào `/www/backup/site_decommission/<site>-<ngày-giờ>/` trên VPS. Sao lưu lỗi thì không xoá.

Đợt đầu chỉ xoá 1 site; sau khi thành công mới xoá tiếp, tối đa 100 site/ngày. Dừng đợt sau 3 lỗi liên tiếp. Site bị giữ lại được xét lại sau 24 giờ.
Kết quả hiện trên trang và gửi Telegram. Bản sao lưu không tự dọn. Không đụng tới Cloudflare.

**Xoá ngay**: mục *Xoá ngay site không phân giải được DNS* trên trang → **Lấy danh sách** → bỏ tick site muốn giữ → gõ `XOA` → **Xoá ngay**.
Không chờ đủ số ngày, không giới hạn 100 site/ngày, không cần bật tự xoá; các điều kiện an toàn khác giữ nguyên. Chạy nền, 5 VPS cùng lúc, có nút dừng.

Xem trước, không thay đổi gì: `php site_dns_cleanup.php --dry-run --all` (thêm `--ip=IP` để xem một VPS).

## Lập lịch
Windows:
```powershell
schtasks /Create /TN "Site Monitor VPS" /SC MINUTE /MO 5 /F /TR "\"C:\wamp64\bin\php\php8.1.33\php-win.exe\" \"D:\Note\site_monitor_run.php\""
```
Linux:
```cron
*/5 * * * * /usr/bin/php /var/www/html/site_monitor_run.php >/dev/null 2>&1
```
Tạm dừng: bỏ tick **Bật theo dõi** trong Cài đặt. Gỡ lịch trên Windows: `schtasks /Delete /TN "Site Monitor VPS"`.

Tham số: `--no-telegram` (không gửi tin), `--refresh` (đọc lại danh sách site ngay), `--data-dir=DIR` (chạy thử với thư mục dữ liệu khác).
