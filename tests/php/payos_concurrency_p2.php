<?php
// Disposable MySQL database; PayOS receives no actual requests.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/core/bootstrap.php';
require __DIR__ . '/../../api/shop/loader.php';
require __DIR__ . '/../../api/admin/lib.php';
require __DIR__ . '/../../api/admin/orders-read.php';
require __DIR__ . '/../../api/admin/orders-actions.php';

$testDb = 'sportzone_payos_p2_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4", $config['db_user'], $config['db_password']);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;
$config['vietqr'] = ['enabled' => true, 'provider' => 'payos', 'bank_id' => 'TESTBANK', 'bank_name' => 'Test Bank', 'account_no' => 'TEST0001', 'account_name' => 'TEST'];
$config['payos'] = ['client_id' => 'fixture', 'api_key' => 'fixture', 'checksum_key' => 'fixture', 'return_url' => 'http://localhost/return'];

function p2_check(bool $ok, string $title): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $title);
    echo 'PASS: ' . $title . PHP_EOL;
}
function p2_rejected(callable $f, int $status, string $title): void {
    try { $f(); } catch (ApiError $e) { p2_check($e->getCode() === $status, $title); return; }
    throw new RuntimeException('FAIL: ' . $title);
}
function p2_order(int $id): array {
    $code = "SZ-P2-$id";
    query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,total_amount,recipient_name,recipient_phone,shipping_address) VALUES (?,?,?,901,125000,'Fixture','0900000000','Fixture')", [$id, $code, 'chk-' . $code]);
    query("INSERT INTO Payments (payment_id,order_id,request_key,payment_method,amount,payment_status) VALUES (?,?,?,'BANK_TRANSFER',125000,'PENDING')", [$id, $id, 'payos-' . $code]);
    qr_snapshot($id, $code);
    return one('SELECT * FROM QR_Payments WHERE payment_id=?', [$id]);
}
function p2_create_response(array $request, string $link): array {
    $data = array_intersect_key($request, array_flip(['orderCode','amount','description'])) + [
        'currency' => 'VND', 'bin' => 'TESTBANK', 'accountNumber' => 'TEST0001', 'paymentLinkId' => $link, 'qrCode' => 'synthetic-fixture-qrcode',
    ];
    return ['code' => '00', 'data' => $data, 'signature' => payos_signature($data)];
}

try {
    $schema = preg_replace('/^(?:CREATE DATABASE|USE )[^
]*
/m', '', file_get_contents(__DIR__ . '/../../database/01_install_new.sql'));
    db()->exec($schema);
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status) VALUES (901,'p2-a@fixture.test','fixture','A','CUSTOMER','ACTIVE'),(902,'p2-b@fixture.test','fixture','B','CUSTOMER','ACTIVE'),(903,'p2-admin@fixture.test','fixture','Admin','ADMIN','ACTIVE')");
    $owner = ['user_id' => 901, 'role' => 'CUSTOMER'];
    $other = ['user_id' => 902, 'role' => 'CUSTOMER'];
    $_SERVER['REMOTE_ADDR'] = '192.0.2.44';

    $qr = p2_order(701);
    $link = 'fixture-link-p2-701';
    $depth = 0;
    $nested = null;
    $lookup = false;
    $GLOBALS['payos_http_transport'] = function (string $method, string $path, ?array $data = null) use (&$depth, &$nested, &$lookup, $link, $owner, $qr): array {
        if ($method === 'POST' && $path === '/v2/payment-requests') {
            if ($depth++) return p2_create_response($data, $link);
            $nested = qr_payment(['id' => 'SZ-P2-701'], $owner, true);
            return ['code' => '231'];
        }
        if ($method === 'GET' && $path === '/v2/payment-requests/' . $qr['provider_order_code']) {
            $lookup = true;
            return ['code' => 'fixture-unavailable'];
        }
        throw new LogicException('Unexpected test traffic.');
    };
    $outer = qr_payment(['id' => 'SZ-P2-701'], $owner, true);
    p2_check($lookup && $nested['checkoutUrl'] === $outer['checkoutUrl'] && $outer['checkoutUrl'] === 'https://pay.payos.vn/web/' . $link, '231 retry reuses verified link committed while its PayOS call was in flight');
    p2_check(one('SELECT failure_reason FROM Payments WHERE payment_id=701')['failure_reason'] === null, 'No redundant reconciliation flag after a committed link');
    p2_rejected(fn()=>qr_payment(['id' => 'SZ-P2-701'], $other, true), 404, 'Different account cannot see a stored payment link');

    $cancel = [];
    $GLOBALS['payos_http_transport'] = function (string $method, string $path, ?array $data = null) use (&$cancel): array {
        $cancel[] = [$method,$path,$data,db()->inTransaction(),one('SELECT order_status FROM Orders WHERE order_id=701')['order_status']];
        throw new RuntimeException('Fixture network unavailable');
    };
    change_order(['id' => 'SZ-P2-701', 'operation' => 'cancel'], $owner);
    p2_check($cancel === [['POST','/v2/payment-requests/' . $link . '/cancel',['cancellationReason' => 'Order cancelled in SportZone'],false,'CANCELLED']], 'Remote cancellation uses saved link only after local commit');
    p2_check(one('SELECT payment_status FROM Payments WHERE payment_id=701')['payment_status'] === 'CANCELLED', 'PayOS I/O failure does not undo local cancellation');

    $qr = p2_order(702);
    $link = 'fixture-link-p2-702';
    $cancel = [];
    $GLOBALS['payos_http_transport'] = function (string $method, string $path, ?array $data = null) use ($owner, $link, &$cancel): array {
        if ($method === 'POST' && $path === '/v2/payment-requests') {
            change_order(['id'=>'SZ-P2-702','operation'=>'cancel'], $owner);
            return p2_create_response($data, $link);
        }
        $cancel[] = [$path,db()->inTransaction()];
        return ['code' => '00'];
    };
    $late = qr_payment(['id' => 'SZ-P2-702'], $owner, true);
    p2_check($late['orderStatus'] === 'CANCELLED' && $late['qrPayload'] === null && $late['checkoutUrl'] === null, 'Link arriving after cancellation never goes back to the customer');
    p2_check($cancel === [['/v2/payment-requests/' . $qr['provider_order_code'] . '/cancel',false],['/v2/payment-requests/' . $link . '/cancel',false]], 'Local cancel closes by order code, then late signed create is closed by verified link ID');
    p2_check(one('SELECT payment_link_id FROM QR_Payments WHERE payment_id=702')['payment_link_id'] === $link,
        'A late verified link remains identifiable for legitimate late provider events');

    // Real admin cancellation path, with only the synthetic CLI provider.
    $qr = p2_order(703);
    $link = 'fixture-link-p2-703';
    query('UPDATE QR_Payments SET payment_link_id=? WHERE payment_id=703', [$link]);
    $admin = ['user_id' => 903, 'role' => 'ADMIN'];
    $cancel = [];
    $GLOBALS['payos_http_transport'] = function (string $method, string $path, ?array $data = null) use (&$cancel): array {
        $cancel[] = [$method, $path, db()->inTransaction(), one('SELECT order_status FROM Orders WHERE order_id=703')['order_status']];
        throw new RuntimeException('Fixture network unavailable');
    };
    a_order_cancel(['code' => 'SZ-P2-703', 'reason' => 'Hủy theo yêu cầu'], $admin);
    p2_check($cancel === [['POST', '/v2/payment-requests/' . $link . '/cancel', false, 'CANCELLED']],
        'Admin cancellation closes the verified link outside the committed transaction');
    p2_check(one('SELECT payment_status FROM Payments WHERE payment_id=703')['payment_status'] === 'CANCELLED'
        && (int)one("SELECT COUNT(*) AS n FROM Admin_Audit_Logs WHERE action='order_cancel' AND target_id='SZ-P2-703'")['n'] === 1,
        'Provider outage leaves admin cancellation and audit committed');

    // Advance the fixture expiry at the I/O boundary without sleeps or real provider calls.
    p2_order(704);
    $link = 'fixture-link-p2-704';
    $GLOBALS['payos_http_transport'] = function (string $method, string $path, ?array $data = null) use ($link): array {
        if ($method !== 'POST' || $path !== '/v2/payment-requests' || db()->inTransaction()) throw new LogicException('Unexpected provider I/O.');
        query("UPDATE QR_Payments SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE payment_id=704");
        return p2_create_response($data, $link);
    };
    $expired = qr_payment(['id' => 'SZ-P2-704'], $owner, true);
    p2_check($expired['expired'] && $expired['status'] === 'PENDING' && $expired['qrPayload'] === null && $expired['checkoutUrl'] === null,
        'An expired checkout does not expose a payable QR or link');
    p2_check(one('SELECT payment_link_id FROM QR_Payments WHERE payment_id=704')['payment_link_id'] === $link,
        'Verified provider link ID is retained across expiry for later reconciliation');

    // If authenticated evidence of possible receipt returns while another
    // request saves the same link, do not overwrite it or ignore the evidence.
    $qr = p2_order(705);
    $link = 'fixture-link-p2-705';
    $depth = 0; $nested = null;
    $GLOBALS['payos_http_transport'] = function (string $method, string $path, ?array $data = null) use (&$depth, &$nested, $link, $owner, $qr): array {
        if ($method === 'POST' && $path === '/v2/payment-requests') {
            if ($depth++) return p2_create_response($data, $link);
            $nested = qr_payment(['id'=>'SZ-P2-705'], $owner, true);
            return ['code'=>'231'];
        }
        if ($method !== 'GET' || $path !== '/v2/payment-requests/' . $qr['provider_order_code']) throw new LogicException('Unexpected test traffic');
        $data = ['id'=>$link,'orderCode'=>(int)$qr['provider_order_code'],'amount'=>125000,
            'status'=>'PENDING','amountPaid'=>100000,'amountRemaining'=>25000,
            'accountNumber'=>$qr['account_no'],'bin'=>$qr['bank_id'],'transactions'=>[]];
        $signed = array_replace($data, ['transactions'=>'[]']);
        return ['code'=>'00','data'=>$data,'signature'=>payos_signature($signed)];
    };
    $outer = qr_payment(['id'=>'SZ-P2-705'], $owner, true);
    p2_check($nested['checkoutUrl'] !== null && $outer['reviewRequired'] && $outer['checkoutUrl'] === null && $outer['qrPayload'] === null,
        'Signed receipt uncertainty racing a saved link blocks further payment');
    p2_check(one('SELECT payment_link_id FROM QR_Payments WHERE payment_id=705')['payment_link_id'] === $link
        && one('SELECT payment_status FROM Payments WHERE payment_id=705')['payment_status'] === 'PENDING'
        && qr_payment(['id'=>'SZ-P2-705'], $owner)['reviewRequired'],
        'Racing receipt observation retains identity and blocks status polls without recording money');

    $GLOBALS['payos_http_transport'] = fn()=>throw new LogicException('Provider should not be reached for a saturated bucket.');
    foreach (['qr-prepare-user'=>'901','qr-prepare-ip'=>client_ip()] as $purpose=>$identity) {
        throttle_clear('qr-prepare-user','901');
        throttle_clear('qr-prepare-ip',client_ip());
        query('INSERT INTO Api_Rate_Limits (bucket_key,attempts,window_start) VALUES (?,?,UTC_TIMESTAMP())', [hash('sha256',$purpose.'|'.$identity),$purpose==='qr-prepare-ip'?90:30]);
        p2_rejected(fn()=>qr_payment(['id'=>'SZ-P2-702'],$owner,true),429,'Full ' . $purpose . ' bucket stops prepare');
        p2_check(qr_payment(['id'=>'SZ-P2-702'],$owner)['orderStatus'] === 'CANCELLED','Status polling does not spend prepare budget');
    }
} finally {
    unset($GLOBALS['payos_http_transport']);
    if (!preg_match('/^sportzone_payos_p2_[a-f0-9]{12}$/D', $testDb)) throw new RuntimeException('Unsafe test database name');
    $server->exec("DROP DATABASE `$testDb`");
}
