<?php
// Synthetic checkout/COD fixtures and limiter counters on a disposable database.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../api/core/bootstrap.php';
require_once __DIR__ . '/../../api/shop/loader.php';

function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS: $label\n";
}

function rejected(callable $call, int $status, string $label, string $code = ''): void {
    try {
        $call();
    } catch (ApiError $e) {
        check($e->getCode() === $status && $e->apiCode === $code,
            "$label (status " . $e->getCode() . ', code ' . $e->apiCode . ')');
        return;
    }
    throw new RuntimeException("$label: expected HTTP $status");
}

function prime_bucket(string $purpose, string $identity, int $attempts, int $ageMinutes = 0): void {
    query('INSERT INTO Api_Rate_Limits (bucket_key,attempts,window_start) VALUES (?,?,UTC_TIMESTAMP()-INTERVAL ? MINUTE)
        ON DUPLICATE KEY UPDATE attempts=VALUES(attempts),window_start=VALUES(window_start)',
        [hash('sha256', "$purpose|$identity"), $attempts, $ageMinutes]);
}

function confirmed(array $u, string $key): array {
    $rows = cart_rows($u);
    $totals = coupon_calc($rows, '', $u);
    return [
        'key' => $key, 'name' => 'Khách thử', 'phone' => '0000000000',
        'address' => '123 Đường Kiểm Thử', 'note' => '', 'payment' => 'cod',
        'expectedCartFingerprint' => cart_fingerprint($rows, '', $totals), 'expectedTotal' => $totals['total'],
    ];
}

function order_fixture(PDO $connection, int $userId, string $key, string $status): void {
    $stmt = $connection->prepare('INSERT INTO Orders
        (order_code,checkout_key,user_id,total_amount,order_status,recipient_name,recipient_phone,shipping_address)
        VALUES (?,?,?,?,?,?,?,?)');
    $stmt->execute([$key, $key, $userId, 100000, $status, 'Khách thử', '0000000000', '123 Đường Kiểm Thử']);
}

if (($argv[1] ?? '') === '--checkout-guard-worker') {
    $dbName = $argv[2] ?? '';
    if (!preg_match('/^sportzone_guard_[0-9a-f]{12}$/D', $dbName)) exit(2);
    $config['db_name'] = $dbName;
    $payload = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
    fwrite(STDOUT, "READY\n");
    fflush(STDOUT);
    try {
        checkout_order($payload, ['user_id' => 9902]);
        echo "UNEXPECTED_ORDER\n";
    } catch (ApiError $e) {
        echo $e->getCode() . ' ' . $e->apiCode . "\n";
    }
    exit;
}

$host = "mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4";
$attrs = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$server = new PDO($host, $config['db_user'], $config['db_password'], $attrs);
$dbName = 'sportzone_guard_' . bin2hex(random_bytes(6));
$server->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $dbName;
try {
    $schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    db()->exec(preg_replace('/^(CREATE DATABASE|USE) [^\n]*\n/m', '', $schema));
    $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
          (9902,'guard@example.test','fixture','Khách thử','CUSTOMER','ACTIVE',UTC_TIMESTAMP()),
          (9903,'guard-other@example.test','fixture','Khách khác','CUSTOMER','ACTIVE',UTC_TIMESTAMP())");
    query("INSERT INTO Categories (category_id,name,slug) VALUES (9902,'Giày thử','guard-cat')");
    query("INSERT INTO Products (product_id,category_id,name,slug) VALUES (9902,9902,'Giày thử','guard-p')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,color,price,stock_quantity)
          VALUES (9902,9902,'SZ-GUARD-42','42','DEFAULT',400000,5)");
    query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9902,9902,1)');
    query("INSERT INTO Coupons (coupon_id,code,discount_type,discount_value,starts_at,expiry_date)
          VALUES (9902,'P2TEST','FIXED',1000,UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()+INTERVAL 1 DAY)");

    $u = ['user_id' => 9902];
    $_SESSION = ['uid' => 9902, 'auth_stamp' => hash('sha256', 'fixture'), 'csrf' => 'fixture'];
    session_issue($u);
    foreach ([1, 2, 3, 4] as $n) order_fixture(db(), 9902, "guard-existing-pending-$n", 'PENDING');
    order_fixture(db(), 9902, 'guard-existing-cancelled', 'CANCELLED');
    order_fixture(db(), 9902, 'guard-existing-processing', 'PROCESSING');
    order_fixture(db(), 9903, 'guard-other-user-pending', 'PENDING');

    $first = confirmed($u, 'guard-customer-first');
    $placed = checkout_place($first);
    check($placed['payment'] === 'COD', 'Checkout is allowed for the fifth PENDING order');
    $_SESSION['coupon'] = 'LATER-CART-COUPON';
    check(checkout_place($first) === $placed && $_SESSION['coupon'] === 'LATER-CART-COUPON', 'Exact retry at cap returns order and preserves current coupon');
    rejected(fn() => checkout_place(array_replace($first,['expectedTotal'=>1])),409,'Changed confirmation is not a retry','CHECKOUT_REQUEST_CONFLICT');
    $_SESSION['coupon'] = '';
    query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9902,9902,1)');
    $next = confirmed($u, 'guard-customer-next-order');
    rejected(fn() => checkout_place($next), 409, 'A sixth PENDING order is rejected', 'CHECKOUT_PENDING_LIMIT');
    check(one('SELECT 1 FROM Orders WHERE checkout_key=?', [$next['key']]) === null
        && (int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9902')['stock_quantity'] === 4
        && (int)one('SELECT quantity FROM Cart_Items WHERE user_id=9902 AND variant_id=9902')['quantity'] === 1,
        'Rejection does not write an order, consume inventory, or clear the cart');

    query("UPDATE Orders SET order_status='CANCELLED' WHERE checkout_key='guard-existing-pending-1'");
    db()->beginTransaction();
    $worker = null;
    $pipes = [];
    try {
        lock_user(9902);
        order_fixture(db(), 9902, 'guard-other-connection', 'PENDING');
        $worker = proc_open([PHP_BINARY, __FILE__, '--checkout-guard-worker', $dbName],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        if (!is_resource($worker)) throw new RuntimeException('Could not start independent checkout worker');
        fwrite($pipes[0], json_encode($next, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        check(fgets($pipes[1]) === "READY\n", 'Independent checkout starts while another transaction holds the account lock');
        usleep(100000);
        db()->commit();
        check(fgets($pipes[1]) === "409 CHECKOUT_PENDING_LIMIT\n",
            'Parallel checkout sees the fifth order after the other transaction commits');
    } finally {
        if (db()->inTransaction()) db()->rollBack();
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        if (is_resource($worker)) proc_close($worker);
    }
    query("UPDATE Orders SET order_status='CANCELLED' WHERE checkout_key='guard-other-connection'");
    check(checkout_place($next)['payment'] === 'COD', 'Cancelling a pending order frees a slot');

    // Check historical order keys with no request fingerprint safely conflict.
    $historic = array_replace($next,['key'=>'guard-existing-pending-1']);
    rejected(fn()=>checkout_order($historic,$u),409,'Historical request cannot be replayed blindly','CHECKOUT_REQUEST_CONFLICT');
    // Isolated cart/checkout caps use fixture counts, with no real payment.
    check(cart_increase_fits(['lines'=>24,'units'=>49],0,1)
        && !cart_increase_fits(['lines'=>25,'units'=>25],0,1)
        && !cart_increase_fits(['lines'=>5,'units'=>50],9,10)
        && cart_increase_fits(['lines'=>26,'units'=>51],8,7), 'Cart limit boundaries preserve reductions');
    prime_bucket('checkout-user', 'user:9902', 9);
    check(checkout_place($next)['payment'] === 'COD', 'Checkout allowed at account limit');
    rejected(fn() => checkout_place($next), 429, 'Checkout account over budget');
    prime_bucket('checkout-user', 'user:9902', 10, 16);
    check(checkout_place($next)['payment'] === 'COD', 'Checkout allowed again after the window');
    prime_bucket('checkout-ip', client_ip(), 60);
    rejected(fn() => checkout_place($next), 429, 'Checkout IP over budget independently');

    $config['bank']['enabled'] = true;
    query("UPDATE Orders SET order_status='CANCELLED' WHERE user_id=9902");
    foreach ([1, 2] as $n) {
        order_fixture(db(), 9902, "guard-online-$n", 'PENDING');
        query("INSERT INTO Payments (order_id,request_key,payment_method,amount,payment_status)
            VALUES (?,?, 'BANK_TRANSFER',100000,'PENDING')",
            [(int)db()->lastInsertId(), "pay-online-$n"]);
    }
    query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9902,9902,1)');
    $wouldPay = array_replace(confirmed($u, 'guard-new-online-key'), ['payment'=>'bank']);
    rejected(fn()=>checkout_order($wouldPay,$u),409,'Unpaid online cap preserves checkout cart','CHECKOUT_UNPAID_ONLINE_LIMIT');
    check((int)one('SELECT quantity FROM Cart_Items WHERE user_id=9902 AND variant_id=9902')['quantity']===1,
        'Online cap did not consume cart or stock');
    query("UPDATE Orders SET order_status='CANCELLED' WHERE checkout_key='guard-online-1'");
    check(str_starts_with(checkout_order($wouldPay,$u),'SZ-'), 'Cancelling one unpaid online order frees exactly a slot without a provider call');
    query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9902,9902,1)');
    query("INSERT INTO Coupons (coupon_id,code,discount_type,discount_value,min_order_value,starts_at,expiry_date)
        VALUES (9903,'GUARD-PRIVATE','FIXED',1000,2000000,UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()+INTERVAL 1 DAY)");
    $outcomes=[];
    foreach (['GUARD-PRIVATE','GUARD-UNKNOWN'] as $code) {
        try { coupon_apply(['code'=>$code]); throw new RuntimeException('Expected a non-applicable code'); }
        catch (CouponUnavailable $e) { $outcomes[]=[$e->getCode(),$e->apiCode,$e->getMessage()]; }
    }
    check($outcomes[0]===$outcomes[1],'Private code eligibility and absent code have the same customer response');

    $coupon = ['code' => 'P2TEST'];
    prime_bucket('coupon-actor', 'user:9902', 19);
    coupon_apply($coupon);
    check($_SESSION['coupon'] === 'P2TEST', 'Coupon accepted at the account limit');
    rejected(fn() => coupon_apply(['code' => '']), 429, 'Coupon account over budget');
    check($_SESSION['coupon'] === 'P2TEST', 'Throttled request preserves the selected coupon');

    $_SESSION = ['csrf' => 'guest-fixture'];
    coupon_apply($coupon);
    check($_SESSION['coupon'] === 'P2TEST' && is_string($_SESSION['coupon_guest_token'] ?? null),
        'Guest can apply a coupon with a per-session bucket');
    prime_bucket('coupon-actor', 'guest:' . $_SESSION['coupon_guest_token'], 20);
    rejected(fn() => coupon_apply($coupon), 429, 'Coupon guest session over budget');
    $_SESSION = ['csrf' => 'other-guest-fixture'];
    coupon_apply($coupon);
    check($_SESSION['coupon'] === 'P2TEST', 'Separate guest session has its own budget');
    prime_bucket('coupon-ip', client_ip(), 60);
    rejected(fn() => coupon_apply($coupon), 429, 'Coupon IP over budget independently');
    // A fixture old guest cart may be reduced even if it exceeds the new cap.
    $_SESSION = ['guest_cart' => [9902=>1] + array_fill_keys(range(10001,10025),2)];
    rejected(fn()=>cart_set(['variantId'=>9902,'qty'=>1,'mode'=>'add']),409,'Increasing an over-limit guest cart is blocked','CART_LIMIT');
    cart_set(['variantId'=>9902,'qty'=>0,'mode'=>'set','expectedQty'=>1]);
    check(!isset($_SESSION['guest_cart'][9902]), 'Deleting from an over-limit guest cart remains available');
} finally {
    $server->exec("DROP DATABASE `$dbName`");
}
