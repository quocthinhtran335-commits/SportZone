<?php
// Kiểm thử CSV dòng tiền và tổng đối soát trên database dùng riêng.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../api/core/bootstrap.php';
require_once __DIR__ . '/../api/admin/lib.php';
require_once __DIR__ . '/../api/admin/orders-read.php';

function check(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException("FAIL: $name");
    echo "PASS: $name\n";
}

if (($argv[1] ?? '') === '--csv') {
    [$script, $mode, $testDb, $type, $from, $to] = $argv;
    if (!preg_match('/^sportzone_c14_test_[a-f0-9]{12}$/D', $testDb)) exit(2);
    $config['db_name'] = $testDb;
    $_GET = compact('type', 'from', 'to');
    a_export();
}

function export_rows(string $db, string $type, string $from, string $to): array {
    $proc = proc_open([PHP_BINARY, __FILE__, '--csv', $db, $type, $from, $to],
        [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Could not run export');
    fclose($pipes[0]);
    $bom = fread($pipes[1], 3);
    $heading = fgetcsv($pipes[1], 0, ',', '"', '');
    $rows = [];
    while (($row = fgetcsv($pipes[1], 0, ',', '"', '')) !== false) $rows[] = $row;
    fclose($pipes[1]);
    if (proc_close($proc) !== 0 || $bom !== "\xEF\xBB\xBF") throw new RuntimeException('Invalid UTF-8 CSV');
    return [$heading, $rows];
}

function check_month(string $db, string $from, string $to, int $net, array $expected): void {
    $_GET = compact('from', 'to');
    $report = a_reconcile();
    check($report['summary']['net'] === $net, "Tổng đối soát $from là $net");
    [$header, $rows] = export_rows($db, 'cashflow', $from, $to);
    check($header === ['Mã đơn', 'Mã thanh toán', 'Mã hoàn', 'Thời điểm (giờ VN)', 'Loại', 'Số tiền'], 'CSV có đúng cột dòng tiền');
    check($rows === $expected, "Các dòng thu/hoàn và mã giao dịch trong kỳ $from đúng");
    check(array_sum(array_column($rows, 5)) === $net, "Tổng CSV $from bằng tổng đối soát");
}

$testDb = 'sportzone_c14_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4", $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;
try {
    $schema = file_get_contents(__DIR__ . '/../database/01_install_new.sql');
    $schema = preg_replace('/^(?:CREATE DATABASE|USE) [^\n]*\n/m', '', $schema);
    db()->exec($schema);
    query("INSERT INTO Users (user_id,email,password_hash,full_name,status) VALUES (9001,'cashflow@example.test','x','Khách kiểm thử','ACTIVE')");
    query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,total_amount,recipient_name,recipient_phone,shipping_address,created_at)
        VALUES (9001,'+TEST-CASHFLOW','test-c14',9001,1000000,'Khách test','0900000000','Địa chỉ giả','2026-11-15 05:00:00')");
    query("INSERT INTO Payments (payment_id,order_id,request_key,payment_method,amount,payment_status,paid_at,created_at) VALUES
        (9001,9001,'test-c14-pay','BANK_TRANSFER',1000000,'SUCCESS','2026-11-30 17:00:00','2026-11-15 05:00:00'),
        (9002,9001,'test-c14-pending','BANK_TRANSFER',1000000,'PENDING',NULL,'2026-12-04 01:00:00'),
        (9003,9001,'test-c14-failed','BANK_TRANSFER',1000000,'FAILED',NULL,'2026-12-04 02:00:00')");
    query("INSERT INTO Refunds (refund_id,payment_id,order_id,request_key,refund_method,amount,reason,status,refunded_at) VALUES
        (9001,9001,9001,'test-c14-ref1','BANK_TRANSFER',200000,'Kiểm thử','SUCCESS','2026-12-31 17:00:00'),
        (9002,9001,9001,'test-c14-ref-pending','BANK_TRANSFER',10000,'Kiểm thử','PENDING',NULL),
        (9003,9001,9001,'test-c14-ref-failed','BANK_TRANSFER',10000,'Kiểm thử','FAILED',NULL)");
    $code = "'+TEST-CASHFLOW";

    [, $orders] = export_rows($testDb, 'orders', '2026-11-01', '2026-11-30');
    check(count($orders) === 1 && $orders[0][0] === $code, 'CSV đơn hàng vẫn lọc ngày tạo và bảo vệ ô mã đơn');
    [, $payments] = export_rows($testDb, 'payments', '2026-11-01', '2026-11-30');
    check(count($payments) === 1 && $payments[0][1] === '9001', 'CSV thanh toán theo ngày tạo vẫn tương thích');

    check_month($testDb, '2026-11-01', '2026-11-30', 0, []);
    check_month($testDb, '2026-12-01', '2026-12-31', 1000000,
        [[$code, '9001', '', '01/12/2026 00:00:00', 'Thu', '1000000']]);
    check_month($testDb, '2027-01-01', '2027-01-31', -200000,
        [[$code, '9001', '9001', '01/01/2027 00:00:00', 'Hoàn', '-200000']]);

    // Hoàn lần hai ở giây cuối kỳ; khoản tiếp theo đúng 00:00 kỳ sau.
    query("INSERT INTO Refunds (refund_id,payment_id,order_id,request_key,refund_method,amount,reason,status,refunded_at) VALUES
        (9004,9001,9001,'test-c14-ref2','BANK_TRANSFER',30000,'Kiểm thử','SUCCESS','2027-01-31 16:59:59'),
        (9005,9001,9001,'test-c14-ref3','BANK_TRANSFER',50000,'Kiểm thử','SUCCESS','2027-01-31 17:00:00')");
    check_month($testDb, '2027-01-01', '2027-01-31', -230000, [
        [$code, '9001', '9001', '01/01/2027 00:00:00', 'Hoàn', '-200000'],
        [$code, '9001', '9004', '31/01/2027 23:59:59', 'Hoàn', '-30000'],
    ]);
    check_month($testDb, '2026-12-01', '2027-01-31', 770000, [
        [$code, '9001', '', '01/12/2026 00:00:00', 'Thu', '1000000'],
        [$code, '9001', '9001', '01/01/2027 00:00:00', 'Hoàn', '-200000'],
        [$code, '9001', '9004', '31/01/2027 23:59:59', 'Hoàn', '-30000'],
    ]);
    check_month($testDb, '2027-02-01', '2027-02-01', -50000,
        [[$code, '9001', '9005', '01/02/2027 00:00:00', 'Hoàn', '-50000']]);
} finally {
    if (preg_match('/^sportzone_c14_test_[a-f0-9]{12}$/D', $testDb)) $server->exec("DROP DATABASE `$testDb`");
}
