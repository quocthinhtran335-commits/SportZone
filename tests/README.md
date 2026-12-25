# Kiểm thử SportZone

Thư mục kiểm thử được chia theo loại:

- `php/`: Kiểm thử API, database và logic nghiệp vụ bằng PHP CLI (cần MySQL đang chạy với các test tạo DB tạm).
  - Ví dụ: `C:\xampp\php\php.exe tests/php/auth.php`
- `js/`: Unit test Node.js cho frontend JS và realtime WebSocket (không cần MySQL).
  - Cài phụ thuộc relay theo lockfile: `npm ci --prefix realtime`, sau đó chạy tất cả: `node --test tests/js/*.test.mjs`
- `ui/`: Kiểm thử giao diện bằng Python Playwright + Chromium.
  - Ví dụ: `python tests/ui/wishlist_ui.py`
- `ops/`: Kiểm thử vận hành và sao lưu CLI bằng Python `unittest`.
  - Ví dụ: `python3 tests/ops/backup_db.py`

## Chuẩn bị môi trường thử nghiệm

- Dùng bản sao mã nguồn và MySQL/MariaDB dành riêng cho kiểm thử. Đặt biến môi trường kết nối `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASSWORD` cho máy chủ thử nghiệm; tài khoản cần quyền tạo/xóa database tạm. Không dùng `config.local.php` của cửa hàng đang hoạt động. Tắt các tích hợp thanh toán, email và chatbot thật.
- Cần PHP 8 CLI (đúng bản PHP có trên `PATH` khi script gọi thêm tiến trình), PDO MySQL, PDO SQLite cho bài VNPay, `mbstring`, `fileinfo` và `proc_open`; bật zlib để thử cả gzip. Test cú pháp không thay thế test database.
- Các test UI dùng Python với `playwright`, `Pillow`, `zxing-cpp` và Chromium: trong môi trường Python thử nghiệm, cài `python -m pip install playwright Pillow zxing-cpp` rồi `python -m playwright install chromium`. Một số test tích hợp cần PHP CLI và database thử nghiệm, không chỉ trình duyệt.
- Chạy riêng `python3 tests/ops/backup_db.py` trên POSIX để thử sao lưu với mysqldump giả, thư mục tạm, các lỗi ghi/đóng/xuất bản và dọn bản cũ. Tùy chọn `--restore` chỉ chạy trên MariaDB riêng phục vụ kiểm thử (cổng loopback khác 3306, `DB_PORT` trỏ đúng máy thử nghiệm, root thử nghiệm không mật khẩu, có `mariadb` và `mysqldump` trong `PATH`). Lệnh này tạo database dữ liệu mẫu và khôi phục sang database tạm; không trỏ vào máy chủ thật.
