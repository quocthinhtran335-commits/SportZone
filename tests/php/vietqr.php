<?php
// Isolated MySQL database; never writes orders to the shop database or calls PayOS.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/core/bootstrap.php';
require __DIR__ . '/../../api/payments/qr-payment.php';
$testDb = 'sportzone_qr_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4", $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;
$config['vietqr'] = ['enabled'=>true, 'provider'=>'vietqr','bank_id'=>'TESTBANK','bank_name'=>'SportZone Test Bank','account_no'=>'TESTACCT0001','account_name'=>'SPORTZONE TEST ACCOUNT'];
$config['payos'] = ['client_id'=>'test-only', 'api_key'=>'test-only', 'checksum_key'=>'test-key', 'return_url'=>'http://localhost/return'];
function check(bool $condition, string $name): void { if (!$condition) throw new RuntimeException('FAIL: ' . $name); echo 'PASS: ' . $name . PHP_EOL; }
function rejected(callable $fn, int $code, string $name): void { try { $fn(); } catch (RuntimeException $e) { check($e->getCode() === $code, $name); return; } throw new RuntimeException('FAIL: accepted ' . $name); }
function fixture(int $id, bool $auto = true, string $status = 'PENDING'): void {
    global $config;
    query('INSERT INTO Orders VALUES (?,?,?,?,?)',[$id,'SZ-TEST-'.$id,1,$status,'125000.00']);
    query('INSERT INTO Payments(payment_id,order_id,request_key,payment_method,amount,payment_status) VALUES (?,?,?,?,?,?)',[$id,$id,($auto?'payos-':'vietqr-').$id,'BANK_TRANSFER','125000.00',$status==='CANCELLED'?'CANCELLED':'PENDING']);
    $config['vietqr']['provider'] = $auto ? 'payos' : 'vietqr';
    qr_snapshot($id,'SZ-TEST-'.$id);
    if ($auto) query('UPDATE QR_Payments SET payment_link_id=? WHERE payment_id=?',[str_pad((string)$id,32,'a',STR_PAD_LEFT),$id]);
}
function webhook(int $id, array $changes=[]): array {
    $q=one('SELECT * FROM QR_Payments WHERE payment_id=?',[$id]);
    $d=array_merge(['orderCode'=>(int)$q['provider_order_code'],'amount'=>125000,'code'=>'00','currency'=>'VND','accountNumber'=>'TESTACCT0001','paymentLinkId'=>$q['payment_link_id'],'reference'=>'TESTREF'.$id,'transactionDateTime'=>'2026-11-09 12:30:00','description'=>$q['description']],$changes);
    return ['code'=>'00','success'=>true,'data'=>$d,'signature'=>payos_signature($d)];
}
try {
    db()->exec("CREATE TABLE Orders(order_id BIGINT PRIMARY KEY,order_code VARCHAR(40),user_id INT,order_status VARCHAR(20),final_amount DECIMAL(15,2)) ENGINE=InnoDB;
        CREATE TABLE Payments(payment_id BIGINT PRIMARY KEY,order_id BIGINT,request_key VARCHAR(100),payment_method VARCHAR(30),amount DECIMAL(15,2),payment_status VARCHAR(20),transaction_id VARCHAR(255),paid_at DATETIME,failure_reason VARCHAR(500),updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        successful_order_id BIGINT GENERATED ALWAYS AS (CASE WHEN payment_status='SUCCESS' THEN order_id ELSE NULL END) STORED,
        UNIQUE KEY(payment_method,transaction_id),UNIQUE KEY(successful_order_id)) ENGINE=InnoDB;
        CREATE TABLE Order_Tracking(order_id BIGINT,status_update VARCHAR(30),note TEXT) ENGINE=InnoDB;
        CREATE TABLE Refunds(payment_id BIGINT,order_id BIGINT,request_key VARCHAR(100) UNIQUE,refund_method VARCHAR(30),amount DECIMAL(15,2),reason TEXT,status VARCHAR(20)) ENGINE=InnoDB;
        CREATE TABLE Api_Rate_Limits(bucket_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,attempts INT NOT NULL DEFAULT 0,window_start DATETIME NOT NULL,KEY idx_rate_window(window_start)) ENGINE=InnoDB;");
    db()->exec(file_get_contents(__DIR__.'/../../database/migrations/03_vietqr_payos.sql'));
    check(qr_ready(),'configured manual VietQR is ready');
    fixture(1,false);
    $m=qr_payment(['id'=>'SZ-TEST-1'],['user_id'=>1],true);
    parse_str(parse_url($m['imageUrl'],PHP_URL_QUERY),$params);
    check(strpos($m['imageUrl'],'https://img.vietqr.io/image/TESTBANK-TESTACCT0001-compact.png?')===0,'correct synthetic bank and recipient');
    check($params['amount']==='125000' && $params['addInfo']==='SZTEST1' && $m['description']===$params['addInfo'] && $params['accountName']==='SPORTZONE TEST ACCOUNT','server amount, normalized order reference, and account name in QR');
    check(!$m['automatic'] && $m['status']==='PENDING','generating QR does not mark payment successful');
    $config['vietqr']['account_no']='ALTTESTACCT';
    check(qr_payment(['id'=>'SZ-TEST-1'],['user_id'=>1])['accountNo']==='TESTACCT0001','existing order retains its original receiving account');
    $config['vietqr']['account_no']='TESTACCT0001';
    rejected(fn()=>qr_payment(['id'=>'SZ-TEST-1'],['user_id'=>2]),404,'customer cannot read another payment');
    fixture(2);
    $q=one('SELECT * FROM QR_Payments WHERE payment_id=2');
    check(strlen($q['description'])===9 && qr_amount($q['provider_order_code'])>1000000000000,'provider code and 9-character transfer note');
    $bad=webhook(2);$bad['data']['amount']=1;
    rejected(fn()=>payos_webhook($bad),401,'tampered webhook rejected');
    check(payos_webhook(webhook(2,['amount'=>120000,'reference'=>'SHORTREF2']))==='reconcile'
        && one('SELECT payment_status FROM Payments WHERE payment_id=2')['payment_status']==='PENDING',
        'verified differing amount is queued without marking paid');
    rejected(fn()=>payos_webhook(webhook(2,['accountNumber'=>'ALTTESTACCT'])),422,'signed wrong receiving account rejected');
    rejected(fn()=>payos_webhook(webhook(2,['paymentLinkId'=>str_repeat('f',32)])),422,'signed wrong link rejected');
    rejected(fn()=>payos_webhook(webhook(2,['currency'=>'USD'])),422,'wrong currency rejected');
    rejected(fn()=>payos_webhook(webhook(2,['transactionDateTime'=>'2026-02-30 12:30:00'])),422,'invalid transaction date rejected');
    check(payos_webhook(webhook(2,['code'=>'01']))==='ignored','failed provider status cannot mark paid');
    check(payos_webhook(webhook(2))==='paid','valid webhook marks payment successful');
    check(one('SELECT paid_at FROM Payments WHERE payment_id=2')['paid_at']==='2026-11-09 05:30:00','bank timestamp converted to UTC');
    check(payos_webhook(webhook(2))==='duplicate' && (int)one('SELECT COUNT(*) n FROM Order_Tracking WHERE order_id=2')['n']===2,'duplicate webhook has no repeated effects');
    $paid=qr_payment(['id'=>'SZ-TEST-2'],['user_id'=>1]);
    check($paid['status']==='SUCCESS' && !$paid['imageUrl'] && !$paid['qrPayload'],'paid QR hidden and status ready for polling');
    fixture(3);
    rejected(fn()=>payos_webhook(webhook(3,['reference'=>'TESTREF2'])),409,'bank transaction cannot pay two orders');
    fixture(4,true,'CANCELLED');
    check(payos_webhook(webhook(4))==='paid' && one('SELECT order_status FROM Orders WHERE order_id=4')['order_status']==='CANCELLED','late transfer preserves cancelled order');
    check(one('SELECT status FROM Refunds WHERE order_id=4')['status']==='PENDING','late transfer creates refund task');
    payos_webhook(webhook(4));check((int)one('SELECT COUNT(*) n FROM Refunds WHERE order_id=4')['n']===1,'refund is idempotent');
    fixture(5);query("UPDATE QR_Payments SET expires_at='2020-01-01 00:00:00' WHERE payment_id=5");
    check(qr_payment(['id'=>'SZ-TEST-5'],['user_id'=>1],true)['expired'],'expired provider link cannot be recreated');
    $probe=webhook(5,['orderCode'=>123]);check(payos_webhook($probe)==='ignored','signed PayOS registration probe acknowledged without changing orders');
    check(payos_signature(['description'=>'A&B','amount'=>123])===hash_hmac('sha256','amount=123&description=A&B','test-key'),'signature uses raw values, not URL encoding');
    echo "All VietQR/PayOS MySQL checks passed.\n";
} finally {
    // Only the randomly named database created above may be removed.
    if (!preg_match('/^sportzone_qr_test_[a-f0-9]{12}$/D',$testDb)) throw new RuntimeException('Unsafe test database name');
    $server->exec("DROP DATABASE `$testDb`");
}
