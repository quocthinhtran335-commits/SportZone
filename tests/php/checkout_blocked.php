<?php
// Only a new disposable database and synthetic COD data.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../api/core/bootstrap.php';
require_once __DIR__ . '/../../api/core/realtime.php';
require_once __DIR__ . '/../../api/shop/loader.php';

function verify(bool $value, string $reason): void {
    if (!$value) throw new RuntimeException($reason);
}

function orderPayload(array $s): array {
    return [
        'key' => 'checkout-blocked-fixture-key', 'name' => 'Khách thử', 'phone' => '0000000000',
        'address' => '123 Đường Kiểm Thử', 'note' => '', 'payment' => 'cod',
        'expectedCartFingerprint' => $s['cartFingerprint'], 'expectedTotal' => $s['totals']['total'],
    ];
}

function stillBlocked(array $payload, array $cartBefore): void {
    try {
        checkout_place($payload);
        throw new RuntimeException('Checkout không được tạo đơn ở đây');
    } catch (ApiError $e) {
        verify($e->getCode() === 409 && $e->apiCode === 'CART_CHANGED', 'Sai phản hồi checkout');
    }
    verify(cart_rows(account()) === $cartBefore, 'Checkout không được âm thầm bỏ dòng giỏ');
    verify((int)one('SELECT COUNT(*) n FROM Orders WHERE user_id=9900')['n'] === 0, 'Checkout đã ghi đơn ngoài ý muốn');
    verify((int)one('SELECT COUNT(*) n FROM Coupon_Usage WHERE user_id=9900')['n'] === 0, 'Checkout đã ghi lượt dùng mã ngoài ý muốn');
    verify((int)one("SELECT COUNT(*) n FROM Inventory_Movements WHERE variant_id IN (9900,9901) AND movement_type='SALE'")['n'] === 0,
        'Checkout đã ghi xuất kho ngoài ý muốn');
}

$dbName = 'sportzone_blocked_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $dbName;
try {
    $sql = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    db()->exec(preg_replace('/^(CREATE DATABASE|USE) [^\n]*\n/m', '', $sql));
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at)
          VALUES (9900,'blocked@example.test','fixture','Khách thử','CUSTOMER','ACTIVE',UTC_TIMESTAMP())");
    $_SESSION = ['uid' => 9900, 'auth_stamp' => hash('sha256', 'fixture'), 'coupon' => '', 'csrf' => 'fixture'];
    session_issue(['user_id' => 9900]);
    query("INSERT INTO Categories (category_id,name,slug) VALUES
          (9900,'Giày thử 42','block-good-cat'),(9901,'Giày thử 43','block-bad-cat')");
    query("INSERT INTO Products (product_id,category_id,name,slug) VALUES
          (9900,9900,'Giày thử 42','block-good'),(9901,9901,'Giày thử 43','block-bad')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,color,price,stock_quantity) VALUES
          (9900,9900,'SZ-BLOCK-42','42','DEFAULT',400000,5),
          (9901,9901,'SZ-BLOCK-43','43','DEFAULT',700000,5)");
    query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9900,9900,1),(9900,9901,1)');
    $seen = orderPayload(state());

    query('UPDATE Product_Variants SET stock_quantity=0 WHERE variant_id=9901');
    $after = state();
    verify($after['cart'][0]['canBuy'] && $after['cart'][0]['purchaseIssue'] === null, 'Sai trạng thái dòng mua được');
    verify(!$after['cart'][1]['canBuy'] && $after['cart'][1]['purchaseIssue'] === 'OUT_OF_STOCK', 'Chưa báo hết tồn');
    verify($after['totals']['total'] === 430000, 'Sai tổng khi có dòng không mua được');
    stillBlocked($seen, $after['cart']);
    stillBlocked(orderPayload($after), $after['cart']);
    echo "PASS: mixed stock blocks stale and fresh confirmation without writes\n";

    query('UPDATE Product_Variants SET stock_quantity=0 WHERE variant_id=9900');
    $after = state();
    verify(!$after['cart'][0]['canBuy'] && $after['totals']['total'] === 0, 'Sai giỏ hết toàn bộ');
    stillBlocked(orderPayload($after), $after['cart']);
    query('UPDATE Product_Variants SET stock_quantity=5 WHERE variant_id=9900');
    query('UPDATE Product_Variants SET stock_quantity=1 WHERE variant_id=9901');
    query('UPDATE Cart_Items SET quantity=2 WHERE user_id=9900 AND variant_id=9901');
    $after = state();
    verify($after['cart'][1]['purchaseIssue'] === 'QUANTITY', 'Chưa phân biệt vượt tồn');
    stillBlocked(orderPayload($after), $after['cart']);
    query('UPDATE Categories SET is_active=0 WHERE category_id=9901');
    $after = state();
    verify($after['cart'][1]['purchaseIssue'] === 'UNAVAILABLE', 'Chưa phân biệt danh mục đã ẩn');
    stillBlocked(orderPayload($after), $after['cart']);
    echo "PASS: all out of stock, requested quantity exceeds stock, hidden category\n";

    cart_set(['variantId' => 9901, 'qty' => 0, 'mode' => 'set', 'expectedQty' => 2]);
    $after = state();
    verify(count($after['cart']) === 1 && $after['totals']['total'] === 430000, 'Giỏ vẫn sai sau sửa');
    $confirmed = orderPayload($after);
    $first = checkout_place($confirmed);
    verify(checkout_place($confirmed) === $first, 'Gửi lại cùng key phải nhận đúng đơn cũ');
    $order = one('SELECT final_amount FROM Orders WHERE order_code=?', [$first['id']]);
    $item = one('SELECT size_snapshot,quantity FROM Order_Items WHERE variant_id=9900');
    verify((int)$order['final_amount'] === 430000 && $item['size_snapshot'] === '42' && (int)$item['quantity'] === 1, 'Đơn không đúng lựa chọn');
    verify((int)one('SELECT COUNT(*) n FROM Orders WHERE user_id=9900')['n'] === 1
        && (int)one("SELECT COUNT(*) n FROM Inventory_Movements WHERE variant_id IN (9900,9901) AND movement_type='SALE'")['n'] === 1, 'Ghi trùng đơn hoặc trừ kho');
    echo "PASS: cart repaired, one idempotent 430000 VND order for size 42\n";
} finally {
    $server->exec("DROP DATABASE `$dbName`");
}
