# Kiểm tra và xử lý CPU cao (4.15)

Trang: `cpu_doctor.php` · Logic: `CpuDoctor.php` (dùng chung kiểm tra IP với `SiteAttackBlocker.php`) · Test: `tests/CpuDoctorTest.php`
Theo dõi định kỳ: `cpu_monitor_run.php` (chạy 5 phút/lần) · Logic: `CpuMonitor.php` · Test: `tests/CpuMonitorTest.php`

Tìm nguyên nhân CPU cao trên nhiều VPS aaPanel cùng lúc qua SSH. Công cụ cho biết tiến trình nào đang ngốn CPU,
website và IP nào gây tải, truy vấn MySQL nào chạy lâu, rồi xử lý ngay trên trang:
**chặn IP** bằng tường lửa, **gỡ chặn**, **khởi động lại PHP-FPM**.

## Chức năng

| Chức năng | Làm gì | Thay đổi VPS? |
|---|---|---|
| Kiểm tra nhiều VPS | Chẩn đoán nhanh từng VPS, gộp vào bảng tổng quan (AJAX, chạy song song) | Không, chỉ đọc |
| Theo dõi CPU thường xuyên | 5 phút/lần lấy mẫu CPU mọi VPS, lưu lịch sử 48 giờ, báo VPS CPU cao kéo dài hoặc cao thường xuyên (kèm nguyên nhân, Telegram) | Không, chỉ đọc |
| Nguyên nhân làm tăng CPU | Liệt kê CPU đang bị dùng vào việc gì (website, bot, cron/WP-CLI, MySQL, backup, tiến trình lạ…), kèm % CPU, bằng chứng và việc nên làm | Không, chỉ đọc |
| Chi tiết & xử lý | Báo cáo đầy đủ một VPS: nguyên nhân, nhận định, IP nghi vấn, tiến trình, MySQL, top website, IP đang chặn | Không, chỉ đọc |
| Chặn IP đã chọn | Thêm luật chặn vào ufw (hoặc iptables), ngắt kết nối đang mở của IP đó | Có, gỡ được |
| Gỡ chặn | Xoá luật chặn do công cụ tạo (ghi chú `cpu-doctor`) | Có |
| Khởi động lại PHP-FPM | Restart một phiên bản PHP-FPM (website dùng bản đó gián đoạn vài giây) | Có |
| Dừng tiến trình đã chọn | Gửi SIGTERM (tuỳ chọn SIGKILL sau 5 giây) cho tiến trình ≥ 5% CPU | Có, không hoàn lại |
| Dừng truy vấn MySQL | `KILL QUERY` truy vấn đã chọn | Có, không hoàn lại |
| Chặn / gỡ chặn bot | Luật nginx trả 403 theo User-Agent, từng website | Có, gỡ được |

## Cách dùng
1. Đặt `VPS_DNS_TOOL_PASSWORD` (≥ 16 ký tự) trong `.env`, đăng nhập trang bằng mật khẩu này. Trang chỉ chạy qua HTTPS
   (hoặc HTTP từ localhost). SSH vào VPS bằng tài khoản/mật khẩu trong `vps.json`.
2. Tick các VPS cần kiểm tra (có ô lọc, Chọn tất cả), chọn:
   - **Xét log**: số phút log truy cập gần nhất đem ra phân tích (2, 5, 10, 15 phút; mặc định 5).
   - **Song song**: số VPS kiểm tra cùng lúc (1, 2, 4, 6, 8, 12, 16 hoặc **Tất cả cùng lúc**; mặc định 4).
     Lựa chọn được nhớ cho lần mở trang sau. Chọn “Tất cả cùng lúc” thì mọi VPS đã tick được gửi đi ngay một lượt;
     thời gian chờ mỗi VPS được nới thêm 240 giây cho mỗi 8 VPS chạy song song, vì máy chủ công cụ có thể xếp hàng bớt request.
3. Bấm **Kiểm tra các VPS đã chọn**. **Thanh tiến trình** dưới nút cho biết công cụ còn chạy hay không:
   - phần đã xong (số VPS và %), số VPS đang chạy, đang chờ, lỗi, dừng giữa chừng;
   - thời gian đã chạy và thời gian ước tính còn lại; tên tab trình duyệt hiện `(đã xong/tổng)`;
   - danh sách IP đang kiểm tra kèm số giây từng VPS. Vạch sọc chạy liên tục nghĩa là trang vẫn đang chờ kết quả;
     thanh đổi màu xanh đậm khi xong, vàng khi bị dừng.
   - Trong bảng, VPS đang chạy có vòng quay “Đang kiểm tra” và đồng hồ riêng.
   - Nút **Dừng**: bỏ các VPS đang chờ và huỷ các VPS đang chạy (máy chủ công cụ vẫn có thể chạy nốt lệnh SSH đã gửi,
     nhưng chẩn đoán chỉ đọc nên không ảnh hưởng VPS). Một VPS quá thời gian chờ (240 giây, nới thêm khi chạy nhiều VPS song song) được báo lỗi “Quá thời gian”.
   - Rời trang khi đang quét, trình duyệt sẽ hỏi lại.

   Bảng **Kết quả** hiện từng VPS khi xong:
   - trạng thái Cao / Trung bình / Bình thường;
   - % CPU bận, load / số nhân, RAM còn;
   - **Nguyên nhân chính**: 3 nguyên nhân lớn nhất kèm % CPU (dòng đỏ là nguy hiểm) và nhóm tiến trình ngốn CPU nhất;
   - số IP nghi vấn, các nhận định chính.
   VPS lỗi SSH chỉ báo lỗi ở dòng của nó, không làm dừng các VPS khác.
4. Bấm **Chi tiết & xử lý** ở VPS cần xem để mở báo cáo đầy đủ:
   - **Nguyên nhân làm tăng CPU**: danh sách xếp theo % CPU, mỗi mục có thanh tỷ lệ, **Bằng chứng** và **Nên làm**
     (3 mục đầu mở sẵn; xem phần “Bước 2b”).
   - **Nhận định**: kết luận ngắn (xem phần “Nhận định tự động”).
   - **IP truy cập nhiều**: IP gộp qua mọi website, kèm số request, 404, số lần dò file, dò mật khẩu, website,
     lý do nghi vấn, URL bị gọi nhiều nhất, User-Agent. IP đề xuất chặn được tick sẵn. IP Cloudflare/whitelist
     có nhãn “Bảo vệ”, IP đã chặn có nhãn “Đã chặn”.
   - **Tiến trình dùng CPU**: theo nhóm (quy về % toàn máy) và từng tiến trình (PID, user, lệnh đầy đủ).
   - **Truy vấn MySQL đang chạy**: 15 truy vấn lâu nhất.
   - **Top website theo số request** trong cửa sổ log.
   - **IP đang chặn bởi công cụ này**, có ô tick để gỡ.
5. Xử lý:
   - Tick IP và bấm **Chặn IP đã chọn**. Có thể nhập thêm IP/CIDR thủ công, cách nhau bởi dấu cách hoặc dấu phẩy.
   - Nếu PHP-FPM treo hoặc ngốn CPU bất thường sau khi đã chặn nguồn tải: chọn phiên bản và bấm **Khởi động lại PHP-FPM**.
   - Khi bấm **Kiểm tra lại**, **Chặn IP**, **Gỡ chặn** hoặc **Khởi động lại PHP-FPM**, một thanh chờ cố định hiện ở đầu
     trang: tên thao tác, việc đang làm, thời gian đã chạy và thời gian thường gặp. Các nút bị khoá để không bấm trùng.
     Nếu lâu gấp đôi bình thường, thanh báo VPS có thể đang quá tải (vẫn chờ tối đa 5 phút).
   - Sau mỗi thao tác, trang tự chẩn đoán lại để thấy ngay kết quả.
6. Lặp lại **Kiểm tra lại** sau 1–2 phút để xác nhận CPU giảm.

## Phương án làm việc

### Bước 1: Thu thập dữ liệu (script chẩn đoán chỉ đọc)
Trang gửi một script bash qua SSH (`buildDiagnoseScript`), chạy một lần và in kết quả dạng dòng có nhãn
(`SYS`, `PROC`, `PINFO`, `SQL`, `SITE`, `SITEX`, `SITEURL`, `SITEUA`, `IP`, `IGNORE`, `BLOCKED`, `PHP`). Thời gian cửa sổ log giới hạn 1–30 phút.

| Dữ liệu | Lấy từ đâu |
|---|---|
| Load 1/5/15 phút, số nhân, uptime | `/proc/loadavg`, `nproc`, `/proc/uptime` |
| RAM, swap (MB) | `free -m` |
| % CPU us / sy / wa / st / id | `top -bn2 -d2`, chỉ dùng **mẫu thứ 2** (mẫu đầu là trung bình từ lúc khởi động, không đúng mức hiện tại) |
| Tiến trình đang dùng CPU | Mẫu thứ 2 của `top`: PID, user, %CPU, %RAM, tên, lệnh (300 ký tự) |
| Chi tiết tiến trình ngốn CPU (`PINFO`) | Với tối đa 30 tiến trình ≥ 5% (1 nhân): thời gian đã chạy và tiến trình cha (`ps -o ppid,etimes,comm`), thư mục làm việc (`/proc/PID/cwd`), file chạy (`/proc/PID/exe`, có `(deleted)` nếu file đã bị xoá) |
| MySQL | Mật khẩu root lấy từ `/www/server/panel/data/default.db` (bảng `config`), truyền qua biến `MYSQL_PWD` (không lộ trên dòng lệnh). Đếm số kết nối và số đang chạy, lấy 15 truy vấn lâu nhất từ `information_schema.processlist` |
| Log truy cập | `/www/wwwlogs/<site>.log` (bỏ `*error.log`, `access.log`): đọc 30.000 dòng cuối mỗi file, chỉ giữ các dòng thuộc W phút gần nhất |
| Whitelist Fail2ban | Dòng `ignoreip` trong `/etc/fail2ban/jail.local`, `jail.d/*.local`, `jail.d/*.conf` |
| IP đang chặn | ufw (nếu đang bật) hoặc iptables, lọc luật có ghi chú `cpu-doctor` |
| Phiên bản PHP-FPM | `/www/server/php/*/sbin/php-fpm` |

Với mỗi website, `awk` đếm theo IP:
- tổng request và số 404;
- **dò mật khẩu**: `POST` vào `wp-login.php` hoặc `xmlrpc.php`;
- **dò file nhạy cảm**: `.env`, `.git/`, `.sql(.gz)`, file nén/backup (`.zip .tar .gz .rar .7z .bak .old .swp`), `phpinfo`,
  `/administrator/`, `wp-konfig`, `.aws`, `phpunit`, `cgi-bin`, `.cgi`, `.well-known/*.php`, `alfa`, `shell.php`, `wso.php`;
- User-Agent và URL bị gọi nhiều nhất.
Chỉ IP có từ 20 request trở lên trong cửa sổ mới được in ra.

Với mỗi website, `awk` còn đếm riêng **request động** (do PHP xử lý: mọi đường dẫn không phải file tĩnh
`.css .js .png .jpg .gif .webp .svg .ico .woff .ttf .map .mp4 .pdf .txt`…):
- `SITEX`: số request động, `POST`, `xmlrpc.php`, `wp-login.php`, `admin-ajax.php`, `wp-cron.php`, trang tìm kiếm (`?s=`);
- `SITEURL`: 3 URL động bị gọi nhiều nhất (≥ 10 lần; trang tìm kiếm gộp thành `/?s=*`);
- `SITEUA`: 3 nguồn gọi nhiều nhất (≥ 20 lần). Bot được gộp theo tên (Googlebot, Bingbot, AhrefsBot, SemrushBot, MJ12bot,
  DotBot, PetalBot, Bytespider, GPTBot, ClaudeBot, CCBot, Amazonbot, Facebook/Meta, Yandex, Baidu, bot SEO khác,
  script/công cụ như curl/python, không có User-Agent, bot khác); trình duyệt giữ nguyên chuỗi User-Agent.

### Bước 2: Phân tích (`CpuDoctor::analyze`, chạy trên máy chủ công cụ)
1. **Nhóm tiến trình**:
   - gộp các tiến trình cùng tên (mọi `php-fpm: pool …` thành `php-fpm`);
   - quy %CPU của `top` (tính trên 1 nhân) về % toàn máy bằng cách chia cho số nhân;
   - đánh dấu tiến trình **lạ** nếu tên không nằm trong danh sách quen thuộc (web, PHP, MySQL, Redis, aaPanel, cron, công cụ hệ thống, luồng kernel).
2. **Gộp IP qua mọi website**, rồi gắn nhãn:
   - `cloudflare`: IP thuộc dải Cloudflare (log không có IP thật);
   - `protected`: Cloudflare, IP nội bộ/loopback, IP của chính VPS, `ignoreip` của Fail2ban, `SITE_BLOCKER_WHITELIST`;
   - `blocked`: đã bị công cụ chặn;
   - `fake_bot`: xưng Googlebot/Bingbot nhưng IP nằm ngoài dải thật của Google/Bing.
3. **Lý do nghi vấn** (ngưỡng trong `CpuDoctor::THRESHOLDS`):

| Dấu hiệu | Điều kiện |
|---|---|
| Dò đường dẫn | ≥ 150 request và ≥ 50% là 404 |
| Không có User-Agent | ≥ 150 request và UA rỗng hoặc `-` |
| Dò file nhạy cảm | ≥ 5 lần |
| Dò mật khẩu WordPress | ≥ 10 lần `POST wp-login.php / xmlrpc.php` |
| Giả danh bot tìm kiếm | ≥ 50 request, UA Googlebot/Bingbot, IP ngoài dải thật |
| Quá nhiều request | ≥ 600 request trong cửa sổ |

   IP **được đề xuất chặn** khi có ít nhất một lý do, không thuộc nhóm bảo vệ và chưa bị chặn. Danh sách được xếp IP đề xuất lên đầu, sau đó theo số request.
4. **Mức độ của VPS**:
   - **Cao**: CPU bận ≥ 80% hoặc load 1 phút ≥ 1,5 × số nhân.
   - **Trung bình**: CPU bận ≥ 50% hoặc load ≥ số nhân.
   - Còn lại là **Bình thường**.

### Bước 2b: Nguyên nhân làm tăng CPU (`CpuDoctor::explainCauses`)
Mục tiêu là trả lời “CPU đang bị dùng vào việc gì”. Mỗi nguyên nhân có: phần CPU (% toàn máy), mức
(nguy hiểm / cảnh báo / thông tin), **bằng chứng** và **việc nên làm**. Danh sách xếp giảm dần theo % CPU.
Dấu `≈` là số ước tính.

| Nguyên nhân | Cách xác định | Bằng chứng hiển thị | Nên làm (gợi ý tự động) |
|---|---|---|---|
| Tiến trình lạ (nghi mã độc / đào coin) | Tiến trình không quen dùng ≥ 3% CPU | PID, % CPU, thời gian chạy, tiến trình cha, thư mục, file chạy; báo **file chạy đã bị xoá** nếu `exe` có `(deleted)` | Xem `/proc/PID/cmdline`, `exe`, `cwd`; kill, xoá file, kiểm tra crontab/systemd; quét webshell site liên quan bằng 4.16 |
| wp-cron / WP-CLI / script PHP chạy dòng lệnh | Tiến trình `php`/`wp`; website lấy từ `/www/wwwroot/<site>` trong lệnh hoặc thư mục làm việc | Số tiến trình, lâu nhất bao lâu, có khởi động từ cron không, **số bản cùng một lệnh chạy chồng nhau**, lệnh | `DISABLE_WP_CRON` + cron hệ thống; bọc lệnh bằng `flock -n … nice -n 10 timeout 600`; giảm tần suất; kill nếu chạy quá 30 phút |
| Website X (PHP) | CPU của PHP-FPM chia cho website (xem dưới) | Số worker đang chạy code site và % CPU đo được; request PHP/phút và % toàn VPS; URL gọi nhiều; bot chiếm ≥ 10%; một User-Agent trình duyệt chiếm ≥ 40% (≥ 100 request) = botnet giả trình duyệt; điểm nóng `xmlrpc`/`wp-login`/`admin-ajax`/`wp-cron`/`?s=` (≥ 30 và ≥ 10% request); IP nghi tấn công vào site | Chặn bot SEO/AI theo User-Agent (gợi ý sẵn luật nginx với đúng tên bot), luật Cloudflare WAF, chặn `xmlrpc.php`, bảo vệ `wp-login.php`, giảm Heartbeat, tắt wp-cron theo lượt truy cập, chặn bot gọi `?s=`, chặn IP; tốn CPU mà ít request → xem slow log PHP; còn lại → bật cache trang |
| PHP của N website khác | Các site < 2% gộp lại (hiện tối đa 8 site riêng) | Tên vài site, tổng request PHP/phút của VPS | Tìm bot chung; bật cache cho mọi site; chuyển bớt site hoặc nâng CPU |
| Bot / User-Agent lặp lại trên nhiều website | Cùng một bot hoặc chuỗi User-Agent ≥ 10% request PHP toàn VPS, ≥ 100 request, trên ≥ 2 site | Số request, % toàn VPS, danh sách site | Luật Cloudflare WAF chặn theo User-Agent cho mọi zone (Googlebot/Bingbot thật: giảm tốc độ crawl). Mục này **trùng** với phần các website nên không cộng vào tổng |
| MySQL | `mysqld`/`mariadbd` ≥ 3% | Database có truy vấn đang chạy lâu nhất, truy vấn mẫu; không có truy vấn lâu = nhiều truy vấn ngắn theo lưu lượng PHP | `KILL <id>` truy vấn treo; Redis Object Cache; dọn `wp_options` autoload, `wp_postmeta`, Action Scheduler; Query Monitor |
| Web server | nginx/httpd/litespeed ≥ 5% | Tổng request/phút | Cache Cloudflare cho file tĩnh, chặn IP flood, kiểm tra `worker_connections` |
| Backup / nén | `tar`, `gzip`, `zip`, `mysqldump`, `rsync`, `BT-Task`… ≥ 3% | Tiến trình và lệnh | Dời backup aaPanel sang giờ thấp điểm, chạy với `nice -n 19 ionice -c3` |
| Công cụ bảo mật / thống kê | `clamd`, `freshclam`, `fail2ban-server`, `site_total` ≥ 3% | Tên tiến trình | Giới hạn log Fail2ban đọc; đặt lịch quét virus giờ thấp điểm |
| Thiếu RAM | `kswapd` ≥ 2%, hoặc swap > 50% và RAM còn < 10% | RAM còn, swap đang dùng | Giảm `pm.max_children`, `innodb_buffer_pool_size`; nâng RAM |
| Xử lý gói tin mạng | `ksoftirqd` ≥ 5% | — | Kiểm tra `ss -s`, IP kết nối nhiều; đưa site sau Cloudflare (DDoS gói tin) |
| Steal / iowait | `st` ≥ 10% / `wa` ≥ 20% | — | Báo nhà cung cấp / kiểm tra `iotop`, dời backup |
| Tiến trình quen khác | Tiến trình quen ≥ 5% chưa thuộc nhóm nào | Chi tiết tiến trình | — |
| Phần CPU chưa xác định | CPU bận ≥ 40% và phần chưa gán ≥ 15% | Thường do rất nhiều tiến trình ngắn (cron, curl, PHP CLI) mà `top` không bắt kịp | Kiểm tra Cron aaPanel, `crontab -l`; quét lại vài lần |

**Chia CPU PHP-FPM cho từng website.** Mọi pool PHP-FPM của aaPanel chạy cùng user `www`, nên tên tiến trình
không cho biết website. Công cụ dùng hai cách:
1. **Đo trực tiếp**: khi chạy code, worker PHP-FPM chuyển thư mục làm việc sang thư mục của website
   (`/proc/PID/cwd` = `/www/wwwroot/<site>/…`). CPU của các worker ≥ 5% được cộng thẳng cho website đó.
2. **Phần còn lại** (worker nhỏ, không đọc được thư mục) chia theo tỷ lệ request PHP của từng website trong log cùng cửa sổ.

Thư mục làm việc được đọc ngay sau mẫu `top`, nên một worker vừa đổi sang site khác có thể bị gán nhầm; vì vậy
phần của website luôn ghi là ước tính (`≈`). Quét lại vài lần để thấy site nào lặp lại.

Ví dụ thực tế trên .26 (8 nhân, CPU bận 79%): tải PHP dàn đều trên khoảng 76 website (≈ 20% CPU cho các site < 2%).
Công cụ chỉ ra **GPTBot** gửi 21% request PHP toàn VPS trên 6 website (riêng `i-spatialtech.com` 570 request/5 phút
vào `/wp-json/oembed/1.0/embed`). Ngoài ra có một WP-CLI `cron event run` dùng 12% CPU và MySQL dùng 6,7%.

### Bước 3: Nhận định tự động
| Nhận định | Khi nào | Nên làm |
|---|---|---|
| CPU bình thường | Mức Bình thường | CPU cao theo đợt: quét lại đúng lúc đang cao |
| iowait cao | `wa` ≥ 20% | Ổ đĩa chậm, đang backup hoặc ghi log lớn: kiểm tra tác vụ backup/cron |
| CPU steal cao | `st` ≥ 10% | Máy chủ vật lý quá tải: báo nhà cung cấp |
| Tiến trình lạ | Tiến trình không quen dùng ≥ 10% CPU | Nghi mã độc/đào coin: xem lệnh, user, kiểm tra ngay (dùng thêm 4.16 Quét webshell) |
| Web/PHP ngốn CPU | Nhóm đầu là php-fpm/lsphp/nginx/httpd ≥ 20% | Xem bảng IP và top website: thường do bot hoặc lưu lượng dồn vào vài site |
| MySQL ngốn CPU | mysqld/mariadbd ≥ 20% | Xem truy vấn chạy lâu: plugin nặng, bot gọi trang tìm kiếm/lọc |
| IP tấn công | Có IP đề xuất chặn | Chặn IP đã chọn |
| Phần lớn request từ Cloudflare | > 50% request đến từ IP Cloudflare | Chặn ở tầng ứng dụng bằng 4.13 Chặn tấn công Website (đọc `CF-Connecting-IP`) hoặc chặn bằng luật trên Cloudflare; **không** chặn IP Cloudflare bằng tường lửa |
| Hết RAM, dùng nhiều swap | Swap dùng > 50% và RAM còn < 10% | Giảm `pm.max_children` của PHP-FPM, bật/tăng cache, nâng RAM |
| Truy vấn MySQL chậm | Truy vấn chạy ≥ 10 giây | Tìm plugin/trang gây truy vấn, thêm index hoặc cache |

### Bước 4: Xử lý
**Chặn IP** (`buildFirewallScript('block', …)`):
1. Mỗi mục được chuẩn hoá bằng `SiteAttackBlocker::normalizeEntry`: chỉ nhận IP/CIDR hợp lệ, CIDR không rộng hơn
   IPv4 `/16` hoặc IPv6 `/32`. Tối đa 500 mục mỗi lần.
2. Ngay trước khi chặn, trang **chẩn đoán lại** VPS để lấy whitelist Fail2ban mới nhất. Mục nào trùng Cloudflare,
   IP nội bộ, IP của VPS hoặc whitelist thì cả thao tác bị từ chối.
3. Trên VPS:
   - Nếu ufw đang bật: `ufw prepend deny from <ip> comment 'cpu-doctor'` (máy không hỗ trợ `prepend` thì dùng `insert 1`).
   - Nếu không có ufw: `iptables`/`ip6tables -I INPUT -s <ip> -m comment --comment cpu-doctor -j DROP`, có kiểm tra trước để không thêm trùng luật.
   - Ngắt kết nối đang mở: `ss -K dst <ip>` và `conntrack -D -s <ip>` (nếu máy có `conntrack`).
4. Chặn áp dụng cho **toàn VPS**, mọi website. Luật tồn tại tới khi gỡ; ufw giữ được qua khởi động lại.

**Gỡ chặn** (`buildFirewallScript('unblock', …)`): `ufw delete deny from <ip>` hoặc `iptables -D` đúng luật có ghi chú `cpu-doctor`.
Chỉ gỡ luật do công cụ tạo.

**Khởi động lại PHP-FPM** (`buildRestartPhpScript`): phiên bản phải là 2–3 chữ số (ví dụ `74`, `84`).
Lệnh chạy là `/etc/init.d/php-fpm-<ver> restart` (không có thì dùng `systemctl restart php-fpm-<ver>`).
Sau 1 giây, công cụ kiểm tra tiến trình `php/<ver>/` đã chạy lại.

**Dừng tiến trình / dừng truy vấn / chặn bot** (`CpuDoctorActions.php`, test: `tests/CpuDoctorActionsTest.php`). Không mục nào được tick sẵn,
nút nào cũng hỏi xác nhận, và VPS kiểm tra lại mục tiêu ngay trước khi làm:
- **Tiến trình**: PID phải trùng thời điểm khởi động (tránh nhầm PID đã cấp lại). Không cho dừng luồng kernel, tiến trình aaPanel,
  tiến trình chính của PHP-FPM và dịch vụ hệ thống (sshd, systemd, nginx, MySQL, Redis…) có file chạy trong thư mục hệ thống.
  Tiến trình trùng tên dịch vụ nhưng chạy từ nơi khác (ví dụ `/tmp/nginx`) vẫn dừng được.
- **Truy vấn MySQL**: ID phải còn chạy đúng truy vấn đó (so MD5). Chỉ dừng truy vấn, không ngắt kết nối. UPDATE/ALTER bị dừng sẽ được hoàn tác, có thể lâu.
- **Bot**: chỉ chặn được các bot trong `CpuDoctorActions::BOTS`. Không có Googlebot/Bingbot, trình duyệt, curl/python, UA rỗng.
  Website phải nạp thư mục `extension/<site>/`. Công cụ sao lưu, chạy `nginx -t`, reload; có lỗi thì khôi phục.
  Request bot đã bị chặn (403) không còn tính là request PHP trong chẩn đoán.

### Nút trong mục “Nên làm”
Mỗi khuyến nghị có nút ngay bên dưới; việc không tự động hoá an toàn được thì ghi **làm tay**.

| Nút | Việc thực hiện | Hoàn tác |
|---|---|---|
| Dừng tiến trình / bản chạy chồng / tiến trình treo | SIGTERM đúng các PID của nguyên nhân đó (bản chạy chồng: giữ bản lâu nhất) | Không |
| Giảm ưu tiên | `renice 19`, `ionice -c3` cho backup, quét virus, script cron đang chạy (chỉ lần chạy này) | Tự hết khi tiến trình kết thúc |
| Chặn bot trên website này / trên N website | Luật nginx theo User-Agent | Bảng “Luật nginx đang áp dụng” |
| Chặn xmlrpc.php; Chặn bot gọi `?s=` (trừ Googlebot/Bingbot) | Luật nginx trong cùng file `cpu-doctor-bots.conf` | Bảng “Luật nginx đang áp dụng” |
| Chuyển sang cron hệ thống | Thêm `DISABLE_WP_CRON` vào `wp-config.php`, thêm lịch 10 phút/lần vào `/etc/cron.d/cpu-doctor-wpcron`. Đã có lịch wp-cron khác thì không thêm. Bản cũ lưu ở `/root/cpu-doctor-backup/` | Nút Hoàn tác wp-cron (nếu không thêm lịch mới: xoá dòng `// cpu-doctor` trong `wp-config.php`) |
| Chặn N IP nghi vấn | Như Chặn IP | Gỡ chặn IP |
| Dừng N SELECT chạy ≥ 10 giây | `KILL QUERY`; không gồm UPDATE/ALTER và mysqldump | Không |
| Xem … (tiến trình, cron, slow log, mạng, ổ đĩa, RAM, tên bot) | Chỉ đọc, kết quả hiện ngay dưới nút (AJAX `inspect_json`) | — |

## Theo dõi CPU thường xuyên (5 phút/lần)

Kiểm tra bằng tay chỉ thấy CPU lúc bấm nút. Theo dõi định kỳ cho biết VPS nào **CPU cao kéo dài** hoặc **cao thường xuyên**
(cao theo đợt, lúc bấm kiểm tra lại có thể đang bình thường), cùng tiến trình và website hay ăn CPU vào các lúc đó.

### Cách hoạt động
1. `cpu_monitor_run.php` chạy mỗi 5 phút, bằng **hẹn giờ JavaScript** trên trang (khi trang đang mở) hoặc **lịch hệ thống**
   (Task Scheduler/cron, không cần mở trang). Mỗi lần:
   - SSH vào từng VPS đang theo dõi (song song, mặc định 8), chạy script **chỉ đọc** khoảng 4 giây:
     load, số nhân, RAM trống, CPU bận đo bằng `/proc/stat` qua 3 giây (gồm iowait, steal), `top` lấy tiến trình ≥ 1%,
     thư mục làm việc của tiến trình ≥ 10% (worker PHP-FPM chạy trong thư mục website, nên biết được website nào).
   - Ghi một mẫu vào `data/cpu_monitor/history_<ip>.json`, giữ 48 giờ. VPS không kết nối được thì ghi mẫu lỗi.
   - Đánh giá từng VPS (bảng dưới), quyết định cảnh báo.
   - VPS vừa cảnh báo: chạy **chẩn đoán đầy đủ** của CPU Doctor (thêm khoảng 1 phút, chỉ đọc), lưu 3 nguyên nhân lớn nhất.
   - Gửi Telegram (nếu cấu hình), ghi `events.json` (300 cảnh báo gần nhất), `state.json`, `run.json`.
   - Có khoá `run.lock`: lần trước chưa xong thì lần sau bỏ qua.
2. Trang `cpu_doctor.php` (sau khi đăng nhập) có khu **Theo dõi CPU thường xuyên** ngay dưới danh sách VPS:
   bảng trạng thái, biểu đồ 24 giờ, cảnh báo gần đây và **Cài đặt theo dõi**. Bảng tự làm mới mỗi phút.

### Trạng thái
| Trạng thái | Điều kiện (mặc định) | Cảnh báo? |
|---|---|---|
| CPU cao kéo dài | ≥ 3 lần kiểm tra **liên tiếp** CPU bận ≥ 85% (15 phút) | Có |
| CPU cao thường xuyên | ≥ 6 trong 12 lần gần nhất (1 giờ) CPU bận ≥ 85% | Có |
| CPU đang cao | Chỉ lần gần nhất ≥ 85% | Không |
| Lỗi lần này / Không kết nối được | Lần gần nhất lỗi / 2 lần liền lỗi | Tuỳ chọn |
| Chưa có dữ liệu | Không có mẫu trong 30 phút (lịch đã dừng hoặc VPS mới thêm) | Không |

Vòng đời cảnh báo của một VPS:
- Vào trạng thái cảnh báo: gửi **🔴 CPU cao**.
- Vẫn cao sau 60 phút: gửi **🔴 Vẫn CPU cao** kèm nguyên nhân mới. Trong 60 phút đó không gửi lại.
- Đang cảnh báo mà chỉ còn cao lẻ tẻ hoặc mất kết nối: vẫn giữ cảnh báo.
- Về **Bình thường**: gửi **✅ CPU đã bình thường**.

Tin nhắn gồm: CPU, load, RAM hiện tại; số lần cao; trung bình và đỉnh 24 giờ; tiến trình và website hay đứng đầu lúc cao;
3 nguyên nhân từ CPU Doctor kèm việc nên làm. Tên VPS lấy từ trường `name` (hoặc `info` nếu không phải URL);
URL đăng nhập aaPanel không bao giờ được hiển thị hay gửi đi.

### Cài đặt
Trên trang, mở **Cài đặt theo dõi** (lưu ở `data/cpu_monitor/config.json`):
- Bật/tắt theo dõi; theo dõi **mọi VPS** trong `vps.json` hoặc **chỉ các VPS đang tick** ở danh sách phía trên
  (nút “Tick các VPS này ở trên” để xem lại danh sách đang theo dõi).
- Ngưỡng CPU cao (%), số lần liên tiếp, số lần cao / số lần gần nhất, thời gian nhắc lại, số VPS song song.
- Chẩn đoán nguyên nhân khi cảnh báo; gửi Telegram; cảnh báo cả khi mất kết nối.

Telegram: thêm vào `.env`:
```
CPU_MONITOR_TELEGRAM_TOKEN=<token bot>
CPU_MONITOR_TELEGRAM_CHAT_ID=<chat id>
```
Không có thì dùng `TELEGRAM_BOT_TOKEN` / `TELEGRAM_ALLOWED_CHAT_ID`. Chưa cấu hình thì cảnh báo vẫn được ghi trên trang.

### Chạy từ trình duyệt (hẹn giờ JavaScript)
Trên trang có ô **Tự chạy từ trình duyệt mỗi 5 phút khi trang này đang mở** (mặc định bật, nhớ theo trình duyệt)
và nút **Chạy ngay**:
- Khi mở trang và sau mỗi 5 phút, JavaScript gọi API `monitor_tick` (cần đăng nhập, có CSRF).
- Máy chủ khởi chạy `cpu_monitor_run.php` **ở nền** bằng PHP dòng lệnh rồi trả lời ngay, không giữ request chờ.
  Trong Apache, `PHP_BINARY` là `httpd.exe`, nên đường dẫn PHP được suy ra từ `extension_dir`
  (ví dụ `C:\wamp64\bin\php\php8.1.33\php.exe`). Ghi đè bằng `CPU_MONITOR_PHP=<đường dẫn php.exe>` trong `.env`.
- Trang hiện “Đang chạy theo dõi… m:ss” và hỏi lại mỗi 10 giây. Khi xong, trang cập nhật bảng, dòng “Lần chạy cuối”,
  rồi đếm ngược “Lần chạy tới sau m:ss”.
- **Không chạy trùng**: máy chủ bỏ qua nếu lần trước còn chạy (khoá `run.lock`) hoặc mới bắt đầu chưa đủ 5 phút.
  Mở nhiều tab, hay vừa bật JavaScript vừa có Task Scheduler, vẫn chỉ chạy 5 phút/lần.
  “Chạy ngay” bỏ qua mốc 5 phút, nhưng vẫn không chạy khi lần trước chưa xong.
- Hạn chế: đóng trang, máy tính ngủ, hay trình duyệt làm chậm tab nền thì sẽ không chạy, hoặc chạy trễ.
  Muốn theo dõi liên tục 24/7, dùng lịch hệ thống bên dưới.

### Lập lịch hệ thống
**Windows (WAMP)**: tạo tác vụ chạy `php-win.exe` (không mở cửa sổ) mỗi 5 phút, bằng tài khoản Windows chạy WAMP.
Trang hiện sẵn lệnh đúng đường dẫn khi chưa có lịch; ví dụ:
```powershell
schtasks /Create /TN "CPU Monitor VPS" /SC MINUTE /MO 5 /F /TR "\"C:\wamp64\bin\php\php8.1.33\php-win.exe\" \"D:\Note\cpu_monitor_run.php\""
```
```powershell
schtasks /Run /TN "CPU Monitor VPS"
```
Muốn xem kết quả trên màn hình, chạy bằng `php.exe`:
```powershell
C:\wamp64\bin\php\php8.1.33\php.exe D:\Note\cpu_monitor_run.php --no-telegram
```

**Linux**: thêm cron
```cron
*/5 * * * * /usr/bin/php /var/www/html/cpu_monitor_run.php >> /var/log/cpu-monitor.log 2>&1
```

Trang báo “bộ lập lịch có vẻ đã dừng” nếu lần chạy cuối cách hơn 15 phút.

Tham số dòng lệnh:
- `--no-telegram`: không gửi tin.
- `--vps-file=FILE --data-dir=DIR`: chạy thử với danh sách VPS và thư mục dữ liệu khác. Hồ sơ VPS có thể dùng
  `ssh_key` (đường dẫn private key) thay cho `password`.
- `--probe=N`, `--diagnose=N`: dùng nội bộ cho tiến trình con.

Thời gian một lần chạy: khoảng 5 giây mỗi VPS chia cho số VPS song song; VPS không kết nối được tốn thêm 10 giây;
mỗi VPS cảnh báo cần thêm khoảng 1 phút chẩn đoán. Ví dụ đo thật: 3 VPS (1 cảnh báo, 2 lỗi) mất 73 giây; không cảnh báo mất 21 giây.

Dữ liệu ở `data/cpu_monitor/` chỉ gồm số liệu CPU, không có mật khẩu. Thư mục có `.htaccess` chặn truy cập web
và nằm trong `.gitignore`. Đổi thư mục bằng biến môi trường `CPU_MONITOR_DATA_DIR`.

## Quy trình xử lý CPU cao đề xuất
Công cụ xử lý được nguồn tải từ IP. Các nguyên nhân khác cần sửa trên VPS; đây là các bước đã dùng thực tế:

1. **Xác định nguyên nhân** bằng Kiểm tra các VPS đã chọn (cột Nguyên nhân chính), rồi Chi tiết & xử lý → mục
   **Nguyên nhân làm tăng CPU**. Làm theo phần “Nên làm” của các mục lớn nhất trước. Theo nhóm:
   - Nhóm đầu là php-fpm/nginx: sang bước 2.
   - Nhóm đầu là MySQL: sang bước 4.
   - Có tiến trình lạ: sang bước 5.
   - `wa`/`st` cao: vấn đề ổ đĩa hoặc nhà cung cấp, không phải do website.
2. **Lưu lượng web**:
   - IP thật tấn công/quét: chặn ngay trên trang.
   - Request chủ yếu qua Cloudflare: dùng 4.13 Chặn tấn công Website, hoặc tạo luật chặn theo User-Agent/ASN trên Cloudflare.
     Ví dụ trên .26, bot giả `Chrome/131` gửi khoảng 10.600 request/giờ, kèm `meta-webindexer` và `ClaudeBot`.
   - Bot gọi URL lỗi lặp lại (ví dụ link hỏng `${C.url}` trên .26): thêm luật nginx trả 404 sớm vào thư mục
     `/www/server/panel/vhost/nginx/extension/<site>/` để request không chạm tới PHP. Sao lưu trước, chạy `nginx -t` trước khi reload.
3. **Tác vụ nền chồng lấn**: kiểm tra `/etc/cron.d/`, `crontab -l` và Cron của aaPanel.
   Ví dụ trên .26, WP-CLI `cron event run` cho nhiều site chạy 10 phút/lần nhưng mỗi vòng lâu hơn 10 phút, nên các vòng chồng lên nhau.
   Cách sửa là thêm `flock -n` (không chạy chồng), `nice` (ưu tiên thấp) và `timeout` (giới hạn mỗi site).
4. **MySQL**: xem truy vấn chạy lâu trong bảng; tìm plugin hoặc trang gây ra, thêm cache hoặc index; tắt plugin nặng nếu cần.
5. **Tiến trình lạ**: ghi lại PID, user, lệnh; kiểm tra file thực thi và cron của user đó. Quét webshell các website
   trên VPS bằng 4.16. Chỉ chặn hoặc xoá sau khi xác nhận là mã độc.
6. **Cấu hình PHP**: nếu PHP-FPM ngốn CPU dù lưu lượng không lớn, kiểm tra cấu hình PHP:
   - `php-fpm -m` thiếu `Zend OPcache` hoặc ionCube: có thể `php.ini` bị lỗi cú pháp, khiến PHP bỏ qua **toàn bộ** file
     (ví dụ trên .115: giá trị `sendmail_path` có dấu `=` mà không đặt trong ngoặc kép). Sửa, sao lưu, rồi khởi động lại PHP-FPM.
   - OPcache đầy (tỷ lệ trúng cache thấp) trên VPS nhiều site: cân nhắc tăng `opcache.memory_consumption` và
     `max_accelerated_files`. Đây là thay đổi lâu dài, cần người quản trị đồng ý trước.
7. **Xác nhận**: bấm Kiểm tra lại sau 1–2 phút, so sánh CPU bận, load và số request với lần trước.

Mọi thay đổi lâu dài trên VPS (cron, nginx, php.ini, xoá file) đều phải sao lưu trước và được người quản trị đồng ý.

## Những gì được thay đổi trên VPS
| Thay đổi | Khi nào | Cách gỡ |
|---|---|---|
| Luật ufw/iptables `deny`/`DROP` có ghi chú `cpu-doctor` | Bấm Chặn IP | Gỡ chặn trên trang, hoặc `ufw delete deny from <ip>` |
| Kết nối đang mở của IP bị ngắt | Bấm Chặn IP | — |
| PHP-FPM khởi động lại | Bấm Khởi động lại PHP-FPM | — |
| Tiến trình bị dừng | Bấm Dừng tiến trình | — |
| Truy vấn MySQL bị dừng | Bấm Dừng truy vấn | — |
| `wp-config.php` (một dòng) và `/etc/cron.d/cpu-doctor-wpcron` | Bấm Chuyển sang cron hệ thống | Nút Hoàn tác wp-cron |
| File `/www/server/panel/vhost/nginx/extension/<site>/cpu-doctor-bots.conf`, nginx reload | Bấm Chặn bot | Gỡ chặn bot trên trang, hoặc xoá file rồi reload nginx |

Kiểm tra và theo dõi định kỳ chỉ đọc, không tạo file nào trên VPS.

## An toàn
- Đăng nhập bằng mật khẩu công cụ, chống dò (khoá 15 phút sau 5 lần sai), mọi form/request có CSRF token.
- Không bao giờ chặn: dải Cloudflare, IP nội bộ/loopback, IP của chính VPS, `ignoreip` của Fail2ban và các mục trong
  `SITE_BLOCKER_WHITELIST` (biến `.env`, phân cách bằng dấu cách hoặc dấu phẩy). Whitelist được kiểm tra lại trên VPS ngay trước khi chặn.
- Danh sách IP đưa vào script đã chuẩn hoá (chỉ gồm số, hex, `.`, `:`, `/`), nên không chèn lệnh được.
  Phiên bản PHP chỉ nhận 2–3 chữ số.
- Mật khẩu MySQL root đọc trên VPS và truyền qua biến môi trường, không đi qua máy chủ công cụ.
- Chặn bằng tường lửa áp dụng cho toàn VPS. Website sau Cloudflare chỉ thấy IP Cloudflare, nên dùng 4.13 để chặn theo IP thật.

## Kiểm thử
```powershell
php vendor/bin/phpunit tests/CpuDoctorTest.php tests/CpuMonitorTest.php
```
Test bao phủ:
- đọc output chẩn đoán;
- quy đổi %CPU theo số nhân, nhận diện tiến trình lạ;
- gộp IP qua website, lý do nghi vấn và ngưỡng;
- bảo vệ Cloudflare/whitelist, phát hiện bot giả;
- mức độ VPS và nhận định;
- đọc chi tiết website (`SITEX`/`SITEURL`/`SITEUA`) và tiến trình (`PINFO`), tương thích output cũ;
- nguyên nhân: chia CPU PHP-FPM theo request và theo thư mục worker, botnet giả trình duyệt, bot SEO/AI, điểm nóng
  `?s=`, tiến trình lạ có file đã xoá, WP-CLI chạy chồng, MySQL theo database, bot lặp lại trên nhiều site (không cộng trùng),
  phần CPU chưa xác định, thứ tự giảm dần;
- script chặn/gỡ chặn và từ chối đầu vào xấu;
- script khởi động lại PHP;
- theo dõi: đọc mẫu nhanh (gộp php-fpm, website theo thư mục worker), giữ lịch sử, các trạng thái
  (kéo dài, thường xuyên, cao lẻ, lỗi, mất kết nối, không có dữ liệu), vòng đời cảnh báo (cảnh báo, chờ, nhắc lại, hết),
  nội dung tin nhắn, ẩn URL aaPanel, biểu đồ, lưu cấu hình và Telegram.
