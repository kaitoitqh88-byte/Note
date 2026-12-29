# Gỡ website: 301, source, thư mục, DNS (4.17)

Trang: `site_decommission.php` · Logic: `SiteDecommissioner.php` · Test: `tests/SiteDecommissionerTest.php`

Dán danh sách website (domain). Với từng domain, công cụ làm tối đa 4 việc, mỗi việc bật/tắt riêng:

| Bước | Làm gì | Ở đâu | Khôi phục được? |
|---|---|---|---|
| 1. Gỡ trỏ 301 | Gỡ Redirect Rules (Rulesets, pha `http_request_dynamic_redirect`) và Page Rules `forwarding_url` của domain | Cloudflare, zone của domain | Không (tạo lại bằng 4.x Bulk Redirect) |
| 2. Xoá source | Sao lưu rồi xoá site aaPanel chứa domain, kèm thư mục, database và FTP | VPS aaPanel trong `vps.json` | Có, từ bản sao lưu |
| 3. Xoá thư mục (mặc định tắt) | Sao lưu rồi xoá `/www/wwwroot/<domain>` còn sót sau khi gỡ site, hoặc không thuộc site aaPanel nào | VPS aaPanel | Có, từ bản sao lưu |
| 4. Xoá DNS | Xoá các DNS record của domain, hoặc xoá cả zone | Cloudflare | Không |

## Cách dùng
1. Đặt `VPS_DNS_TOOL_PASSWORD` (≥ 16 ký tự) trong `.env`, đăng nhập trang bằng mật khẩu này.
   Trang chỉ chạy qua HTTPS (hoặc HTTP từ localhost).
2. Dán danh sách domain (mỗi dòng một domain; chấp nhận URL, `www.`, domain tiếng Việt).
   Chọn các bước, cách sao lưu và cách xoá DNS:
   - **3. Xoá thư mục** mặc định tắt; tick để bật. Tick thêm **Tìm thư mục trên mọi VPS (chậm)** khi domain không còn trỏ về VPS
     (DNS đã xoá trước đó): công cụ SSH lần lượt vào mọi VPS trong `vps.json` để tìm thư mục.
   - **Sao lưu**: *Nén* vào `/www/backup/site_decommission/<site>-<ngày-giờ>/site.tar.gz` (mặc định),
     hoặc *Chuyển* thư mục sang `/www/pending_delete/<site>-<ngày-giờ>/files` để xoá tay sau.
     Cả hai cách đều dump từng database của site thành `db-<tên>.sql.gz` trong cùng thư mục.
   - **DNS**: *Chỉ xoá record* (mặc định) hoặc *Xoá cả zone*. Xoá zone chỉ áp dụng khi domain chính là zone gốc;
     subdomain luôn chỉ xoá record.
3. Bấm **Xem trước**. Công cụ đọc Cloudflare và aaPanel cho từng domain, **chưa thay đổi gì**, rồi hiện bảng:
   zone, VPS, từng rule/record sẽ bị xoá, site aaPanel (ID, thư mục, database, các domain của site) và nơi sao lưu.
4. Bỏ tick những gì không muốn chạy, gõ `XOA` vào ô xác nhận, bấm **Chạy các mục đã chọn** và xác nhận lần nữa.
5. Trang chạy lần lượt từng domain, từng bước bằng AJAX; mỗi ô hiện ✅/❌ và chi tiết. Domain lỗi không làm dừng domain khác.
   Nút **Dừng sau domain hiện tại** để ngắt giữa chừng. Chạy xong, bấm **Xem trước** lại để kiểm tra.

## Phương án làm việc

### 1. Gỡ trỏ 301
- `bulk_redirect_manager.php` tạo redirect trên Cloudflare bằng `CloudflareAPI::bulkRedirectManager()`:
  Rulesets (Redirect Rules) với biểu thức `(http.host eq "domain") or (http.host eq "www.domain")` hoặc
  `http.request.full_uri eq "https://domain/"`, hoặc Page Rules `forwarding_url`. Công cụ gỡ đúng ở đó.
- Rule thuộc domain khi biểu thức nhắc tới `domain` hoặc `www.domain`. Rule không nhắc host nào (ví dụ “mọi request”)
  chỉ bị gỡ khi domain là zone gốc. Rule của subdomain khác trong cùng ruleset được **giữ lại**
  (ruleset được ghi lại chỉ với các rule giữ); ruleset chỉ còn rule của domain thì bị xoá (ruleset gốc của zone thì làm trống).
- Page Rule bị xoá khi là `forwarding_url` và URL nguồn có host `domain`, `www.domain`, `*domain` hoặc `*.domain`.
- Lúc chạy, công cụ đọc lại trạng thái thật trên Cloudflare rồi áp dụng cùng quy tắc.
- Redirect cấp WordPress/nginx của site (ví dụ do `auto301_wp.php` cài) nằm trong source nên mất theo bước 2.

### 2. Xoá source
- **Tìm VPS**:
  1. Lấy IP bản ghi A của `domain`/`www.domain` trên Cloudflare, so với `ip` trong `vps.json`.
  2. Nếu không khớp, đọc bảng `domain` (pid, tên) của mọi VPS qua API aaPanel (`/data?action=getData`, tự thử `/v2/…`
     khi gặp 404), gọi song song và lưu tạm 10 phút ở thư mục tạm của PHP (tick *Đọc lại danh sách site* để bỏ bộ nhớ tạm).
     Xác thực API giống các công cụ aaPanel khác: `request_token = md5(time + md5(aapanel_keyapi))`, header `x-http-token`,
     gọi ở gốc panel `scheme://IP:port` lấy từ trường `info` (bỏ đường dẫn bảo mật phía sau).
     VPS báo sai khoá được ghi lỗi trong bộ nhớ tạm và không bị gọi lại liên tục, vì aaPanel **khoá API 1 giờ sau 20 lần xác thực sai**.
  3. Chi tiết site luôn đọc qua SSH (tài khoản trong `vps.json`, phpseclib) từ CSDL panel
     `/www/server/panel/data/default.db` ở chế độ chỉ đọc: dòng site (ID, tên, thư mục, loại `PHP`/`WP2`), các domain,
     database (kèm tài khoản để dump), FTP, site con.
  > Lý do không dùng API cho phần này: trên aaPanel 8 các site WordPress đã chuyển sang WP Toolkit (`project_type = WP2`)
  > không có trong `getData` bảng `sites`, và phải xoá bằng `delete_wp_site` thay cho `DeleteSite`.
- **Chặn an toàn** (ô bị khoá, có lý do):
  - site còn domain khác không nằm trong danh sách đang gỡ (xoá site sẽ làm sập domain đó);
  - site con của WP Toolkit, hoặc site có site con;
  - thư mục site không nằm trong `/www/wwwroot/…` hoặc có ký tự lạ; database có tên/tài khoản lạ;
  - domain thuộc danh sách bảo vệ (mặc định `8kbetz.co`; thêm bằng biến `SITE_DECOMMISSION_PROTECTED` trong `.env`, phân tách bằng dấu phẩy).
- **Khi chạy** (một phiên SSH):
  1. Đọc lại CSDL panel; nếu ID/tên/thư mục khác bản xem trước hoặc có lý do chặn thì dừng.
  2. Script sao lưu: kiểm tra dung lượng trống, `tar -czf` (hoặc `mv` khi chọn chuyển thư mục),
     `mysqldump --single-transaction` từng database bằng tài khoản database lưu trong aaPanel (mật khẩu qua `MYSQL_PWD`).
  3. Chỉ khi sao lưu **đầy đủ** (có bản sao site và mọi database) mới xoá bằng chính mã của aaPanel, chạy bằng Python của panel
     (`/www/server/panel/pyenv/bin/python3`, giống `WpToolkitMigrator.php`):
     `panelSite().delete_wp_site()` cho site `WP2`, `panelSite().DeleteSite()` cho site thường; tham số `path=1` khi nén,
     `path=0` khi đã chuyển thư mục; `database=1`, `ftp=1`. Script kiểm tra lại ID/tên/thư mục ngay trước khi xoá.
     Sao lưu lỗi thì không xoá gì.
  4. Đọc lại CSDL panel: site phải biến mất. aaPanel chỉ xoá **một** database gắn với site; database còn sót
     (đã có bản dump) và thư mục còn sót được báo trong kết quả để xoá tay.
- Nếu aaPanel bật Thùng rác (Recycle bin), thư mục còn được giữ thêm trong `/www/.Recycle_bin`.
- Bản sao lưu/thư mục chờ xoá **không tự dọn**: xoá tay khi chắc chắn không cần, ví dụ
  `rm -rf /www/pending_delete/<site>-<ngày-giờ>`.

### 3. Xoá thư mục trong /www/wwwroot
Dùng cho thư mục **mồ côi**: site đã bị xoá khỏi aaPanel nhưng còn file, thư mục chưa từng là site aaPanel, hoặc thư mục còn sót
sau bước 2. Với site bình thường, bước 2 đã nhờ aaPanel xoá thư mục nên bước này chỉ báo “không còn”.
- **Thư mục ứng viên**: `/www/wwwroot/<domain>`, `/www/wwwroot/www.<domain>` (kể cả dạng Unicode của domain tiếng Việt) và thư mục cấp 1
  chứa thư mục của site aaPanel tìm được ở bước 2. Chỉ xoá **thư mục con trực tiếp** của `/www/wwwroot`, tên chỉ gồm chữ, số, `. _ -`,
  không bắt đầu bằng dấu chấm, không phải tên dành riêng (`default`, `html`, `www`, `wwwroot`, `phpmyadmin`, `backup`, `cgi-bin`).
- **VPS được kiểm tra**: VPS của site (bước 2), VPS có IP trùng bản ghi A của domain, và mọi VPS nếu tick “Tìm thư mục trên mọi VPS”.
- **Xem trước (chỉ đọc, script Python qua SSH)**: với mỗi thư mục, đọc có tồn tại không, là thư mục hay symlink, chủ sở hữu, số mục,
  dung lượng (`du -sk`); các site aaPanel có thư mục trùng, nằm trong hoặc chứa thư mục này (CSDL panel, chế độ chỉ đọc);
  các file cấu hình web server còn nhắc tới đường dẫn (`/www/server/panel/vhost/nginx|apache|openlitespeed/…/*.conf`).
  Site/cấu hình là “của mình” khi mọi domain của nó nằm trong danh sách đang gỡ.
- **Bị chặn** (không tick được, có lý do): symlink hoặc không phải thư mục; còn site aaPanel **khác** hoặc cấu hình web server của
  domain khác dùng thư mục; không đọc được CSDL aaPanel. Thư mục còn thuộc site đang gỡ thì vẫn “Sẵn sàng” với ghi chú
  *chỉ xoá được sau bước Xoá source*.
- **Khi chạy** (một phiên SSH mỗi VPS):
  1. Kiểm tra lại từng thư mục. Lúc này **bất kỳ** site aaPanel hay cấu hình web server nào còn dùng thư mục đều làm thư mục đó bị bỏ qua
     (thường do bước Xoá source chưa chạy hoặc bị lỗi). Thư mục đã biến mất thì báo “không còn”.
  2. Sao lưu theo lựa chọn chung:
     - *Nén*: kiểm tra dung lượng trống, `tar -czf /www/backup/site_decommission/<tên>_dir-<ngày-giờ>/folder.tar.gz`.
       Nén lỗi thì **không xoá gì**. Nén xong mới bỏ cờ `chattr +i` và `rm -rf --one-file-system`, rồi kiểm tra thư mục đã hết.
     - *Chuyển*: bỏ cờ `chattr +i`, `mv` sang `/www/pending_delete/<tên>_dir-<ngày-giờ>/files` để xoá tay sau.
  3. Script tự kiểm tra lại đường dẫn là con trực tiếp của `/www/wwwroot` và không phải symlink trước khi đụng tới.
- Hậu tố `_dir` giúp bản sao lưu thư mục không trùng với bản sao lưu của bước 2 khi chạy cùng giây.

### 4. Xoá DNS
- Chỉ xoá record: xoá mọi record có tên là `domain` hoặc `*.domain` trong zone (domain là zone gốc ⇒ toàn bộ record của zone).
- Xoá cả zone: `DELETE /zones/<id>` (hàm mới `CloudflareAPI::deleteZone`). Zone bị xoá thì mọi cài đặt, rule, SSL của zone cũng mất.
- Chạy bước này sau cùng để bước 1 còn zone mà gỡ, và để bước 3 còn tìm được VPS qua bản ghi A.

### Bảo vệ khác
- Đăng nhập bằng mật khẩu công cụ, CSRF, khoá 15 phút sau 5 lần sai, phiên hết hạn sau 1 giờ.
- Kế hoạch xem trước lưu trong phiên (1 giờ); `run_json` chỉ chạy bước có trạng thái *Sẵn sàng* trong kế hoạch đó và yêu cầu `confirm=XOA`.
- Mật khẩu database không lưu vào phiên hay bộ nhớ tạm; chỉ đọc từ aaPanel lúc chạy và chuyển cho `mysqldump` qua `MYSQL_PWD`.

## Kiểm thử
```
php vendor/bin/phpunit tests/SiteDecommissionerTest.php
```
Test phủ: chuẩn hoá danh sách domain, domain bảo vệ, nhận diện Redirect Rules/Page Rules của domain, kế hoạch DNS/zone,
URL panel aaPanel, tìm site theo bảng domain, các lý do chặn xoá source, script đọc/xoá aaPanel, script sao lưu
(chạy thật bằng bash trên thư mục tạm cho cả hai cách nén và chuyển thư mục) và đọc kết quả; bước xoá thư mục: đường dẫn an toàn,
thư mục ứng viên, lý do chặn lúc xem trước/lúc chạy, script xoá (chạy thật bằng bash: nén rồi xoá, chạy lại báo không còn,
chuyển thư mục, thư mục khác không bị đụng).
