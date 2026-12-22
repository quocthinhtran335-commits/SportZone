<?php
// Chạy: C:\xampp\php\php.exe tests/php/vnpay.php
// SQLite trong bộ nhớ: kiểm tra logic giao dịch, không chạm database cửa hàng.
// Không thay thế kiểm thử khóa đồng thời trên MySQL hoặc đối soát sandbox VNPAY.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/payments/vnpay.php';
$config = ['vnpay' => [
    'enabled' => true, 'tmn_code' => 'TESTONLY', 'hash_secret' => 'local-test-secret-not-a-merchant-key',
    'payment_url' => 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html',
    'return_url' => 'http://localhost/SportZone/user/vnpay-return.php',
]];
function db(): PDO {
    static $db;
    return $db ??= new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}
function query(string $sql, array $params = []): PDOStatement {
    $s = db()->prepare(str_replace(' FOR UPDATE', '', $sql)); $s->execute($params); return $s;
}
function one(string $sql, array $params = []): ?array { return query($sql, $params)->fetch() ?: null; }
function transaction(callable $fn) { db()->beginTransaction(); try { $v = $fn(); db()->commit(); return $v; } catch (Throwable $e) { db()->rollBack(); throw $e; } }
function client_ip(): string { return '192.0.2.10'; }
function fail(string $message, int $status = 422): void { throw new RuntimeException($message, $status); }
function strval_input(array $data, string $key, int $max): string { return (string)$data[$key]; }
function check(bool $condition, string $name): void { if (!$condition) throw new RuntimeException('FAIL: ' . $name); echo 'PASS: ' . $name . PHP_EOL; }
db()->exec("CREATE TABLE Orders (order_id INTEGER PRIMARY KEY,order_code TEXT,user_id INTEGER,order_status TEXT,final_amount TEXT);
CREATE TABLE Payments (payment_id INTEGER PRIMARY KEY,order_id INTEGER,request_key TEXT UNIQUE,payment_method TEXT,amount TEXT,payment_status TEXT,transaction_id TEXT,paid_at TEXT,created_at TEXT,failure_reason TEXT);
CREATE UNIQUE INDEX successful_order ON Payments(order_id) WHERE payment_status='SUCCESS';
CREATE UNIQUE INDEX provider_txn ON Payments(payment_method,transaction_id);
CREATE TABLE Order_Tracking (order_id INTEGER,status_update TEXT,note TEXT);
CREATE TABLE Refunds (payment_id INTEGER,order_id INTEGER,request_key TEXT UNIQUE,refund_method TEXT,amount TEXT,reason TEXT,status TEXT);");
function fixture(int $id, string $status = 'PENDING', int $age = 0): void {
    query('INSERT INTO Orders VALUES (?,?,?,?,?)', [$id, 'SZ-TEST-' . $id, 1, $status, '1290000.00']);
    query('INSERT INTO Payments(payment_id,order_id,request_key,payment_method,amount,payment_status,created_at) VALUES (?,?,?,?,?,?,?)', [$id, $id, 'SZTEST' . $id, 'VN_PAY', '1290000.00', $status === 'CANCELLED' ? 'CANCELLED' : 'PENDING', gmdate('Y-m-d H:i:s', time() - $age)]);
}
function callback(int $id, array $changes = []): array {
    $p = array_merge(['vnp_TmnCode' => 'TESTONLY', 'vnp_TxnRef' => 'SZTEST' . $id, 'vnp_Amount' => '129000000',
        'vnp_ResponseCode' => '00', 'vnp_TransactionStatus' => '00', 'vnp_TransactionNo' => (string)(900000 + $id), 'vnp_PayDate' => '20261109103000'], $changes);
    // Independent canonical encoding, same algorithm specified by VNPAY.
    ksort($p); $parts = []; foreach ($p as $k => $v) $parts[] = urlencode($k) . '=' . urlencode($v);
    $p['vnp_SecureHash'] = hash_hmac('sha512', implode('&', $parts), 'local-test-secret-not-a-merchant-key'); return $p;
}
check(vnpay_ready(), 'valid merchant configuration');
$config['vnpay']['hash_secret'] = '   '; check(!vnpay_ready(), 'blank sandbox secret cannot enable payment');
$config['vnpay']['hash_secret'] = 'local-test-secret-not-a-merchant-key';
$config['vnpay']['enabled'] = false; check(!vnpay_ready(), 'disabled by default'); $config['vnpay']['enabled'] = true;
check(vnpay_amount('123.45') === 12345 && vnpay_amount('1290000.00') === 129000000, 'exact amount conversion');
fixture(1);
$payment = vnpay_payment(['id' => 'SZ-TEST-1'], ['user_id' => 1]);
parse_str(parse_url($payment['url'], PHP_URL_QUERY), $url);
check($url['vnp_IpAddr'] === client_ip(), 'payment URL uses the application-resolved client IP');
$hash = $url['vnp_SecureHash']; unset($url['vnp_SecureHash']); ksort($url);
$parts = []; foreach ($url as $k => $v) $parts[] = urlencode($k) . '=' . urlencode($v);
check(hash_equals(hash_hmac('sha512', implode('&', $parts), $config['vnpay']['hash_secret']), $hash), 'gateway URL signature and URL encoding');
check($url['vnp_BankCode'] === 'VNPAYQR' && $url['vnp_Amount'] === '129000000', 'QR channel and server amount');
check(parse_url($payment['url'], PHP_URL_HOST) === 'sandbox.vnpayment.vn' && $payment['sandbox'], 'sandbox payments use the test gateway');
check($url['vnp_TxnRef'] === 'SZTEST1', 'stable reference when resuming payment');
try { vnpay_payment(['id' => 'SZ-TEST-1'], ['user_id' => 2]); check(false, 'ownership'); } catch (RuntimeException $e) { check($e->getCode() === 404, 'another customer cannot access payment URL'); }
$bad = callback(1); $bad['vnp_Amount'] = '1'; check(vnpay_ipn($bad)['RspCode'] === '97', 'tampered callback rejected');
$bad = callback(1); $bad['vnp_TxnRef'] = ['SZTEST1']; check(vnpay_ipn($bad)['RspCode'] === '97', 'array input rejected');
check(vnpay_ipn(callback(1, ['vnp_TmnCode' => 'OTHER']))['RspCode'] === '97', 'wrong merchant rejected');
check(vnpay_ipn(callback(1, ['vnp_Amount' => '129000001']))['RspCode'] === '04', 'signed amount mismatch rejected');
check(vnpay_ipn(callback(99))['RspCode'] === '01', 'unknown payment rejected');
check(vnpay_verified(callback(1)) !== null && one('SELECT payment_status FROM Payments WHERE payment_id=1')['payment_status'] === 'PENDING', 'browser verification never marks paid');
check(vnpay_ipn(callback(1))['RspCode'] === '00', 'valid successful IPN accepted');
$paid = one('SELECT * FROM Payments WHERE payment_id=1');
check($paid['payment_status'] === 'SUCCESS' && $paid['paid_at'] === '2026-11-09 03:30:00', 'paid timestamp stored in UTC');
check(vnpay_ipn(callback(1))['RspCode'] === '02' && (int)one('SELECT COUNT(*) AS n FROM Order_Tracking')['n'] === 1, 'duplicate callback is idempotent');
check(vnpay_payment(['id' => 'SZ-TEST-1'], ['user_id' => 1])['url'] === null, 'paid order cannot pay again');
fixture(2);
check(vnpay_ipn(callback(2, ['vnp_ResponseCode' => '24', 'vnp_TransactionStatus' => '02']))['RspCode'] === '00' && one('SELECT payment_status FROM Payments WHERE payment_id=2')['payment_status'] === 'FAILED', 'cancellation recorded as failed payment');
check(vnpay_payment(['id' => 'SZ-TEST-2'], ['user_id' => 1])['url'] === null, 'failed attempt is not reused');
fixture(3, 'CANCELLED');
check(vnpay_ipn(callback(3))['RspCode'] === '00', 'late successful payment recorded');
check(one('SELECT order_status FROM Orders WHERE order_id=3')['order_status'] === 'CANCELLED' && one('SELECT status FROM Refunds WHERE order_id=3')['status'] === 'PENDING', 'late payment keeps cancellation and creates refund request');
vnpay_ipn(callback(3)); check((int)one('SELECT COUNT(*) AS n FROM Refunds')['n'] === 1, 'late callback cannot duplicate refund');
fixture(4, 'PENDING', 1000);
check(vnpay_payment(['id' => 'SZ-TEST-4'], ['user_id' => 1])['url'] === null, 'expired attempt cannot create another link');
check(vnpay_ipn(callback(4, ['vnp_TransactionNo' => '900001']))['RspCode'] === '02' && one('SELECT payment_status FROM Payments WHERE payment_id=4')['payment_status'] === 'PENDING', 'provider transaction cannot be reused across orders');
check(vnpay_ipn(callback(4, ['vnp_PayDate' => '20260230103000']))['RspCode'] === '99', 'invalid provider date rejected');
echo "All VNPAY checks passed.\n";
