<?php
// P4 storefront domain regression, using only a disposable local database.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../api/core/bootstrap.php';
require_once __DIR__ . '/../../api/core/realtime.php';
require_once __DIR__ . '/../../api/shop/loader.php';
require_once __DIR__ . '/../../api/admin/lib.php';
require_once __DIR__ . '/../../api/admin/orders-actions.php';
require_once __DIR__ . '/../../api/admin/orders-read.php';

function p4_check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo "PASS: $label\n";
}
function p4_rejected(callable $fn, int $status, string $message, string $label): void {
    try { $fn(); } catch (ApiError $e) {
        p4_check($e->getCode() === $status && str_contains($e->getMessage(), $message), $label);
        return;
    }
    throw new RuntimeException('Unexpected acceptance: ' . $label);
}

$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$dbName = 'sportzone_store_p4_' . bin2hex(random_bytes(6));
$server->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $dbName;
try {
    $schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    db()->exec(preg_replace('/^(CREATE DATABASE|USE) [^\n]*\n/m', '', $schema));
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (9851,'p4-user@example.test','fixture','Khách thử','CUSTOMER','ACTIVE',UTC_TIMESTAMP()),
        (9852,'p4-admin@example.test','fixture','Quản trị thử','ADMIN','ACTIVE',UTC_TIMESTAMP())");
    query("INSERT INTO Categories (category_id,name,slug,is_active) VALUES (9851,'Nhóm thử','p4-group',1)");
    query("INSERT INTO Products (product_id,category_id,name,slug) VALUES
        (9851,9851,'Mẫu A','p4-a'),(9852,9851,'Mẫu B','p4-b')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,price,stock_quantity) VALUES
        (9851,9851,'P4-A-42','42',1000000,8),(9852,9852,'P4-B-43','43',400000,3)");
    query("INSERT INTO Coupons (coupon_id,code,discount_type,discount_value,starts_at,expiry_date) VALUES
        (9851,'P4ZERO','FIXED',1000000,UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()+INTERVAL 1 DAY),
        (9852,'P4SHIP','FREE_SHIPPING',0,UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()+INTERVAL 1 DAY)");
    $u = ['user_id' => 9851, 'role' => 'CUSTOMER'];
    $admin = ['user_id' => 9852, 'role' => 'ADMIN'];
    $_SESSION = ['uid' => 9851, 'auth_stamp' => hash('sha256', 'fixture'), 'csrf' => 'fixture'];
    session_issue($u);
    $config['bank']['enabled'] = true;
    query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9851,9851,1)');
    $originalOffers = $config['public_coupon_codes'];
    $config['public_coupon_codes'] = 'P4SHIP';
    p4_rejected(fn() => coupon_apply(['code'=>'P4SHIP']), 422, 'đã được miễn phí', 'Free-shipping code is rejected above the free-shipping threshold');
    p4_check(!isset($_SESSION['coupon']), 'Redundant coupon does not change session selection');
    $config['public_coupon_codes'] = $originalOffers;
    coupon_apply(['code'=>'P4ZERO']);
    $rows = cart_rows($u);
    $totals = coupon_calc($rows, 'P4ZERO', $u);
    $payload = ['key'=>'p4-bank-zero-total', 'name'=>'Khách thử', 'phone'=>'0000000000',
        'address'=>'123 Đường Kiểm Thử', 'note'=>'', 'payment'=>'bank', 'expectedTotal'=>0,
        'expectedCartFingerprint'=>cart_fingerprint($rows, 'P4ZERO', $totals)];
    p4_rejected(fn() => checkout_place($payload), 422, 'tối thiểu 1đ', 'Zero-value bank checkout is rejected');
    p4_check(!one('SELECT order_id FROM Orders WHERE checkout_key=?', [$payload['key']])
        && (int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9851')['stock_quantity'] === 8
        && !one('SELECT order_id FROM Coupon_Usage WHERE coupon_id=9851'), 'Rejected bank order leaves inventory and coupon usage untouched');
    $payload['payment'] = 'cod';
    $placed = checkout_place($payload);
    p4_check($placed['payment'] === 'COD', 'Zero-value COD remains available');

    $_SESSION['guest_cart'] = [9852=>5, 9851=>9];
    merge_guest($u);
    p4_check(strpos($_SESSION['cart_merge_warning'], 'Mẫu A') < strpos($_SESSION['cart_merge_warning'], 'Mẫu B')
        && array_map('intval', query('SELECT quantity FROM Cart_Items WHERE user_id=9851 ORDER BY variant_id')->fetchAll(PDO::FETCH_COLUMN)) === [7,3],
        'Guest merge follows ascending variant IDs while preserving stock and warning logic');
    query('DELETE FROM Cart_Items WHERE user_id=9851 AND variant_id=9851');
    query('UPDATE Cart_Items SET quantity=1 WHERE user_id=9851 AND variant_id=9852');
    coupon_apply(['code'=>'P4SHIP']);
    p4_check($_SESSION['coupon'] === 'P4SHIP' && coupon_calc(cart_rows($u),'P4SHIP',$u)['shipping'] === 0,
        'Free-shipping code still applies when shipping is payable');

    wishlist_toggle(['product'=>'p4-a'],$u);
    query("UPDATE Products SET status='DISCONTINUED' WHERE product_id=9851");
    wishlist_toggle(['product'=>'p4-a'],$u);
    p4_check(!one('SELECT product_id FROM Wishlists WHERE user_id=9851 AND product_id=9851'), 'Discontinued favorite is removable');
    p4_rejected(fn()=>wishlist_toggle(['product'=>'p4-a'],$u),404,'Không tìm thấy','Discontinued product cannot be added back');
    wishlist_toggle(['product'=>'p4-b'],$u);
    query('UPDATE Categories SET is_active=0 WHERE category_id=9851');
    wishlist_toggle(['product'=>'p4-b'],$u);
    p4_check(!one('SELECT product_id FROM Wishlists WHERE user_id=9851 AND product_id=9852'), 'Favorite in hidden category is removable');
    p4_rejected(fn()=>wishlist_toggle(['product'=>'p4-b'],$u),404,'Không tìm thấy','Product in hidden category cannot be added back');

    $code = $placed['id'];
    query("UPDATE Orders SET order_status='SHIPPING' WHERE order_code=?",[$code]);
    $oid=(int)one('SELECT order_id FROM Orders WHERE order_code=?', [$code])['order_id'];
    query("INSERT INTO Shipments (order_id,carrier_name,tracking_number,shipping_status,shipped_at) VALUES
        (?,'Hãng giả lập','P4-SYNTHETIC-TRACK','IN_TRANSIT',UTC_TIMESTAMP()-INTERVAL 1 HOUR)",[$oid]);
    p4_rejected(fn()=>change_order(['id'=>$code,'operation'=>'advance'],$admin),410,'bảng quản trị','Legacy storefront admin advance no longer changes order state');
    a_ship_update(['code'=>$code,'status'=>'DELIVERED'],$admin);
    $pair = one('SELECT o.order_status,o.delivered_at AS order_delivered_at,s.shipping_status,s.delivered_at,s.tracking_number
        FROM Orders o JOIN Shipments s ON o.order_id=s.order_id WHERE o.order_id=?', [$oid]);
    p4_check($pair['order_status']==='DELIVERED' && $pair['shipping_status']==='DELIVERED'
        && $pair['delivered_at']!==null && $pair['delivered_at']===$pair['order_delivered_at']
        && $pair['tracking_number']==='P4-SYNTHETIC-TRACK', 'Audited admin delivery synchronizes shipment and preserves tracking');
    query("INSERT INTO Returns (order_id,reason,status) VALUES (?,'Trả hàng đang xử lý','APPROVED')",[$oid]);
    p4_rejected(fn()=>change_order(['id'=>$code,'operation'=>'return_request','reasonCode'=>'DEFECT'],$u),422,'chưa hoàn tất',
        'An approved return blocks a duplicate request');
    p4_check((int)one('SELECT COUNT(*) n FROM Returns WHERE order_id=?',[$oid])['n']===1, 'Duplicate rejection does not create a return row');

    query("INSERT INTO Orders (order_code,checkout_key,user_id,total_amount,order_status,recipient_name,recipient_phone,shipping_address)
        VALUES ('P4-LEGACY-NO-SHIP','p4-legacy-no-ship',9851,100000,'SHIPPING','Khách thử','0000000000','123 Đường Kiểm Thử')");
    $missingShip = (int)db()->lastInsertId();
    query("INSERT INTO Payments (order_id,request_key,payment_method,amount) VALUES (?,'payment-p4-legacy-no-ship','COD',100000)",[$missingShip]);
    p4_rejected(fn()=>change_order(['id'=>'P4-LEGACY-NO-SHIP','operation'=>'advance'],$admin),410,'bảng quản trị','Legacy delivery does not create a fabricated shipment');
    p4_check(!one('SELECT shipment_id FROM Shipments WHERE order_id=?',[$missingShip]), 'Historical order needs explicit fulfillment review');
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$dbName`");
}
