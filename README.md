SportZone — Cửa hàng thể thao trực tuyến
SportZone là website bán đồ thể thao (giày, trang phục chạy bộ, bóng rổ, bóng đá, bóng chuyền, cầu lông) do Nhóm 07 xây dựng cho môn Lập trình Web. Hệ thống dùng PHP 8 với PDO MySQL, cơ sở dữ liệu MySQL/MariaDB và giao diện HTML/CSS/JavaScript (ES Modules). Website có 3 khu vực: khách hàng, quản trị viên và nhân viên.

Cài đặt trên XAMPP
Đặt mã nguồn vào C:\xampp\htdocs\SportZone, bật Apache và MySQL trong XAMPP Control Panel. Không chạy bằng Live Server vì trang cần gọi API PHP.
Tạo cơ sở dữ liệu: mở phpMyAdmin, import tệp database/01_install_new.sql. Tệp này tạo database sports_shop_db gồm 31 bảng, 2 view và dữ liệu mẫu 126 sản phẩm.
Nếu nâng cấp từ database cũ: sao lưu trước, chạy database/02_upgrade_existing.sql, rồi chạy C:\xampp\php\php.exe tools/migrate.php để áp dụng các migration còn lại.
Nếu đã nâng cấp đến 06: sao lưu rồi chạy C:\xampp\php\php.exe tools/migrate.php để tạo Inventory_Requests trước khi dùng API kho mới. Không dùng --baseline để bỏ qua migration 07.
Nếu đã nâng cấp đến 07: sao lưu rồi chạy `php tools/migrate.php` để áp dụng 08 (cột đối chiếu lần gửi lại đơn và hai chỉ mục) trước khi triển khai mã mới. Không nhập lại 01_install_new.sql lên DB đang dùng. Tải lại panel khi cập nhật vì xuất CSV nay dùng POST, và khởi động lại dịch vụ WebSocket nếu đang sử dụng.
Nếu đã nâng cấp đến 08: sao lưu rồi chạy `php tools/migrate.php` để áp dụng 09 (phiên bản kiểm kê); tải lại panel. Nếu tồn biến động sau lúc mở phiếu, hãy đóng phiếu, kiểm đếm lại và mở phiếu mới.
Nếu đã nâng cấp đến 09: sao lưu rồi chạy `php tools/migrate.php` để áp dụng 10 (liên kết nguồn khoản hoàn thử lại). Tải lại panel. Khi khoản hoàn thất bại hoặc bị hủy, chọn Thử lại khoản hoàn trên khoản đó để giữ đúng hồ sơ trả hàng; chỉ dùng Tạo khoản hoàn riêng của đơn nếu là khoản khác.
Cấu hình: sao chép api/core/config.local.example.php thành api/core/config.local.php rồi điền thông tin kết nối database, email và thanh toán. Không commit cấu hình cục bộ hoặc chia sẻ giá trị bí mật. Nếu cấu hình từng bị phục vụ công khai, hãy thay token realtime ở cả PHP và relay.
Nếu dùng reverse proxy, chỉ thêm các địa chỉ IPv4/IPv6 cụ thể của proxy tin cậy trong chuỗi chuyển tiếp vào `trusted_proxies` trong `api/core/config.local.php` (không dùng CIDR). Nếu `REMOTE_ADDR` không thuộc danh sách này, ứng dụng bỏ qua toàn bộ header chuyển tiếp; truy cập HTTPS trực tiếp không đổi. Proxy ngoài cùng phải thay `X-Forwarded-For` bằng địa chỉ nó thực sự nhận kết nối từ đó; proxy nội bộ nối địa chỉ hop trước nó. Ứng dụng bỏ qua các proxy tin cậy từ phải sang trái và lấy IP hợp lệ kế tiếp. Proxy kết nối trực tiếp phải ghi đè `X-Forwarded-Proto` bằng đúng một giá trị `https` hoặc `http`. Chỉ cho phép proxy đã cấu hình kết nối tới máy chủ ứng dụng nếu triển khai qua proxy.

Phiên ADMIN/STAFF hết hạn sau 30 phút không hoạt động hoặc 12 giờ kể từ đăng nhập; phiên CUSTOMER có giới hạn tương ứng 7 và 30 ngày (máy chủ PHP có thể dọn phiên sớm hơn). Muốn cấp quyền STAFF/ADMIN trên bảng quản trị, tài khoản phải xác thực email trước; khi đổi vai trò, phiên và các liên kết xác thực/đặt lại mật khẩu còn chờ bị thu hồi.

Các yêu cầu JSON của API cửa hàng có giới hạn 16 KiB; API quản trị và nhân viên giới hạn 256 KiB. PHP tự xử lý multipart trước khi chạy API tải ảnh; trên Apache, `api/.htaccess` giới hạn toàn bộ yêu cầu đến `api/admin.php` ở 6 MiB, và ứng dụng giữ giới hạn 5 MiB mỗi ảnh. Nếu máy chủ không dùng `.htaccess`, cấu hình giới hạn toàn yêu cầu 6 MiB tương đương cho đầu mối quản trị ở máy chủ web/proxy. Kiểm tra thêm `upload_max_filesize = 5M` và `post_max_size = 6M` trong cấu hình PHP của máy chủ.

Mở http://localhost/SportZone/ để kiểm tra. Có thể gọi http://localhost/SportZone/api/health.php để xem kết nối database có ổn không.
Tạo tài khoản quản trị: đăng ký tài khoản thường trên website, lấy link xác thực email trong thư mục storage/mail/ (khi chạy local), sau đó cấp quyền bằng lệnh C:\xampp\php\php.exe tools/account.php admin email@example.com. Đăng nhập quản trị tại http://localhost/SportZone/admin/admin-login.html.

Cấu trúc thư mục
- user/: các trang dành cho khách hàng (trang chủ, sản phẩm, giỏ hàng, thanh toán, đơn hàng...).
- admin/: giao diện HTML cho quản trị viên (admin.html, admin-login.html) và nhân viên (staff.html).
- assets/js/: JavaScript phía khách hàng. app.js khởi động trang, các chức năng nằm trong modules/ (forms.js gom các form đơn giản như liên hệ và đánh giá), pages/ và legacy/.
- assets/panel/: tài nguyên trang quản trị và nhân viên — shared/ (core.js, usercard.js, load-region.js, charts.js, panel.css), admin/ (main.js, login, views/) và staff/ (main.js, views/).
- api/: đầu mối xử lý phía máy chủ — index.php (cửa hàng), admin.php (quản trị), staff.php (nhân viên), chat.php (chatbot). Thư viện dùng chung nằm trong api/core/ (cấu hình, bootstrap, auth, mailer, realtime, panel-api.php), hàm cửa hàng trong api/shop/, hàm quản trị trong api/admin/ (thao tác đơn hàng tách gọn thành orders-actions.php, payments-actions.php, shipments-actions.php, returns-actions.php), cổng thanh toán trong api/payments/.
- database/: script cài mới (01_install_new.sql), nâng cấp cũ (02_upgrade_existing.sql) và thư mục migrations/ chứa các migration 03..10 (tự động đọc bởi tools/migrate.php).
- tools/: công cụ chạy bằng dòng lệnh như cấp quyền admin, sao lưu database, dọn dữ liệu cũ.
- tests/: kiểm thử được chia thành php/ (API & DB), js/ (unit test Node.js), ui/ (Playwright Python) và ops/ (sao lưu/vận hành CLI). Xem tests/README.md.
- realtime/: dịch vụ Node.js WebSocket cập nhật ảnh sản phẩm theo thời gian thực.
- storage/: nơi lưu email gửi đi ở chế độ local và các bản sao lưu database.
- images/: ảnh sản phẩm hiện có (giữ phẳng để khớp với đường dẫn trong database hiện tại và tools/cleanup.php).

Lưu ý thanh toán legacy (VNPay)
Các tệp VNPay (api/payments/vnpay.php, api/payments/vnpay-ipn.php, assets/js/legacy/vnpay-legacy.js, user/vnpay-return.php, tools/vnpay-check.php) được giữ nguyên vị trí để tương thích URL IPN/return cũ và bộ test. Không tự xóa khi chưa rà soát cấu hình và lịch sử đơn hàng.

Cơ sở dữ liệu
Database có 31 bảng và 2 view. Các nhóm bảng chính:
Người dùng và bảo mật: Users, User_Addresses, Auth_Tokens, User_Sessions, Api_Rate_Limits.
Sản phẩm: Categories, Brands, Products, Product_Variants, Product_Images, Cart_Items, Wishlists, Reviews.
Đơn hàng và giao nhận: Coupons, Orders, Order_Items, Shipments, Order_Tracking, Returns, Inventory_Movements, Inventory_Requests.
Thanh toán: Payments, QR_Payments, Refunds.
Hỗ trợ: Chat_Sessions, Chat_Messages, Contact_Messages.
View v_Product_Catalog tổng hợp giá và tồn kho theo sản phẩm, view v_Daily_Cashflow tổng hợp tiền thu và tiền hoàn theo ngày.

Thanh toán
COD: khách đặt hàng, đơn ở trạng thái chờ; quản trị viên xác nhận đã thu tiền sau khi giao hàng.
VietQR: khách quét mã QR chuyển khoản ngay trên trang thanh toán; quản trị viên đối chiếu sao kê rồi xác nhận trong mục Đối soát.
PayOS: thanh toán được xác nhận tự động qua webhook, trang thanh toán tự kiểm tra trạng thái mỗi 2 giây.

Đối soát QR PayOS quá hạn (C08)
---------------------------------
Chỉ chạy bằng CLI từ thư mục dự án. Chưa bật lịch tự động. Trước khi dùng với cửa hàng, kiểm tra trên MySQL/MariaDB thử nghiệm (cấp quyền tạo/xóa database tạm, bật PDO MySQL, mbstring và proc_open):

```text
C:\xampp\php\php.exe tests/php/payos_expiry.php
C:\xampp\php\php.exe tools/expire-payos.php --dry-run --limit=10
C:\xampp\php\php.exe tools/expire-payos.php --apply --limit=10
```

- Bài test dùng PayOS giả. Hai lệnh sau dùng cấu hình DB và PayOS của cửa hàng, cần cURL và khóa PayOS. Cả hai chỉ **GET** thông tin liên kết, không hủy hay tạo liên kết từ xa. Mặc định xem trước, chỉ `--apply` mới ghi vào DB. Một lần chạy xử lý tối đa một lô (mặc định 20, giới hạn 1–100).
- `paid`: ghi nhận giao dịch khớp đủ tiền. `cancel`: chỉ hủy đơn chờ khi liên kết đã lưu khớp với phản hồi có chữ ký, trạng thái CANCELLED/EXPIRED, chưa thu đồng nào, còn đủ số phải trả và danh sách giao dịch rỗng. Tồn kho, coupon, thanh toán, vận đơn chờ và lịch sử cập nhật trong cùng giao dịch. Tiền đến sau hủy được webhook đưa vào yêu cầu hoàn tiền chờ xử lý, **không tự chuyển tiền**.
- `skip`: dữ liệu đã thay đổi, không ghi. `review`: kiểm tra ở **Đối soát → Liên kết PayOS cần đối soát**. Liên kết còn mở, trả một phần, nhiều lần thanh toán, mất kết nối, thiếu hoặc sai bằng chứng đều giữ hàng và coupon. Khi áp dụng, lần kiểm tra kế tiếp sớm nhất sau 15 phút tính từ `Payments.updated_at` (UTC). Cần chạy lại lệnh; không có tiến trình nền. Chỉ cấu hình Task Scheduler/cron sau khi đã kiểm thử, kiểm tra bản xem trước và đối chiếu phản hồi thực tế với [API PayOS](https://payos.vn/docs/api/).
- Mã thoát 0: lô chạy xong (có thể còn `review`); 1: lỗi thực thi/cấu hình; 2: tham số sai. Không cần migration mới cho C08.

Xác thực và bảo mật
Đăng ký xong phải bấm link xác thực trong email (hiệu lực 24 giờ) mới đăng nhập được. Quên mật khẩu sẽ nhận link đặt lại mật khẩu hiệu lực 60 phút, dùng một lần.
Mỗi tài khoản chỉ giữ một phiên đăng nhập: đăng nhập trên thiết bị mới sẽ thay thế phiên cũ. Đổi mật khẩu hoặc đặt lại mật khẩu đều hủy các phiên cũ.
Các thao tác nhạy cảm như đăng nhập, đăng ký, gửi lại email xác thực đều có giới hạn số lần thử để chống dò mật khẩu và spam.
Mọi yêu cầu thay đổi dữ liệu đều kèm CSRF token. Truy vấn database dùng PDO prepared statement để chống SQL injection. Dữ liệu hiển thị lên trang được mã hóa để chống XSS.
Khi chạy local, email được lưu thành tệp .eml trong storage/mail/; khi gửi thật thì cấu hình Gmail SMTP bằng App Password trong config.local.php.

Tính năng đáng chú ý
Tìm kiếm sản phẩm không cần gõ dấu tiếng Việt; lọc theo danh mục, thương hiệu, khoảng giá và sắp xếp ngay trên trình duyệt.
Giỏ hàng của khách chưa đăng nhập được lưu trong session, đăng nhập xong hệ thống tự gộp vào tài khoản. Mỗi biến thể tối đa 10 sản phẩm; mỗi giỏ và đơn tối đa 25 biến thể, tổng cộng 50 sản phẩm. Đơn đang chờ xử lý giới hạn 5 mỗi khách, trong đó chỉ nhận thêm chuyển khoản/QR nếu có dưới 2 đơn đang chờ thanh toán. Khách có thể giảm hoặc xóa các dòng trong giỏ cũ vượt giới hạn.
Danh sách yêu thích (tối đa 200 sản phẩm) dành cho khách đã đăng nhập.
Chatbot tư vấn sản phẩm dùng Gemini, có giới hạn số lượt hỏi theo IP và tài khoản. Giới hạn gọi Gemini toàn hệ thống mặc định 250 lượt/giờ, điều chỉnh qua `SPORTZONE_GEMINI_HOURLY_LIMIT` (1–10000); có thể đặt `SPORTZONE_GEMINI_MODEL` thành mã mô hình Gemini được cấp quyền.
Điều phối giao hàng qua web quản trị, không còn hỗ trợ thao tác `advance` ở API cửa hàng. Khách theo dõi được trạng thái giao hàng và lịch sử vận chuyển của đơn.

Kiểm thử
Các script PHP dưới đây tự tạo database tạm để kiểm tra rồi tự xóa sau khi chạy (cần MySQL đang bật):
C:\xampp\php\php.exe tests/php/auth.php
C:\xampp\php\php.exe tests/php/chat_history.php
C:\xampp\php\php.exe tests/php/config_migration.php
C:\xampp\php\php.exe tests/php/inventory_c09.php
C:\xampp\php\php.exe tests/php/ops_security.php

Kiểm tra gửi lại phiếu kho trên giao diện (Node.js, không cần MySQL): node --test tests/js/inventory_c09.test.mjs
Chạy toàn bộ unit test JS: node --test tests/js/*.test.mjs

## Lệnh CLI và phạm vi tác động

- `php tools/migrate.php` và `--baseline` dùng khóa chung theo database. Nếu đang có lượt migration hoặc backfill ghi dữ liệu, lệnh dừng và có thể chạy lại sau. `--status` chỉ đọc.
- `php tools/cleanup.php --images` mặc định xem trước ảnh upload không còn tham chiếu. Muốn xét cả ảnh không bắt đầu bằng `admin-`, phải chọn rõ `--images --all-images --confirm-all-images`; chỉ thêm `--apply` sau khi đã xem trước và sao lưu.
- `php tools/backfill-legacy-emails.php --before="2026-12-01 00:00:00"` xem trước tài khoản cũ được tạo đến mốc UTC đã chọn (gồm cả mốc đó). Nếu chủ đích xét mọi tài khoản chưa xác thực, dùng `--all` **thay cho** `--before`. Chỉ thêm `--confirm` để ghi dữ liệu sau khi kiểm tra kết quả. Không chạy backfill cho tài khoản mới chưa xác thực thông thường.

- php tools/cleanup.php --sessions xem trước các phiên đã hết hạn; chỉ thêm --apply để dọn thật.
- php tools/qr-setup.php --migrate đăng ký và áp dụng migration QR 03 dưới cùng khóa với tools/migrate.php; chạy tools/migrate.php riêng cho toàn bộ schema.
- `php tools/backup-db.php` tạo bản sao lưu trong `storage/backups` và chỉ sau khi xác minh bản mới thành công mới dọn bản do công cụ này tạo cho đúng máy chủ, cổng và tên database (mặc định quá 14 ngày, tính theo thời gian sửa tệp). `--keep-days=0` giữ tất cả bản sao lưu, không dọn tệp cũ. Tệp tên theo định dạng cũ, bản lưu thủ công, database khác, liên kết tượng trưng và `.part` không bị dọn tự động; chủ động rà soát và giữ bản cần thiết ở nơi lưu trữ riêng. Tên chứa dấu `~sz2_` là định dạng mới dành cho bản sao lưu do công cụ quản lý. Không cần migration database cho thay đổi này.
- Hàng đợi email bất đồng bộ (tùy chọn): áp dụng migration `11_mail_outbox.sql` (`Mail_Outbox`), bật `mail.async = true` (hoặc biến môi trường `MAIL_ASYNC=1`), chạy worker `php tools/send-mail-queue.php [--dry-run] [--limit=20] [--max-attempts=5]` định kỳ để gửi email, và dọn bản ghi cũ đã hoàn tất bằng `php tools/cleanup.php --mail-outbox` (mặc định dry-run, chỉ thêm `--apply` để xóa thật).
- Trên Windows, giới hạn ACL thư mục tạm của tài khoản chạy sao lưu và storage/backups (PHP chmod không đặt quyền POSIX trên Windows).

Realtime image updates
----------------------
The product image update path is implemented in `api/core/realtime.php`, `api/shop/catalog.php`, `api/admin/catalog.php`, `api/index.php`, `assets/js/modules/realtime.js`, and the product/cart renderers. The Node relay is in `realtime/`.

Install Node.js LTS, copy `realtime/config.example.json` to `realtime/config.json`, set a random token in both that file and `api/core/config.local.php`, then run `npm --prefix realtime install` followed by `npm --prefix realtime start`. The full Windows/XAMPP procedure and LAN notes are in `realtime/README.md`.

The browser does not poll for image changes. It opens one WebSocket per tab, reconnects with 1, 2, 4, 8 and up to 30 second delays, performs one image sync when the socket opens, and fetches an image only after a `product.image.changed` event. The update changes image elements and CSS backgrounds in place, so selected size, quantity, forms, and scroll position remain intact.
