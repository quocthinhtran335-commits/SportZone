<?php
// Kiểm thử tích hợp cho C06: phân biệt mode=add với mode=set, đối chiếu expectedQty,
// tránh tái tạo dòng đã xóa bằng INSERT ... ON DUPLICATE KEY UPDATE, giữ luồng giỏ khách và tranh chấp 2 tiến trình.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../../api/core/bootstrap.php';

if (($argv[1] ?? '') === '--cart-worker') {
    $testDb = $argv[2];
    $userId = (int)$argv[3];
    $variantId = (int)$argv[4];
    $qty = (int)$argv[5];
    $expectedQty = (int)$argv[6];
    $readyFile = $argv[7];
    $goFile = $argv[8];

    $config['db_name'] = $testDb;
    require_once __DIR__ . '/../../api/shop/loader.php';
require_once __DIR__ . '/../../api/core/realtime.php';
    $_SESSION = [
        'uid' => $userId,
        'auth_stamp' => hash('sha256', 'x'),
        'sid' => 'worker-sid-' . $userId . '-' . bin2hex(random_bytes(4)),
        'sid_seen' => time(),
        'coupon' => '',
    ];
    $sidFile = $readyFile . '.sid';
    if (is_file($sidFile)) {
        $_SESSION['sid'] = trim((string)file_get_contents($sidFile));
    }

    file_put_contents($readyFile, '1');
    $deadline = microtime(true) + 10.0;
    while (!file_exists($goFile)) {
        if (microtime(true) > $deadline) {
            fwrite(STDERR, "Timeout waiting for go signal\n");
            exit(3);
        }
        usleep(2000);
    }

    try {
        cart_set([
            'variantId' => $variantId,
            'qty' => $qty,
            'mode' => 'set',
            'expectedQty' => $expectedQty,
        ]);
        echo json_encode(['ok' => true, 'qty' => $qty], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        exit(0);
    } catch (Throwable $e) {
        echo json_encode([
            'ok' => false,
            'status' => $e->getCode(),
            'code' => $e instanceof ApiError ? $e->apiCode : '',
            'error' => $e->getMessage(),
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        exit(0);
    }
}

$testDb = 'sportzone_c06_test_' . bin2hex(random_bytes(6));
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

require_once __DIR__ . '/../../api/shop/loader.php';
require_once __DIR__ . '/../../api/core/realtime.php';

function check(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $name);
    echo 'PASS: ' . $name . PHP_EOL;
}

function rejected(callable $fn, int $status, string $code, string $name): void {
    try {
        $fn();
    } catch (ApiError $e) {
        check($e->getCode() === $status && $e->apiCode === $code, $name . " (HTTP $status, $code)");
        return;
    }
    throw new RuntimeException('FAIL: accepted ' . $name);
}

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sz_c06_' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0777, true);

try {
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (9701,'c06-user@example.com','x','Khách C06','CUSTOMER','ACTIVE',UTC_TIMESTAMP())");
    query("INSERT INTO Categories (category_id,name,slug,is_active) VALUES (9701,'Danh mục C06','c06-running-shoes',1)");
    query("INSERT INTO Products (product_id,category_id,name,slug,status) VALUES
        (9701,9701,'Giày Alpha','giay-alpha-c06','ACTIVE'),
        (9702,9701,'Giày Beta','giay-beta-c06','ACTIVE')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,color,price,stock_quantity,is_active) VALUES
        (9701,9701,'SKU-C06-42','42','DEFAULT',500000,10,1),
        (9702,9701,'SKU-C06-43','43','DEFAULT',500000,10,1),
        (9703,9702,'SKU-C06-40','40','DEFAULT',400000,10,1)");
    query("INSERT INTO Coupons (coupon_id,code,discount_type,discount_value,min_order_value,usage_limit,per_user_limit,starts_at,expiry_date,is_active) VALUES
        (9701,'C06SAVE10','PERCENT',10,0,100,10,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 7 DAY),1)");

    $sid = bin2hex(random_bytes(32));
    query(
        'INSERT INTO User_Sessions (user_id,token_hash,ip,user_agent,created_at,last_seen_at) VALUES (?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())',
        [9701, hash('sha256', $sid), '127.0.0.1', 'SportZone-C06/1.0']
    );
    $_SESSION = [
        'uid' => 9701,
        'auth_stamp' => hash('sha256', 'x'),
        'sid' => $sid,
        'sid_seen' => time(),
        'csrf' => 'test-csrf',
        'coupon' => '',
    ];

    // 1. mode=add adds new lines and increments existing line without expectedQty.
    cart_set(['variantId' => 9701, 'qty' => 2, 'mode' => 'add']);
    cart_set(['variantId' => 9702, 'qty' => 1, 'mode' => 'add']);
    cart_set(['variantId' => 9703, 'qty' => 2, 'mode' => 'add']);
    cart_set(['variantId' => 9701, 'qty' => 1, 'mode' => 'add']);
    check((int)one('SELECT quantity FROM Cart_Items WHERE user_id=9701 AND variant_id=9701')['quantity'] === 3, 'mode=add tạo mới và cộng dồn số lượng');

    // 2. mode=set with matching expectedQty updates or deletes correctly.
    cart_set(['variantId' => 9701, 'qty' => 2, 'mode' => 'set', 'expectedQty' => 3]);
    check((int)one('SELECT quantity FROM Cart_Items WHERE user_id=9701 AND variant_id=9701')['quantity'] === 2, 'mode=set giảm số lượng khi khớp expectedQty');
    cart_set(['variantId' => 9701, 'qty' => 4, 'mode' => 'set', 'expectedQty' => 2]);
    check((int)one('SELECT quantity FROM Cart_Items WHERE user_id=9701 AND variant_id=9701')['quantity'] === 4, 'mode=set tăng số lượng khi khớp expectedQty');

    // 3. Stale expectedQty returns 409 and does not overwrite DB.
    rejected(fn() => cart_set(['variantId' => 9701, 'qty' => 3, 'mode' => 'set', 'expectedQty' => 2]), 409, 'CART_CHANGED', 'mode=set với expectedQty cũ trả 409');
    check((int)one('SELECT quantity FROM Cart_Items WHERE user_id=9701 AND variant_id=9701')['quantity'] === 4, 'Xung đột không ghi đè số lượng mới');

    // 4. Missing expectedQty on mode=set is rejected.
    rejected(fn() => cart_set(['variantId' => 9701, 'qty' => 1, 'mode' => 'set']), 409, 'CART_CHANGED', 'mode=set thiếu expectedQty bị từ chối');

    // 5. Tab B deletes 9701; Tab A +, -, and remove on 9701 fail with 409 and never recreate 9701.
    cart_set(['variantId' => 9701, 'qty' => 0, 'mode' => 'set', 'expectedQty' => 4]);
    check(one('SELECT quantity FROM Cart_Items WHERE user_id=9701 AND variant_id=9701') === null, 'Tab B xóa dòng 9701 thành công');

    rejected(fn() => cart_set(['variantId' => 9701, 'qty' => 5, 'mode' => 'set', 'expectedQty' => 4]), 409, 'CART_CHANGED', 'Tab A tăng dòng đã xóa trả 409');
    rejected(fn() => cart_set(['variantId' => 9701, 'qty' => 3, 'mode' => 'set', 'expectedQty' => 4]), 409, 'CART_CHANGED', 'Tab A giảm dòng đã xóa trả 409');
    rejected(fn() => cart_set(['variantId' => 9701, 'qty' => 0, 'mode' => 'set', 'expectedQty' => 4]), 409, 'CART_CHANGED', 'Tab A xóa lại dòng đã xóa trả 409');
    rejected(fn() => cart_set(['variantId' => 9701, 'qty' => 2, 'mode' => 'set']), 409, 'CART_CHANGED', 'Tab A set không kèm expectedQty trên dòng đã xóa trả 409');
    check(one('SELECT quantity FROM Cart_Items WHERE user_id=9701 AND variant_id=9701') === null, 'Không tái tạo dòng 9701 đã xóa');
    check((int)one('SELECT quantity FROM Cart_Items WHERE user_id=9701 AND variant_id=9702')['quantity'] === 1, 'Size 43 (9702) còn nguyên');
    check((int)one('SELECT quantity FROM Cart_Items WHERE user_id=9701 AND variant_id=9703')['quantity'] === 2, 'Sản phẩm thứ hai (9703) còn nguyên');

    // 6. Coupon apply reflects updated DB rows after Tab B deleted 9701.
    coupon_apply(['code' => 'C06SAVE10']);
    $s = state();
    check(count($s['cart']) === 2 && array_column($s['cart'], 'variantId') === [9702, 9703], 'coupon_apply trả giỏ chỉ còn 9702 và 9703');
    check($s['totals']['sub'] === 1300000 && $s['totals']['discount'] === 130000 && $s['totals']['total'] === 1170000, 'Tổng tiền sau coupon khớp giỏ hiện có');

    // 7. Two concurrent PHP processes editing the same row (9703 qty=2) -> 1 succeeds, 1 gets 409.
    $r1 = $tmpDir . DIRECTORY_SEPARATOR . 'r1';
    $r2 = $tmpDir . DIRECTORY_SEPARATOR . 'r2';
    $go = $tmpDir . DIRECTORY_SEPARATOR . 'go';
    file_put_contents($r1 . '.sid', $sid);
    file_put_contents($r2 . '.sid', $sid);

    $phpBin = PHP_BINARY;
    $script = __FILE__;
    $cmd1 = escapeshellarg($phpBin) . ' ' . escapeshellarg($script) . ' --cart-worker ' . escapeshellarg($testDb) . ' 9701 9703 3 2 ' . escapeshellarg($r1) . ' ' . escapeshellarg($go);
    $cmd2 = escapeshellarg($phpBin) . ' ' . escapeshellarg($script) . ' --cart-worker ' . escapeshellarg($testDb) . ' 9701 9703 1 2 ' . escapeshellarg($r2) . ' ' . escapeshellarg($go);
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $p1 = proc_open($cmd1, $spec, $pipes1);
    $p2 = proc_open($cmd2, $spec, $pipes2);
    fclose($pipes1[0]);
    fclose($pipes2[0]);

    $deadline = microtime(true) + 10.0;
    while (!file_exists($r1) || !file_exists($r2)) {
        if (microtime(true) > $deadline) throw new RuntimeException('Timeout waiting for cart workers');
        usleep(5000);
    }
    file_put_contents($go, '1');

    $raw1 = (string)stream_get_contents($pipes1[1]);
    $raw2 = (string)stream_get_contents($pipes2[1]);
    $out1 = json_decode(ltrim(trim($raw1), "\xEF\xBB\xBF"), true);
    $err1 = trim((string)stream_get_contents($pipes1[2]));
    $out2 = json_decode(ltrim(trim($raw2), "\xEF\xBB\xBF"), true);
    $err2 = trim((string)stream_get_contents($pipes2[2]));
    fclose($pipes1[1]); fclose($pipes1[2]);
    fclose($pipes2[1]); fclose($pipes2[2]);
    $rc1 = proc_close($p1);
    $rc2 = proc_close($p2);

    check($rc1 === 0 && $rc2 === 0, 'Hai worker đồng thời kết thúc sạch (' . $err1 . ' | ' . $err2 . ')');
    $wins = array_values(array_filter([$out1, $out2], fn($r) => !empty($r['ok'])));
    $losses = array_values(array_filter([$out1, $out2], fn($r) => empty($r['ok'])));
    check(count($wins) === 1 && count($losses) === 1, 'Đúng 1 tab thành công và 1 tab bị xung đột (' . json_encode($out1) . ' | ' . json_encode($out2) . ')');
    check(($losses[0]['status'] ?? 0) === 409 && ($losses[0]['code'] ?? '') === 'CART_CHANGED', 'Tab thua nhận HTTP 409 CART_CHANGED');
    check((int)one('SELECT quantity FROM Cart_Items WHERE user_id=9701 AND variant_id=9703')['quantity'] === (int)$wins[0]['qty'], 'Số lượng cuối khớp tab thắng');

    // 8. Guest cart flow: add, set, conflict 409, delete without recreating.
    $_SESSION = ['csrf' => 'guest-csrf', 'coupon' => ''];
    cart_set(['variantId' => 9701, 'qty' => 2, 'mode' => 'add']);
    cart_set(['variantId' => 9702, 'qty' => 1, 'mode' => 'add']);
    check(($_SESSION['guest_cart'][9701] ?? 0) === 2 && ($_SESSION['guest_cart'][9702] ?? 0) === 1, 'Giỏ khách mode=add hoạt động');
    cart_set(['variantId' => 9701, 'qty' => 3, 'mode' => 'set', 'expectedQty' => 2]);
    check(($_SESSION['guest_cart'][9701] ?? 0) === 3, 'Giỏ khách mode=set tăng đúng');
    rejected(fn() => cart_set(['variantId' => 9701, 'qty' => 1, 'mode' => 'set', 'expectedQty' => 2]), 409, 'CART_CHANGED', 'Giỏ khách xung đột expectedQty cũ trả 409');
    cart_set(['variantId' => 9701, 'qty' => 0, 'mode' => 'set', 'expectedQty' => 3]);
    check(!isset($_SESSION['guest_cart'][9701]) && ($_SESSION['guest_cart'][9702] ?? 0) === 1, 'Giỏ khách xóa đúng dòng');
    rejected(fn() => cart_set(['variantId' => 9701, 'qty' => 2, 'mode' => 'set', 'expectedQty' => 3]), 409, 'CART_CHANGED', 'Giỏ khách thao tác trên dòng đã xóa trả 409');
    check(!isset($_SESSION['guest_cart'][9701]), 'Giỏ khách không tái tạo dòng đã xóa');

    echo 'Tất cả kiểm thử C06 PHP đã đạt.' . PHP_EOL;
} finally {
    foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmpDir);
    if (preg_match('/^sportzone_c06_test_[a-f0-9]{12}$/D', $testDb)) {
        $server->exec("DROP DATABASE `$testDb`");
    }
}
