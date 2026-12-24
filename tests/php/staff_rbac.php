<?php
// Kiểm thử phân quyền STAFF vs ADMIN (RBAC) trên database tạm, không chạm database cửa hàng.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/core/bootstrap.php';

$testDb = 'sportzone_rbac_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4", $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;

$schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
$schema = preg_replace('/^CREATE DATABASE[^\n]*\n/m', '', $schema);
$schema = preg_replace('/^USE [^\n]*\n/m', '', $schema);
db()->exec($schema);

foreach (['lib', 'catalog', 'coupons', 'users', 'orders-read', 'orders-actions', 'inventory', 'stats'] as $module) {
    require __DIR__ . '/../../api/admin/' . $module . '.php';
}
$_SESSION = [];
$_GET = [];

function check(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $name);
    echo 'PASS: ' . $name . PHP_EOL;
}
function rejected(callable $fn, int $status, string $name): void {
    try { $fn(); } catch (ApiError $e) { check($e->getCode() === $status, $name); return; }
    throw new RuntimeException('FAIL: accepted ' . $name);
}

try {
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (9001,'admin-rbac@example.com','x','Admin RBAC','ADMIN','ACTIVE',UTC_TIMESTAMP()),
        (9002,'staff-rbac@example.com','x','Staff RBAC','STAFF','ACTIVE',UTC_TIMESTAMP()),
        (9003,'cust-rbac@example.com','x','Customer RBAC','CUSTOMER','ACTIVE',UTC_TIMESTAMP())");

    query("INSERT INTO Categories (category_id,name,slug,is_active) VALUES (9001,'RBAC Cat','rbac-cat-9001',1)");
    query("INSERT INTO Products (product_id,category_id,name,slug,status) VALUES (9001,9001,'Giày RBAC Test','giay-rbac-9001','ACTIVE')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,color,price,stock_quantity,is_active) VALUES
        (9001,9001,'RBAC-SKU-9001','41','DEFAULT',500000,10,1)");

    query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,total_amount,order_status,recipient_name,recipient_phone,shipping_address,delivered_at,cancelled_at,cancel_reason) VALUES
        (9001,'SZ-RBAC-PEND','key-rbac-pend',9003,500000,'PENDING','Khách RBAC','0900000001','123 Đường Test',NULL,NULL,NULL),
        (9002,'SZ-RBAC-PROC','key-rbac-proc',9003,1000000,'PROCESSING','Khách RBAC','0900000001','123 Đường Test',NULL,NULL,NULL),
        (9003,'SZ-RBAC-FAIL','key-rbac-fail',9003,1000000,'SHIPPING','Khách RBAC','0900000001','123 Đường Test',NULL,NULL,NULL),
        (9004,'SZ-RBAC-DELV','key-rbac-delv',9003,500000,'DELIVERED','Khách RBAC','0900000001','123 Đường Test',UTC_TIMESTAMP(),NULL,NULL),
        (9005,'SZ-RBAC-REF','key-rbac-ref',9003,500000,'CANCELLED','Khách RBAC','0900000001','123 Đường Test',NULL,UTC_TIMESTAMP(),'Hủy trước đó')");

    query("INSERT INTO Order_Items (order_item_id,order_id,variant_id,product_name_snapshot,sku_snapshot,size_snapshot,color_snapshot,quantity,unit_price) VALUES
        (9001,9001,9001,'Giày RBAC Test','RBAC-SKU-9001','41','DEFAULT',1,500000),
        (9002,9002,9001,'Giày RBAC Test','RBAC-SKU-9001','41','DEFAULT',2,500000),
        (9003,9003,9001,'Giày RBAC Test','RBAC-SKU-9001','41','DEFAULT',2,500000),
        (9004,9004,9001,'Giày RBAC Test','RBAC-SKU-9001','41','DEFAULT',1,500000)");

    query("INSERT INTO Inventory_Movements (variant_id,order_item_id,movement_type,quantity_change,event_key,note,created_by) VALUES
        (9001,NULL,'OPENING',16,'rbac-opening-9001','Tồn đầu kỳ test',9001),
        (9001,9001,'SALE',-1,'rbac-sale-9001','Đơn SZ-RBAC-PEND',9003),
        (9001,9002,'SALE',-2,'rbac-sale-9002','Đơn SZ-RBAC-PROC',9003),
        (9001,9003,'SALE',-2,'rbac-sale-9003','Đơn SZ-RBAC-FAIL',9003),
        (9001,9004,'SALE',-1,'rbac-sale-9004','Đơn SZ-RBAC-DELV',9003)");

    query("INSERT INTO Payments (payment_id,order_id,request_key,payment_method,transaction_id,amount,payment_status,paid_at) VALUES
        (9001,9001,'pay-rbac-9001','COD',NULL,500000,'PENDING',NULL),
        (9002,9002,'pay-rbac-9002','COD',NULL,1000000,'PENDING',NULL),
        (9003,9003,'pay-rbac-9003','BANK_TRANSFER','TXN-RBAC-9003',1000000,'SUCCESS',UTC_TIMESTAMP()),
        (9004,9004,'pay-rbac-9004','BANK_TRANSFER','TXN-RBAC-9004',500000,'SUCCESS',UTC_TIMESTAMP()),
        (9005,9005,'pay-rbac-9005','BANK_TRANSFER','TXN-RBAC-9005',500000,'SUCCESS',UTC_TIMESTAMP())");

    query("INSERT INTO Shipments (shipment_id,order_id,carrier_name,tracking_number,shipping_status,shipped_at,delivered_at) VALUES
        (9003,9003,'GHN','GHN-RBAC-9003','FAILED',UTC_TIMESTAMP(),NULL),
        (9004,9004,'GHTK','GHTK-RBAC-9004','DELIVERED',UTC_TIMESTAMP(),UTC_TIMESTAMP())");

    query("INSERT INTO Returns (return_id,order_id,reason,status) VALUES (9001,9004,'Đổi size không vừa','REQUESTED')");
    query("INSERT INTO Return_Items (return_item_id,return_id,order_id,order_item_id,quantity,restock_quantity,refund_amount) VALUES
        (9001,9001,9004,9004,1,0,500000)");

    $admin = ['user_id' => 9001, 'role' => 'ADMIN'];
    $staff = ['user_id' => 9002, 'role' => 'STAFF'];
    $customer = ['user_id' => 9003, 'role' => 'CUSTOMER'];

    // ── CUSTOMER bị từ chối (403) ───────────────────────────────────────────
    rejected(fn() => a_order_confirm(['code' => 'SZ-RBAC-PEND'], $customer), 403, 'CUSTOMER bị chặn a_order_confirm (403)');
    rejected(fn() => a_ship_update(['code' => 'SZ-RBAC-FAIL', 'status' => 'IN_TRANSIT'], $customer), 403, 'CUSTOMER bị chặn a_ship_update (403)');

    // ── Kiểm tra order_detail & a_shipments cho STAFF ───────────────────────
    $dPendStaff = order_detail('SZ-RBAC-PEND', $staff);
    check($dPendStaff['allowed']['cancel'] === false, 'order_detail STAFF không cho phép cancel đơn PENDING');

    $dFailStaff = order_detail('SZ-RBAC-FAIL', $staff);
    check(!in_array('RETURNED', $dFailStaff['allowed']['ship'], true), 'order_detail STAFF ẩn RETURNED khỏi allowed.ship');
    check(in_array('IN_TRANSIT', $dFailStaff['allowed']['ship'], true), 'order_detail STAFF vẫn cho phép giao lại IN_TRANSIT');
    check($dFailStaff['allowed']['cancel'] === false, 'order_detail STAFF có allowed.cancel === false');

    $_GET = ['code' => 'SZ-RBAC-FAIL'];
    $dFailViaAction = a_order($staff);
    check(!in_array('RETURNED', $dFailViaAction['allowed']['ship'], true) && $dFailViaAction['allowed']['cancel'] === false, 'a_order($staff) ẩn RETURNED và cancel');

    $_GET = ['stage' => 'failed'];
    $shStaff = a_shipments($staff);
    $failRowStaff = null;
    foreach ($shStaff['rows'] as $r) {
        if ($r['order_code'] === 'SZ-RBAC-FAIL') $failRowStaff = $r;
    }
    check($failRowStaff !== null && !in_array('RETURNED', $failRowStaff['next'], true), 'a_shipments($staff) không có RETURNED trong next');
    check(in_array('IN_TRANSIT', $failRowStaff['next'], true), 'a_shipments($staff) vẫn có IN_TRANSIT trong next');

    // ── API chỉ trả các trường cần cho nghiệp vụ; không rò dữ liệu qua các danh sách khác ──
    rejected(fn() => a_badges($customer), 403, 'huy hiệu từ chối vai trò ngoài ADMIN/STAFF');
    rejected(fn() => a_inventory($customer), 403, 'kho từ chối vai trò ngoài ADMIN/STAFF');
    rejected(fn() => order_detail('SZ-RBAC-FAIL', $customer), 403, 'chi tiết quản trị từ chối vai trò ngoài ADMIN/STAFF');
    $staffBadges = a_badges($staff);
    check(array_keys($staffBadges) === ['pendingOrders','toShip','shipping','shipFailed','outStock','lowStock'],
        'huy hiệu STAFF chỉ có các số đếm vận hành');
    check(count(array_intersect(['codUncollected','bankWaiting','refundPending','mismatch'], array_keys(a_badges($admin)))) === 4,
        'ADMIN vẫn thấy đủ huy hiệu đối soát');
    $_GET = ['q' => 'RBAC-SKU-9001'];
    $staffInventory = a_inventory($staff);
    $adminInventory = a_inventory($admin);
    check($staffInventory['rows'][0]['sku'] === 'RBAC-SKU-9001' && $staffInventory['rows'][0]['stock_quantity'] === 10
        && !array_key_exists('price', $staffInventory['rows'][0]) && !array_key_exists('value', $staffInventory['summary']),
        'tồn kho STAFF có SKU/số lượng nhưng không có đơn giá hoặc định giá');
    check($adminInventory['rows'][0]['price'] === 500000 && isset($adminInventory['summary']['value']), 'ADMIN có đủ số liệu giá kho');
    $_GET = ['id' => '9001'];
    $staffHistory = a_inventory_history($staff);
    $adminHistory = a_inventory_history($admin);
    check($staffHistory['rows'][0]['order_code'] !== null && !array_key_exists('note', $staffHistory['rows'][0])
        && !array_key_exists('created_by_name', $staffHistory['rows'][0]) && $adminHistory['rows'][0]['created_by_name'] === 'Customer RBAC',
        'lịch sử kho STAFF giữ mã đơn nhưng không có ghi chú/tên tài khoản');
    $_GET = ['q' => 'cust-rbac@example.com'];
    check(a_orders($staff)['total'] === 0 && a_orders($admin)['total'] === 5, 'chỉ ADMIN lọc danh sách đơn bằng email tài khoản');
    $_GET = ['q' => '0900000001'];
    check(a_orders($staff)['total'] === 3 && a_orders($admin)['total'] === 5, 'STAFF chỉ tìm theo số điện thoại người nhận của đơn cần xử lý');
    $_GET = ['q' => 'SZ-RBAC-FAIL'];
    $staffRow = a_orders($staff)['rows'][0];
    check(array_keys($staffRow) === ['order_id','order_code','order_status','created_at','recipient_name','recipient_phone','payment_method','payment_status','cod_status','shipping_status','carrier_name','tracking_number','item_qty'],
        'danh sách đơn STAFF chỉ có cột đã duyệt');
    check($staffRow['recipient_phone'] === '0900000001' && $staffRow['item_qty'] === 2 && $staffRow['payment_status'] === 'SUCCESS',
        'STAFF vẫn xem được số lượng, số người nhận và trạng thái thanh toán để xử lý');
    check(!array_key_exists('final_amount', $failRowStaff) && $failRowStaff['cod_due'] === null && $failRowStaff['shipping_address'] === '123 Đường Test',
        'vận chuyển STAFF chỉ có địa chỉ tác nghiệp, không gửi tổng tiền chuyển khoản');
    $_GET = ['stage' => 'prepare'];
    $procRows = array_column(a_shipments($staff)['rows'], null, 'order_code');
    check($procRows['SZ-RBAC-PROC']['cod_due'] === 1000000, 'vận chuyển STAFF có tiền COD cần thu của đơn đang xử lý');
    $_GET = ['stage' => 'done'];
    $doneRows = array_column(a_shipments($staff)['rows'], null, 'order_code');
    check($doneRows['SZ-RBAC-DELV']['recipient_phone'] === null && $doneRows['SZ-RBAC-DELV']['shipping_address'] === null,
        'vận chuyển STAFF không có PII người nhận sau khi đã giao');
    check(array_keys($dFailStaff) === ['order','items','fulfillment','shipment','tracking','allowed']
        && array_keys($dFailStaff['items'][0]) === ['product_name_snapshot','sku_snapshot','size_snapshot','color_snapshot','quantity','image']
        && array_keys($dFailStaff['fulfillment']) === ['payment_method','payment_status','cod_due','cod_status']
        && !array_key_exists('checkout_key', $dFailStaff['order']) && !array_key_exists('email', $dFailStaff['order']),
        'chi tiết đơn STAFF không có thanh toán thô, hủy/hoàn tiền, giá sản phẩm hoặc PII tài khoản');
    check($dPendStaff['fulfillment']['cod_due'] === 500000 && $dFailStaff['fulfillment']['cod_due'] === null,
        'chi tiết STAFF chỉ có tiền COD chưa thu khi cần giao');
    $dDeliveredStaff = order_detail('SZ-RBAC-DELV', $staff);
    check($dDeliveredStaff['order']['shipping_address'] === null && $dDeliveredStaff['order']['recipient_phone'] === null,
        'chi tiết đã giao không tiết lộ thông tin liên hệ người nhận');
    check(order_detail('SZ-RBAC-FAIL', $admin)['payments'][0]['transaction_id'] === 'TXN-RBAC-9003',
        'chi tiết ADMIN vẫn có mã giao dịch');

    // ── STAFF được phép xác nhận đơn COD và cập nhật vận chuyển hợp lệ ─────
    $confirmed = a_order_confirm(['code' => 'SZ-RBAC-PEND'], $staff);
    check($confirmed['order']['order_status'] === 'PROCESSING', 'STAFF xác nhận được đơn COD PENDING -> PROCESSING');
    check($confirmed['allowed']['cancel'] === false, 'Kết quả a_order_confirm cho STAFF có allowed.cancel === false');
    check(!array_key_exists('payments', $confirmed) && !array_key_exists('final_amount', $confirmed['order']),
        'phản hồi ghi STAFF xác nhận đơn vẫn giới hạn dữ liệu');

    $s1 = a_ship_update(['code' => 'SZ-RBAC-PROC', 'status' => 'PENDING', 'carrier' => 'GHN', 'tracking' => 'GHN-PROC-1'], $staff);
    check($s1['shipment']['shipping_status'] === 'PENDING' && $s1['order']['order_status'] === 'PROCESSING', 'STAFF tạo vận đơn PENDING');

    $s2 = a_ship_update(['code' => 'SZ-RBAC-PROC', 'status' => 'PICKED_UP'], $staff);
    check($s2['shipment']['shipping_status'] === 'PICKED_UP' && $s2['order']['order_status'] === 'SHIPPING', 'STAFF chuyển PENDING -> PICKED_UP (đơn sang SHIPPING)');

    $s3 = a_ship_update(['code' => 'SZ-RBAC-PROC', 'status' => 'IN_TRANSIT'], $staff);
    check($s3['shipment']['shipping_status'] === 'IN_TRANSIT', 'STAFF chuyển PICKED_UP -> IN_TRANSIT');

    $s4 = a_ship_update(['code' => 'SZ-RBAC-PROC', 'status' => 'FAILED', 'note' => 'Khách không nghe máy'], $staff);
    check($s4['shipment']['shipping_status'] === 'FAILED' && !in_array('RETURNED', $s4['allowed']['ship'], true), 'STAFF chuyển IN_TRANSIT -> FAILED và không có RETURNED trong allowed.ship');

    $s5 = a_ship_update(['code' => 'SZ-RBAC-PROC', 'status' => 'IN_TRANSIT'], $staff);
    check($s5['shipment']['shipping_status'] === 'IN_TRANSIT', 'STAFF chuyển FAILED -> IN_TRANSIT');

    $s6 = a_ship_update(['code' => 'SZ-RBAC-PROC', 'status' => 'DELIVERED'], $staff);
    check($s6['shipment']['shipping_status'] === 'DELIVERED' && $s6['order']['order_status'] === 'DELIVERED', 'STAFF chuyển IN_TRANSIT -> DELIVERED');
    check($s6['order']['recipient_phone'] === null && $s6['fulfillment']['cod_due'] === null && !array_key_exists('note', $s6['tracking'][0]),
        'phản hồi ghi STAFF đã giao không có PII, tiền COD hay ghi chú lịch sử');

    // ── STAFF bị từ chối (403) với thao tác hoàn kho, hủy đơn, tiền, kho ────
    rejected(
        fn() => a_ship_update(['code' => 'SZ-RBAC-FAIL', 'status' => 'RETURNED', 'restockConfirmed' => true], $staff),
        403,
        'STAFF bị chặn a_ship_update sang RETURNED (403)'
    );
    check((int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9001')['stock_quantity'] === 10, 'tồn kho không đổi sau khi STAFF cố RETURNED');
    check((int)one("SELECT COUNT(*) n FROM Inventory_Movements WHERE movement_type='CANCEL'")['n'] === 0, 'không ghi Inventory_Movements CANCEL khi STAFF cố RETURNED');
    check((int)one('SELECT COUNT(*) n FROM Refunds WHERE order_id=9003')['n'] === 0, 'không tạo Refunds khi STAFF cố RETURNED');
    $oFailCheck = one('SELECT order_status FROM Orders WHERE order_id=9003');
    $sFailCheck = one('SELECT shipping_status FROM Shipments WHERE order_id=9003');
    check($oFailCheck['order_status'] === 'SHIPPING' && $sFailCheck['shipping_status'] === 'FAILED', 'đơn SZ-RBAC-FAIL giữ nguyên SHIPPING + FAILED');

    $oFailRow = one('SELECT * FROM Orders WHERE order_id=9003');
    $pFailRows = query('SELECT * FROM Payments WHERE order_id=9003')->fetchAll();
    rejected(
        fn() => cancel_in_tx($oFailRow, $pFailRows, 'Hủy thử', 'BANK_TRANSFER', $staff, 'Note'),
        403,
        'STAFF bị chặn gọi trực tiếp cancel_in_tx (403)'
    );

    rejected(fn() => a_order_cancel(['code' => 'SZ-RBAC-PEND', 'reason' => 'Nhân viên tự hủy'], $staff), 403, 'STAFF bị chặn a_order_cancel (403)');
    rejected(fn() => a_return_approve(['code' => 'SZ-RBAC-DELV'], $staff), 403, 'STAFF bị chặn a_return_approve (403)');
    rejected(fn() => a_return_reject(['code' => 'SZ-RBAC-DELV', 'note' => 'Từ chối thử'], $staff), 403, 'STAFF bị chặn a_return_reject (403)');
    rejected(fn() => a_refund_create(['paymentId' => 9005, 'amount' => 500000, 'method' => 'BANK_TRANSFER', 'reason' => 'Hoàn tiền thử', 'key' => 'rbac-staff-refund-01'], $staff), 403, 'STAFF bị chặn a_refund_create (403)');
    rejected(fn() => a_refund_update(['refundId' => 1, 'status' => 'SUCCESS'], $staff), 403, 'STAFF bị chặn a_refund_update (403)');
    rejected(fn() => a_stock_adjust(['variantId' => 9001, 'mode' => 'receipt', 'quantity' => 5, 'key' => 'rbac-staff-stock-01'], $staff), 403, 'STAFF bị chặn a_stock_adjust (403)');
    rejected(fn() => a_pay_confirm(['paymentId' => 9001, 'amount' => 500000], $staff), 403, 'STAFF bị chặn a_pay_confirm (403)');
    rejected(fn() => a_pay_reject(['paymentId' => 9001, 'reason' => 'Từ chối thử'], $staff), 403, 'STAFF bị chặn a_pay_reject (403)');
    rejected(fn() => a_stats($staff), 403, 'STAFF bị chặn a_stats (403)');
    rejected(fn() => a_reconcile($staff), 403, 'STAFF bị chặn a_reconcile (403)');
    rejected(fn() => a_returns($staff), 403, 'STAFF bị chặn a_returns (403)');
    rejected(fn() => a_export($staff), 403, 'STAFF bị chặn a_export (403)');
    rejected(fn() => a_audit_logs($staff), 403, 'STAFF bị chặn a_audit_logs (403)');
    rejected(fn() => a_category_save(['name' => 'Cat', 'slug' => 'cat-rbac-denied'], $staff), 403, 'STAFF bị chặn a_category_save (403)');
    rejected(fn() => a_product_status(['id' => 9001, 'status' => 'HIDDEN'], $staff), 403, 'STAFF bị chặn a_product_status (403)');
    rejected(fn() => a_coupon_save(['code' => 'NOSTAFF', 'discountType' => 'FIXED', 'discountValue' => 10000, 'perUserLimit' => 1, 'startsAt' => '2026-01-01T00:00', 'expiryDate' => '2026-12-31T00:00'], $staff), 403, 'STAFF bị chặn a_coupon_save (403)');
    rejected(fn() => a_user_update(['id' => 9003, 'status' => 'BANNED'], $staff), 403, 'STAFF bị chặn a_user_update (403)');
    $metaStaff = a_meta($staff);
    check(isset($metaStaff['categories'], $metaStaff['brands']), 'STAFF được phép gọi a_meta($staff)');

    // ── ADMIN được phép thực hiện đầy đủ các thao tác quản trị ──────────────
    $dFailAdmin = order_detail('SZ-RBAC-FAIL', $admin);
    check(in_array('RETURNED', $dFailAdmin['allowed']['ship'], true), 'order_detail ADMIN vẫn có RETURNED trong allowed.ship');

    $retShip = a_ship_update(['code' => 'SZ-RBAC-FAIL', 'status' => 'RETURNED', 'restockConfirmed' => true, 'note' => 'Khách từ chối nhận'], $admin);
    check($retShip['order']['order_status'] === 'CANCELLED' && $retShip['shipment']['shipping_status'] === 'RETURNED', 'ADMIN chuyển FAILED -> RETURNED hủy đơn');
    check((int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9001')['stock_quantity'] === 12, 'ADMIN RETURNED hoàn lại 2 sản phẩm vào kho (10 -> 12)');
    $cancelMov = one("SELECT movement_type,quantity_change,created_by FROM Inventory_Movements WHERE event_key='cancel-9003'");
    check($cancelMov !== null && $cancelMov['movement_type'] === 'CANCEL' && (int)$cancelMov['quantity_change'] === 2, 'ADMIN RETURNED ghi Inventory_Movements CANCEL');
    $autoRefund = one('SELECT status,amount FROM Refunds WHERE order_id=9003');
    check($autoRefund !== null && $autoRefund['status'] === 'PENDING' && (int)$autoRefund['amount'] === 1000000, 'ADMIN RETURNED tạo hoàn tiền PENDING cho đơn đã thu');

    a_refund_create(['paymentId' => 9005, 'amount' => 500000, 'method' => 'BANK_TRANSFER', 'reason' => 'Hoàn tiền đơn hủy', 'key' => 'rbac-admin-refund-01'], $admin);
    $createdRefund = one("SELECT refund_id,status,amount FROM Refunds WHERE request_key='adm-rbac-admin-refund-01'");
    check($createdRefund !== null && $createdRefund['status'] === 'PENDING' && (int)$createdRefund['amount'] === 500000, 'ADMIN tạo yêu cầu hoàn tiền thành công');

    a_refund_update(['refundId' => (int)$createdRefund['refund_id'], 'status' => 'SUCCESS', 'providerRefundId' => 'RF-RBAC-001'], $admin);
    $updatedRefund = one('SELECT status,refunded_at FROM Refunds WHERE refund_id=?', [$createdRefund['refund_id']]);
    check($updatedRefund['status'] === 'SUCCESS' && $updatedRefund['refunded_at'] !== null, 'ADMIN cập nhật hoàn tiền sang SUCCESS');

    $adj = a_stock_adjust(['variantId' => 9001, 'mode' => 'receipt', 'quantity' => 5, 'key' => 'rbac-admin-stock-01', 'note' => 'Nhập bổ sung'], $admin);
    check($adj['stock'] === 17 && (int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9001')['stock_quantity'] === 17, 'ADMIN điều chỉnh nhập kho thành công (12 -> 17)');

    $retApprove = a_return_approve(['code' => 'SZ-RBAC-DELV'], $admin);
    check($retApprove['order']['order_status'] === 'RETURNED', 'ADMIN duyệt hoàn hàng đơn DELIVERED -> RETURNED');
    check((int)one('SELECT stock_quantity FROM Product_Variants WHERE variant_id=9001')['stock_quantity'] === 18, 'ADMIN duyệt hoàn hàng cộng lại tồn kho (17 -> 18)');
    check(one('SELECT status FROM Returns WHERE return_id=9001')['status'] === 'COMPLETED', 'ADMIN duyệt hoàn hàng cập nhật Returns COMPLETED');
    check((int)one('SELECT restock_quantity FROM Return_Items WHERE return_item_id=9001')['restock_quantity'] === 1, 'ADMIN duyệt hoàn hàng cập nhật Return_Items.restock_quantity');
    check((int)one("SELECT quantity_change FROM Inventory_Movements WHERE event_key='return-9004'")['quantity_change'] === 1, 'ADMIN duyệt hoàn hàng ghi Inventory_Movements RETURN');
    $retRefund = one("SELECT status,amount FROM Refunds WHERE request_key='refund-return-9001'");
    check($retRefund !== null && $retRefund['status'] === 'PENDING' && (int)$retRefund['amount'] === 500000, 'ADMIN duyệt hoàn hàng tạo hoàn tiền PENDING');

    echo 'Tất cả kiểm thử STAFF RBAC đã đạt.' . PHP_EOL;
} finally {
    if (preg_match('/^sportzone_rbac_test_[a-f0-9]{12}$/D', $testDb)) $server->exec("DROP DATABASE `$testDb`");
}
