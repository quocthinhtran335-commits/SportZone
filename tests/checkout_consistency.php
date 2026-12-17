<?php
// R1, R3, R4, R9: chỉ dùng dữ liệu thử, không gọi cổng thanh toán.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../api/core/bootstrap.php';
require_once __DIR__ . '/../api/core/realtime.php';
require_once __DIR__ . '/../api/shop.php';
foreach (['lib', 'catalog', 'orders-read', 'orders-actions'] as $module) {
    require_once __DIR__ . '/../api/admin/' . $module . '.php';
}

function check(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
}

// Roll back each scenario independently, including any writes made by broken code.
function scenario(string $name, callable $test): void {
    global $failures, $customer;
    db()->beginTransaction();
    try {
        $_SESSION = ['uid' => 9800, 'auth_stamp' => hash('sha256', 'fixture'), 'coupon' => '', 'csrf' => 'test'];
        session_issue($customer);
        $test();
        echo "PASS: $name\n";
    } catch (Throwable $e) {
        ++$failures;
        fwrite(STDERR, "FAIL: $name: " . $e->getMessage() . "\n");
    } finally {
        db()->rollBack();
    }
}

function confirmation(string $method = 'cod'): array {
    $s = state();
    return ['key' => bin2hex(random_bytes(16)), 'name' => 'Khách thử', 'phone' => '0000000000',
        'address' => 'Địa chỉ thử nghiệm', 'note' => '', 'payment' => $method,
        'expectedTotal' => $s['totals']['total'], 'expectedCartFingerprint' => $s['cartFingerprint']];
}

function failed_order(array $payload, int $status = 409): void {
    $snapshot = static fn() => one("SELECT (SELECT COUNT(*) FROM Orders) AS orders_n,
        (SELECT COUNT(*) FROM Coupon_Usage) AS usage_n, (SELECT COUNT(*) FROM Payments) AS payments_n,
        (SELECT COUNT(*) FROM Inventory_Movements) AS moves_n,
        (SELECT SUM(stock_quantity) FROM Product_Variants WHERE product_id=9800) AS stock,
        (SELECT SUM(quantity) FROM Cart_Items WHERE user_id=9800) AS cart");
    $before = $snapshot();
    try {
        checkout_place($payload);
        throw new RuntimeException('Đã tạo đơn ngoài dự kiến');
    } catch (ApiError $e) {
        check($e->getCode() === $status && ($status !== 409 || $e->apiCode === 'CART_CHANGED'),
            'Sai phản hồi: ' . $e->getCode() . ' ' . $e->apiCode . ' ' . $e->getMessage());
    }
    check($snapshot() === $before, 'Checkout lỗi nhưng đã ghi dữ liệu');
}

$dbName = 'sportzone_checkout_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $dbName;
$config['bank']['enabled'] = true;
$config['vietqr'] = ['enabled' => true, 'provider' => 'vietqr', 'bank_id' => 'TEST',
    'bank_name' => 'Test Bank', 'account_no' => 'TESTONLY', 'account_name' => 'TEST ONLY'];
$customer = ['user_id' => 9800];
$admin = ['user_id' => 9801, 'role' => 'ADMIN'];
$failures = 0;
try {
    $sql = file_get_contents(__DIR__ . '/../database/01_install_new.sql');
    db()->exec(preg_replace('/^(CREATE DATABASE|USE) [^\n]*\n/m', '', $sql));
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (9800,'checkout@example.test','fixture','Khách thử','CUSTOMER','ACTIVE',UTC_TIMESTAMP()),
        (9801,'admin@example.test','fixture','Admin thử','ADMIN','ACTIVE',UTC_TIMESTAMP())");
    query("INSERT INTO Categories (category_id,name,slug) VALUES (9800,'Giày thử','test-r1'),(9801,'Vớ thử','test-r4')");
    query("INSERT INTO Products (product_id,category_id,name,slug) VALUES
        (9800,9800,'Giày thử','test-r1'),(9801,9801,'Vớ thử','test-r4')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,color,price,stock_quantity) VALUES
        (9800,9800,'SHOE-A','42','Đỏ',500000,10),(9801,9800,'SHOE-B','44','DEFAULT',500000,10),
        (9802,9801,'SOCK','M','DEFAULT',200000,10)");
    query("INSERT INTO Coupons (coupon_id,code,discount_type,discount_value,min_order_value,usage_limit,per_user_limit,starts_at,expiry_date)
        VALUES (9800,'FLASH','FIXED',50000,450000,5,1,UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()+INTERVAL 1 DAY)");
    query("INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9800,9800,1)");

    foreach (['size' => '43', 'color' => 'Xanh', 'sku' => 'SHOE-NEW'] as $field => $replacement) {
        foreach ([1, 2] as $count) {
            scenario("R1: đổi $field, $count biến thể", function () use ($field, $replacement, $count, $admin) {
                if ($count === 2) query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9800,9801,1)');
                coupon_apply(['code' => 'FLASH']);
                $stale = confirmation();
                $variant = ['id' => 9800, 'sku' => 'SHOE-A', 'size' => '42', 'color' => 'Đỏ', 'price' => 500000];
                $variant[$field] = $replacement;
                a_product_save(['id' => 9800, 'name' => 'Giày thử', 'slug' => 'test-r1', 'categoryId' => 9800,
                    'targetGroup' => 'UNISEX', 'status' => 'ACTIVE', 'variants' => [$variant]], $admin);
                failed_order($stale);
                $order = checkout_place(confirmation());
                $item = one('SELECT i.sku_snapshot,i.size_snapshot,i.color_snapshot FROM Order_Items i
                    JOIN Orders o ON i.order_id=o.order_id WHERE o.order_code=? AND i.variant_id=9800', [$order['id']]);
                check($item[$field . '_snapshot'] === $replacement, 'Xác nhận mới chưa dùng đúng biến thể');
            });
        }
    }
    foreach (['tắt' => 'is_active=0', 'hết hạn' => 'expiry_date=UTC_TIMESTAMP()-INTERVAL 1 MINUTE',
              'dưới tối thiểu' => 'min_order_value=600000', 'hết lượt' => 'usage_limit=1',
              'hết lượt cá nhân' => 'per_user_limit=1'] as $label => $change) {
        scenario("R3: mã $label", function () use ($label, $change) {
            coupon_apply(['code' => 'FLASH']);
            $stale = confirmation();
            query("UPDATE Coupons SET $change WHERE coupon_id=9800");
            if (str_starts_with($label, 'hết lượt')) {
                query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,coupon_id,total_amount,recipient_name,recipient_phone,shipping_address)
                    VALUES (9800,'TEST','prior-use',9800,9800,500000,'Khách','0000000000','Địa chỉ thử')");
                query("INSERT INTO Coupon_Usage (coupon_id,user_id,order_id,status) VALUES (9800,9800,9800,'USED')");
            }
            failed_order($stale);
            check($_SESSION['coupon'] === '', 'Chưa xóa mã mất hiệu lực');
            failed_order($stale);
            $fresh = state();
            check($fresh['coupon'] === '' && $fresh['totals']['total'] === 530000, 'Chưa tính lại tổng');
            try { coupon_apply(['code' => 'FLASH']); throw new RuntimeException('Áp lại mã không hợp lệ'); }
            catch (ApiError $e) { check($e->getCode() === 422, 'Áp mã trực tiếp phải giữ HTTP 422'); }
        });
    }
    scenario('R4: gộp giỏ không tính danh mục ẩn và không tăng ưu đãi', function () use ($customer) {
        query('DELETE FROM Cart_Items WHERE user_id=9800');
        $_SESSION['guest_cart'] = [9800 => 2, 9802 => 2];
        query('UPDATE Categories SET is_active=0 WHERE category_id=9800');
        merge_guest($customer);
        $login = state(false);
        $s = state();
        check($login['warning'] === $s['warning'] && state()['warning'] === '', 'Báo một lần sau chuyển trang đăng nhập');
        check(array_column($s['cart'], 'variantId') === [9802] && $s['cart'][0]['qty'] === 2, 'Gộp sai mặt hàng');
        check(str_contains($s['warning'], 'Giày thử') && str_contains($s['warning'], '42'), 'Không báo dòng bỏ qua');
        check($s['totals']['sub'] === 400000 && $s['totals']['shipping'] === 30000, 'Sai tổng/phí vận chuyển');
        try { coupon_apply(['code' => 'FLASH']); throw new RuntimeException('Áp mã dưới tối thiểu'); }
        catch (ApiError $e) { check($e->getCode() === 422, 'Phản hồi sai khi không đủ điều kiện'); }
    });
    foreach (['UPDATE Categories SET is_active=0 WHERE category_id=9800',
              "UPDATE Products SET status='HIDDEN' WHERE product_id=9800",
              'UPDATE Product_Variants SET is_active=0 WHERE variant_id=9800',
              'UPDATE Product_Variants SET stock_quantity=0 WHERE variant_id=9800'] as $change) {
        scenario("R4: $change", function () use ($change) {
            query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9800,9802,2)');
            query($change);
            $s = state();
            check(count($s['cart']) === 2 && $s['totals']['sub'] === 400000 && $s['totals']['shipping'] === 30000,
                'Phải giữ dòng cũ để xóa nhưng loại khỏi tổng');
            failed_order(confirmation());
        });
    }
    foreach (['cod', 'bank', 'vietqr'] as $method) {
        foreach ([1999999999, 2000000000, 2000000001, 2200000000] as $total) {
            scenario("R9: $method $total", function () use ($method, $total, $admin) {
                query('UPDATE Product_Variants SET price=? WHERE variant_id=9800', [intdiv($total, 2)]);
                query('UPDATE Product_Variants SET price=? WHERE variant_id=9801', [$total - intdiv($total, 2)]);
                query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9800,9801,1)');
                $payload = confirmation($method);
                check($payload['expectedTotal'] === $total, 'Sai số tiền thử');
                if ($total > 2000000000) { failed_order($payload, 422); return; }
                $order = checkout_place($payload);
                query("UPDATE Orders SET order_status='DELIVERED' WHERE order_code=?", [$order['id']]);
                $payment = one('SELECT payment_id FROM Payments JOIN Orders USING (order_id) WHERE order_code=?', [$order['id']]);
                $pid = (int)$payment['payment_id'];
                a_pay_confirm(['paymentId' => $pid, 'amount' => $total, 'transactionId' => 'TEST-'.$pid], $admin);
                a_refund_create(['paymentId' => $pid, 'amount' => $total, 'method' => 'ORIGINAL_PAYMENT',
                    'reason' => 'Hoàn thử', 'key' => bin2hex(random_bytes(16))], $admin);
                check((int)one('SELECT amount FROM Refunds WHERE payment_id=?', [$pid])['amount'] === $total,
                    'Số tiền hoàn không khớp');
            });
        }
    }
} finally {
    $server->exec("DROP DATABASE `$dbName`");
}
if ($failures) throw new RuntimeException("$failures ca không đạt");
