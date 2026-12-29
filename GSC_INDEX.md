# Gửi lập chỉ mục Google (6.10)

Trang: `gsc_index.php` · Logic: `GscIndexer.php` · Test: `tests/GscIndexerTest.php`

## Cách dùng

Nhập link, mỗi dòng một link, bấm **Gửi Google index**. Công cụ chỉ làm với những link bạn nhập. Với mỗi link:

1. Site chưa có trong Google Search Console (GSC) thì tự xác minh và thêm vào (xem bên dưới).
2. Hỏi Google link đã index chưa. Đã index thì bỏ qua.
3. Chưa index thì tìm sitemap của site, gửi sitemap lên GSC, và kiểm tra link có thật sự nằm trong sitemap không.

| Kết quả | Ý nghĩa và xử lý |
|---|---|
| Đã gửi | Google đã nhận sitemap có chứa link này |
| Đã gửi sitemap | Đã gửi, nhưng sitemap quá lớn hoặc có phần không đọc được nên không chắc link có trong đó |
| Đã index rồi | Không cần gửi |
| Không có trong sitemap / Không có sitemap | Google chưa nhận được link. Bấm **Mở trong GSC** → **Yêu cầu lập chỉ mục**, hoặc thêm link vào sitemap rồi gửi lại |
| Chờ xác minh | DNS chưa cập nhật xong, bấm gửi lại sau ít phút |
| Cần thêm TXT tay | Domain không có trong tài khoản Cloudflare của token, zone chưa active, hoặc token thiếu quyền sửa DNS. Tự thêm TXT với nội dung hiện trên trang rồi gửi lại |

**Kiểm tra đã index chưa** chỉ xem trạng thái, không gửi gì.

Sitemap được tìm trong `robots.txt` trước, không có thì thử `sitemap_index.xml`, `wp-sitemap.xml`, `sitemap.xml`. Website chặn máy này (HTTP 403/503, thường do
Cloudflare Under Attack) thì nhập thẳng URL sitemap, ví dụ `https://example.com/sitemap_index.xml`, để gửi đúng sitemap đó.

## Giới hạn cần biết

- Gửi **không bảo đảm** link được index. Google tự quyết định link nào và khi nào.
- Google **không có API** cho nút "Yêu cầu lập chỉ mục", nút này phải bấm tay trong GSC.
- Công cụ cố ý không dùng Indexing API: Google chỉ cho phép với trang `JobPosting` và livestream (`BroadcastEvent`), lạm dụng có thể bị thu quyền
  ([tài liệu](https://developers.google.com/search/apis/indexing-api/v3/quickstart)).

## Cài đặt (một lần)

1. `.env` có `VPS_DNS_TOOL_PASSWORD` dài ít nhất 16 ký tự (dùng chung với các công cụ khác).
2. Google Cloud Console, đúng project của `credentials.json`: bật **Google Search Console API** và **Site Verification API**.
3. **Credentials** → OAuth client đang dùng → thêm địa chỉ trang vào **Authorized redirect URIs**.
   Trang `gsc_index.php` hiện sẵn địa chỉ chính xác cần thêm.
   Google không nhận địa chỉ nội bộ như `http://cf-tool.dev1/...`. Khi mở trang ở địa chỉ đó thì vẫn thêm `http://localhost:8081/gsc_index.php`;
   cho phép xong, tab Google báo không mở được trang (bình thường, không cần chạy gì ở cổng 8081), hãy chép địa chỉ của tab đó dán lại vào trang.
4. Mở trang, đăng nhập, bấm **Kết nối Google Search Console**, chọn tài khoản Google đang quản lý GSC và tích đủ các ô quyền.

Nếu màn hình đồng ý OAuth (OAuth consent screen) đang ở chế độ **Testing**: phải thêm tài khoản Google vào **Test users**, và quyền truy cập hết hạn
sau 7 ngày, khi đó bấm **Kết nối lại**. Chuyển sang **In production** thì không bị hết hạn kiểu này.

## Tự xác minh site chưa có trong GSC

1. Xin mã xác minh của Google cho đúng domain trong link (bỏ `www.`; link của tên miền phụ thì xác minh riêng tên miền phụ đó).
2. Thêm **một bản ghi TXT** vào DNS Cloudflare (dùng `token.txt`), không sửa hay xoá bản ghi nào khác, không tạo trùng.
3. Chờ DNS cập nhật, hỏi lại Google tối đa 5 lần, mỗi lần cách 20 giây.
4. Google chấp nhận thì thêm `sc-domain:<domain>` vào GSC rồi gửi link luôn.

Hãy giữ bản ghi TXT, xoá đi có thể mất xác minh.

## Giới hạn của Google

Kiểm tra URL: 2.000 lượt/ngày và 600 lượt/phút cho mỗi website ([tài liệu](https://developers.google.com/webmaster-tools/limits)).

## Dữ liệu lưu

`data/gsc/` (đã có trong `.gitignore`, chặn tải qua web bằng `.htaccess` của Apache): `token.json` là token Google, `sites.json` là danh sách property của tài khoản, nhớ tạm 10 phút để biết link nhập vào thuộc property nào.
**Ngắt kết nối Google** xoá token trên máy, không thu hồi quyền ở Google vì `xoa_backup_ggd.php` dùng chung OAuth client.
