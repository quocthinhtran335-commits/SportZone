<?php
// Regression tests for the COD payment lifecycle guard.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../../api/core/bootstrap.php';

$testDb = 'sportzone_cod_guard_' . bin2hex(random_bytes(6));
$server = new PDO(
    "mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'],
    $config['db_password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;
$schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
$schema = preg_replace('/^CREATE DATABASE[^\n]*\n/m', '', $schema);
$schema = preg_replace('/^USE [^\n]*\n/m', '', $schema);
db()->exec($schema);

foreach (['lib', 'orders-read', 'orders-actions', 'inventory', 'stats'] as $module) {
    require __DIR__ . '/../../api/admin/' . $module . '.php';
}

function guard_check(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $name);
    echo 'PASS: ' . $name . PHP_EOL;
}
function guard_rejected(callable $fn, int $status, string $code, string $name): void {
    try {
        $fn();
    } catch (ApiError $e) {
        guard_check($e->getCode() === $status && ($code === '' || $e->apiCode === $code), $name);
        return;
    }
    throw new RuntimeException('FAIL: accepted ' . $name);
}

try {
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at)
        VALUES (9901,'cod-guard-admin@example.com','x','COD Guard Admin','ADMIN','ACTIVE',UTC_TIMESTAMP())");
    query("INSERT INTO Categories (category_id,name,slug) VALUES (9901,'COD Guard','cod-guard')");
    query("INSERT INTO Products (product_id,category_id,name,slug,status)
        VALUES (9901,9901,'COD Guard Product','cod-guard-product','ACTIVE')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,color,price,stock_quantity,is_active)
        VALUES (9901,9901,'COD-GUARD-1','ONE_SIZE','DEFAULT',500000,20,1)");

    query("INSERT INTO Orders
        (order_id,order_code,checkout_key,user_id,total_amount,shipping_fee,order_status,recipient_name,recipient_phone,shipping_address,delivered_at)
        VALUES
        (9901,'SZ-COD-PENDING','cod-guard-pending',9901,500000,30000,'PENDING','COD Customer','0900000001','COD Street',NULL),
        (9902,'SZ-COD-FAILED-PENDING','cod-guard-failed-pending',9901,500000,30000,'PENDING','COD Customer','0900000001','COD Street',NULL),
        (9903,'SZ-COD-FAILED-PROCESSING','cod-guard-failed-processing',9901,500000,30000,'PROCESSING','COD Customer','0900000001','COD Street',NULL),
        (9904,'SZ-COD-DELIVERED','cod-guard-delivered',9901,500000,30000,'DELIVERED','COD Customer','0900000001','COD Street',UTC_TIMESTAMP())");
    query("INSERT INTO Order_Items
        (order_item_id,order_id,variant_id,product_name_snapshot,sku_snapshot,size_snapshot,color_snapshot,quantity,unit_price)
        VALUES
        (9901,9901,9901,'COD Guard Product','COD-GUARD-1','ONE_SIZE','DEFAULT',1,500000),
        (9902,9902,9901,'COD Guard Product','COD-GUARD-1','ONE_SIZE','DEFAULT',1,500000),
        (9903,9903,9901,'COD Guard Product','COD-GUARD-1','ONE_SIZE','DEFAULT',1,500000),
        (9904,9904,9901,'COD Guard Product','COD-GUARD-1','ONE_SIZE','DEFAULT',1,500000)");
    query("INSERT INTO Payments
        (payment_id,order_id,request_key,payment_method,amount,payment_status,failure_reason)
        VALUES
        (9901,9901,'cod-guard-payment-1','COD',530000,'PENDING',NULL),
        (9902,9902,'cod-guard-payment-2','COD',530000,'FAILED','legacy rejection'),
        (9903,9903,'cod-guard-payment-3','COD',530000,'FAILED','legacy rejection'),
        (9904,9904,'cod-guard-payment-4','COD',530000,'PENDING',NULL)");

    $admin = ['user_id' => 9901, 'role' => 'ADMIN'];
    $staff = ['user_id' => 9901, 'role' => 'STAFF'];

    $pending = order_detail('SZ-COD-PENDING', $admin);
    guard_check($pending['payments'][0]['can_reject'] === false, 'COD pending before delivery hides can_reject');
    foreach ([$admin, $staff] as $actor) {
        $pendingAllowed = order_detail('SZ-COD-PENDING', $actor)['allowed'];
        guard_check($pendingAllowed['confirm'] === true && $pendingAllowed['confirm_blocked'] === null,
            $actor['role'] . ' can confirm normal pending COD');
    }
    // Cờ hiển thị phải khớp API cho cả dữ liệu COD cũ bị ghi sai, kể cả SUCCESS trước giao.
    foreach (['FAILED', 'CANCELLED', 'SUCCESS'] as $status) {
        query("UPDATE Payments SET payment_status=?,paid_at=CASE WHEN ?='SUCCESS' THEN UTC_TIMESTAMP() ELSE NULL END WHERE payment_id=9902", [$status, $status]);
        foreach ([$admin, $staff] as $actor) {
            $allowed = order_detail('SZ-COD-FAILED-PENDING', $actor)['allowed'];
            guard_check($allowed['confirm'] === false && str_contains($allowed['confirm_blocked'] ?? '', 'COD'),
                $actor['role'] . ' cannot confirm legacy COD ' . $status . ' and sees a reason');
            guard_check($allowed['cancel'] === ($actor['role'] === 'ADMIN'),
                $actor['role'] . ' retains the correct cancel permission');
        }
        guard_rejected(fn() => a_order_confirm(['code' => 'SZ-COD-FAILED-PENDING'], $admin),
            409, 'COD_RECONCILIATION_REQUIRED', 'Admin API agrees with COD ' . $status . ' flag');
    }
    // Không để thay đổi điều kiện COD ảnh hưởng các phương thức đã được xác minh.
    foreach (['PENDING', 'FAILED', 'CANCELLED', 'SUCCESS'] as $status) {
        query("UPDATE Payments SET payment_method='BANK_TRANSFER',payment_status=?,paid_at=CASE WHEN ?='SUCCESS' THEN UTC_TIMESTAMP() ELSE NULL END WHERE payment_id=9902", [$status, $status]);
        foreach ([$admin, $staff] as $actor) {
            $allowed = order_detail('SZ-COD-FAILED-PENDING', $actor)['allowed'];
            guard_check($allowed['confirm'] === ($status === 'SUCCESS')
                && ($allowed['confirm_blocked'] === null) === ($status === 'SUCCESS'),
                $actor['role'] . ' bank transfer confirmation flag agrees with ' . $status);
        }
    }
    query("UPDATE Payments SET payment_method='COD',payment_status='FAILED',paid_at=NULL WHERE payment_id=9902");
    guard_check(recon_counts()['cod_failed_active'] >= 2, 'Legacy COD remains visible in reconciliation');
    guard_rejected(
        fn() => a_pay_reject(['paymentId' => 9901, 'reason' => 'too early'], $admin),
        409,
        'COD_REJECT_BEFORE_DELIVERY',
        'COD rejection before delivery is rejected by the API'
    );
    guard_check(one('SELECT payment_status FROM Payments WHERE payment_id=9901')['payment_status'] === 'PENDING',
        'Rejected early COD remains pending');

    guard_rejected(
        fn() => a_order_confirm(['code' => 'SZ-COD-FAILED-PENDING'], $staff),
        409,
        'COD_RECONCILIATION_REQUIRED',
        'A failed COD cannot confirm an order'
    );
    guard_check(one('SELECT order_status FROM Orders WHERE order_id=9902')['order_status'] === 'PENDING',
        'Failed COD pending order remains pending');

    $legacy = order_detail('SZ-COD-FAILED-PROCESSING', $staff);
    guard_check($legacy['fulfillment']['cod_due'] === 530000,
        'STAFF still sees the COD amount for an active failed payment');
    guard_check(!in_array('PICKED_UP', $legacy['allowed']['ship'], true),
        'Legacy failed COD cannot be handed to the carrier');
    guard_rejected(
        fn() => a_ship_update(['code' => 'SZ-COD-FAILED-PROCESSING', 'status' => 'PICKED_UP', 'carrier' => 'GHN'], $staff),
        409,
        'COD_RECONCILIATION_REQUIRED',
        'Legacy failed COD handover requires reconciliation'
    );

    $_GET = ['stage' => 'prepare'];
    $prepare = array_column(a_shipments($staff)['rows'], null, 'order_code');
    guard_check($prepare['SZ-COD-FAILED-PROCESSING']['cod_due'] === 530000
        && !in_array('PICKED_UP', $prepare['SZ-COD-FAILED-PROCESSING']['next'], true),
        'STAFF shipment list retains COD due and blocks legacy handover');

    $delivered = order_detail('SZ-COD-DELIVERED', $admin);
    guard_check($delivered['payments'][0]['can_reject'] === true,
        'COD rejection is available only after delivery');
    a_pay_reject(['paymentId' => 9904, 'reason' => 'customer did not pay'], $admin);
    guard_check(one('SELECT payment_status FROM Payments WHERE payment_id=9904')['payment_status'] === 'FAILED',
        'Delivered COD can be marked uncollected');

    a_order_confirm(['code' => 'SZ-COD-PENDING'], $staff);
    guard_check(one('SELECT order_status FROM Orders WHERE order_id=9901')['order_status'] === 'PROCESSING',
        'Pending COD still confirms normally');

    echo 'All COD guard tests passed.' . PHP_EOL;
} finally {
    if (preg_match('/^sportzone_cod_guard_[a-f0-9]{12}$/D', $testDb)) {
        $server->exec("DROP DATABASE `$testDb`");
    }
}

