# Mini WP Toolkit

PHP thuần phối hợp aaPanel API và WP-CLI: API tạo website (virtual host) cùng MySQL database; WP-CLI chạy qua SSH trên VPS để tải và cài WordPress. Mỗi lần gửi form có thể xử lý tối đa 20 domain; tiến trình được trả về liên tục dưới dạng JSON Lines để giao diện cập nhật chính xác.

## Cấu trúc

```text
mini-wp-toolkit/
├── api/
│   └── install.php
├── src/
│   ├── AaPanelClient.php
│   ├── CloudflareSslClient.php
│   ├── RemoteWpCli.php
│   ├── VpsProfileRepository.php
│   ├── WpCliInterface.php
│   ├── WpCli.php
│   └── WordPressInstaller.php
├── .env.example
├── bootstrap.php
├── index.php
└── README.md
```

## Yêu cầu

- PHP 7.4+ với `curl`, `json` và các hàm `proc_open` được bật.
- Composer dependencies đã được cài trong thư mục gốc dự án (bao gồm phpseclib qua `vendor/autoload.php`).
- Bật extension PHP `curl`, `json` và HTTPS cho giao diện.
- Mỗi VPS trong `vps.json` cần có IP, mật khẩu SSH root ở trường `password` và aaPanel API key.
- aaPanel API đã bật; WP-CLI và thư mục `/www/wwwroot` phải dùng được trên VPS đã chọn.

## Cấu hình

Chọn VPS Profile từ `vps.json` trong giao diện. Các credential được đọc ở backend và không gửi ra HTML. Schema profile sử dụng:

- `ip`, `password`: kết nối SSH; Mini WP Toolkit luôn đăng nhập SSH bằng `root` và dùng `password` làm mật khẩu root. WP-CLI sẽ chạy với `--allow-root`.
- `aapanel_keyapi` (hoặc `api_key`, `x_http_token`, `api_token`): aaPanel API key.
- `info` (hoặc `aapanel_api_url`, `aapanel_url`, `panel_url`): URL gốc aaPanel, có thể gồm security entrance, ví dụ `https://panel.example.com/apsess_xxxxx`. Ứng dụng tự thêm `/v2` trước endpoint (`.../apsess_xxxxx/v2/site?action=AddSite`); nếu URL đã kết thúc bằng `/v2` thì không thêm lặp. Nếu thiếu URL thì mặc định `http://<ip>:8888`.
- `aapanel_api_secret` hoặc `api_secret`: secret ký request tùy chọn; mặc định dùng API key.
- `aapanel_ca_bundle`: (tùy chọn) đường dẫn local tới CA bundle PEM dùng riêng để xác minh chứng chỉ HTTPS của aaPanel; hữu ích nếu panel dùng CA nội bộ. Không dùng file leaf/server certificate trừ khi chứng chỉ đó tự ký và được chủ động tin cậy như CA.
- `aapanel_verify_tls`: (tùy chọn, boolean; mặc định `true`) đặt `false` để tắt xác minh chứng chỉ CA và hostname TLS chỉ cho aaPanel của VPS này. Kết nối vẫn dùng HTTPS nhưng có thể bị giả mạo/MITM; chỉ dùng khi chấp nhận rủi ro.
- `ssh_port`: SSH port tùy chọn, mặc định `22`.

Chọn phiên bản PHP trong form; lựa chọn được gửi tới aaPanel API khi tạo từng virtual host. Danh sách gồm PHP 7.4 và PHP 8.0–8.5; phiên bản đã chọn phải được cài đặt trong aaPanel trên VPS. `AAPANEL_PHP_VERSION` trong `.env.example` (mặc định `84`) đặt lựa chọn ban đầu của form, `AAPANEL_WEBROOT` đặt document root (mặc định `/www/wwwroot`), và `WP_CLI_BINARY` chọn WP-CLI executable trên VPS (mặc định `wp`). Để tắt xác minh TLS cho một VPS, thêm thuộc tính JSON boolean sau vào đúng entry VPS trong `vps.json`:

```json
"aapanel_verify_tls": false
```

Mặc định là `true`; khi đặt `false`, aaPanel API bỏ qua xác minh chứng chỉ CA và hostname, nhưng kết nối vẫn dùng HTTPS. Giao diện sẽ hiện cảnh báo và log ghi lại trạng thái này. API key có nguy cơ bị lộ nếu kết nối bị giả mạo/MITM; chỉ dùng khi chấp nhận rủi ro. Biến môi trường `AAPANEL_VERIFY_TLS` có thể đặt mặc định toàn cục nếu profile không khai báo khóa trên; `vps.json` được ưu tiên.

Đặt `MINI_WP_LOG_DIR` thành đường dẫn tuyệt đối ngoài document root để chọn thư mục ghi nhật ký; mặc định là `.mini-wp-toolkit/logs` bên ngoài thư mục ứng dụng. Tài khoản PHP cần quyền tạo/ghi thư mục này. Nhật ký được ghi theo ngày thành `install-YYYY-MM-DD.jsonl`, khóa quyền thư mục/file lần lượt `0700`/`0600` trên hệ điều hành hỗ trợ, và không tự xóa file cũ.

Không đưa API key/secret hoặc SSH password vào HTML hay gửi chúng từ trình duyệt. Đảm bảo `password` trong VPS profile là mật khẩu SSH của root và máy chủ cho phép SSH root login; giữ xác thực TLS của aaPanel bật. Nếu panel dùng chứng chỉ tự ký, cài CA tin cậy thay vì tắt xác minh TLS.

Nếu Cloudflare hoặc aaPanel báo lỗi `unable to get local issuer certificate`, cấu hình CA bundle PEM đáng tin cậy trong `MINI_WP_CA_BUNDLE` hoặc `curl.cainfo` của đúng `php.ini` mà PHP web đang dùng. Trên Windows/WAMP, tải bundle CA công khai từ `https://curl.se/ca/cacert.pem`, đặt ở vị trí đọc được, rồi khai báo trong `php.ini`:

```ini
curl.cainfo = "C:/path/to/cacert.pem"
openssl.cafile = "C:/path/to/cacert.pem"
```

Khởi động lại Apache sau khi thay đổi `php.ini`; kiểm tra cấu hình PHP web thực sự đang dùng vì CLI và Apache có thể nạp các `php.ini` khác nhau. Mặc định, cả hai API client xác minh TLS. Nếu chỉ aaPanel dùng CA riêng/tự ký, đặt `aapanel_ca_bundle` trong VPS entry của `vps.json` thành đường dẫn local tới PEM của CA phát hành chứng chỉ panel; giá trị này không được gửi tới giao diện. Chỉ tin CA nội bộ/tự ký sau khi xác minh fingerprint/chủ thể qua kênh tin cậy; không đơn thuần tin chứng chỉ server bất kỳ. Mọi bundle phải là file đọc được. Chỉ tắt xác minh aaPanel qua `aapanel_verify_tls: false` khi chấp nhận rủi ro; không tắt xác minh TLS cho Cloudflare.

## Chạy thử

Trỏ document root của virtual host riêng tới thư mục `mini-wp-toolkit`, thiết lập các biến môi trường tùy chọn rồi mở URL bằng HTTPS. Có thể chạy PHP built-in server để kiểm tra giao diện:

```sh
php -S 127.0.0.1:8000 -t mini-wp-toolkit
```

**Không public công cụ trực tiếp ra Internet.** UI/API không có đăng nhập riêng; bắt buộc đặt phía sau VPN/IP allowlist hoặc xác thực của reverse proxy, dùng HTTPS và giới hạn quyền OS của PHP. Endpoint yêu cầu CSRF token nhưng CSRF không thay thế xác thực và không ngăn gọi trực tiếp từ bên ngoài. PHP kết nối tới VPS đã chọn qua aaPanel API và SSH; WP-CLI chạy trên VPS đó.

## Quy trình cài đặt

Chọn VPS, nhập domain và thông tin Admin WP. Với từng domain, quy trình phối hợp hai giao thức theo thứ tự:

1. AaPanel API dùng `/site?action=get_site_list` để tìm site theo domain chính xác. Nếu không tìm thấy site khớp, bỏ qua bước dọn dẹp và tiếp tục tạo mới. Nếu tìm thấy, Toolkit tra database theo tên hash bằng endpoint dữ liệu tương thích legacy, xóa database đó nếu có, rồi xóa vhost cùng document root của site. Cách này tránh nhánh `/v2/data` đang lỗi trên một số phiên bản aaPanel. Không xóa site có domain chỉ là alias hay database khác.
2. AaPanel API `POST /site?action=AddSite` tạo virtual host trong document root đã cấu hình.
3. AaPanel API `POST /database?action=AddDatabase` tạo database và user MySQL.
4. SSH vào VPS, chạy WP-CLI `wp core download` trong thư mục site.
5. Chạy `wp config create` để ghi thông tin kết nối vào `wp-config.php`.
6. Chạy `wp core install` để tạo tài khoản quản trị WordPress.

Các lệnh/API tương ứng được gửi theo từng sự kiện tiến trình và hiển thị dưới kết quả của bước. Mật khẩu database và mật khẩu Admin được che trong nội dung lệnh; credential aaPanel/SSH không được gửi tới trình duyệt. Tên database/user được tạo xác định từ hash domain; mật khẩu database được sinh ngẫu nhiên riêng cho từng domain trên server và chỉ dùng để cấu hình database/ghi vào `wp-config.php`. Mật khẩu admin WP vẫn do người dùng nhập. URL WordPress mặc định dùng HTTP vì luồng cài cơ bản chưa cài chứng chỉ origin.

Nếu bật tùy chọn Cloudflare DNS, chỉ cần nhập API Token. Hệ thống xác minh token qua Cloudflare `/user/tokens/verify` trước khi cài đặt; token không hợp lệ/dừng sẽ ngăn mọi thay đổi. Sau đó hệ thống dò Zone ID theo từng domain và tạo/cập nhật A record proxied trỏ về IP VPS đã chọn. Quy trình bỏ qua hoàn toàn cấu hình Cloudflare SSL mode và cài chứng chỉ SSL; hãy cấu hình chứng chỉ riêng nếu cần HTTPS. Cấp token quyền Zone Read và Zone DNS Edit. Có thể chọn lưu token để dùng lần sau; token chỉ được lưu sau khi xác minh thành công, không hiển thị trong HTML, được ghi vào file JSON ngoài document root với quyền truy cập hạn chế. Theo mặc định, file nằm trong `.mini-wp-toolkit` ngoài thư mục mã nguồn; có thể đặt đường dẫn tuyệt đối khác ngoài document root bằng biến môi trường `MINI_WP_CLOUDFLARE_TOKEN_FILE`. Hãy giới hạn quyền truy cập file/thư mục này cho tài khoản PHP và quản trị viên.

`WpCli::runCommand($sitePath, $arguments)` nhận mảng argv thay vì chuỗi shell; không nhận lệnh tùy ý từ request của trình duyệt.

API trả về mỗi dòng một JSON object (`started`, `step_started`, `progress`, `error`, `completed`). Giao diện hiển thị trực tiếp tiến trình theo từng bước cùng mã phiên log để tiện tra cứu; các bước gọi aaPanel hiển thị URL tuyệt đối gồm scheme, host, port, panel path và endpoint. Lỗi HTTP aaPanel cũng chứa URL thực tế được gọi để hỗ trợ chẩn đoán 404. Nếu aaPanel trả HTTP 200 nhưng từ chối tạo site/database mà không gửi thông báo, phản hồi JSON đã lọc trường nhạy cảm sẽ được đính kèm để chẩn đoán. API key chỉ được gửi trong header, không nằm trong URL. Máy chủ ghi nhật ký JSONL cho lúc bắt đầu/kết thúc/thất bại của từng bước, domain, lệnh hoặc endpoint đã dùng, thông báo lỗi và thời lượng; có thể theo dõi file ngày hiện tại bằng `tail -f <MINI_WP_LOG_DIR>/install-YYYY-MM-DD.jsonl`. Mật khẩu database/admin, API token và credential aaPanel/SSH không được ghi nguyên văn. Nếu không thể tạo/ghi nhật ký, request cài đặt sẽ báo lỗi rõ ràng thay vì âm thầm bỏ qua. Bước thay thế domain là thao tác phá hủy: nếu site aaPanel có tên khớp domain chính xác thì xóa database Toolkit có tên hash khớp chính xác (nếu có) và document root của site; nếu không tìm thấy site khớp thì bỏ qua dọn dẹp và tiếp tục tạo mới. Không xóa database khác hoặc site nơi domain chỉ là alias. Khi một bước thất bại, quy trình dừng tại domain đó.

## Tab Tạo WP trong Auto 301

Trang tích hợp [auto301_wp.php](../auto301_wp.php) sử dụng các VPS Profile đã lưu trong `vps.json`; UI chỉ nhận ID và nhãn VPS, không nhận SSH password hoặc aaPanel API key. Profile phải có `ip`, `username`, `password`, `aapanel_keyapi`; có thể đặt thêm `aapanel_api_secret`, `aapanel_url` hoặc `panel_url`, `ssh_port`. Nếu URL aaPanel không có trong profile, mặc định dùng `http://<ip>:8888`. Cloudflare token nhập tại trang chỉ được dùng trong request hiện tại và không được lưu.

Yêu cầu bổ sung cho tab này: cài Composer dependencies (đặc biệt phpseclib), bật PHP cURL và bảo vệ route bằng xác thực ở reverse proxy hoặc VPN/IP allowlist. Token Cloudflare cần quyền đọc Accounts/Zones và sửa DNS. Zone phải tồn tại sẵn trong account đã chọn. VPS cần có aaPanel API bật, tài khoản SSH đủ quyền, WP-CLI và một web server đang hoạt động; aaPanel tạo vhost bằng web server đã cấu hình tại panel.

Tab cập nhật DNS A cho domain và `www` (proxy bật), tạo vhost/database qua aaPanel rồi chạy WP-CLI qua SSH. Để tránh ghi đè site cũ, việc cài bị dừng nếu `/www/wwwroot/<domain>` đã tồn tại. SSL hiện chỉ cấp bằng Certbot cho Nginx/Apache; OpenLiteSpeed có thể cài site khi tắt SSL. Cloudflare Origin Certificate chưa được triển khai. Trang từ chối HTTP trừ khi truy cập loopback; triển khai thật cần HTTPS, VPN/IP allowlist hoặc xác thực reverse proxy và chặn truy cập trực tiếp tới file hồ sơ VPS trên web server. Tool chưa tự rollback DNS, vhost hoặc database nếu một bước sau thất bại; xử lý tài nguyên một phần thủ công trước khi chạy lại.
