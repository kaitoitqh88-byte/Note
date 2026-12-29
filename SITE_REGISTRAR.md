# Khôi phục site vào aaPanel (4.19)

Trang: `site_registrar.php` · Logic: `SiteRegistrar.php` · Test: `tests/SiteRegistrarTest.php`

## Mục đích

Đôi khi trong `/www/wwwroot` có thư mục site đang chạy bình thường (có vhost nginx/apache và SSL) nhưng site đó
**không có trong danh sách Website của aaPanel**. Trường hợp hay gặp là site được chuyển từ VPS khác sang: file và vhost đã chép
qua, nhưng site chưa được đăng ký vào CSDL aaPanel. Khi đó aaPanel không quản lý được site: không đổi PHP, SSL, redirect hay
sao lưu được, và các công cụ dựa trên danh sách site (4.10, 4.17, 4.18…) cũng bỏ sót nó.

Công cụ này tìm các thư mục đó trên nhiều VPS và đăng ký lại vào aaPanel **mà không đụng tới vhost, SSL hay file site**.

## Cách làm

1. **Chọn VPS** (lấy từ `vps.json`, hỗ trợ `ssh_key` hoặc mật khẩu), bấm **Quét các VPS đã chọn**. Quét song song nhiều VPS (mặc định 4).
2. Trên mỗi VPS, script Python **chỉ đọc**:
   - đọc bảng `sites` (tên, đường dẫn) và `domain` trong `/www/server/panel/data/default.db`, mở ở chế độ read-only;
   - liệt kê thư mục con của `/www/wwwroot`, bỏ các thư mục đã thuộc một site trong aaPanel (trùng đường dẫn, là thư mục cha hoặc con);
   - đọc các vhost `/www/server/panel/vhost/nginx/*.conf` và `/www/server/panel/vhost/apache/*.conf`, lấy `root`/`DocumentRoot`,
     `server_name`/`ServerName`/`ServerAlias`, `listen`, phiên bản PHP (`enable-php-XX`) và việc có SSL hay không;
   - ghi nhận thư mục có `wp-config.php` (WordPress) hoặc có file index.
3. Phân loại từng thư mục chưa đăng ký:

   | Trạng thái | Ý nghĩa | Làm gì |
   |---|---|---|
   | **Sẵn sàng đăng ký** | Có đúng một vhost trỏ vào thư mục (hoặc thư mục con như `public`), tên vhost là tên miền hợp lệ, không trùng site nào | Đăng ký được |
   | **Không có vhost** | Không vhost nào trỏ vào thư mục | Thêm bằng aaPanel: Website → Add site, chọn đúng thư mục (aaPanel tự tạo vhost) |
   | **Vhost trỏ chỗ khác** | Có vhost cùng tên thư mục nhưng `root` là thư mục khác (ví dụ khác chữ hoa/thường) | Kiểm tra tay xem thư mục nào là bản đang chạy |
   | **Nhiều vhost** | Nhiều vhost cùng trỏ vào thư mục, và không có vhost nào trùng tên thư mục | Kiểm tra tay |
   | **Trùng tên** | aaPanel đã có site cùng tên, tên miền chính đã thuộc site khác, hoặc hai thư mục ra cùng một tên site | Kiểm tra tay |
   | **Bỏ qua** | `default`, tên bắt đầu bằng `#` hoặc `.`, đuôi `.bak/.old/.del/.disabled`, hoặc tên vhost không phải tên miền | Không làm gì |

4. Với site sẵn sàng:
   - **tên site** = tên file vhost (bỏ `.conf`), giống cách aaPanel đặt tên;
   - **đường dẫn** = thư mục trong `/www/wwwroot`;
   - **tên miền** = các tên trong `server_name`, bỏ tên không hợp lệ, IP, `_`, tên trùng và tên đã thuộc site khác (có ghi chú);
   - **cổng** của tên miền = cổng HTTP trong `listen` (không tính 443/ssl), mặc định 80;
   - **mô tả** = mặc định của aaPanel (tên miền thay `.` bằng `_`).

## Đăng ký

Bấm **Đăng ký các dòng đã chọn vào aaPanel** cho từng VPS, hoặc **Đăng ký tất cả dòng đã chọn** cho mọi VPS đã quét.

- Trước khi ghi, server **quét lại** VPS và chỉ đăng ký các thư mục vẫn ở trạng thái sẵn sàng. Trình duyệt chỉ gửi tên thư mục; mọi dữ liệu ghi vào CSDL đều lấy từ lần quét mới này.
- Script ghi mọi thay đổi trong **một transaction** trên `default.db`. Với mỗi site, nó kiểm tra lại: thư mục còn tồn tại, aaPanel chưa có site cùng tên hoặc cùng đường dẫn, tên miền chính chưa thuộc site khác.
  Site không qua được bị bỏ qua và có ghi lý do.
- Mỗi site thêm **1 dòng vào bảng `sites`** (`status=1`, `project_type=PHP`) và **1 dòng vào bảng `domain` cho mỗi tên miền**.
- **Không sửa** vhost, rewrite, SSL, file site, `.user.ini`; **không tải lại** nginx/apache. Site đang chạy không bị gián đoạn.
- Danh sách ID đã thêm được lưu vào `/www/server/panel/data/site_registrar/registered-<ngày-giờ>.json` trên VPS (quyền 600).

Site được đăng ký với loại **PHP** (không phải loại WP Toolkit của aaPanel) vì loại WP cần thêm dữ liệu riêng của WP Toolkit.
Site WordPress vẫn chạy và quản lý bình thường như một site PHP.

## Hoàn tác

Sau khi đăng ký, trên thẻ VPS có nút **Hoàn tác lần đăng ký …**. Nút này đọc file `registered-<ngày-giờ>.json` và xoá đúng các dòng đã thêm:

- chỉ xoá dòng `sites` vẫn cùng ID, tên và đường dẫn như lúc thêm, cùng các dòng `domain` đã thêm cho site đó;
- site đã bị đổi tên/đường dẫn trong aaPanel sau khi đăng ký thì được giữ lại và báo ra;
- mỗi file chỉ hoàn tác được một lần.

Hoàn tác **không** xoá thư mục, vhost hay SSL. Nút hoàn tác chỉ có trên trang ngay sau khi đăng ký; nếu đã tải lại trang thì file vẫn còn trên VPS để xử lý tay.

## Lưu ý

- Sau khi đăng ký, aaPanel đọc trạng thái PHP, SSL, rewrite… trực tiếp từ vhost hiện có, nên thông tin trên aaPanel khớp với site đang chạy.
- Nếu aaPanel không hiện ngay site mới, tải lại trang Website của aaPanel.
- Mật khẩu đăng nhập công cụ dùng chung `VPS_DNS_TOOL_PASSWORD` trong `.env`; truy cập phải là HTTPS hoặc localhost.

## Ví dụ: 142.91.101.144 (22/12/2026)

aaPanel có 32 site; `/www/wwwroot` có 39 thư mục chưa đăng ký:

- 35 thư mục sẵn sàng (WordPress, PHP 8.4, có SSL, đã có vhost nginx và đang chạy);
- `da888.us.com`: không có vhost;
- `applebookshop.co.uk`: vhost trỏ tới `AppleBookshop.co.uk` (khác chữ hoa);
- `#ind444.in.net` và `default`: bỏ qua.

## Sửa DB_USER / DB_PASSWORD trong wp-config.php

Logic: `WpDbCredentialFixer.php` · Test: `tests/WpDbCredentialFixerTest.php` · Cùng trang `site_registrar.php`, phần dưới.

### Mục đích

Sau khi chép site từ VPS khác hoặc clone từ một source chung, nhiều site WordPress trong danh sách **Website** (không phải WP Toolkit)
có `wp-config.php` dùng một user MySQL chung (ví dụ `m_mu88vn_in_ne_7ef8`), hoặc database không có trong mục **Database** của aaPanel,
hoặc aaPanel lưu mật khẩu cũ. Khi đó không quản lý/sao lưu database qua aaPanel được và WP Toolkit báo
"DB_USER trong wp-config khác user aaPanel". Công cụ đưa mọi site về dạng **DB_USER = DB_NAME, mỗi site một user riêng**, và aaPanel lưu đúng mật khẩu.

### Kiểm tra (chỉ đọc)

Bấm **Kiểm tra wp-config trên các VPS đã chọn**. Trên mỗi VPS, script:

1. lấy các site trong bảng `sites` có `project_type` khác `WP2` và không có trong `wordpress_onekey`, có `wp-config.php`;
2. đọc `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_HOST` (chỉ nhận `define()` là chuỗi cố định, xuất hiện đúng một lần, bỏ dòng đã comment);
3. thử đăng nhập MySQL bằng thông tin hiện tại (`DB_HOST` phải là `localhost`/`127.0.0.1` của chính VPS);
4. đọc bảng `databases` của aaPanel, danh sách user MySQL (bằng root MySQL mà aaPanel lưu trong bảng `config`), và user mà mọi wp-config.php trên VPS đang dùng.

Mật khẩu (của site và root MySQL) chỉ được dùng trên VPS, **không trả về trình duyệt**. Lệnh SQL có mật khẩu đi qua stdin để không hiện trong danh sách tiến trình.

Ngoài user và mật khẩu, database còn phải **gắn với site** trong aaPanel: cột `pid` của dòng `databases` = ID site. Thiếu bước này,
nút Migrate sang WP Toolkit báo **"The database bound to the website was not found. Please modify the configuration file and try again"**.

| Kết quả | Điều kiện | Việc sẽ làm |
|---|---|---|
| **Đã đúng** | DB_USER = DB_NAME, aaPanel lưu đúng mật khẩu, database đã gắn với site | Không làm gì |
| **Cần sửa · sync** | DB_USER = DB_NAME, đăng nhập được, nhưng database chưa có trong aaPanel, aaPanel lưu mật khẩu khác, hoặc chưa gắn site | Thêm dòng `databases` hoặc sửa mật khẩu aaPanel cho khớp wp-config, gắn `pid`. **Không đụng MySQL và wp-config** |
| **Cần sửa · use_panel** | User tên DB_NAME đăng nhập được bằng mật khẩu aaPanel lưu (wp-config đang dùng user khác, ví dụ bị cắt còn 16 ký tự, hoặc sai mật khẩu) | Sửa DB_USER/DB_PASSWORD trong wp-config theo aaPanel, gắn `pid`. **Không đụng MySQL** |
| **Cần sửa · reset** | DB_USER khác, đăng nhập được; user DB_NAME đã có trong MySQL nhưng không wp-config nào dùng và mật khẩu aaPanel không đúng | Đặt mật khẩu mới cho user DB_NAME, sửa wp-config, ghi vào aaPanel |
| **Cần sửa · create** | DB_USER khác, đăng nhập được; chưa có user DB_NAME | Tạo user MySQL tên DB_NAME với mật khẩu mới, sửa wp-config, ghi vào aaPanel |
| **Không sửa được** | cả wp-config lẫn mật khẩu aaPanel đều không đăng nhập được; DB_HOST ở máy khác; aaPanel ghi user khác cho database; database đang gắn với site khác còn tồn tại; user DB_NAME đang được wp-config khác dùng; tên dài quá giới hạn user MySQL (32 ký tự, MariaDB 80); không đăng nhập được root MySQL | Xử lý tay |

### Sửa

Chọn dòng, bấm **Sửa wp-config các dòng đã chọn**. Trình duyệt chỉ gửi ID site; script **kiểm tra lại từng site** ngay trước khi sửa.

- **sync**: chỉ ghi bảng `databases` của aaPanel (`UPDATE password, pid` hoặc `INSERT` với `username = name = DB_NAME`, `accept = 127.0.0.1`, `pid` = ID site, `ps` = tên site).
- **use_panel / reset / create**:
  1. sao lưu wp-config.php vào `/www/server/panel/data/site_registrar/dbfix-<ngày-giờ>/<id>-wp-config.php` (root, quyền 600, **ngoài thư mục web**);
  2. *reset*: lưu `SHOW CREATE USER` của từng host của user DB_NAME (để hoàn tác), `ALTER USER … IDENTIFIED BY` mật khẩu ngẫu nhiên 20 ký tự,
     thêm `GRANT ALL` trên database nếu chưa có, tạo thêm host `localhost`/`127.0.0.1` còn thiếu.
     *create*: tạo `DB_NAME`@`localhost` và `DB_NAME`@`127.0.0.1`, `GRANT ALL` trên đúng database đó.
     *use_panel*: không đụng MySQL, dùng mật khẩu aaPanel lưu;
  3. thử đăng nhập bằng thông tin mới; lỗi thì trả MySQL lại như cũ và bỏ qua site;
  4. chỉ thay hai dòng `define( 'DB_USER', … )` và `define( 'DB_PASSWORD', … )`, ghi đè tại chỗ (giữ chủ sở hữu và quyền file);
  5. kiểm tra cú pháp bằng `php -n -l` và đọc lại giá trị; lỗi thì trả lại file cũ và trả MySQL lại như cũ;
  6. ghi vào aaPanel như sync. User cũ (ví dụ user chung) **giữ nguyên**, các site khác dùng nó không bị ảnh hưởng.
- Mỗi thay đổi được ghi vào `/www/server/panel/data/site_registrar/dbfix-<ngày-giờ>.json` (quyền 600).

### Hoàn tác

Nút **Hoàn tác lần sửa …** đọc file `dbfix-<ngày-giờ>.json`, làm ngược từng site: xoá dòng `databases` đã thêm hoặc trả lại mật khẩu/pid cũ;
với site đã sửa wp-config thì trả lại file từ bản sao, trả lại mật khẩu cũ của user có sẵn (từ `SHOW CREATE USER` đã lưu), bỏ quyền đã thêm và xoá user đã tạo. Nếu wp-config.php đã bị sửa sau đó thì giữ nguyên file
và user, có báo ra. Mỗi file chỉ hoàn tác được một lần.

### Ví dụ: 142.91.101.144 (22/12/2026, mới chỉ kiểm tra, chưa sửa)

67 site, bỏ qua 29 site WP Toolkit; 36 site WordPress còn lại đều kết nối DB được:

- 14 site DB_USER = DB_NAME nhưng aaPanel lưu mật khẩu cũ → sync (cập nhật mật khẩu aaPanel);
- 13 site DB_USER = DB_NAME nhưng database chưa có trong aaPanel → sync (thêm vào aaPanel);
- 9 site dùng user khác (5 site dùng chung `m_mu88vn_in_ne_7ef8`) → create.

Lưu ý: nếu lấy mật khẩu aaPanel ghi vào wp-config cho 14 site đầu thì site sẽ mất kết nối DB, vì mật khẩu aaPanel lưu không còn đúng;
vì vậy với site đã đúng user, công cụ cập nhật aaPanel theo wp-config chứ không làm ngược lại.

### Ví dụ: 160.25.147.26 (22/12/2026)

Lần chạy 22:00 sửa 18 site (đều là sync), sau đó cả 18 đã chuyển được sang WP Toolkit. 47 site còn lại bị báo lỗi khi Migrate vì
database có `pid` trống. 46 site trong số đó có wp-config dùng user bị cắt còn 16 ký tự (ví dụ `pcreviewer_org_w`), còn user đầy đủ
`pcreviewer_org_wp` do aaPanel tạo vẫn đăng nhập được bằng mật khẩu aaPanel. twocoasttable.com có mật khẩu wp-config không còn đúng.
Bản sửa ngày 22/12 xếp cả 47 site vào **use_panel**: chỉ sửa wp-config và gắn `pid`, không đụng MySQL.
