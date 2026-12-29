# Quét webshell các website (4.16)

Trang: `webshell_scanner.php` · Logic: `WebshellScanner.php` · Test: `tests/WebshellScannerTest.php`

Tìm webshell và mã độc PHP trong `/www/wwwroot` của nhiều VPS aaPanel cùng lúc qua SSH, rồi xử lý ngay trên trang:
**Cách ly**, **Làm sạch** (gỡ mã độc chèn vào file hợp lệ) hoặc **Xoá vĩnh viễn**.

## Chức năng

| Chức năng | Làm gì | Khôi phục được? |
|---|---|---|
| Quét | Chạy nền trên từng VPS, tìm file theo dấu hiệu webshell; trang cập nhật tiến độ bằng AJAX | Chỉ đọc, không sửa gì |
| Xem | Hiện 6000 byte đầu, kích thước, ngày sửa, chủ sở hữu, quyền, sha256 | — |
| Cách ly | Chuyển file vào kho cách ly `/root/webshell-quarantine/<ngày-giờ>/` | Có (nút **Khôi phục đợt này**) |
| Làm sạch | Gỡ các câu lệnh độc khỏi file hợp lệ, giữ phần mã còn lại | Có (bản gốc nằm trong kho cách ly) |
| Xoá vĩnh viễn file | Xoá hẳn file khỏi site, ghi nhật ký `DELETED.log` | Không |
| Xoá vĩnh viễn đợt | Xoá một đợt trong kho cách ly | Không |

## Cách dùng
1. Đặt biến môi trường `VPS_DNS_TOOL_PASSWORD` (≥ 16 ký tự) trong `.env`; đăng nhập trang bằng mật khẩu này.
   Trang chỉ chạy qua HTTPS (hoặc HTTP từ localhost). SSH vào VPS bằng tài khoản/mật khẩu trong `vps.json`.
2. Tick một hoặc nhiều VPS (có ô lọc, Chọn tất cả; lựa chọn được nhớ trong trình duyệt), chọn **Phạm vi**
   (toàn bộ file, hoặc file thay đổi trong 1/7/30 ngày) và số VPS chạy song song, bấm **Quét các VPS đã chọn**.
3. Bảng **Tổng quan** cập nhật vài giây một lần: thanh tiến độ “Site x / y · tên site”, số file đã quét,
   số file Nguy hiểm / Nghi vấn / Thấp, các website bị nhiễm. Có nút **Dừng** từng VPS và **Dừng tất cả**.
   Có thể đóng tab hoặc tải lại trang: trang tự theo dõi tiếp lượt quét đang chạy.
4. Mỗi VPS có bảng file nghi vấn. Bấm **Xem** để kiểm tra nội dung trước khi xử lý.
   - File là webshell nguyên khối (ví dụ `wp-loader.php`, `pixel.php` trong uploads): tick rồi bấm **Cách ly**,
     hoặc **Xoá vĩnh viễn** (phải gõ `XOA` để xác nhận).
   - File hợp lệ bị chèn mã (ví dụ `functions.php` của theme, `index.php`, `.user.ini`): bấm **Làm sạch**,
     đọc kỹ danh sách đoạn sẽ bị gỡ, rồi bấm **Áp dụng làm sạch**.
5. Đọc nhật ký dưới bảng: mã HTTP trang chủ trước → sau mỗi thao tác. Nếu khác trước (⚠), kiểm tra site và
   khôi phục đợt tương ứng nếu cần.

## Phương án làm việc

### Quét chạy nền trên VPS
- `start_json` ghi script quét vào `/root/.ws-scan/<mã lượt>/scan.sh` rồi chạy bằng
  `nohup setsid nice -n 19 ionice -c3` (ưu tiên CPU/ổ đĩa thấp nhất), trả về ngay khoảng 2 giây.
- Mỗi VPS chỉ một lượt quét cùng lúc; bấm quét khi đang có lượt khác thì trang theo dõi lượt đang chạy.
- `poll_json` (4 giây/lần) đọc file tiến độ và kết quả. Kết quả chỉ được tải lại khi kích thước file kết quả thay đổi.
- `cancel_json` dừng cả nhóm tiến trình và xoá thư mục lượt quét. Lượt quét cũ hơn 2 ngày tự bị dọn.
- Mã lượt quét được lưu trong `localStorage` (`ws_jobs`) để theo dõi tiếp sau khi tải lại trang.

### Những gì được quét (từng website)
- File `*.php, *.phtml, *.php[0-9], *.phar, *.inc, *.ico` nhỏ hơn 600 KB (bỏ qua `wp-content/cache`, `node_modules`, `.git`),
  dò bằng `grep -E` theo các mẫu:
  - PHAR ngụy trang PHP (`include "\160\x68\141\x72…"`, `__HALT_COMPILER`), `readfile(__FILE__)`;
  - `eval/assert` bọc hàm giải mã (`base64_decode`, `gzinflate`, `str_rot13`…);
  - chạy lệnh/mã lấy từ `$_POST/$_GET/$_REQUEST/$_COOKIE`, gọi hàm có tên lấy từ request;
  - `preg_replace` với cờ `/e`, `create_function` với dữ liệu request, làm rối kiểu `${"\x47\x4c…"}`;
  - tên shell đã biết (WSO/FilesMan, b374k, IndoXploit, Alfa, c99, r57, WPR-OWNED…);
  - nhận file upload và lưu theo đường dẫn từ request; giải mã lồng nhiều lớp; chuỗi base64 rất dài.
- Mọi file PHP trong `wp-content/uploads` (bỏ `index.php` rỗng ≤ 120 byte).
- File PHP lạ ở thư mục gốc site WordPress (ngoài danh sách file lõi WordPress).
- Dòng `auto_prepend_file`, `auto_append_file`, `SetHandler`/`AddHandler`/`AddType` chạy PHP trong file ảnh
  ở `.user.ini`, `.htaccess`, `wp-content/uploads/.htaccess`.

### Phân loại mức độ
- **Nguy hiểm**: khớp dấu hiệu webshell rõ ràng; file Nghi vấn có từ 2 dấu hiệu trở lên cũng được nâng lên Nguy hiểm.
- **Nghi vấn**: giải mã lồng nhau, chuỗi base64 dài, PHP trong uploads, PHP lạ ở thư mục gốc.
- **Thấp**: dấu hiệu nằm trong plugin bảo mật/sao lưu (Wordfence, Sucuri, UpdraftPlus…) vốn chứa chữ ký mẫu.
- Kết quả là gợi ý; luôn bấm **Xem** trước khi xử lý.

### Cách ly
- Kiểm tra từng file là file thật (không phải symlink) và nằm trong `/www/wwwroot/<site>/`.
- Gỡ cờ `chattr +i` nếu webshell tự khoá, rồi `mv` vào `/root/webshell-quarantine/<YYYYmmdd-HHMMSS>/files/<site>/…`.
- Ghi `MANIFEST.tsv` (đường dẫn, kích thước, ngày sửa, chủ:nhóm, quyền, sha256) và `KIND=quarantine`.
- **Khôi phục**: chuyển file về chỗ cũ, trả lại chủ sở hữu và quyền; không ghi đè nếu đã có file cùng tên.

### Làm sạch
1. `clean_preview_json` tải toàn bộ file (tối đa 1 MB) về máy chạy công cụ, kiểm tra sha256.
2. Tách file PHP thành các câu lệnh cấp ngoài cùng bằng `token_get_all` (không dùng regex trên cả file), rồi:
   - gỡ câu lệnh khớp dấu hiệu độc: `eval(base64_decode(...))`, `eval($_POST[..])`, `system($_REQUEST[..])`,
     `$_POST['f']($_POST['a'])`, `eval($bien)`, `preg_replace` cờ `/e`, `${"\x47…"}`, nạp PHAR, tên webshell…;
   - gỡ thêm các biến chứa mã mã hoá mà câu lệnh độc dùng (`$x = 'base64…'; $y = base64_decode($x);`);
   - xoá khối `<?php ?>` rỗng còn lại (ví dụ đoạn chèn ở đầu file `<?php @eval(...); ?><?php …`).
   - Với `.user.ini`/`.htaccess`: bỏ dòng nạp thêm PHP, giữ dòng `auto_prepend_file` của Wordfence (`wordfence-waf.php`).
3. Trang hiện từng đoạn sẽ bị gỡ (số dòng, lý do, nội dung), dấu hiệu chưa gỡ được, kích thước trước/sau.
   Không cho làm sạch khi:
   - file là PHAR ngụy trang hoặc sau khi gỡ không còn mã hợp lệ (webshell nguyên khối → hãy Xoá/Cách ly);
   - mã độc nằm trong class/function hoặc khối mã dài hơn 30 dòng (cần sửa tay hoặc thay file gốc).
4. `clean_json` **tính lại** bản làm sạch trên máy chủ công cụ (không nhận nội dung từ trình duyệt),
   kiểm tra sha256 file trên VPS vẫn giống lúc xem trước, rồi gửi nội dung mới lên VPS theo từng phần 64 KB
   (một lệnh SSH chỉ nhận tham số khoảng 128 KB) vào `/root/.ws-scan/up-<ngẫu nhiên>.b64`.
5. Script trên VPS:
   - kiểm tra lại sha256 file gốc và sha256 nội dung mới;
   - ghi ra file tạm cùng thư mục, chạy `php -n -l` bằng PHP mới nhất trong `/www/server/php/*/bin/php`; lỗi cú pháp thì huỷ;
   - sao lưu bản gốc (`cp -p`) vào đợt cách ly mới với `KIND=clean`;
   - giữ chủ sở hữu, quyền và cờ `chattr +i`; thay file bằng `mv` (nguyên tử);
   - so HTTP trang chủ trước/sau; nếu trước là 2xx/3xx mà sau là 5xx/000 thì **tự trả lại bản gốc**.
6. **Khôi phục** đợt `KIND=clean` ghi đè bản đã làm sạch bằng bản gốc.

### Xoá vĩnh viễn
- File: cùng kiểm tra như Cách ly, gỡ `chattr +i`, `rm -f`, ghi một dòng (thời gian, đường dẫn, metadata, sha256)
  vào `/root/webshell-quarantine/DELETED.log`. Không có bản sao lưu.
- Đợt cách ly: `rm -rf` thư mục đợt, ghi dòng `purge` vào `DELETED.log`.

## Những gì được tạo trên VPS
| Đường dẫn | Vai trò |
|---|---|
| `/root/.ws-scan/<YYYYmmdd-HHMMSS-xxxxxx>/` | Lượt quét: `scan.sh`, `pid`, `progress`, `out.tsv` (tự xoá sau 2 ngày) |
| `/root/.ws-scan/up-<hex>.b64` | Nội dung làm sạch đang gửi lên (xoá ngay sau khi ghi) |
| `/root/webshell-quarantine/<YYYYmmdd-HHMMSS>/` | Đợt cách ly / bản gốc trước khi làm sạch: `files/`, `MANIFEST.tsv`, `KIND` |
| `/root/webshell-quarantine/DELETED.log` | Nhật ký xoá vĩnh viễn |

Mọi thư mục trên có quyền `700`, chỉ root đọc được.

## An toàn
- Đăng nhập bằng mật khẩu công cụ, chống dò (khoá 15 phút sau 5 lần sai), mọi request có CSRF token.
- Mọi đường dẫn đều được kiểm tra: phải nằm trong `/www/wwwroot/<site>/`, không `..`, không ký tự điều khiển,
  không symlink; tối đa 300 file mỗi lần. Tên đợt và mã lượt quét được kiểm tra bằng regex chặt.
- Quét chỉ đọc, chạy ưu tiên thấp; tối đa 800 kết quả mỗi VPS và 600 giây mỗi site.
- Trước khi tin kết quả “sạch”: công cụ chỉ phát hiện dấu hiệu đã biết. Webshell mới, hoặc mã độc nằm trong
  cơ sở dữ liệu, cron hay SSH key, cần kiểm tra thêm.

## Kiểm thử
```powershell
php vendor/bin/phpunit tests/WebshellScannerTest.php
```
Test bao phủ: đọc/phân tích kết quả quét, script quét/lượt nền, kiểm tra đường dẫn, cách ly/khôi phục/xoá/xoá đợt,
làm sạch (đoạn chèn đầu file, biến chứa mã, template HTML, từ chối webshell nguyên khối, PHAR, mã trong class),
làm sạch `.user.ini`/`.htaccess`.

Đã chạy thật trên VPS 160.25.147.26 (12/2026):
- Quét 86 site, 227.150 file.
- Làm sạch một file mẫu khoá `+i` (giữ quyền, chủ sở hữu và cờ khoá).
- Chặn bản làm sạch lỗi cú pháp.
- Khôi phục đúng sha256.
- Xoá file bị khoá và xoá đợt cách ly.
