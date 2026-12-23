<?php
// R03 / trả hàng: DB riêng, không gọi thanh toán thật.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/core/bootstrap.php';
foreach (['lib', 'orders-read', 'orders-actions'] as $module) require __DIR__ . '/../../api/admin/' . $module . '.php';
require_once __DIR__ . '/../../api/shop/orders.php';

function review_check(bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $name);
    echo 'PASS: ' . $name . PHP_EOL;
}
function review_rejected(callable $fn, int $status, string $label): void {
    try { $fn(); }
    catch (ApiError $e) {
        review_check($e->getCode() === $status, $label);
        return;
    }
    throw new RuntimeException('FAIL: accepted ' . $label);
}

$testDb = 'sportzone_return_review_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;
try {
    db()->exec(preg_replace('/^(?:CREATE DATABASE|USE) [^\n]*\n/m', '', file_get_contents(__DIR__ . '/../../database/01_install_new.sql')));
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (9801,'return-admin@example.test','x','Admin thử','ADMIN','ACTIVE',UTC_TIMESTAMP()),
        (9802,'return-buyer@example.test','x','Khách thử','CUSTOMER','ACTIVE',UTC_TIMESTAMP()),
        (9803,'return-other@example.test','x','Khách khác','CUSTOMER','ACTIVE',UTC_TIMESTAMP())");
    query("INSERT INTO Categories (category_id,name,slug) VALUES (9801,'Kiểm thử','return-review')");
    query("INSERT INTO Products (product_id,category_id,name,slug,status) VALUES (9801,9801,'Giày thử','return-review-shoe','ACTIVE')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,price,stock_quantity) VALUES
        (9801,9801,'RET-42','42',100000,4),(9802,9801,'RET-43','43',100000,6)");
    // Two distinct variants, delivered order with three units.
    // Fixtures also represent legitimate previously canceled and unpaid orders.
    foreach ([
        [9801, 'DEFECT', 'DELIVERED', 'BANK_TRANSFER', 'SUCCESS', 9802, 100000],
        [9802, 'MIXED', 'DELIVERED', 'BANK_TRANSFER', 'SUCCESS', 9802, 300000],
        [9803, 'NORMAL', 'DELIVERED', 'COD', 'FAILED', 9802, 100000],
        [9804, 'CANCELLED', 'CANCELLED', 'BANK_TRANSFER', 'SUCCESS', 9802, 100000],
        [9805, 'UNPAID', 'CANCELLED', 'COD', 'CANCELLED', 9802, 100000],
        [9806, 'OTHER', 'CANCELLED', 'BANK_TRANSFER', 'SUCCESS', 9803, 100000],
    ] as [$id, $code, $status, $method, $pay, $buyer, $total]) {
        query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,total_amount,shipping_fee,order_status,recipient_name,recipient_phone,shipping_address,delivered_at)
            VALUES (?,?,?,?,?,30000,?,'Khách thử','0900000000','Địa chỉ thử',?)",
            [$id, 'RET-' . $code, 'checkout-' . $code, $buyer, $total, $status, $status === 'DELIVERED' ? gmdate('Y-m-d H:i:s') : null]);
        query("INSERT INTO Payments (payment_id,order_id,request_key,payment_method,payment_status,amount,paid_at) VALUES (?,?,?,?,?,?,?)",
            [$id, $id, 'pay-' . $code, $method, $pay, $total + 30000, $pay === 'SUCCESS' ? gmdate('Y-m-d H:i:s') : null]);
        query("INSERT INTO Order_Items (order_item_id,order_id,variant_id,product_name_snapshot,sku_snapshot,size_snapshot,color_snapshot,quantity,unit_price)
            VALUES (?,?,9801,'Giày thử','RET-42','42','DEFAULT',?,100000)", [$id, $id, $id === 9802 ? 2 : 1]);
    }
    query("INSERT INTO Order_Items (order_item_id,order_id,variant_id,product_name_snapshot,sku_snapshot,size_snapshot,color_snapshot,quantity,unit_price)
        VALUES (9812,9802,9802,'Giày thử','RET-43','43','DEFAULT',1,100000)");
    query("INSERT INTO Returns (return_id,order_id,reason,status) VALUES
        (9801,9801,'[DEFECT] Hàng lỗi','REQUESTED'),(9802,9802,'[DEFECT] Một phần bị lỗi','REQUESTED'),
        (9803,9803,'[WRONG_SIZE] Sai size','REQUESTED')");
    query("INSERT INTO Return_Items (return_item_id,return_id,order_id,order_item_id,quantity,refund_amount) VALUES
        (9801,9801,9801,9801,1,100000),(9802,9802,9802,9802,2,200000),(9812,9802,9802,9812,1,100000),
        (9803,9803,9803,9803,1,100000)");

    $admin = ['user_id'=>9801,'role'=>'ADMIN'];
    $buyer = ['user_id'=>9802,'role'=>'CUSTOMER'];
    $stock = fn($id): int => (int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=?', [$id])['stock_quantity'];
    $ledger = fn($oid): int => (int)one("SELECT COALESCE(SUM(quantity_change),0) n FROM Inventory_Movements WHERE movement_type='RETURN' AND order_item_id=?", [$oid])['n'];
    $refund = fn($id): int => (int)one("SELECT COALESCE(SUM(amount),0) n FROM Refunds WHERE order_id=? AND status='PENDING'", [$id])['n'];
    $history = fn(): array => array_column(order_list($buyer), null, 'id');

    $d = order_detail('RET-DEFECT', $admin);
    review_check($d['returns'][0]['items'][0]['default_restock_quantity'] === 0, 'Hàng hỏng mặc định không nhập kho');
    $result = a_return_approve(['code'=>'RET-DEFECT'], $admin);
    review_check($result['order']['order_status'] === 'RETURNED' && $stock(9801) === 4 && $ledger(9801) === 0,
        'API cũ không truyền số: hoàn hàng hỏng không cộng kho');
    review_check($result['returns'][0]['items'][0]['restock_quantity'] === 0 && $refund(9801) === 130000,
        'Hàng hỏng vẫn hoàn đủ tiền đã thu (bao gồm giao hàng)');

    $mixed = order_detail('RET-MIXED', $admin)['returns'][0];
    review_check(count($mixed['items']) === 2 && array_column($mixed['items'],'quantity') === [2,1],
        'Admin thấy đúng từng dòng hàng trả');
    $payload = ['code'=>'RET-MIXED','returnId'=>9802,'restock'=>[
        ['returnItemId'=>9802,'quantity'=>1],['returnItemId'=>9812,'quantity'=>0],
    ]];
    review_rejected(fn()=>a_return_approve(array_replace($payload, ['restock'=>[['returnItemId'=>9802,'quantity'=>3],['returnItemId'=>9812,'quantity'=>0]]]), $admin), 422, 'Không nhập nhiều hơn số hàng trả');
    review_rejected(fn()=>a_return_approve(array_replace($payload, ['restock'=>[['returnItemId'=>9802,'quantity'=>1]]]), $admin), 422, 'Không bỏ qua một dòng');
    review_rejected(fn()=>a_return_approve(array_replace($payload, ['restock'=>[['returnItemId'=>9802,'quantity'=>1],['returnItemId'=>9802,'quantity'=>0]]]), $admin), 422, 'Không lặp dòng');
    review_rejected(fn()=>a_return_approve(array_replace($payload, ['restock'=>[['returnItemId'=>9802,'quantity'=>1],['returnItemId'=>9801,'quantity'=>0]]]), $admin), 422, 'Không lấy dòng hồ sơ khác');
    review_rejected(fn()=>a_return_approve(array_replace($payload, ['returnId'=>9801]), $admin), 409, 'Không áp lựa chọn cho hồ sơ đã thay đổi');
    review_rejected(fn()=>a_return_approve(array_replace($payload, ['restock'=>[['returnItemId'=>9802,'quantity'=>true],['returnItemId'=>9812,'quantity'=>0]]]), $admin), 422, 'Không nhận boolean làm số lượng');
    review_check($stock(9801) === 4 && $stock(9802) === 6 && !$refund(9802), 'Mọi ca lỗi không cộng kho hay sinh yêu cầu hoàn');
    $res = a_return_approve($payload, $admin);
    review_check($stock(9801) === 5 && $stock(9802) === 6 && $ledger(9802) === 1 && $ledger(9812) === 0,
        'Chỉ cộng 1 sản phẩm còn bán được vào kho và ledger');
    review_check(array_column($res['returns'][0]['items'],'restock_quantity') === [1,0] && $refund(9802) === 330000,
        'Số nhập lại theo từng dòng, hoàn tiền không phụ thuộc tồn bán');
    review_rejected(fn()=>a_return_approve($payload, $admin), 409, 'Bấm duyệt lần hai bị chặn');
    review_check($stock(9801) === 5 && $refund(9802) === 330000, 'Duyệt lại không trùng kho/khoản hoàn');
    a_return_approve(['code'=>'RET-NORMAL'], $admin);
    review_check($stock(9801) === 6 && $ledger(9803) === 1 && $refund(9803) === 0, 'Trả size sai mặc định nhập kho; COD chưa thu không hoàn tiền');

    query("INSERT INTO Refunds (order_id,payment_id,request_key,refund_method,status,amount,reason,refunded_at) VALUES
        (9804,9804,'rr-ok','BANK_TRANSFER','SUCCESS',20000,'Thử',UTC_TIMESTAMP()),
        (9804,9804,'rr-wait','BANK_TRANSFER','PENDING',30000,'Thử',NULL),
        (9804,9804,'rr-fail','BANK_TRANSFER','FAILED',40000,'Thử',NULL),
        (9804,9804,'rr-cancel','BANK_TRANSFER','CANCELLED',40000,'Thử',NULL),
        (9806,9806,'rr-other','BANK_TRANSFER','SUCCESS',130000,'Thử',UTC_TIMESTAMP())");
    $orders = $history();
    review_check($orders['RET-CANCELLED']['return'] === null && $orders['RET-CANCELLED']['paid']
        && $orders['RET-CANCELLED']['refundSummary'] === ['paidAmount'=>130000,'refunded'=>20000,'pending'=>30000,'remaining'=>80000],
        'Đơn hủy không có hồ sơ trả vẫn hiện tiền đã hoàn, chờ và còn phải tạo; bỏ FAILED/CANCELLED');
    review_check($orders['RET-UNPAID']['refundSummary'] === ['paidAmount'=>0,'refunded'=>0,'pending'=>0,'remaining'=>0]
        && !isset($orders['RET-OTHER']), 'COD chưa thu không nợ khoản hoàn và không lộ đơn người khác');
    query("UPDATE Refunds SET status='SUCCESS',refunded_at=UTC_TIMESTAMP() WHERE request_key='rr-wait'");
    query("INSERT INTO Refunds (order_id,payment_id,request_key,refund_method,status,amount,reason,refunded_at)
        VALUES (9804,9804,'rr-final','BANK_TRANSFER','SUCCESS',80000,'Thử',UTC_TIMESTAMP())");
    review_check($history()['RET-CANCELLED']['refundSummary'] === ['paidAmount'=>130000,'refunded'=>130000,'pending'=>0,'remaining'=>0], 'Đã hoàn đủ vẫn giữ lịch sử thu tiền');
} finally {
    if (preg_match('/^sportzone_return_review_[a-f0-9]{12}$/D', $testDb)) $server->exec("DROP DATABASE `$testDb`");
}
