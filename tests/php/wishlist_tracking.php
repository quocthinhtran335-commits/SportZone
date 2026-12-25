<?php
// Kiểm thử wishlist + theo dõi đơn hàng trên database tạm, không chạm database cửa hàng.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/core/bootstrap.php';

$testDb = 'sportzone_wl_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4", $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;

$schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
$schema = preg_replace('/^CREATE DATABASE[^\n]*\n/m', '', $schema);
$schema = preg_replace('/^USE [^\n]*\n/m', '', $schema);
db()->exec($schema);

require __DIR__ . '/../../api/shop/loader.php';
require_once __DIR__ . '/../../api/core/realtime.php';
$_SESSION = [];

function check(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $name);
    echo 'PASS: ' . $name . PHP_EOL;
}
function rejected(callable $fn, int $status, string $name): void {
    try { $fn(); } catch (ApiError $e) { check($e->getCode() === $status, $name); return; }
    throw new RuntimeException('FAIL: accepted ' . $name);
}

try {
    query("INSERT INTO Categories (category_id,name,slug,is_active) VALUES (9001,'Giày test','giay-test-9001',1)");
    query("INSERT INTO Products (product_id,category_id,name,slug,status) VALUES (9001,9001,'Sản phẩm 1','p-test-1','ACTIVE'),(9002,9001,'Sản phẩm 2','p-test-2','HIDDEN')");
    query("INSERT INTO Users (user_id,email,password_hash,full_name,status,email_verified_at) VALUES
        (9001,'a@example.com','x','User A','ACTIVE',UTC_TIMESTAMP()),
        (9002,'b@example.com','x','User B','ACTIVE',UTC_TIMESTAMP())");
    query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,total_amount,recipient_name,recipient_phone,shipping_address,order_status) VALUES
        (9001,'SZ-TEST-1','key-test-1',9001,100000,'User A','0900000000','Địa chỉ A','SHIPPING'),
        (9002,'SZ-TEST-2','key-test-2',9001,50000,'User A','0900000000','Địa chỉ A','PENDING')");
    query("INSERT INTO Order_Tracking (order_id,status_update,note,changed_by) VALUES
        (9001,'PENDING','Khách tạo đơn',9001),
        (9001,'SHIPPING','Đang giao hàng',NULL)");
    query("INSERT INTO Shipments (order_id,carrier_name,tracking_number,shipping_status,shipped_at,estimated_delivery_at) VALUES
        (9001,'GHN','GHN123456','IN_TRANSIT',UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 DAY))");

    $u1 = ['user_id' => 9001, 'role' => 'CUSTOMER'];
    $u2 = ['user_id' => 9002, 'role' => 'CUSTOMER'];

    $sid = str_repeat('a', 64);
    query("INSERT INTO User_Sessions (user_id,token_hash,ip,user_agent,created_at,last_seen_at) VALUES (9001,?,'127.0.0.1','test',UTC_TIMESTAMP(),UTC_TIMESTAMP())", [hash('sha256', $sid)]);
    $_SESSION = ['uid' => 9001, 'auth_stamp' => hash('sha256', 'x'), 'sid' => $sid, 'sid_seen' => time(), 'csrf' => 'test', 'coupon' => ''];

    $state = wishlist_toggle(['product' => 'p-test-1'], $u1);
    check($state['cart'] === [], 'ca đầu giữ nguyên giỏ trống');
    check(in_array('p-test-1', $state['wishlist'], true), 'thêm sản phẩm vào wishlist');
    check((int)one('SELECT COUNT(*) n FROM Wishlists WHERE user_id=9001')['n'] === 1, 'wishlist lưu đúng một dòng');

    $state = wishlist_toggle(['product' => 'p-test-1'], $u1);
    check(!in_array('p-test-1', $state['wishlist'], true), 'bấm lần hai bỏ sản phẩm khỏi wishlist');
    check((int)one('SELECT COUNT(*) n FROM Wishlists WHERE user_id=9001')['n'] === 0, 'wishlist xoá đúng dòng');

    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,price,stock_quantity,is_active)
        VALUES (9001,9001,'WS05-SZ-43','43',100000,5,1)");
    query("INSERT INTO Product_Images (product_id,image_url,is_primary)
        VALUES (9001,'images/ws05-cart-synthetic.png',1)");
    query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9001,9001,2)');
    foreach ([true, false] as $wished) {
        $state = wishlist_toggle(['product' => 'p-test-1'], $u1);
        $step = $wished ? 'thêm tim' : 'bỏ tim';
        check($state['wishlist'] === ($wished ? ['p-test-1'] : []), "$step khi giỏ có hàng");
        $row = $state['cart'][0] ?? [];
        check(count($state['cart']) === 1
            && ($row['variantId'] ?? null) === 9001 && ($row['qty'] ?? null) === 2
            && ($row['image'] ?? null) === 'images/ws05-cart-synthetic.png', "$step giữ đúng variantId, số lượng và ảnh trong giỏ");
    }

    rejected(fn() => wishlist_toggle(['product' => 'p-test-2'], $u1), 404, 'không thêm được sản phẩm đang ẩn');
    rejected(fn() => wishlist_toggle(['product' => 'khong-ton-tai'], $u1), 404, 'không thêm được sản phẩm không tồn tại');

    // Mục đã lưu nhưng bị ẩn vẫn xuất hiện riêng để khách có thể gỡ.
    query("INSERT INTO Wishlists (user_id,product_id) VALUES (9001,9002),(9002,9001)");
    $state = state();
    check($state['wishlist'] === ['p-test-2'] && $state['wishlistItems'] === [['id'=>'p-test-2','name'=>'Sản phẩm 2']],
        'Chỉ trả mục yêu thích ẩn của tài khoản hiện tại để gỡ');
    check(!in_array('p-test-2', array_column($state['products'], 'id'), true),
        'Mục yêu thích ẩn không được công bố trong danh mục');
    $state = wishlist_toggle(['product' => 'p-test-2', 'removeOnly' => true], $u1);
    check($state['wishlist'] === [] && $state['wishlistItems'] === [],
        'Gỡ sản phẩm ẩn qua thao tác chỉ xóa');
    query("UPDATE Products SET status='ACTIVE' WHERE product_id=9002");
    $state = wishlist_toggle(['product' => 'p-test-2', 'removeOnly' => true], $u1);
    check($state['wishlist'] === [] && (int)one('SELECT COUNT(*) n FROM Wishlists WHERE user_id=9002')['n'] === 1,
        'Gửi lại thao tác gỡ không thêm lại hàng vừa mở bán hoặc ảnh hưởng tài khoản khác');
    query("UPDATE Products SET status='HIDDEN' WHERE product_id=9002");

    $track = order_track('SZ-TEST-1', $u1);
    check($track['status'] === 'SHIPPING', 'trả đúng trạng thái đơn');
    check($track['shipment']['carrier'] === 'GHN' && $track['shipment']['trackingNumber'] === 'GHN123456', 'trả đúng carrier và mã vận đơn');
    check(count($track['timeline']) === 2, 'timeline có đủ 2 cập nhật');
    check($track['timeline'][0]['status'] === 'PENDING' && $track['timeline'][1]['status'] === 'SHIPPING', 'timeline sắp xếp tăng dần');
    check(!isset($track['timeline'][0]['by_name']), 'không lộ người thay đổi trạng thái');

    $noShip = order_track('SZ-TEST-2', $u1);
    check($noShip['shipment'] === null, 'đơn chưa bàn giao trả shipment null');
    check(count($noShip['timeline']) === 0, 'đơn chưa có cập nhật trả timeline rỗng');

    rejected(fn() => order_track('SZ-TEST-1', $u2), 404, 'user khác không xem được đơn');
    rejected(fn() => order_track('SZ-KHONG-CO', $u1), 404, 'mã đơn không tồn tại');

    echo 'Tất cả kiểm thử wishlist/theo dõi đơn đã đạt.' . PHP_EOL;
} finally {
    if (preg_match('/^sportzone_wl_test_[a-f0-9]{12}$/D', $testDb)) $server->exec("DROP DATABASE `$testDb`");
}
