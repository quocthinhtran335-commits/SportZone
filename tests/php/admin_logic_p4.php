<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Synthetic administrative operations on an isolated database. No payment or external I/O.
require_once __DIR__ . '/../../api/core/bootstrap.php';
foreach (['lib', 'catalog', 'coupons', 'orders-read', 'orders-actions', 'inventory', 'stats'] as $module) {
    require_once __DIR__ . '/../../api/admin/' . $module . '.php';
}
$admin = ['user_id' => 9701, 'role' => 'ADMIN'];

if (($argv[1] ?? '') === '--category-worker') {
    if (!preg_match('/\Asz_p4_admin_[a-f0-9]{12}\z/', (string)($argv[2] ?? ''))) exit(2);
    $config['db_name'] = $argv[2];
    db()->exec('SET SESSION innodb_lock_wait_timeout=2');
    echo "READY\n";
    flush();
    try {
        a_category_save(['id' => 9703, 'parentId' => 9702, 'name' => 'Category B', 'slug' => 'p4-cat-b'], $admin);
        echo "SAVED\n";
    } catch (ApiError $e) {
        echo $e->getCode() . "\n";
    }
    exit;
}

function p4_admin_check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $message);
    echo 'PASS: ' . $message . PHP_EOL;
}
function p4_admin_rejected(callable $run, int $status, string $message, ?string $code = null): void {
    try {
        $run();
    } catch (ApiError $e) {
        p4_admin_check($e->getCode() === $status && ($code === null || $e->apiCode === $code), $message);
        return;
    }
    throw new RuntimeException('FAIL: ' . $message . ' (unexpected success)');
}

$name = 'sz_p4_admin_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4", $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $name;

try {
    $schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    $schema = preg_replace('/^(?:CREATE DATABASE|USE )[^\n]*\n/m', '', $schema);
    db()->exec($schema);
    $_GET = [];
    $_SESSION = [];
    p4_admin_rejected(fn() => num_in(['n' => true], 'n', 0, 10), 422, 'Integer validator rejects true');
    p4_admin_rejected(fn() => num_in(['n' => false], 'n', 0, 10), 422, 'Integer validator rejects false');
    p4_admin_check(num_in(['n' => ' 10 '], 'n', 0, 10) === 10, 'Integer validator still accepts numeric form field');
    p4_admin_check(local_to_utc('2028-02-29T00:01', 'test') === '2028-02-28 17:01:00'
        && local_to_utc('2028-02-29T00:01:45', 'test') === '2028-02-28 17:01:45', 'Local datetime uses deterministic minute and second formats');
    p4_admin_rejected(fn() => local_to_utc('2027-02-29T00:01', 'test'), 422, 'Invalid calendar dates rejected');

    $attempts = 0;
    try {
        tx(function () use (&$attempts) {
            ++$attempts;
            $e = new PDOException('Synthetic retry signal');
            $e->errorInfo = ['40001', 1213, 'synthetic'];
            throw $e;
        });
        throw new RuntimeException('FAIL: synthetic deadlock must surface after bounded retries');
    } catch (PDOException $e) {
        p4_admin_check($attempts === 3 && !db()->inTransaction(), 'Admin transaction retries only at the shared transaction layer');
    }

    query("INSERT INTO Users (user_id,email,password_hash,full_name,role) VALUES
        (9701,'p4-admin@example.test','x','P4 Admin','ADMIN'), (9702,'p4-shopper@example.test','x','P4 Shopper','CUSTOMER')");
    $coupon = ['code' => 'P4FIXED', 'discountType' => 'FIXED', 'perUserLimit' => 1,
        'startsAt' => '2027-01-01T00:00', 'expiryDate' => '2027-02-01T00:00'];
    p4_admin_rejected(fn() => a_coupon_save($coupon + ['discountValue' => PAYMENT_MAX_VND + 1], $admin), 422, 'Fixed coupon capped at payment maximum');
    p4_admin_rejected(fn() => a_coupon_save($coupon + ['discountValue' => 100.001], $admin), 422, 'Fixed coupon does not round a fractional VND into an integer');
    a_coupon_save($coupon + ['discountValue' => PAYMENT_MAX_VND], $admin);
    p4_admin_check((int)one("SELECT discount_value FROM Coupons WHERE code='P4FIXED'")['discount_value'] === PAYMENT_MAX_VND,
        'Fixed coupon accepts the exact maximum');

    query("INSERT INTO Categories (category_id,name,slug) VALUES
        (9701,'Category Root','p4-root'), (9702,'Category A','p4-cat-a'), (9703,'Category B','p4-cat-b')");
    $db = db();
    $db->beginTransaction();
    $worker = null;
    $pipes = [];
    try {
        a_category_save(['id' => 9702, 'parentId' => 9703, 'name' => 'Category A', 'slug' => 'p4-cat-a'], $admin);
        $worker = proc_open([PHP_BINARY, __FILE__, '--category-worker', $name], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($worker)) throw new RuntimeException('Could not start category worker');
        stream_set_timeout($pipes[1], 5);
        if (trim((string)fgets($pipes[1])) !== 'READY') throw new RuntimeException('Category worker did not start');
        $db->commit();
        p4_admin_check(trim((string)fgets($pipes[1])) === '422', 'Another connection checks the committed category graph and cannot create a cycle');
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        foreach ($pipes as $pipe) fclose($pipe);
        if (is_resource($worker)) proc_close($worker);
    }
    $cursor = 9701;
    for ($id = 9710; $id < 9765; ++$id) {
        query('INSERT INTO Categories (category_id,name,slug,parent_id) VALUES (?,?,?,?)', [$id, 'P4 Nested', 'p4-nested-' . $id, $cursor]);
        $cursor = $id;
    }
    p4_admin_rejected(fn() => a_category_save(['id' => 9701, 'parentId' => $cursor, 'name' => 'Category Root', 'slug' => 'p4-root'], $admin),
        422, 'Descendant validation is not limited to 50 ancestors');
    a_category_save(['id' => 9702, 'parentId' => 9701, 'name' => 'Category A', 'slug' => 'p4-cat-a'], $admin);
    p4_admin_check((int)one('SELECT parent_id FROM Categories WHERE category_id=9702')['parent_id'] === 9701, 'Valid category reparent is saved');

    $prior = a_badges($admin);
    query("INSERT INTO Products (product_id,category_id,name,slug,status) VALUES
        (9701,9701,'Visible','p4-visible','ACTIVE'), (9702,9701,'Hidden','p4-hidden','HIDDEN'),
        (9703,9701,'Discontinued','p4-discontinued','DISCONTINUED')");
    query("INSERT INTO Product_Variants (product_id,sku,size,color,price,stock_quantity,is_active) VALUES
        (9701,'P4-OUT','42','DEFAULT',1000,0,1), (9702,'P4-LOW','42','DEFAULT',1000,5,1),
        (9703,'P4-NO-CAT','42','DEFAULT',1000,0,1), (9701,'P4-NO-VAR','43','DEFAULT',1000,3,0)");
    $badge = a_badges($admin);
    $stock = a_inventory($admin)['summary'];
    p4_admin_check($badge['outStock'] === $prior['outStock'] + 1 && $badge['lowStock'] === $prior['lowStock'] + 1
        && $badge['outStock'] === $stock['out'] && $badge['lowStock'] === $stock['low'], 'Stock alert counts use the same variant/product scope as the inventory summary');

    query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,total_amount,order_status,recipient_name,recipient_phone,shipping_address) VALUES
        (9751,'SZ-P4-REFUND-A','p4-order-a',9702,10000,'CANCELLED','P4 Shopper','0900000000','Test Street'),
        (9752,'SZ-P4-REFUND-B','p4-order-b',9702,10000,'RETURNED','P4 Shopper','0900000000','Test Street'),
        (9753,'SZ-P4-REFUND-C','p4-order-c',9702,10000,'PROCESSING','P4 Shopper','0900000000','Test Street'),
        (9754,'SZ-P4-CLOSED','p4-order-d',9702,10000,'CANCELLED','P4 Shopper','0900000000','Test Street'),
        (9755,'SZ-P4-OPEN','p4-order-e',9702,10000,'PENDING','P4 Shopper','0900000000','Test Street')");
    query("INSERT INTO Payments (payment_id,order_id,request_key,payment_method,amount,payment_status,paid_at) VALUES
        (9751,9751,'p4-payment-a','BANK_TRANSFER',10000,'SUCCESS',UTC_TIMESTAMP()),
        (9752,9752,'p4-payment-b','BANK_TRANSFER',10000,'SUCCESS',UTC_TIMESTAMP()),
        (9753,9753,'p4-payment-c','BANK_TRANSFER',10000,'SUCCESS',UTC_TIMESTAMP()),
        (9754,9754,'p4-payment-d','BANK_TRANSFER',10000,'PENDING',NULL),
        (9755,9755,'p4-payment-e','BANK_TRANSFER',10000,'PENDING',NULL)");
    query("INSERT INTO Refunds (payment_id,order_id,request_key,refund_method,amount,reason,status) VALUES
        (9751,9751,'p4-refund-a1','BANK_TRANSFER',1000,'Partial','PENDING'),
        (9751,9751,'p4-refund-a2','BANK_TRANSFER',1000,'Partial','PENDING'),
        (9753,9753,'p4-refund-c1','BANK_TRANSFER',10000,'Pending','PENDING')");
    p4_admin_check(a_badges($admin)['refundPending'] === $prior['refundPending'] + 3,
        'Refund badge counts one payment across pending rows and uncommitted balance');
    p4_admin_rejected(fn() => a_pay_reject(['paymentId' => 9754, 'reason' => 'Synthetic review'], $admin),
        409, 'Cannot reject a pending payment for a closed order', 'ORDER_CLOSED');
    p4_admin_check(one('SELECT payment_status FROM Payments WHERE payment_id=9754')['payment_status'] === 'PENDING', 'Closed-order rejection leaves its payment unchanged');
    a_pay_reject(['paymentId' => 9755, 'reason' => 'Synthetic review'], $admin);
    p4_admin_check(one('SELECT payment_status FROM Payments WHERE payment_id=9755')['payment_status'] === 'FAILED', 'Pending payment of an active order can still be rejected');
} finally {
    $server->exec("DROP DATABASE `$name`");
}
