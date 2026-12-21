<?php
// Kiểm thử vận hành & bảo mật: Admin Audit Logs + các tác vụ dọn dẹp (cleanup.php) trên database tạm.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../../api/core/bootstrap.php';

$testDb = 'sportzone_ops_test_' . bin2hex(random_bytes(6));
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

foreach (['lib', 'orders-read', 'orders-actions', 'inventory'] as $module) {
    require_once __DIR__ . '/../../api/admin/' . $module . '.php';
}
require_once __DIR__ . '/../../tools/cleanup.php';

$_SESSION = [];
$_GET = [];
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'SportZone-OpsTest/1.0';

function check(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $name);
    echo 'PASS: ' . $name . PHP_EOL;
}

$imagesDir = realpath(__DIR__ . '/../../images') ?: (__DIR__ . '/../../images');
$orphanImg = $imagesDir . DIRECTORY_SEPARATOR . 'admin-test-orphan-cleanup.png';
$keptImg = $imagesDir . DIRECTORY_SEPARATOR . 'admin-test-kept-image.png';

try {
    // ── Seed dữ liệu cơ bản ─────────────────────────────────────────────────
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (9101,'ops-admin@example.com','x','Ops Admin','ADMIN','ACTIVE',UTC_TIMESTAMP()),
        (9102,'ops-cust@example.com','x','Ops Customer','CUSTOMER','ACTIVE',UTC_TIMESTAMP())");

    query("INSERT INTO Categories (category_id,name,slug,is_active) VALUES (9101,'Ops Cat','ops-cat-9101',1)");
    query("INSERT INTO Products (product_id,category_id,name,slug,status) VALUES (9101,9101,'Giày Ops Test','giay-ops-9101','ACTIVE')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,color,price,stock_quantity,is_active) VALUES
        (9101,9101,'OPS-SKU-9101','42','DEFAULT',600000,10,1)");
    query("INSERT INTO Product_Images (product_id,image_url,alt_text,sort_order,is_primary) VALUES
        (9101,'images/admin-test-kept-image.png','Kept test image',0,1)");
    query("INSERT INTO Inventory_Movements (variant_id,order_item_id,movement_type,quantity_change,event_key,note,created_by) VALUES
        (9101,NULL,'OPENING',12,'ops-opening-9101','Tồn đầu test',9101)");

    query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,total_amount,order_status,recipient_name,recipient_phone,shipping_address) VALUES
        (9101,'SZ-OPS-CANCEL','key-ops-cancel',9102,600000,'PENDING','Khách Ops','0900000011','100 Đường Ops'),
        (9102,'SZ-OPS-REFUND','key-ops-refund',9102,600000,'CANCELLED','Khách Ops','0900000011','100 Đường Ops')");
    query("INSERT INTO Order_Items (order_item_id,order_id,variant_id,product_name_snapshot,sku_snapshot,size_snapshot,color_snapshot,quantity,unit_price) VALUES
        (9101,9101,9101,'Giày Ops Test','OPS-SKU-9101','42','DEFAULT',2,600000)");
    query("INSERT INTO Inventory_Movements (variant_id,order_item_id,movement_type,quantity_change,event_key,note,created_by) VALUES
        (9101,9101,'SALE',-2,'ops-sale-9101','Đơn SZ-OPS-CANCEL',9102)");

    query("INSERT INTO Payments (payment_id,order_id,request_key,payment_method,transaction_id,amount,payment_status,paid_at) VALUES
        (9101,9101,'pay-ops-9101','BANK_TRANSFER','TXN-OPS-9101',600000,'SUCCESS',UTC_TIMESTAMP()),
        (9102,9102,'pay-ops-9102','BANK_TRANSFER','TXN-OPS-9102',600000,'SUCCESS',UTC_TIMESTAMP())");

    $admin = ['user_id' => 9101, 'role' => 'ADMIN'];

    // ── 1. Kiểm thử audit_log() + a_audit_logs() ────────────────────────────
    $adj = a_stock_adjust(['variantId' => 9101, 'mode' => 'receipt', 'quantity' => 5, 'key' => 'ops-stock-key-0001', 'note' => 'Nhập kho ops'], $admin);
    check($adj['stock'] === 15, 'a_stock_adjust cập nhật tồn kho thành công');

    $cancelled = a_order_cancel(['code' => 'SZ-OPS-CANCEL', 'reason' => 'Khách đổi ý test ops'], $admin);
    check($cancelled['order']['order_status'] === 'CANCELLED', 'a_order_cancel hủy đơn thành công');

    a_refund_create(['paymentId' => 9102, 'amount' => 600000, 'method' => 'BANK_TRANSFER', 'reason' => 'Hoàn tiền test ops', 'key' => 'ops-refund-key-0001'], $admin);
    $refundRow = one("SELECT refund_id FROM Refunds WHERE request_key='adm-ops-refund-key-0001'");
    check($refundRow !== null, 'a_refund_create tạo bản ghi hoàn tiền');

    a_refund_update(['refundId' => (int)$refundRow['refund_id'], 'status' => 'SUCCESS', 'providerRefundId' => 'RF-OPS-001'], $admin);

    // Gọi trực tiếp audit_log với targetId null để kiểm tra chuẩn hóa NOT NULL '' và details JSON
    audit_log($admin, 'manual_probe', 'system', null, 'Kiểm tra audit_log trực tiếp', ['probe' => true]);

    $_GET = ['action' => 'audit_logs'];
    $allLogs = a_audit_logs();
    check($allLogs['total'] === 5 && count($allLogs['rows']) === 5, 'a_audit_logs bỏ qua router action=audit_logs và trả đủ 5 bản ghi audit');
    check(isset($allLogs['page'], $allLogs['size'], $allLogs['pages']) && $allLogs['size'] === 30, 'a_audit_logs trả phân trang chuẩn (size 30)');

    $actionsFound = array_column($allLogs['rows'], 'action');
    foreach (['stock_adjust', 'order_cancel', 'refund_create', 'refund_update', 'manual_probe'] as $expectedAction) {
        check(in_array($expectedAction, $actionsFound, true), 'audit log có action: ' . $expectedAction);
    }

    $_GET = ['action' => 'audit_logs', 'audit_action' => 'order_cancel'];
    $cancelLogs = a_audit_logs();
    check($cancelLogs['total'] === 1 && $cancelLogs['rows'][0]['target_id'] === 'SZ-OPS-CANCEL', 'a_audit_logs lọc theo audit_action=order_cancel');
    check($cancelLogs['rows'][0]['actor_name'] === 'Ops Admin' && $cancelLogs['rows'][0]['actor_email'] === 'ops-admin@example.com', 'a_audit_logs join Users trả actor_name & actor_email');
    check(is_array($cancelLogs['rows'][0]['details']) && ($cancelLogs['rows'][0]['details']['to_status'] ?? '') === 'CANCELLED', 'a_audit_logs trả details JSON đã giải mã');
    check(str_ends_with((string)$cancelLogs['rows'][0]['created_at'], 'Z'), 'a_audit_logs cast created_at dạng ISO UTC');

    $_GET = ['targetType' => 'refund'];
    $refundLogs = a_audit_logs();
    check($refundLogs['total'] === 2, 'a_audit_logs lọc theo targetType=refund');

    $_GET = ['q' => 'ops-admin@example.com'];
    $qLogs = a_audit_logs();
    check($qLogs['total'] === 5, 'a_audit_logs tìm kiếm q theo email actor');

    // ── 2. Kiểm thử cleanup_rate_limits() ───────────────────────────────────
    $expiredBucket = hash('sha256', 'ops-expired-bucket');
    $freshBucket = hash('sha256', 'ops-fresh-bucket');
    $recentBucket = hash('sha256', 'ops-recent-bucket');
    query('INSERT INTO Api_Rate_Limits (bucket_key,attempts,window_start) VALUES (?,5,DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3 HOUR))', [$expiredBucket]);
    query('INSERT INTO Api_Rate_Limits (bucket_key,attempts,window_start) VALUES (?,2,UTC_TIMESTAMP())', [$freshBucket]);
    query('INSERT INTO Api_Rate_Limits (bucket_key,attempts,window_start) VALUES (?,4,DATE_SUB(UTC_TIMESTAMP(), INTERVAL 90 MINUTE))', [$recentBucket]);

    check(cleanup_rate_limits(false) === 1, 'cleanup_rate_limits(false) đếm đúng 1 bucket quá hạn');
    check(cleanup_rate_limits(true) === 1, 'cleanup_rate_limits(true) xóa đúng 1 bucket quá hạn');
    check(one('SELECT bucket_key FROM Api_Rate_Limits WHERE bucket_key=?', [$expiredBucket]) === null, 'bucket quá hạn >2h đã bị xóa');
    check(one('SELECT bucket_key FROM Api_Rate_Limits WHERE bucket_key=?', [$freshBucket]) !== null, 'bucket mới vẫn được giữ lại');
    check(one('SELECT bucket_key FROM Api_Rate_Limits WHERE bucket_key=?', [$recentBucket]) !== null, 'bucket 90 phút vẫn được giữ theo TTL dùng chung');

    // ── 3. Kiểm thử cleanup_chats() ─────────────────────────────────────────
    $oldToken = hash('sha256', 'ops-old-guest');
    $freshToken = hash('sha256', 'ops-fresh-guest');
    query("INSERT INTO Chat_Sessions (session_id,user_id,guest_token_hash,status,created_at,updated_at) VALUES
        (9101,NULL,?,'OPEN',DATE_SUB(UTC_TIMESTAMP(), INTERVAL 41 DAY),DATE_SUB(UTC_TIMESTAMP(), INTERVAL 41 DAY)),
        (9102,NULL,?,'OPEN',UTC_TIMESTAMP(),UTC_TIMESTAMP())", [$oldToken, $freshToken]);
    query("INSERT INTO Chat_Messages (session_id,sender_type,message,created_at) VALUES
        (9101,'USER','Tin nhắn cũ',DATE_SUB(UTC_TIMESTAMP(), INTERVAL 41 DAY)),
        (9101,'AI','Phản hồi cũ',DATE_SUB(UTC_TIMESTAMP(), INTERVAL 41 DAY)),
        (9102,'USER','Tin nhắn mới',UTC_TIMESTAMP())");

    check(cleanup_chats(false) === 1, 'cleanup_chats(false) đếm đúng 1 phiên khách >40 ngày');
    check(cleanup_chats(true) === 1, 'cleanup_chats(true) xóa đúng 1 phiên khách >40 ngày');
    check(one('SELECT session_id FROM Chat_Sessions WHERE session_id=9101') === null, 'Chat_Sessions cũ đã bị xóa');
    check((int)one('SELECT COUNT(*) n FROM Chat_Messages WHERE session_id=9101')['n'] === 0, 'Chat_Messages của phiên cũ bị xóa theo cascade');
    check(one('SELECT session_id FROM Chat_Sessions WHERE session_id=9102') !== null, 'Chat_Sessions mới vẫn được giữ lại');
    check((int)one('SELECT COUNT(*) n FROM Chat_Messages WHERE session_id=9102')['n'] === 1, 'Chat_Messages của phiên mới vẫn được giữ lại');

    // ── 4. Kiểm thử cleanup_orphan_images() ─────────────────────────────────
    if (!is_dir($imagesDir)) {
        mkdir($imagesDir, 0755, true);
    }
    $pngStub = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    file_put_contents($orphanImg, $pngStub);
    file_put_contents($keptImg, $pngStub);
    $backdated = time() - (49 * 3600);
    touch($orphanImg, $backdated);
    touch($keptImg, $backdated);

    $dry = cleanup_orphan_images(false);
    check(in_array('admin-test-orphan-cleanup.png', $dry['orphans'], true), 'cleanup_orphan_images(false) phát hiện ảnh mồ côi >48h');
    check(!in_array('admin-test-kept-image.png', $dry['orphans'], true), 'cleanup_orphan_images(false) không đánh dấu ảnh đang được Product_Images tham chiếu');
    check(file_exists($orphanImg) && file_exists($keptImg), 'cleanup_orphan_images(false) không xóa tệp khi dry-run');

    $applied = cleanup_orphan_images(true);
    check($applied['deleted'] >= 1 && !file_exists($orphanImg), 'cleanup_orphan_images(true) xóa tệp ảnh mồ côi');
    check(file_exists($keptImg), 'cleanup_orphan_images(true) giữ lại ảnh đang được tham chiếu');

    echo 'Tất cả kiểm thử ops_security đã đạt.' . PHP_EOL;
} finally {
    if (file_exists($orphanImg)) {
        @unlink($orphanImg);
    }
    if (file_exists($keptImg)) {
        @unlink($keptImg);
    }
    if (preg_match('/^sportzone_ops_test_[a-f0-9]{12}$/D', $testDb)) {
        $server->exec("DROP DATABASE `$testDb`");
    }
}
