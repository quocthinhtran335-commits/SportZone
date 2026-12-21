# Kiểm thử SportZone

Thư mục kiểm thử được chia theo loại:

- `php/`: Kiểm thử API, database và logic nghiệp vụ bằng PHP CLI (cần MySQL đang chạy với các test tạo DB tạm).
  - Ví dụ: `C:\xampp\php\php.exe tests/php/auth.php`
- `js/`: Unit test Node.js cho frontend JS và realtime WebSocket (không cần MySQL).
  - Chạy tất cả: `node --test tests/js/*.test.mjs`
- `ui/`: Kiểm thử giao diện bằng Python Playwright + Chromium.
  - Ví dụ: `python tests/ui/wishlist_ui.py`
