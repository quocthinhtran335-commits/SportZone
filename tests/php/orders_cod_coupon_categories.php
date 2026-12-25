<?php
// Kiểm thử tích hợp cho các mục:
// (2) Xác nhận thanh toán tập trung & trả hàng COD (đã thu / chưa thu / chờ đối soát)
// (3) Hủy đơn đồng bộ vận đơn + tồn kho + coupon & tranh chấp lượt coupon đồng thời 2 tiến trình
// (4) Danh mục động trả về từ API cửa hàng
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../../api/core/bootstrap.php';
require_once __DIR__ . '/../../api/core/realtime.php';

// ── Chế độ worker cho bài kiểm thử tranh chấp coupon đồng thời 2 tiến trình ─
if (($argv[1] ?? '') === '--coupon-worker') {
    $testDb = $argv[2];
    $userId = (int)$argv[3];
    $checkoutKey = $argv[4];
    $readyFile = $argv[5];
    $goFile = $argv[6];

    $config['db_name'] = $testDb;
    require_once __DIR__ . '/../../api/shop/loader.php';
    $_SESSION = ['coupon' => 'RACE1'];

    $u = one('SELECT * FROM Users WHERE user_id=?', [$userId]);
    if (!$u) {
        fwrite(STDERR, "User $userId not found\n");
        exit(2);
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
        $workerCart = cart_rows($u);
        $workerTotals = coupon_calc($workerCart, 'RACE1', $u);
        $workerFingerprint = cart_fingerprint($workerCart, 'RACE1', $workerTotals);
        $orderCode = checkout_order([
            'key' => $checkoutKey,
            'name' => 'Khách Race ' . $userId,
            'phone' => '0901234567',
            'address' => '123 Đường Kiểm Thử, Quận 1, TP.HCM',
            'note' => '',
            'payment' => 'cod',
            'expectedCartFingerprint' => $workerFingerprint,
            'expectedTotal' => $workerTotals['total'],
        ], $u);
        echo json_encode(['ok' => true, 'userId' => $userId, 'orderCode' => $orderCode], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        exit(0);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'userId' => $userId, 'code' => $e->getCode(), 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        exit(0);
    }
}

$testDb = 'sportzone_t234_test_' . bin2hex(random_bytes(6));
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

foreach (['lib', 'catalog', 'orders-read', 'orders-actions'] as $module) {
    require_once __DIR__ . '/../../api/admin/' . $module . '.php';
}
require_once __DIR__ . '/../../api/shop/loader.php';

$_SESSION = ['csrf' => 'test-csrf', 'coupon' => ''];
$_GET = [];
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'SportZone-Test234/1.0';

function check(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $name);
    echo 'PASS: ' . $name . PHP_EOL;
}

function rejected(callable $fn, int $status, string $name): void {
    try { $fn(); } catch (ApiError $e) { check($e->getCode() === $status, $name . " (HTTP $status)"); return; }
    throw new RuntimeException('FAIL: accepted ' . $name);
}

function rejected_code(callable $fn, int $status, string $code, string $name): void {
    try { $fn(); } catch (ApiError $e) {
        check($e->getCode() === $status && $e->apiCode === $code, $name . " (HTTP $status, $code)");
        return;
    }
    throw new RuntimeException('FAIL: accepted ' . $name);
}

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sz_race_' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0777, true);

try {
    // ── Seed người dùng, sản phẩm, mã giảm giá ──────────────────────────────
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (9501,'admin-t234@example.com','x','Admin T234','ADMIN','ACTIVE',UTC_TIMESTAMP()),
        (9502,'cust1-t234@example.com','x','Khách 1','CUSTOMER','ACTIVE',UTC_TIMESTAMP()),
        (9503,'cust2-t234@example.com','x','Khách 2','CUSTOMER','ACTIVE',UTC_TIMESTAMP())");

    query("INSERT INTO Categories (category_id,name,slug,is_active) VALUES (9501,'Danh mục Test','danh-muc-test',1)");
    query("INSERT INTO Products (product_id,category_id,name,slug,status) VALUES (9501,9501,'Sản phẩm Test A','san-pham-test-a','ACTIVE')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,color,price,stock_quantity,is_active) VALUES
        (9501,9501,'SKU-T234-1','40','DEFAULT',500000,10,1),
        (9502,9501,'SKU-T234-2','41','DEFAULT',500000,10,1)");

    $admin = ['user_id' => 9501, 'role' => 'ADMIN'];
    $cust1 = ['user_id' => 9502, 'role' => 'CUSTOMER'];
    $cust2 = ['user_id' => 9503, 'role' => 'CUSTOMER'];

    // ═══════════════════════════════════════════════════════════════════════════
    // PHẦN 2: XÁC NHẬN THANH TOÁN & TRẢ HÀNG COD
    // ═══════════════════════════════════════════════════════════════════════════
    query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,total_amount,shipping_fee,order_status,recipient_name,recipient_phone,shipping_address,delivered_at) VALUES
        (9501,'SZ-T2-BANK','key-t2-bank',9502,500000,30000,'PENDING','Khách 1','0900000001','123 Đường A',NULL),
        (9502,'SZ-T2-COD-WAIT','key-t2-cod-wait',9502,500000,30000,'DELIVERED','Khách 1','0900000001','123 Đường A',UTC_TIMESTAMP()),
        (9503,'SZ-T2-COD-PAID','key-t2-cod-paid',9502,500000,30000,'DELIVERED','Khách 1','0900000001','123 Đường A',UTC_TIMESTAMP()),
        (9504,'SZ-T2-COD-UNPAID','key-t2-cod-unpaid',9502,500000,30000,'DELIVERED','Khách 1','0900000001','123 Đường A',UTC_TIMESTAMP())");

    query("INSERT INTO Order_Items (order_item_id,order_id,variant_id,product_name_snapshot,sku_snapshot,size_snapshot,color_snapshot,quantity,unit_price) VALUES
        (9501,9501,9501,'Sản phẩm Test A','SKU-T234-1','40','DEFAULT',1,500000),
        (9502,9502,9501,'Sản phẩm Test A','SKU-T234-1','40','DEFAULT',1,500000),
        (9503,9503,9501,'Sản phẩm Test A','SKU-T234-1','40','DEFAULT',1,500000),
        (9504,9504,9501,'Sản phẩm Test A','SKU-T234-1','40','DEFAULT',1,500000)");

    query("INSERT INTO Payments (payment_id,order_id,request_key,payment_method,amount,payment_status) VALUES
        (9501,9501,'pay-t2-bank','BANK_TRANSFER',530000,'PENDING'),
        (9502,9502,'pay-t2-cod-wait','COD',530000,'PENDING'),
        (9503,9503,'pay-t2-cod-paid','COD',530000,'PENDING'),
        (9504,9504,'pay-t2-cod-unpaid','COD',530000,'PENDING')");

    query("INSERT INTO Returns (return_id,order_id,reason,status) VALUES
        (9502,9502,'[DEFECT] Lỗi sản phẩm','REQUESTED'),
        (9503,9503,'[WRONG_SIZE] Sai size','REQUESTED'),
        (9504,9504,'[CHANGED_MIND] Đổi ý','REQUESTED')");

    query("INSERT INTO Return_Items (return_item_id,return_id,order_id,order_item_id,quantity,restock_quantity,refund_amount) VALUES
        (9502,9502,9502,9502,1,0,500000),
        (9503,9503,9503,9503,1,0,500000),
        (9504,9504,9504,9504,1,0,500000)");

    // 2.1 Nhánh pay cũ ở api/shop/checkout.php đã bị loại bỏ
    rejected(fn() => change_order(['id' => 'SZ-T2-BANK', 'operation' => 'pay'], $admin), 422, 'Nhánh pay cũ ở checkout.php bị từ chối');

    // 2.2 Chuyển khoản thiếu mã giao dịch hoặc sai số tiền phải bị từ chối
    rejected(fn() => a_pay_confirm(['paymentId' => 9501, 'amount' => 530000], $admin), 422, 'Chuyển khoản thiếu mã giao dịch bị từ chối');
    rejected(fn() => a_pay_confirm(['paymentId' => 9501, 'amount' => 500000, 'transactionId' => 'BANK-TXN-01'], $admin), 409, 'Chuyển khoản sai số tiền bị từ chối');
    $bankConfirmed = a_pay_confirm(['paymentId' => 9501, 'amount' => 530000, 'transactionId' => 'BANK-TXN-01'], $admin);
    check($bankConfirmed['payments'][0]['payment_status'] === 'SUCCESS', 'Chuyển khoản đủ số tiền và mã GD được xác nhận SUCCESS');

    // 2.3 COD đang chờ đối soát: không được hoàn tất trả hàng
    $detailWait = order_detail('SZ-T2-COD-WAIT', $admin);
    check($detailWait['cod_status'] === 'PENDING_RECONCILIATION', 'Đơn COD PENDING trả về cod_status=PENDING_RECONCILIATION');
    check($detailWait['returns'][0]['can_complete'] === false && $detailWait['returns'][0]['can_receive_cod_wait'] === true, 'Đơn COD chờ đối soát khóa hoàn tất trả hàng');
    rejected(fn() => a_return_approve(['code' => 'SZ-T2-COD-WAIT'], $admin), 409, 'COD chờ đối soát không thể hoàn tất trả hàng');
    $recvWait = a_return_receive(['code' => 'SZ-T2-COD-WAIT', 'note' => 'Chờ shipper nộp tiền'], $admin);
    check($recvWait['returns'][0]['status'] === 'RECEIVED' && $recvWait['order']['order_status'] === 'DELIVERED', 'a_return_receive chuyển Returns sang RECEIVED, giữ đơn DELIVERED');
    rejected(fn() => a_return_approve(['code' => 'SZ-T2-COD-WAIT'], $admin), 409, 'COD đã RECEIVED nhưng vẫn chờ đối soát vẫn bị chặn hoàn tất');
    check((int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9501')['stock_quantity'] === 10, 'COD chờ đối soát không cộng tồn kho');

    // 2.4 COD đã thu tiền rồi trả hàng -> tạo đúng 1 yêu cầu hoàn tiền, bấm duyệt 2 lần vẫn chỉ 1
    a_pay_confirm(['paymentId' => 9503, 'amount' => 530000, 'transactionId' => 'COD-RECV-03'], $admin);
    $paidDetail = order_detail('SZ-T2-COD-PAID', $admin);
    check($paidDetail['cod_status'] === 'COLLECTED' && $paidDetail['returns'][0]['can_complete'] === true, 'COD đã thu trả về cod_status=COLLECTED và cho phép hoàn tất');
    $retPaid = a_return_approve(['code' => 'SZ-T2-COD-PAID'], $admin);
    check($retPaid['order']['order_status'] === 'RETURNED' && $retPaid['returns'][0]['status'] === 'COMPLETED', 'COD đã thu hoàn tất trả hàng');
    check((int)one('SELECT COUNT(*) n FROM Refunds WHERE order_id=9503')['n'] === 1, 'COD đã thu trả hàng tạo đúng 1 yêu cầu hoàn tiền');
    check((int)one('SELECT refund_amount FROM Return_Items WHERE return_id=9503')['refund_amount'] === 530000,
        'Tổng các dòng hoàn khớp khoản hoàn và bao gồm phí giao hàng');
    $split = return_refund_allocations([['unit_price'=>6,'quantity'=>1,'discount_amount'=>0],['unit_price'=>4,'quantity'=>1,'discount_amount'=>0]], 13);
    check($split === [8,5], 'Chia tiền hoàn theo giá trị hàng, chính xác đến một đồng');
    check((int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9501')['stock_quantity'] === 11, 'COD đã thu trả hàng cộng kho 1 lần (10 -> 11)');
    rejected(fn() => a_return_approve(['code' => 'SZ-T2-COD-PAID'], $admin), 409, 'Bấm duyệt trả hàng lần 2 bị chặn');
    check((int)one('SELECT COUNT(*) n FROM Refunds WHERE order_id=9503')['n'] === 1, 'Bấm duyệt lần 2 vẫn chỉ có đúng 1 yêu cầu hoàn tiền');
    check((int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9501')['stock_quantity'] === 11, 'Bấm duyệt lần 2 không cộng kho thêm');

    // 2.5 COD xác nhận chưa thu -> hoàn tất trả hàng nhập kho nhưng KHÔNG tạo khoản hoàn
    a_pay_reject(['paymentId' => 9504, 'reason' => 'Đối soát xác nhận chưa thu tiền COD'], $admin);
    $unpaidDetail = order_detail('SZ-T2-COD-UNPAID', $admin);
    check($unpaidDetail['cod_status'] === 'NOT_COLLECTED' && $unpaidDetail['returns'][0]['can_complete'] === true, 'COD chưa thu trả về cod_status=NOT_COLLECTED và cho phép hoàn tất');
    $retUnpaid = a_return_approve(['code' => 'SZ-T2-COD-UNPAID'], $admin);
    check($retUnpaid['order']['order_status'] === 'RETURNED' && $retUnpaid['returns'][0]['status'] === 'COMPLETED', 'COD chưa thu hoàn tất trả hàng');
    check((int)one('SELECT COUNT(*) n FROM Refunds WHERE order_id=9504')['n'] === 0, 'COD xác nhận chưa thu không tạo khoản hoàn');
    check((int)one('SELECT refund_amount FROM Return_Items WHERE return_id=9504')['refund_amount'] === 0,
        'COD chưa thu không có tiền hoàn ở dòng hàng');
    a_return_reject(['code'=>'SZ-T2-COD-WAIT','note'=>'Mẫu quyết định từ chối'], $admin);
    rejected_code(fn()=>change_order(['id'=>'SZ-T2-COD-WAIT','operation'=>'return_request','reasonCode'=>'DEFECT'], $cust1), 409,
        'RETURN_REQUEST_REJECTED','Yêu cầu đã từ chối giữ nguyên quyết định');
    check((int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9501')['stock_quantity'] === 12, 'COD chưa thu vẫn nhập kho đúng 1 lần (11 -> 12)');

    // ═══════════════════════════════════════════════════════════════════════════
    // PHẦN 3: HỦY ĐƠN ĐỒNG BỘ VẬN ĐƠN + TỒN KHO + COUPON & TRANH CHẤP COUPON
    // ═══════════════════════════════════════════════════════════════════════════
    query("INSERT INTO Coupons (coupon_id,code,discount_type,discount_value,min_order_value,usage_limit,per_user_limit,starts_at,expiry_date,is_active) VALUES
        (9501,'CANCEL1','FIXED',50000,0,1,1,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 7 DAY),1),
        (9502,'RACE1','FIXED',50000,0,1,1,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 7 DAY),1)");

    query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,coupon_id,coupon_code_snapshot,total_amount,discount_amount,shipping_fee,order_status,recipient_name,recipient_phone,shipping_address) VALUES
        (9505,'SZ-T3-CANCEL','key-t3-cancel',9502,9501,'CANCEL1',1000000,50000,0,'PROCESSING','Khách 1','0900000001','123 Đường A')");
    query("INSERT INTO Order_Items (order_item_id,order_id,variant_id,product_name_snapshot,sku_snapshot,size_snapshot,color_snapshot,quantity,unit_price,discount_amount) VALUES
        (9505,9505,9501,'Sản phẩm Test A','SKU-T234-1','40','DEFAULT',2,500000,50000)");
    query("INSERT INTO Payments (payment_id,order_id,request_key,payment_method,amount,payment_status) VALUES
        (9505,9505,'pay-t3-cancel','COD',950000,'PENDING')");
    query("INSERT INTO Shipments (shipment_id,order_id,carrier_name,tracking_number,shipping_status) VALUES
        (9505,9505,'GHN','GHN-T3-CANCEL','PENDING')");
    query("INSERT INTO Coupon_Usage (coupon_id,user_id,order_id,status) VALUES (9501,9502,9505,'USED')");

    // Ca 1: Khách hủy đơn COD đang chuẩn bị và đã có vận đơn PENDING
    change_order(['id' => 'SZ-T3-CANCEL', 'operation' => 'cancel'], $cust1);
    check(one('SELECT order_status FROM Orders WHERE order_id=9505')['order_status'] === 'CANCELLED', 'Ca 1: Đơn chuyển sang CANCELLED');
    check(one('SELECT shipping_status FROM Shipments WHERE order_id=9505')['shipping_status'] === 'CANCELLED', 'Ca 1: Vận đơn PENDING cùng chuyển sang CANCELLED');
    check(one('SELECT payment_status FROM Payments WHERE order_id=9505')['payment_status'] === 'CANCELLED', 'Ca 1: Thanh toán PENDING chuyển sang CANCELLED');
    check(one('SELECT status FROM Coupon_Usage WHERE order_id=9505')['status'] === 'RELEASED', 'Ca 1: Lượt coupon chuyển sang RELEASED');
    check((int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9501')['stock_quantity'] === 14, 'Ca 1: Tồn kho tăng lại 2 (12 -> 14)');
    check((int)one("SELECT COUNT(*) n FROM Inventory_Movements WHERE event_key='cancel-9505'")['n'] === 1, 'Ca 1: Có đúng 1 bút toán CANCEL');
    rejected(fn() => change_order(['id' => 'SZ-T3-CANCEL', 'operation' => 'cancel'], $cust1), 422, 'Ca 1: Hủy lại lần 2 bị từ chối');
    check((int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9501')['stock_quantity'] === 14, 'Ca 1: Tồn kho chỉ tăng lại một lần');

    // Ca 2: Hai tài khoản ở hai phiên riêng đặt hàng đồng thời với coupon còn 1 lượt
    query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9502,9501,1),(9503,9502,1)');
    $expectedTotal = 500000 - 50000 + 30000; // 480000

    $phpBin = PHP_BINARY;
    $script = __FILE__;
    $ready1 = $tmpDir . DIRECTORY_SEPARATOR . 'r1';
    $ready2 = $tmpDir . DIRECTORY_SEPARATOR . 'r2';
    $goFile = $tmpDir . DIRECTORY_SEPARATOR . 'go';

    $cmd1 = escapeshellarg($phpBin) . ' ' . escapeshellarg($script) . ' --coupon-worker ' . escapeshellarg($testDb) . ' 9502 ' . escapeshellarg('race-checkout-key-9502') . ' ' . escapeshellarg($ready1) . ' ' . escapeshellarg($goFile);
    $cmd2 = escapeshellarg($phpBin) . ' ' . escapeshellarg($script) . ' --coupon-worker ' . escapeshellarg($testDb) . ' 9503 ' . escapeshellarg('race-checkout-key-9503') . ' ' . escapeshellarg($ready2) . ' ' . escapeshellarg($goFile);

    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $p1 = proc_open($cmd1, $spec, $pipes1);
    $p2 = proc_open($cmd2, $spec, $pipes2);
    fclose($pipes1[0]);
    fclose($pipes2[0]);

    $waitDeadline = microtime(true) + 10.0;
    while (!file_exists($ready1) || !file_exists($ready2)) {
        if (microtime(true) > $waitDeadline) throw new RuntimeException('Timeout waiting for race workers');
        usleep(5000);
    }
    file_put_contents($goFile, '1');

    $out1 = trim((string)stream_get_contents($pipes1[1]));
    $err1 = trim((string)stream_get_contents($pipes1[2]));
    $out2 = trim((string)stream_get_contents($pipes2[1]));
    $err2 = trim((string)stream_get_contents($pipes2[2]));
    fclose($pipes1[1]); fclose($pipes1[2]);
    fclose($pipes2[1]); fclose($pipes2[2]);
    $rc1 = proc_close($p1);
    $rc2 = proc_close($p2);

    check($rc1 === 0 && $rc2 === 0, 'Ca 2: Cả hai tiến trình kết thúc sạch (err1=' . $err1 . ' err2=' . $err2 . ')');
    $res1 = json_decode($out1, true);
    $res2 = json_decode($out2, true);
    check(is_array($res1) && is_array($res2), 'Ca 2: Đọc kết quả JSON từ cả hai phiên (' . $out1 . ' | ' . $out2 . ')');
    $winners = array_values(array_filter([$res1, $res2], fn($r) => !empty($r['ok'])));
    $losers = array_values(array_filter([$res1, $res2], fn($r) => empty($r['ok'])));
    check(count($winners) === 1 && count($losers) === 1, 'Ca 2: Đúng 1 phiên đặt thành công và 1 phiên bị từ chối');
    $winId = (int)$winners[0]['userId'];
    $loseId = (int)$losers[0]['userId'];
    check((int)one('SELECT COUNT(*) n FROM Coupon_Usage WHERE coupon_id=9502 AND status IN (\'RESERVED\',\'USED\')')['n'] === 1, 'Ca 2: Chỉ đúng 1 lượt coupon RACE1 được giữ');
    check((int)one('SELECT COUNT(*) n FROM Orders WHERE coupon_id=9502')['n'] === 1, 'Ca 2: Chỉ đúng 1 đơn hàng được tạo với coupon RACE1');
    check((int)one('SELECT COUNT(*) n FROM Cart_Items WHERE user_id=?', [$winId])['n'] === 0, 'Ca 2: Giỏ của khách thắng đã xóa');
    check((int)one('SELECT COUNT(*) n FROM Cart_Items WHERE user_id=?', [$loseId])['n'] === 1, 'Ca 2: Giỏ của khách còn lại vẫn còn nguyên');

    // ═══════════════════════════════════════════════════════════════════════════
    // PHẦN 4: DANH MỤC ĐỘNG Ở CỬA HÀNG
    // ═══════════════════════════════════════════════════════════════════════════
    $publishedImages = [];
    $config['realtime']['publish_handler'] = static function (int $productId) use (&$publishedImages): void {
        $publishedImages[] = $productId;
    };
    $catAcc = a_category_save(['name' => 'Phụ kiện', 'slug' => 'phu-kien', 'isActive' => true], $admin);
    $catHidden = a_category_save(['name' => 'Danh mục Ẩn', 'slug' => 'danh-muc-an', 'isActive' => false], $admin);
    $createdProduct = a_product_save([
        'name' => 'Bình nước thể thao',
        'slug' => 'binh-nuoc-the-thao',
        'categoryId' => $catAcc['id'],
        'targetGroup' => 'UNISEX',
        'status' => 'ACTIVE',
        'variants' => [['sku' => 'ACC-BOTTLE-01', 'size' => '750ml', 'price' => 150000, 'stock' => 20]],
        'images' => [['url' => 'images/ws05-before.jpg', 'primary' => true]],
    ], $admin);
    $productId = (int)$createdProduct['product']['product_id'];
    $imageId = (int)$createdProduct['images'][0]['image_id'];
    $variantId = (int)$createdProduct['variants'][0]['variant_id'];
    check($publishedImages === [], 'Ảnh sản phẩm mới không phát sự kiện realtime');
    $imageSave = [
        'id' => $productId,
        'name' => 'Bình nước thể thao',
        'slug' => 'binh-nuoc-the-thao',
        'categoryId' => $catAcc['id'],
        'targetGroup' => 'UNISEX',
        'status' => 'ACTIVE',
        'variants' => [['id' => $variantId, 'sku' => 'ACC-BOTTLE-01', 'size' => '750ml', 'price' => 150000]],
        'images' => [['id' => $imageId, 'url' => 'images/ws05-after.jpg', 'primary' => true]],
    ];
    a_product_save($imageSave, $admin);
    check($publishedImages === [$productId], 'Đổi ảnh chính sau commit phát đúng một sự kiện realtime');
    check(one('SELECT image_url FROM Product_Images WHERE image_id=?', [$imageId])['image_url'] === 'images/ws05-after.jpg', 'Đổi ảnh chính được lưu');
    a_product_save($imageSave, $admin);
    check($publishedImages === [$productId], 'Lưu lại ảnh không đổi không phát thêm sự kiện realtime');
    $rollbackSave = $imageSave;
    $rollbackSave['images'] = [['id' => $imageId, 'url' => 'images/ws05-rollback.jpg', 'primary' => true]];
    $rollbackSave['variants'][0]['id'] = 9501;
    try {
        a_product_save($rollbackSave, $admin);
        $rolledBack = false;
    } catch (ApiError $e) {
        $rolledBack = true;
    }
    check($rolledBack, 'Dữ liệu biến thể sai khiến lưu sản phẩm rollback');
    check(one('SELECT image_url FROM Product_Images WHERE image_id=?', [$imageId])['image_url'] === 'images/ws05-after.jpg', 'Rollback giữ nguyên ảnh đã lưu trước đó');
    check($publishedImages === [$productId], 'Rollback không phát sự kiện realtime');

    $shopState = state();
    $catSlugs = array_column($shopState['categories'], 'slug');
    $catBySlug = array_column($shopState['categories'], 'name', 'slug');
    check(in_array('phu-kien', $catSlugs, true) && ($catBySlug['phu-kien'] ?? '') === 'Phụ kiện', 'Danh mục động: state().categories trả về Phụ kiện (phu-kien)');
    check(!in_array('danh-muc-an', $catSlugs, true), 'Danh mục động: không trả danh mục đang ẩn');
    $prodAcc = array_values(array_filter($shopState['products'], fn($p) => $p['id'] === 'binh-nuoc-the-thao'));
    check(count($prodAcc) === 1 && $prodAcc[0]['cat'] === 'phu-kien' && $prodAcc[0]['catName'] === 'Phụ kiện', 'Danh mục động: sản phẩm mới mang slug và tên danh mục Phụ kiện');

    // ═══════════════════════════════════════════════════════════════════════════
    // PHẦN 5: PHÂN BỔ GIẢM GIÁ KHÔNG VƯỢT QUÁ GIÁ TRỊ DÒNG HÀNG (chk_item_money)
    // ═══════════════════════════════════════════════════════════════════════════
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,color,price,stock_quantity,is_active) VALUES
        (9603,9501,'SKU-T234-100K-A','42','DEFAULT',100000,10,1),
        (9604,9501,'SKU-T234-100K-B','43','DEFAULT',100000,10,1),
        (9605,9501,'SKU-T234-1D','44','DEFAULT',1,10,1),
        (9606,9501,'SKU-T234-500K-A','42','C07',500000,10,1),
        (9607,9501,'SKU-T234-500K-B','43','C07',500000,10,1)");
    query("INSERT INTO Coupons (coupon_id,code,discount_type,discount_value,min_order_value,usage_limit,per_user_limit,starts_at,expiry_date,is_active) VALUES
        (9603,'FIX200K','FIXED',200000,0,5,5,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 7 DAY),1),
        (9604,'C07ONE','FIXED',50000,0,1,1,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 7 DAY),1)");
    query('DELETE FROM Cart_Items WHERE user_id=9502');
    query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9502,9603,1),(9502,9604,1),(9502,9605,1)');
    $_SESSION['coupon'] = 'FIX200K';
    $chkCode = checkout_order([
        'key' => 'chk-item-money-edge-001',
        'name' => 'Khách Test',
        'phone' => '0900000001',
        'address' => '123 Đường Kiểm Thử Quận 1',
        'note' => '',
        'payment' => 'cod',
        'expectedCartFingerprint' => cart_fingerprint(
            cart_rows($cust1),
            'FIX200K',
            coupon_calc(cart_rows($cust1), 'FIX200K', $cust1),
        ),
        'expectedTotal' => 30001,
    ], $cust1);
    $_SESSION['coupon'] = '';
    $chkOrder = one('SELECT order_id, total_amount, discount_amount FROM Orders WHERE order_code=?', [$chkCode]);
    $chkItems = query('SELECT unit_price, quantity, discount_amount FROM Order_Items WHERE order_id=? ORDER BY order_item_id', [$chkOrder['order_id']])->fetchAll();
    $sumItemDisc = 0;
    $allWithinGross = true;
    foreach ($chkItems as $it) {
        $gross = (int)$it['unit_price'] * (int)$it['quantity'];
        $disc = (int)$it['discount_amount'];
        if ($disc < 0 || $disc > $gross) $allWithinGross = false;
        $sumItemDisc += $disc;
    }
    check(count($chkItems) === 3 && $allWithinGross && $sumItemDisc === 200000, 'Phân bổ giảm giá [100000, 100000, 1] với FIXED 200000 không vỡ chk_item_money');

    // PHẦN 6: C07 - SIZE, SỐ LƯỢNG, GIÁ VÀ COUPON KHÔNG ĐƯỢC ẨN SAU CÙNG TỔNG
    query('DELETE FROM Cart_Items WHERE user_id=9503');
    query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9503,9606,1)');
    $_SESSION['coupon'] = 'C07ONE';
    $c07BeforeCart = cart_rows($cust2);
    $c07BeforeTotals = coupon_calc($c07BeforeCart, 'C07ONE', $cust2);
    $c07BeforeFingerprint = cart_fingerprint($c07BeforeCart, 'C07ONE', $c07BeforeTotals);
    check($c07BeforeTotals['total'] === 480000, 'C07: giỏ size 42 có tổng 480000');

    query('DELETE FROM Cart_Items WHERE user_id=9503');
    query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9503,9607,1)');
    $c07StockBefore = (int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9607')['stock_quantity'];
    $c07Key = 'c07-size-race-001';
    rejected_code(fn() => checkout_order([
        'key' => $c07Key,
        'name' => 'Khách C07',
        'phone' => '0900000002',
        'address' => '123 Đường Kiểm Thử Quận 1',
        'note' => '',
        'payment' => 'cod',
        'expectedCartFingerprint' => $c07BeforeFingerprint,
        'expectedTotal' => $c07BeforeTotals['total'],
    ], $cust2), 409, 'CART_CHANGED', 'C07: đổi size cùng giá buộc xác nhận lại');
    check((int)one('SELECT COUNT(*) n FROM Orders WHERE checkout_key=?', [$c07Key])['n'] === 0, 'C07: mismatch không tạo đơn');
    check((int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9607')['stock_quantity'] === $c07StockBefore, 'C07: mismatch không trừ tồn size 43');
    check((int)one("SELECT COUNT(*) n FROM Coupon_Usage WHERE coupon_id=9604 AND status IN ('RESERVED','USED')")['n'] === 0, 'C07: mismatch không giữ coupon');

    $fpBase = cart_fingerprint([['variantId' => 1, 'qty' => 1, 'price' => 100000]], '', ['discount' => 0, 'shipping' => 0, 'total' => 100000]);
    $fpQuantity = cart_fingerprint([['variant_id' => '1', 'qty' => 2, 'price' => 50000]], '', ['discount' => 0, 'shipping' => 0, 'total' => 100000]);
    $fpPrice = cart_fingerprint([['variantId' => 1, 'qty' => 1, 'price' => 110000]], '', ['discount' => 10000, 'shipping' => 0, 'total' => 100000]);
    $fpCoupon = cart_fingerprint([['variantId' => 1, 'qty' => 1, 'price' => 100000]], 'C07ONE', ['discount' => 0, 'shipping' => 0, 'total' => 100000]);
    $fpDisplayBase = cart_fingerprint([
        ['variantId' => 1, 'qty' => 1, 'price' => 60000, 'image' => 'old-1.jpg'],
        ['variantId' => 2, 'qty' => 1, 'price' => 40000, 'image' => 'old-2.jpg'],
    ], '', ['discount' => 0, 'shipping' => 0, 'total' => 100000]);
    $fpDisplayReordered = cart_fingerprint([
        ['variant_id' => '2', 'qty' => 1, 'price' => 40000, 'image' => 'new-2.jpg'],
        ['variant_id' => '1', 'qty' => 1, 'price' => 60000, 'image' => 'new-1.jpg'],
    ], '', ['discount' => 0, 'shipping' => 0, 'total' => 100000]);
    check($fpBase !== $fpQuantity && $fpBase !== $fpPrice && $fpBase !== $fpCoupon, 'C07: fingerprint phân biệt số lượng, giá và coupon dù tổng bằng nhau');
    check($fpDisplayBase === $fpDisplayReordered, 'C07: fingerprint bỏ qua ảnh và thứ tự dòng, đồng thời chuẩn hóa variantId/variant_id');

    $c07AfterCart = cart_rows($cust2);
    $c07AfterTotals = coupon_calc($c07AfterCart, 'C07ONE', $cust2);
    $c07AfterFingerprint = cart_fingerprint($c07AfterCart, 'C07ONE', $c07AfterTotals);
    $c07Request = [
        'key' => $c07Key,
        'name' => 'Khách C07',
        'phone' => '0900000002',
        'address' => '123 Đường Kiểm Thử Quận 1',
        'note' => 'Giữ lại thông tin đã xác nhận',
        'payment' => 'cod',
        'expectedCartFingerprint' => $c07AfterFingerprint,
        'expectedTotal' => $c07AfterTotals['total'],
    ];
    $c07Order = checkout_order($c07Request, $cust2);
    $c07Replay = checkout_order($c07Request, $cust2);
    rejected_code(fn()=>checkout_order(array_replace($c07Request,['name'=>'Tên khác']),$cust2),409,'CHECKOUT_REQUEST_CONFLICT','C07: cùng mã với xác nhận khác bị từ chối');
    check($c07Replay === $c07Order, 'C07: gửi lại cùng key sau khi giỏ rỗng trả đúng đơn cũ');
    check((int)one('SELECT COUNT(*) n FROM Orders WHERE checkout_key=?', [$c07Key])['n'] === 1, 'C07: cùng key chỉ tạo một đơn');
    $c07Item = one('SELECT variant_id,size_snapshot,quantity FROM Order_Items oi JOIN Orders o ON o.order_id=oi.order_id WHERE o.checkout_key=?', [$c07Key]);
    check((int)$c07Item['variant_id'] === 9607 && $c07Item['size_snapshot'] === '43' && (int)$c07Item['quantity'] === 1, 'C07: đơn thành công chứa đúng size 43');
    check((int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9607')['stock_quantity'] === $c07StockBefore - 1, 'C07: tồn size 43 chỉ giảm một lần');
    check((int)one("SELECT COUNT(*) n FROM Coupon_Usage WHERE coupon_id=9604 AND status IN ('RESERVED','USED')")['n'] === 1, 'C07: coupon chỉ được giữ một lần');
    check((int)one('SELECT COUNT(*) n FROM Cart_Items WHERE user_id=9503')['n'] === 0, 'C07: giỏ được xóa sau đơn thành công');

    echo 'Tất cả kiểm thử mục 2, 3, 4 đã đạt.' . PHP_EOL;
} finally {
    foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmpDir);
    if (preg_match('/^sportzone_t234_test_[a-f0-9]{12}$/D', $testDb)) {
        $server->exec("DROP DATABASE `$testDb`");
    }
}
