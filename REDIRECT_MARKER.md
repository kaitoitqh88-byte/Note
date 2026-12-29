# Đánh dấu site 301 trên aaPanel (4.18)

Trang: `redirect_marker.php` · Logic: `RedirectMarker.php` · Test: `tests/RedirectMarkerTest.php`

## Mục đích

Nhìn danh sách Website trong aaPanel là biết ngay site nào đang chuyển hướng (301) sang đâu.
Công cụ ghi nhãn vào đầu **mô tả (Remark, cột `ps`)** của site:

```
301
```

## Cách làm

1. **Chọn VPS** (lấy từ `vps.json`, hỗ trợ `ssh_key` hoặc mật khẩu), bấm **Quét các VPS đã chọn**. Quét song song nhiều VPS (mặc định 4).
2. Trên mỗi VPS, script Python **chỉ đọc**:
   - đọc bảng `sites` và `domain` trong `/www/server/panel/data/default.db` (mở chế độ read-only);
   - đọc `/www/server/panel/data/redirect.conf` (mục Redirect của aaPanel);
   - gọi `curl` trang chủ `https://site/` (nếu lỗi thì thử `http://site/`), không tự đi theo chuyển hướng,
     16 site song song, timeout 8 giây. Gọi qua DNS công khai nên thấy cả 301 đặt trên Cloudflare (Redirect Rules, Page Rules).
3. Phân loại từng site:
   - **Đang chuyển hướng**: bước chuyển hướng đầu tiên trỏ ra **host khác** (http→https, www, domain phụ của chính site thì đi tiếp, không tính);
     hoặc aaPanel có chuyển hướng **toàn site** đang bật (chuyển hướng một đường dẫn riêng không tính).
   - **Chuyển hướng tạm** (302/307): chỉ đánh dấu khi bật “Đánh dấu cả chuyển hướng tạm”.
   - **Không chuyển hướng**: trang trả nội dung (200, 403, 5xx…).
   - **Không gọi được**: lỗi kết nối/timeout → không đổi gì (không gỡ nhãn cũ).
4. Đề xuất mô tả mới:
   - **Thêm nhãn** / **Sửa nhãn**: mô tả chỉ còn mã, `301` (hoặc `302`/`307`/`308` khi bật chuyển hướng tạm). Đích chuyển hướng chỉ hiện trong bảng kết quả, không ghi vào mô tả.
     Mô tả kiểu cũ `[301→đích] …` được nhận ra và đổi thành `301`.
   - **Gỡ nhãn** (tuỳ chọn “Gỡ nhãn của site không còn chuyển hướng”, mặc định bật): đặt lại mô tả mặc định của aaPanel (`ten_mien_com`); với nhãn kiểu cũ thì trả lại phần mô tả sau nhãn. Mô tả gốc chính xác nằm trong file sao lưu.
5. **Tự động ghi mô tả khi quét xong** (mặc định bật, lựa chọn được nhớ trong trình duyệt): mỗi VPS quét xong sẽ ghi ngay mọi mô tả cần đổi, không hỏi lại; kết quả và file sao lưu hiện dưới bảng của VPS đó.
6. Nếu tắt tự động: kiểm tra bảng (mô tả cũ gạch ngang → mô tả mới), bỏ chọn dòng không muốn, bấm **Ghi mô tả các dòng đã chọn** (từng VPS) hoặc **Ghi mô tả tất cả dòng đã chọn**.

## Khi ghi mô tả

- Máy chủ công cụ kiểm tra lại từng thay đổi (`RedirectMarker::validateChange`): mô tả mới chỉ được là mã chuyển hướng (`301`…) hoặc mô tả trả lại khi gỡ nhãn.
- Trên VPS: sao lưu mô tả hiện tại của các site sẽ đổi vào `/www/server/panel/data/redirect_marker/ps-<ngày-giờ>.json`,
  rồi `UPDATE sites SET ps=? WHERE id=? AND ps=?` trong một giao dịch. Site có mô tả đã bị đổi từ lúc quét sẽ **bị bỏ qua** (báo lại để quét lại).
- Chỉ đổi cột `ps`. Không đổi cấu hình site, nginx, redirect hay Cloudflare.

## Khôi phục

File sao lưu là JSON `{"time":…, "sites":[{"id","name","ps"}]}`; có thể sửa lại mô tả trong aaPanel theo file này.

## Giới hạn

- Chỉ kiểm tra trang chủ của domain chính (tên site). Site chỉ 301 một số đường dẫn sẽ không bị tính.
- Chuyển hướng bằng JavaScript/meta refresh không được phát hiện.
- Kết quả HTTP phụ thuộc DNS lúc quét: domain đã trỏ đi nơi khác vẫn được tính theo phản hồi thực tế.
