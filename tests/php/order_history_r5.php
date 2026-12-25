<?php
// R5: giữ nguyên hợp đồng state() và đo SELECT trên cùng một kết nối, chỉ dùng DB thử.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../api/core/bootstrap.php';
require_once __DIR__ . '/../../api/core/realtime.php';
require_once __DIR__ . '/../../api/shop/loader.php';

function check(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException("FAIL: $name");
    echo "PASS: $name\n";
}
function measure(callable $request): array {
    $count = fn(): int => (int)db()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
    $start = $count();
    $data = $request();
    return [$count() - $start, $data];
}

$testDb = 'sportzone_r5_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4", $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;
try {
    $schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    db()->exec(preg_replace('/^(?:CREATE DATABASE|USE) [^\n]*\n/m', '', $schema));
    query("INSERT INTO Users (user_id,email,password_hash,full_name,status,email_verified_at) VALUES
        (9001,'one@r5.example.test','x','Khách thử A','ACTIVE',UTC_TIMESTAMP()),
        (9002,'two@r5.example.test','x','Khách thử B','ACTIVE',UTC_TIMESTAMP())");
    query("INSERT INTO Categories (category_id,name,slug) VALUES (9001,'Kiểm thử','r5-cat')");
    query("INSERT INTO Products (product_id,category_id,name,slug,status) VALUES
        (9001,9001,'Giày','r5-shoe','ACTIVE'),(9002,9001,'Áo','r5-shirt','ACTIVE')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,price,stock_quantity) VALUES
        (9001,9001,'R5-42','42',500000,10),(9002,9001,'R5-43','43',500000,10),(9003,9002,'R5-L','L',500000,10)");
    query("INSERT INTO Product_Images (product_id,image_url,is_primary) VALUES (9001,'images/r5.png',1)");

    $u = ['user_id'=>9001, 'role'=>'CUSTOMER'];
    $_SESSION = ['uid'=>9001, 'csrf'=>'test', 'auth_stamp'=>hash('sha256', 'x')];
    session_issue($u);
    $order = db()->prepare("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,total_amount,recipient_name,recipient_phone,shipping_address)
        VALUES (?,?,?,?,500000,'Khách thử','0000000000','Địa chỉ thử')");
    $item = db()->prepare("INSERT INTO Order_Items (order_id,variant_id,product_name_snapshot,sku_snapshot,size_snapshot,color_snapshot,quantity,unit_price)
        VALUES (?,?,?,?,?,?,1,500000)");
    $order->execute([8001, 'R5-other', 'R5-other', 9002]);
    $item->execute([8001,9003,'Áo','R5-L','L','DEFAULT']);
    query("UPDATE Orders SET order_status='DELIVERED', delivered_at=UTC_TIMESTAMP() WHERE order_id=8001");
    check(state()['orders'] === [], 'Không có đơn cá nhân thì không thấy đơn người khác');

    $counts = [];
    $id = 9000;
    foreach ([2, 52, 500] as $n) {
        while ($id < 9000 + $n) {
            ++$id;
            $order->execute([$id,"R5-$id","R5-$id",9001]);
            $item->execute([$id,9001,'Giày cũ','R5-42','42','DEFAULT']);
        }
        [$stateCount, $data] = measure(fn() => state());
        [$wishCount, $wished] = measure(fn() => wishlist_toggle(['product'=>'r5-shoe'], $u));
        wishlist_toggle(['product'=>'r5-shoe'], $u);
        [$cartCount, $added] = measure(function() {
            cart_set(['mode'=>'add','variantId'=>9001,'qty'=>1]);
            return state();
        });
        cart_set(['mode'=>'set','variantId'=>9001,'qty'=>0,'expectedQty'=>1]);
        $counts[$n] = [$stateCount, $wishCount, $cartCount];
        echo "SELECT $n đơn: state=$stateCount, wishlist=$wishCount, cart=$cartCount\n";
        check(array_column($data['orders'], 'id') === array_map(fn($i) => "R5-$i", range(9001, $id))
            && array_unique(array_column($data['orders'],'user')) === [9001]
            && array_sum(array_map(fn($o) => count($o['items']), $data['orders'])) === $n,
            "$n đơn đúng tài khoản, thứ tự, số dòng hàng");
        check($wished['wishlist'] === ['r5-shoe'] && $added['cart'][0]['qty'] === 1
            && $wished['orders'] === $data['orders'] && $added['orders'] === $data['orders'],
            "$n đơn: bấm tim và sửa giỏ vẫn trả đúng lịch sử");
    }
    check($counts[2] === $counts[52] && $counts[52] === $counts[500], 'Số SELECT không tăng theo số đơn cá nhân');

    $item->execute([9001,9002,'Giày cũ','R5-43','43','Đỏ']);
    query("UPDATE Orders SET order_status='DELIVERED', total_amount=1000000 WHERE order_id=9001");
    query("UPDATE Orders SET order_status='DELIVERED', delivered_at=UTC_TIMESTAMP()-INTERVAL 10 DAY WHERE order_id=9002");
    query("INSERT INTO Shipments (order_id,carrier_name,shipping_status,delivered_at) VALUES
        (9001,'R5','DELIVERED',UTC_TIMESTAMP()),(9002,'R5','DELIVERED',UTC_TIMESTAMP())");
    query("INSERT INTO Payments (payment_id,order_id,request_key,payment_method,payment_status,amount,paid_at) VALUES
        (9001,9001,'r5-ok','COD','SUCCESS',1000000,UTC_TIMESTAMP()),
        (9002,9001,'r5-failed','BANK_TRANSFER','FAILED',1000000,NULL)");
    query("INSERT INTO Returns (order_id,status,reason,admin_note) VALUES
        (9001,'REJECTED','Cũ',NULL),(9001,'REQUESTED','Mới','Kiểm thử')");
    query("INSERT INTO Refunds (payment_id,order_id,request_key,refund_method,amount,reason,status,refunded_at) VALUES
        (9001,9001,'r5-one','CASH',10000,'Thử','SUCCESS',UTC_TIMESTAMP()),
        (9001,9001,'r5-two','CASH',20000,'Thử','SUCCESS',UTC_TIMESTAMP()),
        (9001,9001,'r5-wait','CASH',40000,'Thử','PENDING',NULL),
        (9001,9001,'r5-fail','CASH',50000,'Thử','FAILED',NULL)");
    // Khoản hoàn riêng của đơn vẫn tính vào tổng, nhưng không được gán vào hồ sơ trả hàng.
    $latestReturn = one("SELECT MAX(return_id) rid FROM Returns WHERE order_id=9001")['rid'];
    query("UPDATE Refunds SET return_id=? WHERE request_key IN ('r5-one','r5-wait')",[$latestReturn]);
    $orders = state()['orders'];
    [$a, $b] = $orders;
    check(count($orders) === 500 && $a['paid'] && $a['payment'] === 'cod'
        && $a['return'] === ['status'=>'REQUESTED','reason'=>'Mới','note'=>'Kiểm thử','refund'=>10000,
                            'refundPending'=>40000,'codStatus'=>'COLLECTED'] && $b['return'] === null
        && $a['refundSummary'] === ['paidAmount'=>1000000,'refunded'=>30000,'pending'=>40000,'remaining'=>0],
        'Giữ lần thu thành công, yêu cầu trả mới nhất, tách hoàn theo hồ sơ và tổng hoàn theo đơn');
    check($a['withinReturnWindow'] && !$a['returnEligible'] && !$b['withinReturnWindow'] && !$b['returnEligible'] && $a['deliveredAt'] !== null,
        'Ưu tiên ngày giao trên đơn, dùng ngày vận đơn nếu thiếu');
    check($a['statusCode'] === 'DELIVERED' && array_column($a['items'],'size') === ['42','43 / Đỏ']
        && $a['items'][0]['id'] === 'r5-shoe' && $a['items'][0]['name'] === 'Giày cũ'
        && $a['items'][0]['image'] === 'images/r5.png', 'Giữ dữ liệu cho canReview, size, tên cũ, ảnh và thứ tự dòng hàng');
    account_review_save(['product'=>'r5-shoe','rating'=>5,'text'=>'Đánh giá thử nghiệm']);
    check(state()['reviews'][0]['product'] === 'r5-shoe', 'Vẫn đánh giá được sản phẩm đã giao');
    query("INSERT INTO Reviews (order_item_id,rating,comment,status)
        SELECT order_item_id,4,'Nhận xét thử của khách khác','APPROVED' FROM Order_Items WHERE order_id=8001");
    $reviews = array_column(state()['reviews'], null, 'product');
    check($reviews['r5-shoe']['isMine'] === true && $reviews['r5-shirt']['isMine'] === false,
        'Chỉ đánh dấu nhận xét của tài khoản đang xem');
    check(!array_key_exists('user', $reviews['r5-shoe']) && !array_key_exists('user', $reviews['r5-shirt'])
        && !array_key_exists('user_id', $reviews['r5-shirt']), 'Không trả mã tài khoản trong nhận xét công khai');
    $signedIn = $_SESSION;
    $_SESSION = ['csrf'=>'guest-test'];
    check(array_column(state()['reviews'], 'isMine') === [false,false], 'Khách chưa đăng nhập không có đánh giá của mình');
    $_SESSION = $signedIn;
    $status = 0;
    try { account_review_save(['product'=>'r5-shirt','rating'=>5,'text'=>'Đánh giá thử nghiệm']); }
    catch (ApiError $error) { $status = $error->getCode(); }
    check($status === 403, 'Không đánh giá được sản phẩm chỉ khách khác đã mua');
} finally {
    if (preg_match('/^sportzone_r5_test_[a-f0-9]{12}$/D', $testDb)) $server->exec("DROP DATABASE `$testDb`");
}
