# SportZone — Cửa hàng thể thao trực tuyến (PHP + MySQL)

SportZone là hệ thống thương mại điện tử bán đồ thể thao (giày và trang phục chạy bộ, bóng rổ, bóng đá, bóng chuyền, cầu lông) xây dựng bằng **PHP 8** (PDO MySQL, session bảo mật, PHPMailer), **MySQL/MariaDB** (`utf8mb4`, lưu thời gian UTC, thống kê theo giờ Việt Nam UTC+7) và giao diện **HTML/CSS/ES Modules** cho 3 phân hệ: Khách hàng (`user/`), Quản trị viên (`admin/admin.html`) và Nhân viên (`admin/staff.html`).

---

## 1. Cài đặt nhanh trên XAMPP (Local)

1. Đặt mã nguồn vào `C:\xampp\htdocs\SportZone`.
2. Mở **XAMPP Control Panel**, bật **Apache** và **MySQL** *(không chạy bằng Live Server vì trang gọi API PHP và MySQL)*.
3. **Cài mới cơ sở dữ liệu**:
   - Mở phpMyAdmin (`http://localhost/phpmyadmin`) hoặc dùng MySQL CLI, import tệp [`database/01_install_new.sql`](database/01_install_new.sql).
   - Tệp này tự tạo database `sports_shop_db` cùng **30 bảng và 2 view**, kèm dữ liệu danh mục, thương hiệu và 126 sản phẩm mẫu.
4. **Nâng cấp từ cơ sở dữ liệu bản cũ** *(chỉ dùng nếu đã có dữ liệu trước đó)*:
   - Sao lưu database trước khi thao tác.
   - Chạy [`database/02_upgrade_existing.sql`](database/02_upgrade_existing.sql), sau đó chạy:
     ```powershell
     C:\xampp\php\php.exe tools/migrate.php
     ```
     để áp dụng và ghi nhận các migration tăng dần (`03_` đến `06_`) vào bảng `schema_migrations`.
   - Nếu cần đánh dấu đã xác thực email cho các tài khoản cũ, chạy một lần:
     ```powershell
     C:\xampp\php\php.exe tools/backfill-legacy-emails.php
     ```
5. **Cấu hình môi trường**:
   - Sao chép [`api/core/config.local.example.php`](api/core/config.local.example.php) thành `api/core/config.local.php` (tệp này đã được `.htaccess` và `.gitignore` chặn truy cập/commit), hoặc cấu hình qua biến môi trường (`APP_ENV`, `APP_URL`, `DB_*`, `MAIL_*`, `VIETQR_*`, `PAYOS_*`, `GEMINI_API_KEY`).
   - Kiểm tra hoạt động tại `http://localhost/SportZone/` và endpoint kiểm tra sức khỏe `http://localhost/SportZone/api/health.php` (`200 ok` / `503 degraded`).
6. **Cấp quyền Quản trị (`ADMIN`) và Nhân viên (`STAFF`)**:
   - Không có tài khoản admin mặc định đi kèm. Hãy đăng ký tài khoản bình thường trên website (`user/signup.html`).
   - Ở môi trường local (`mail.driver = 'log'`), mở tệp `.eml` mới tạo trong `storage/mail/` để lấy liên kết xác thực email.
   - Cấp quyền `ADMIN` bằng CLI trên máy chủ:
     ```powershell
     C:\xampp\php\php.exe tools/account.php admin email@example.com
     ```
   - Đăng nhập khu vực nội bộ tại `http://localhost/SportZone/admin/admin-login.html`. Quản trị viên có thể cấp quyền `STAFF` cho tài khoản nhân viên trong mục **Người dùng** để truy cập `admin/staff.html` (chỉ xem đơn, xác nhận đơn, cập nhật vận chuyển, tra cứu kho).

---

## 2. Cấu trúc thư mục & Công cụ vận hành

- **`user/` & `assets/js/`**: Giao diện cửa hàng cho khách hàng (`app.js` chỉ khởi động và định tuyến; `modules/` chứa từng chức năng; `pages/payment.js` là trang thanh toán; `legacy/vnpay-legacy.js` là VNPAY cũ); các đường dẫn `.php` cũ trong `user/` và `admin/` vẫn tương thích qua `.htaccess` rewrite.
- **`admin/admin.html`, `admin/staff.html`, `assets/admin/`, `assets/staff/`**: Giao diện quản trị (doanh thu, sản phẩm, danh mục, mã giảm giá, đơn hàng, đối soát, vận chuyển, kho, người dùng, liên hệ, lịch sử chat) và nhân viên.
- **`api/`**:
  - `api/core/`: cấu hình (`config.php`, `config.local.example.php`), `bootstrap.php` (PDO, session, CSRF, rate-limit, security headers), `mailer.php` (PHPMailer).
  - `api/index.php` (định tuyến action), `api/auth.php`, `api/chat.php`: API cửa hàng, tài khoản, chatbot Gemini.
  - `api/shop.php`: file nạp chung; các hàm cửa hàng nằm trong `api/shop/` (đã chặn truy cập HTTP): `state.php`, `catalog.php`, `wishlist.php`, `cart.php`, `coupon.php`, `orders.php`, `checkout.php`, `account.php` (đăng ký, đăng nhập, hồ sơ, đánh giá, liên hệ), `chatbot.php`.
  - `api/admin.php`, `api/staff.php`, `api/admin/`: API quản trị và nhân viên.
  - `api/payments/`: xử lý thanh toán. `qr-payment.php` chỉ nạp `payos.php` và `vietqr.php`; `payos-webhook.php` (URL webhook PayOS), `vnpay.php`, `vnpay-ipn.php` (VNPAY cũ, LEGACY) giữ nguyên vị trí vì URL đã đăng ký bên ngoài.
  - `api/health.php`: kiểm tra kết nối DB và quyền ghi thư mục lưu trữ.
- **`database/`**:
  - `01_install_new.sql`: script cài đặt mới toàn bộ 30 bảng, 2 view và dữ liệu mẫu.
  - `02_upgrade_existing.sql`: đồng bộ schema và 126 sản phẩm từ bản cũ.
  - `03_vietqr_payos.sql`: thêm bảng `QR_Payments` cho VietQR/PayOS.
  - `04_email_verification_sessions.sql`: thêm `email_verified_at`, `Auth_Tokens`, `User_Sessions`.
  - `05_wishlist.sql`: thêm bảng `Wishlists`.
  - `06_migrations_and_ops.sql`: thêm `schema_migrations`, `Admin_Audit_Logs` và chỉ mục tối ưu lịch sử chat.
- **`tools/`** *(đã chặn truy cập HTTP qua `tools/.htaccess`)*:
  - `tools/account.php`: cấp quyền `ADMIN` hoặc đặt lại mật khẩu từ CLI.
  - `tools/migrate.php`: áp dụng/kiểm tra trạng thái migration (`--status`, `--baseline`).
  - `tools/backfill-legacy-emails.php`: đánh dấu `email_verified_at` cho tài khoản cũ khi nâng cấp.
  - `tools/qr-setup.php`: kiểm tra cấu hình VietQR/PayOS, chạy `--migrate`, đăng ký webhook HTTPS (`--webhook <url>`).
  - `tools/backup-db.php`: sao lưu DB qua `mysqldump` vào `storage/backups/` (`.sql.gz`, giữ mặc định 14 ngày).
  - `tools/cleanup.php`: dọn dữ liệu quá hạn (`--dry-run` mặc định, `--apply` để xóa `Api_Rate_Limits`, `Auth_Tokens`, `Chat_Sessions`, ảnh upload `admin-*` mồ côi, `storage/mail/*.eml`).
  - `tools/vnpay-check.php`: kiểm tra cấu hình VNPAY legacy.
- **`assets/data/products.json`, `tools/data/`, `images/`**: dữ liệu tham khảo và tệp ảnh cục bộ phục vụ khởi tạo; website khi chạy luôn đọc sản phẩm từ MySQL, không đọc trực tiếp `products.json`.

---

## 3. Thiết kế Cơ sở dữ liệu (30 bảng và 2 view)

Tệp [`database/01_install_new.sql`](database/01_install_new.sql) khởi tạo **30 bảng và 2 view**, gồm **28 bảng nghiệp vụ/ứng dụng** và **2 bảng hệ thống**:

- **28 bảng nghiệp vụ/ứng dụng**:
  - Người dùng & phiên/bảo mật: `Users`, `User_Addresses`, `Auth_Tokens`, `User_Sessions`, `Api_Rate_Limits`.
  - Danh mục & sản phẩm: `Categories`, `Brands`, `Products`, `Product_Variants`, `Product_Images`, `Cart_Items`, `Wishlists`, `Reviews`.
  - Khuyến mãi, đơn hàng & giao nhận: `Coupons`, `Orders`, `Order_Items`, `Coupon_Usage`, `Shipments`, `Order_Tracking`, `Returns`, `Return_Items`, `Inventory_Movements`.
  - Thanh toán & hoàn tiền: `Payments`, `QR_Payments`, `Refunds`.
  - Hỗ trợ & liên hệ: `Chat_Sessions`, `Chat_Messages`, `Contact_Messages`.
- **2 bảng hệ thống**:
  - `schema_migrations`: theo dõi phiên bản, checksum SHA-256 và thời điểm áp dụng các script migration.
  - `Admin_Audit_Logs`: ghi nhật ký kiểm toán các thao tác nhạy cảm của quản trị viên (ai làm, lúc nào, đối tượng nào, dữ liệu trước/sau).
- **2 view**:
  - `v_Product_Catalog`: tổng hợp giá tối thiểu/tối đa và tồn kho khả dụng theo sản phẩm đang kích hoạt.
  - `v_Daily_Cashflow`: tổng hợp dòng tiền thu (`Payments` trạng thái `SUCCESS`) và tiền hoàn (`Refunds` trạng thái `SUCCESS`) theo ngày UTC.

---

## 4. Quy tắc tính doanh thu & Thống kê Dashboard (`api/admin/stats.php`)

Các chỉ số trên màn hình **Doanh thu** (`assets/admin/views/revenue.js` gọi `api/admin.php?action=stats`) được quy đổi về **ngày giờ Việt Nam (UTC+7)** và tách bạch 2 khái niệm để không nhầm giữa tiền thực nhận và giá trị đặt hàng:

- **Doanh thu thực thu (`net`)** = **Tổng tiền đã thu (`collected`) − Tổng tiền đã hoàn (`refunded`)**:
  - `collected`: tổng `Payments.amount` có `payment_status = 'SUCCESS'`, nhóm theo ngày phát sinh giao dịch `paid_at`. Với đơn **COD**, khoản thu chỉ được tính sau khi quản trị viên xác nhận đã thu tiền; với chuyển khoản/VietQR/PayOS, tính ngay khi giao dịch thanh toán chuyển sang `SUCCESS`.
  - `refunded`: tổng `Refunds.amount` có `status = 'SUCCESS'`, nhóm theo ngày hoàn tiền `refunded_at`.
- **Giá trị đơn đặt (`orderValue`)**, **Sản phẩm bán chạy (`topProducts`)** và **Theo danh mục (`byCategory`)**:
  - Tính theo ngày tạo đơn (`Orders.created_at`) trên tất cả các đơn chưa bị hủy hoặc trả hàng (`order_status NOT IN ('CANCELLED', 'RETURNED')`).
  - Giá trị đơn chưa phải tiền đã thu (đơn COD chưa thu hoặc chuyển khoản chờ xác nhận được liệt kê riêng ở mục **Đối soát**).

---

## 5. Thanh toán COD, VietQR & PayOS

- **COD**: đặt hàng thành công tạo đơn `PENDING` và thanh toán `PENDING`; quản trị viên xác nhận đã thu tiền sau khi giao hàng thành công.
- **VietQR chuyển khoản trực tiếp** (`vietqr.provider = 'vietqr'`): cấu hình `bank_id`, `bank_name`, `account_no`, `account_name` trong `api/core/config.local.php`. Khách quét mã QR ngay tại trang `user/payment.html`; quản trị viên kiểm tra sao kê và bấm xác nhận trong mục **Đối soát**.
- **PayOS tự xác nhận qua webhook** (`vietqr.provider = 'payos'`):
  - Điền `payos.client_id`, `payos.api_key`, `payos.checksum_key` và `payos.return_url`.
  - Kiểm tra cấu hình bằng `C:\xampp\php\php.exe tools/qr-setup.php`.
  - Đăng ký webhook HTTPS công khai:
    ```powershell
    C:\xampp\php\php.exe tools/qr-setup.php --webhook https://ten-mien-cua-ban/api/payments/payos-webhook.php
    ```
  - Trang thanh toán tự động kiểm tra trạng thái mỗi 2 giây; backend kiểm tra chữ ký HMAC-SHA256 của webhook, xử lý idempotent khi nhận trùng webhook và hỗ trợ khôi phục/đối soát khi PayOS trả mã lỗi `231`.
- Dữ liệu VNPAY cũ và công cụ đối soát vẫn được giữ lại để tra cứu lịch sử (`tools/vnpay-check.php`), checkout hiện tại chỉ tạo đơn COD hoặc VietQR/PayOS.

---

## 6. Xác thực email, Một phiên/tài khoản, Giới hạn tần suất & Gmail SMTP

- **Xác thực email & Đặt lại mật khẩu**:
  - Sau khi đăng ký, tài khoản cần bấm liên kết xác thực trong email (hiệu lực **24 giờ**, dùng một lần) trước khi đăng nhập.
  - Để tránh làm lộ danh sách email đã đăng ký, cả 3 luồng **Đăng ký (`signup`)**, **Gửi lại email xác thực (`resend_verification`)** và **Quên mật khẩu (`forgot_password`)** đều trả về phản hồi đồng nhất; nếu email đã tồn tại và đang hoạt động khi đăng ký lại, hệ thống gửi email thông báo riêng tới chủ tài khoản (hoặc gửi lại link xác thực nếu tài khoản chưa kích hoạt) mà không ghi đè mật khẩu cũ.
  - Trang `user/forgot-password.html` gửi liên kết đặt lại mật khẩu dùng một lần (hiệu lực **60 phút**); trang `user/reset-password.html` cập nhật mật khẩu và thu hồi toàn bộ phiên cũ.
- **Một phiên mỗi tài khoản**:
  - Bảng `User_Sessions` đặt `PRIMARY KEY (user_id)`: đăng nhập trên thiết bị mới tự động thay thế phiên cũ; đổi mật khẩu, đặt lại mật khẩu hoặc bị khóa tài khoản đều thu hồi phiên và các token đặt lại mật khẩu chưa dùng.
- **Giới hạn tần suất (`Api_Rate_Limits`)**:
  - Đăng nhập (`login`): tối đa **60 lần / 15 phút theo IP** (`auth-ip`) và **10 lần / 15 phút theo tổ hợp `email + IP`** (`auth-email-ip`, tự động xóa bộ đếm khi đăng nhập thành công để tránh kẻ tấn công từ IP khác khóa nhầm tài khoản chính chủ).
  - Đăng ký (`signup`): **20 lần / 15 phút theo IP** (`signup-ip`) và **5 lần / 15 phút theo email** (`signup-email`).
  - Gửi lại xác thực / Quên mật khẩu: **10 lần / 15 phút theo IP** và **5 lần / 15 phút theo email**.
  - Chatbot Gemini (`api/chat.php` & `api/shop/chatbot.php`): giới hạn đồng thời theo **IP** và **tài khoản / phiên khách** trên 2 cửa sổ thời gian — **20 lượt / 15 phút** (`chat-ip`, `chat-user`) và **60 lượt / giờ theo IP** (`chat-ip-hour`), **50 lượt / giờ theo người dùng** (`chat-user-hour`).
- **Cấu hình Gmail SMTP (PHPMailer trong `vendor/`)**:
  - Khi chưa muốn gửi thư thật, để `'driver' => 'log'` để lưu `.eml` trong `storage/mail/`.
  - Khi dùng Gmail thật, bật xác minh 2 bước và tạo **Google App Password** (16 ký tự) trong `api/core/config.local.php`:
    ```php
    'mail' => [
        'driver' => 'smtp',
        'host' => 'smtp.gmail.com',
        'port' => 587,
        'username' => 'your-account@gmail.com',
        'password' => 'xxxx xxxx xxxx xxxx',
        'encryption' => 'tls',
        'from' => 'your-account@gmail.com',
        'from_name' => 'SportZone',
    ],
    ```

---

## 7. Danh sách yêu thích (Wishlist) & Theo dõi đơn hàng

- **Wishlist**: khách đã đăng nhập bấm biểu tượng ♥ trên thẻ sản phẩm hoặc trang chi tiết để lưu/bỏ sản phẩm vào bảng `Wishlists` (tối đa 200 sản phẩm/tài khoản) và xem tại `user/wishlist.html`. Khách chưa đăng nhập được chuyển sang `user/login.html` rồi quay lại.
- **Theo dõi đơn hàng**: tại `user/orders.html`, nút **Theo dõi đơn hàng** truy vấn API `order_track` để hiển thị trạng thái vận chuyển, đơn vị giao hàng, mã vận đơn, ngày dự kiến giao và timeline lịch sử từ `Shipments` và `Order_Tracking` (chỉ chủ đơn hàng hoặc `ADMIN` được phép xem).

---

## 8. Triển khai Production, Bảo mật & Kiểm thử

- **Kiểm tra cấu hình Production (`APP_ENV=production`)**: hàm `config_validate()` trong `api/core/config.php` sẽ từ chối phục vụ (`503 CONFIG_INVALID`) nếu thiếu một trong các điều kiện: `APP_URL` là địa chỉ `https://` công khai (không dùng `localhost`/`127.0.0.1`/`.local`), request đi qua HTTPS, `db_password` khác rỗng, `mail.driver` là `smtp` hoặc `mail` với địa chỉ `from` hợp lệ, và đủ khóa nếu bật PayOS/VNPAY.
- **Bảo vệ tệp & HTTP**: các thư mục nhạy cảm (`api/core/`, `database/`, `storage/`, `tools/`, `tests/`, `vendor/`) đều có `.htaccess` chặn truy cập web trực tiếp; mọi API ghi dữ liệu yêu cầu `X-CSRF-Token`, cookie phiên đặt `HttpOnly`, `SameSite=Lax`, `Secure` (khi HTTPS/production), kèm đầy đủ security headers (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, `Strict-Transport-Security`).
- **Kiểm thử tự động**: các script trong `tests/` tự tạo database tạm có tên ngẫu nhiên rồi tự xóa sau khi chạy xong (yêu cầu dịch vụ MySQL đang bật):
  ```powershell
  C:\xampp\php\php.exe tests/auth.php
  C:\xampp\php\php.exe tests/chat_history.php
  C:\xampp\php\php.exe tests/config_migration.php
  C:\xampp\php\php.exe tests/ops_security.php
  ```
