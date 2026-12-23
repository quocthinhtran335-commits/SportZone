<?php
// C08: chỉ dùng giao dịch giả, hai tiến trình độc lập, DB dùng một lần.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../../tools/expire-payos.php';
require_once __DIR__ . '/../../api/admin/lib.php';
require_once __DIR__ . '/../../api/admin/orders-read.php';
require_once __DIR__ . '/../../api/admin/orders-actions.php';

$config['payos'] = ['checksum_key' => 'test-key-c08'];
$scenarios = [];
$requests = [];
$GLOBALS['payos_http_transport'] = function (string $method, string $path) use (&$scenarios, &$requests): array {
    if ($method !== 'GET' || db()->inTransaction()) throw new LogicException('Chỉ GET ngoài transaction');
    $id = (int)basename($path) - 1000000000000;
    $requests[] = $id;
    $scenario = $scenarios[$id] ?? 'EXPIRED';
    if ($scenario === 'offline') throw new RuntimeException('offline');
    $data = ['id' => link_id($id), 'orderCode' => 1000000000000 + $id, 'amount' => 90000, 'status' => 'EXPIRED',
        'amountPaid' => 0, 'amountRemaining' => 90000, 'transactions' => []];
    switch ($scenario) {
        case 'webhook': payos_webhook(hook($id)); break;
        case 'renewed': query('UPDATE QR_Payments SET expires_at=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE payment_id=?', [$id]); break;
        case 'PENDING': case 'CANCELLED': $data['status'] = $scenario; break;
        case 'partial': $data['amountPaid'] = 500; $data['amountRemaining'] -= 500; break;
        case 'wrong-link': $data['id'] = link_id(0); break;
        case 'wrong-code': ++$data['orderCode']; break;
        case 'wrong-amount': ++$data['amount']; break;
        case 'no-paid': unset($data['amountPaid']); break;
        case 'no-transactions': unset($data['transactions']); break;
        case 'conflict': $data['transactions'] = [['amount' => 500]]; break;
        case 'PAID': case 'wrong-account': case 'tampered':
            $data['status'] = 'PAID';
            $data['amountPaid'] = 90000;
            $data['amountRemaining'] = 0;
            $data['transactions'][] = [
                'reference' => "TEST-$id", 'accountNumber' => $scenario === 'wrong-account' ? 'wrong' : 'TESTACCT0001',
                'amount' => 90000, 'description' => "Pay SZ$id", 'transactionDateTime' => '2026-01-09 16:00:00',
            ];
            break;
    }
    // Ký cả danh sách giao dịch, độc lập với phần kiểm chữ ký.
    $signed = $data;
    if (isset($signed['transactions'])) {
        foreach ($signed['transactions'] as $k => $v) { ksort($v); $signed['transactions'][$k] = $v; }
        $signed['transactions'] = json_encode($signed['transactions']);
    }
    $signature = payos_signature($signed);
    if ($scenario === 'tampered') $data['transactions'][0]['reference'] = 'TAMPERED';
    if ($scenario === 'unsigned') $signature = '';
    return ['code' => '00', 'data' => $data, 'signature' => $signature];
};

function link_id(int $id): string { return 'payos-c08-link-' . $id; }

function hook(int $id): array {
    $data = ['orderCode' => 1000000000000 + $id, 'amount' => 90000, 'currency' => 'VND', 'code' => '00',
        'paymentLinkId' => link_id($id), 'accountNumber' => 'TESTACCT0001', 'reference' => "TEST-$id",
        'transactionDateTime' => '2026-01-09 16:00:00'];
    return ['data' => $data, 'signature' => payos_signature($data)];
}

function fixture(int $id, string $scenario = 'EXPIRED'): void {
    global $scenarios;
    $scenarios[$id] = $scenario;
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,color,price,stock_quantity)
           VALUES (?,9800,?,'42',?,100000,9)", [$id, "C08-$id", "C08-$id"]);
    query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,coupon_id,total_amount,discount_amount,recipient_name,recipient_phone,shipping_address)
           VALUES (?,?,?,9800,9800,100000,10000,'Test','0000000000','Test')", [$id, "C08-$id", "test-$id"]);
    query("INSERT INTO Order_Items (order_item_id,order_id,variant_id,product_name_snapshot,sku_snapshot,size_snapshot,color_snapshot,quantity,unit_price)
           VALUES (?,?,?,'Test',?,'42','Red',1,100000)", [$id, $id, $id, "C08-$id"]);
    query("INSERT INTO Inventory_Movements (variant_id,order_item_id,movement_type,quantity_change,event_key) VALUES (?,?,'SALE',-1,?)", [$id, $id, "sale-$id"]);
    query("INSERT INTO Coupon_Usage (coupon_id,user_id,order_id) VALUES (9800,9800,?)", [$id]);
    query("INSERT INTO Shipments (order_id,carrier_name) VALUES (?,'Test')", [$id]);
    query("INSERT INTO Payments (payment_id,order_id,request_key,payment_method,amount) VALUES (?,?,?,'BANK_TRANSFER',90000)", [$id, $id, "payos-$id"]);
    query("INSERT INTO QR_Payments (payment_id,provider,provider_order_code,payment_link_id,bank_id,bank_name,account_no,account_name,description,expires_at)
           VALUES (?,'PAYOS',?,?,'TESTBANK','Test','TESTACCT0001','Test',?,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR))",
          [$id, 1000000000000 + $id, link_id($id), "SZ$id"]);
}

function state(int $id): string {
    return implode('/', one("SELECT o.order_status,p.payment_status,v.stock_quantity,u.status,s.shipping_status,
              (SELECT COUNT(*) FROM Inventory_Movements WHERE order_item_id=o.order_id AND movement_type='CANCEL') AS n
         FROM Orders o JOIN Payments p ON p.payment_id=o.order_id JOIN Product_Variants v ON v.variant_id=o.order_id
         JOIN Coupon_Usage u ON u.order_id=o.order_id JOIN Shipments s ON s.order_id=o.order_id WHERE o.order_id=?", [$id]));
}

function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}

function run_cli(array $options = []): string {
    ob_start();
    $status = payos_expire_cli($options);
    $result = ob_get_clean();
    if ($status !== 0) throw new RuntimeException("Lỗi CLI $status");
    return $result;
}

if (($argv[1] ?? '') === '--worker') {
    if (!preg_match('/^sportzone_c08_[a-f0-9]{12}$/D', $argv[2])) exit(2);
    $config['db_name'] = $argv[2];
    $id = (int)$argv[3];
    $row = array_column(payos_expiry_candidates(100), null, 'payment_id')[$id];
    echo "READY\n";
    if (trim((string)fgets(STDIN)) !== 'GO') exit(2);
    if ($argv[4] === 'admin') {
        try {
            a_order_cancel(['code' => "C08-$id", 'reason' => 'Hủy theo yêu cầu'], ['user_id' => 9801, 'role' => 'ADMIN']);
            echo 'cancel';
        } catch (ApiError $e) {
            if (one('SELECT order_status FROM Orders WHERE order_id=?', [$id])['order_status'] !== 'CANCELLED') throw $e;
            echo 'skip';
        }
    } else {
        echo payos_expire_one($row, true)[0];
    }
    exit;
}

function race(int $id, string $second): void {
    global $config;
    fixture($id);
    $children = [];
    foreach (['expire', $second] as $mode) {
        $proc = proc_open([PHP_BINARY, __FILE__, '--worker', $config['db_name'], (string)$id, $mode],
                          [['pipe','r'], ['pipe','w'], ['pipe','w']], $pipes);
        if (!$proc || trim((string)fgets($pipes[1])) !== 'READY') throw new RuntimeException('Worker failed');
        $children[] = [$proc, $pipes];
    }
    foreach ($children as [$proc, $pipes]) { fwrite($pipes[0], "GO\n"); fclose($pipes[0]); }
    $results = [];
    foreach ($children as [$proc, $pipes]) {
        $results[] = trim(stream_get_contents($pipes[1]));
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($proc) !== 0) throw new RuntimeException($error . implode(', ', $results));
    }
    sort($results);
    check($results === ['cancel','skip'] && state($id) === 'CANCELLED/CANCELLED/10/RELEASED/CANCELLED/1', "Tranh chấp CLI + $second chỉ hoàn kho một lần");
}

$testDb = 'sportzone_c08_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4", $config['db_user'], $config['db_password']);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;
try {
    $schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    db()->exec(preg_replace('/^(CREATE DATABASE |USE )[^\n]*\n/m', '', $schema));
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role) VALUES (9800,'c08@example.com','x','Test','CUSTOMER'),(9801,'admin-c08@example.com','x','Admin','ADMIN')");
    query("INSERT INTO Categories (category_id,name,slug) VALUES (9800,'C08','c08')");
    query("INSERT INTO Products (product_id,category_id,name,slug) VALUES (9800,9800,'C08','c08')");
    query("INSERT INTO Coupons (coupon_id,code,discount_type,discount_value,starts_at,expiry_date)
           VALUES (9800,'C08','FIXED',10000,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))");

    $pending = 'PENDING/PENDING/9/RESERVED/PENDING/0';
    $cancelled = 'CANCELLED/CANCELLED/10/RELEASED/CANCELLED/1';
    $paid = 'PENDING/SUCCESS/9/RESERVED/PENDING/0';
    fixture(9801); fixture(9802, 'CANCELLED'); fixture(9803, 'PAID'); fixture(9804, 'offline');
    $preview = run_cli();
    check(str_contains($preview, 'DRY-RUN') && str_contains($preview, '#9801 cancel') && str_contains($preview, '#9803 paid')
        && str_contains($preview, '#9804 review') && state(9801) === $pending && state(9803) === $pending
        && !one('SELECT 1 FROM Payments WHERE failure_reason IS NOT NULL') && !one('SELECT 1 FROM Order_Tracking'), 'Mặc định chỉ xem trước, không ghi kho, thanh toán, lịch sử hay cờ đối soát');
    run_cli(['--apply','--limit=1']);
    check(state(9801) === $cancelled && state(9802) === $pending, 'Lô một đơn: hết hạn, chưa trả, tồn 9 → 10 và trả coupon');
    run_cli(['--apply']);
    check(state(9802) === $cancelled && state(9803) === $paid, 'CANCELLED xác minh được thì hủy; PAID hợp lệ thì ghi nhận tiền');
    check(one("SELECT 1 FROM Inventory_Movements WHERE event_key='cancel-9801' AND created_by IS NULL")
        && one("SELECT 1 FROM Order_Tracking WHERE order_id=9801 AND changed_by IS NULL AND status_update='CANCELLED'"), 'Tác nhân hệ thống, không giả admin');
    check(!payos_expiry_candidates(100) && state(9801) === $cancelled && state(9804) === $pending && recon_counts()['payos_reconcile'] === 1,
          'Chạy lại không hoàn lần hai; lỗi mạng hiện trong đối soát, chưa thử lại ngay');
    query('UPDATE Payments SET updated_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 16 MINUTE) WHERE payment_id=9804');
    run_cli(['--apply']);
    check((int)one('SELECT COUNT(*) n FROM Order_Tracking WHERE order_id=9804')['n'] === 1 && !payos_expiry_candidates(100),
          'Thử lại sau 15 phút không tạo lịch sử trùng');
    check(payos_webhook(hook(9801)) === 'paid' && payos_webhook(hook(9801)) === 'duplicate'
        && state(9801) === 'CANCELLED/SUCCESS/10/RELEASED/CANCELLED/1'
        && (int)one("SELECT COUNT(*) n FROM Refunds WHERE order_id=9801 AND status='PENDING'")['n'] === 1, 'Webhook muộn lặp tạo đúng một yêu cầu hoàn tiền');

    foreach ([9810,9811,9812,9813,9814] as $id) fixture($id);
    query("UPDATE Payments SET payment_method='COD' WHERE payment_id=9810");
    query("UPDATE QR_Payments SET provider='VIETQR' WHERE payment_id=9811");
    query("UPDATE Shipments SET shipping_status='PICKED_UP' WHERE order_id=9812");
    query("UPDATE QR_Payments SET expires_at=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE payment_id=9813");
    payos_webhook(hook(9814));
    $requests = [];
    run_cli(['--apply']);
    check(!$requests && state(9810) === $pending && state(9811) === $pending && state(9814) === $paid, 'Không tra cứu COD, VietQR, đơn đã giao vận, QR còn hạn hay đơn đã thu');
    fixture(9815, 'webhook'); fixture(9816, 'renewed');
    run_cli(['--apply']);
    check(state(9815) === $paid && state(9816) === $pending, 'Sau GET đọc lại: webhook trước khi hủy hoặc hạn QR đã đổi ngăn hủy');

    $reviews = ['PENDING','partial','wrong-link','wrong-code','wrong-amount','no-paid','no-transactions','conflict','unsigned','tampered','wrong-account','unlinked','multi'];
    foreach ($reviews as $i => $case) fixture(9820 + $i, $case);
    query('UPDATE QR_Payments SET payment_link_id=NULL WHERE payment_id=9831');
    query("INSERT INTO Payments (order_id,request_key,payment_method,amount) VALUES (9832,'extra','COD',90000)");
    $report = run_cli(['--apply']);
    foreach ($reviews as $i => $case) {
        $id = 9820 + $i;
        check(str_contains($report, "#$id review") && state($id) === $pending, "Giữ nguyên và đối soát: $case");
    }
    // An expired signed lookup observed possible receipt, but the transaction
    // list lacked proof. Preserve the ambiguity and never infer safe closure
    // solely from a subsequent contradictory zero-paid snapshot.
    $ambiguousId = 9821; // 'partial' review fixture above
    check(payos_has_transfer_issue(one('SELECT * FROM Payments WHERE payment_id=?', [$ambiguousId]))
        && state($ambiguousId) === $pending, 'Hết hạn có dữ liệu báo thu một phần chưa đủ bằng chứng: giữ cờ giao dịch, chưa ghi doanh thu');
    $scenarios[$ambiguousId] = 'EXPIRED';
    query('UPDATE Payments SET updated_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 16 MINUTE) WHERE payment_id=?', [$ambiguousId]);
    $report = run_cli(['--apply']);
    check(str_contains($report, "#$ambiguousId review") && state($ambiguousId) === $pending
        && payos_has_transfer_issue(one('SELECT * FROM Payments WHERE payment_id=?', [$ambiguousId])),
        'Dữ liệu 0đ mâu thuẫn sau đó không tự hủy đơn đang cần đối soát giao dịch');

    race(9840, 'expire');
    race(9841, 'admin');
} finally {
    $server->exec("DROP DATABASE `$testDb`");
}
