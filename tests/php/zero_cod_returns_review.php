<?php
// Backend review: free COD lifecycle and return eligibility on an isolated DB.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../api/core/bootstrap.php';
require_once __DIR__ . '/../../api/core/realtime.php';
require_once __DIR__ . '/../../api/shop/loader.php';
foreach (['lib', 'orders-read', 'orders-actions', 'stats'] as $module) {
    require_once __DIR__ . '/../../api/admin/' . $module . '.php';
}

$failed = 0;
function zero_check(bool $ok, string $name): void {
    global $failed;
    if (!$ok) { ++$failed; fwrite(STDERR, "FAIL: $name\n"); }
    else echo "PASS: $name\n";
}
function zero_rejected(callable $fn, int $status, ?string $code, string $name): void {
    try { $fn(); zero_check(false, $name . ' (accepted)'); }
    catch (ApiError $e) { zero_check($e->getCode() === $status && ($code === null || $e->apiCode === $code), $name); }
}

$testDb = 'sportzone_zero_cod_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;
try {
    db()->exec(preg_replace('/^(?:CREATE DATABASE|USE) [^\n]*\n/m', '', file_get_contents(__DIR__ . '/../../database/01_install_new.sql')));
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (9891,'free-admin@example.test','fixture','Admin thử','ADMIN','ACTIVE',UTC_TIMESTAMP()),
        (9892,'free-customer@example.test','fixture','Khách thử','CUSTOMER','ACTIVE',UTC_TIMESTAMP()),
        (9893,'free-staff@example.test','fixture','Nhân viên thử','STAFF','ACTIVE',UTC_TIMESTAMP())");
    query("INSERT INTO Categories (category_id,name,slug) VALUES (9891,'Kiểm thử','zero-cod')");
    query("INSERT INTO Products (product_id,category_id,name,slug,status) VALUES (9891,9891,'Giày thử','zero-cod-shoe','ACTIVE')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,price,stock_quantity) VALUES (9891,9891,'ZEROCOD-42','42',1000000,10)");
    query("INSERT INTO Coupons (coupon_id,code,discount_type,discount_value,min_order_value,usage_limit,per_user_limit,starts_at,expiry_date)
        VALUES (9891,'FREE100','PERCENT',100,0,5,1,UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()+INTERVAL 1 DAY)");
    query("INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9892,9891,1)");
    $admin = ['user_id'=>9891,'role'=>'ADMIN'];
    $buyer = ['user_id'=>9892,'role'=>'CUSTOMER'];
    $staff = ['user_id'=>9893,'role'=>'STAFF'];
    $_SESSION = ['uid'=>9892,'csrf'=>'test','auth_stamp'=>hash('sha256','fixture')];
    session_issue($buyer);
    coupon_apply(['code'=>'FREE100']);
    $s = state();
    zero_check($s['totals']['total'] === 0 && $s['totals']['shipping'] === 0, 'Cart 100% coupon and free shipping: total really zero');
    $_GET = [];
    $beforeSummary = a_reconcile()['summary'];
    $code = checkout_place(['key'=>bin2hex(random_bytes(16)),'name'=>'Khách thử','phone'=>'0900000000','address'=>'Địa chỉ kiểm thử',
        'note'=>'','payment'=>'cod','expectedTotal'=>0,'expectedCartFingerprint'=>$s['cartFingerprint']])['id'];
    $payment = one('SELECT p.* FROM Payments p JOIN Orders o USING (order_id) WHERE o.order_code=?', [$code]);
    $pid = (int)$payment['payment_id']; $oid = (int)$payment['order_id'];
    $history = fn(): array => array_column(order_list($buyer), null, 'id');
    zero_check((int)$payment['amount'] === 0 && $payment['payment_status'] === 'PENDING' && $payment['paid_at'] === null,
        'Checkout leaves zero COD without fake receipt');
    $afterSummary = a_reconcile()['summary'];
    zero_check($afterSummary['dueCount'] === $beforeSummary['dueCount'] && $afterSummary['collectedCount'] === $beforeSummary['collectedCount'], 'Free checkout changes neither unpaid balance count nor collected count');
    zero_check($history()[$code]['codStatus'] === 'NOT_REQUIRED' && !$history()[$code]['paid'], 'Customer sees no collection needed, not paid');
    zero_check(order_detail($code,$admin)['cod_status'] === 'NOT_REQUIRED', 'Admin sees no collection needed');
    $detail = order_detail($code,$staff);
    zero_check(($detail['fulfillment']['cod_status'] ?? null) === 'NOT_REQUIRED' && $detail['fulfillment']['cod_due'] === null && $detail['allowed']['confirm'], 'Staff free order remains confirmable, no collection amount');
    $_GET = ['q'=>$code];
    $rows = a_orders($staff)['rows'];
    zero_check(count($rows) === 1 && ($rows[0]['cod_status'] ?? null) === 'NOT_REQUIRED', 'Staff list shows no collection needed');
    $_GET = ['q'=>$code,'pay'=>'NOT_REQUIRED'];
    zero_check(count(a_orders($admin)['rows']) === 1 && count(a_orders($staff)['rows']) === 1, 'No-collection filter works on both roles');
    $_GET = ['q'=>$code,'pay'=>'PENDING'];
    zero_check(count(a_orders($admin)['rows']) === 0 && count(a_orders($staff)['rows']) === 0, 'Free order not included in unpaid filter');
    a_order_confirm(['code'=>$code],$staff);
    $_GET = ['stage'=>'prepare'];
    $rows = array_column(a_shipments($staff)['rows'], null, 'order_code');
    zero_check(($rows[$code]['cod_status'] ?? null) === 'NOT_REQUIRED' && $rows[$code]['cod_due'] === null && in_array('PICKED_UP',$rows[$code]['next'],true), 'Shipping list still allows normal handoff with no collection');
    a_ship_update(['code'=>$code,'status'=>'PICKED_UP','carrier'=>'Test'], $staff);
    a_ship_update(['code'=>$code,'status'=>'DELIVERED'], $staff);
    $detail = order_detail($code,$admin);
    zero_check(!$detail['payments'][0]['can_confirm'] && !$detail['payments'][0]['can_reject'], 'Delivered free COD offers no manual collect/reject actions');
    $_GET = [];
    $rec = a_reconcile();
    zero_check(!in_array($code,array_column($rec['checks']['cod_uncollected'],'order_code'),true), 'Free delivered COD absent from COD uncollected reconciliation');
    zero_check($history()[$code]['returnEligible'] === true && ($history()[$code]['withinReturnWindow'] ?? null) === true, 'Delivered free COD within return window and eligible');
    change_order(['id'=>$code,'operation'=>'return_request','reasonCode'=>'DEFECT'],$buyer);
    $detail = order_detail($code,$admin);
    $pendingReturn = $history()[$code];
    zero_check($pendingReturn['returnEligible'] === false && ($pendingReturn['withinReturnWindow'] ?? null) === true, 'Existing active request is in window but not eligible to submit again');
    zero_check($detail['cod_status'] === 'NOT_REQUIRED' && $detail['returns'][0]['can_complete'] && !$detail['returns'][0]['can_receive_cod_wait'], 'Admin can approve return without fake money collection');
    $req = array_column(a_returns()['rows'],null,'order_code');
    zero_check($req[$code]['cod_status'] === 'NOT_REQUIRED', 'Returns list shows no collection needed');
    $approved = null;
    try { $approved = a_return_approve(['code'=>$code],$admin); }
    catch (ApiError $e) { fwrite(STDERR, "Approval blocked: {$e->getMessage()}\n"); }
    zero_check($approved !== null && $approved['order']['order_status'] === 'RETURNED' && $approved['returns'][0]['status'] === 'COMPLETED', 'Free COD defect return completes directly');
    $paymentAfter = one('SELECT payment_status,paid_at FROM Payments WHERE payment_id=?',[$pid]);
    zero_check($paymentAfter['payment_status'] === 'PENDING' && $paymentAfter['paid_at'] === null && (int)one('SELECT COUNT(*) n FROM Refunds WHERE order_id=?',[$oid])['n'] === 0, 'Free order return creates no payment success or refund rows');
    if ($approved !== null) {
        zero_check((int)one('SELECT SUM(refund_amount) n FROM Return_Items WHERE order_id=?',[$oid])['n'] === 0, 'Return line amount zero');
        $rec = a_reconcile();
        zero_check(!in_array($code,array_column($rec['checks']['cancelled_pending'],'order_code'),true), 'Returned free COD not flagged as closed unpaid problem');
    }

    // Additional delivered fixtures: positive COD, mismatched money, and previously rejected return.
    foreach ([
        [9894,'ZERO-POSITIVE',100000,100000,'PENDING'],
        [9895,'ZERO-MISMATCH-A',100000,0,'PENDING'],
        [9896,'ZERO-MISMATCH-B',0,100000,'PENDING'],
        [9897,'ZERO-REJECTED',100000,100000,'FAILED'],
        [9898,'ZERO-NOMANUAL',0,0,'PENDING'],
        [9899,'ZERO-EXPIRED',100000,100000,'FAILED'],
    ] as [$id,$c,$total,$pay,$status]) {
        query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,total_amount,order_status,recipient_name,recipient_phone,shipping_address,delivered_at)
            VALUES (?,?,?,9892,?,'DELIVERED','Khách thử','0900000000','Địa chỉ kiểm thử',UTC_TIMESTAMP())",[$id,$c,$c,$total]);
        query("INSERT INTO Payments (payment_id,order_id,request_key,payment_method,amount,payment_status) VALUES (?,?,?,'COD',?,?)", [$id,$id,'pay-'.$c,$pay,$status]);
        query("INSERT INTO Order_Items (order_id,variant_id,product_name_snapshot,sku_snapshot,size_snapshot,color_snapshot,quantity,unit_price)
            VALUES (?,9891,'Giày thử','ZEROCOD-42','42','DEFAULT',1,1000000)", [$id]);
    }
    query("UPDATE Orders SET delivered_at=UTC_TIMESTAMP()-INTERVAL 8 DAY WHERE order_id=9899");
    foreach (['ZERO-POSITIVE','ZERO-MISMATCH-A','ZERO-MISMATCH-B'] as $c) {
        zero_check(order_detail($c,$admin)['cod_status'] === 'PENDING_RECONCILIATION' && $history()[$c]['codStatus'] === 'PENDING_RECONCILIATION', "$c still requires COD reconciliation");
        change_order(['id'=>$c,'operation'=>'return_request','reasonCode'=>'DEFECT'],$buyer);
        zero_rejected(fn()=>a_return_approve(['code'=>$c],$admin),409,null,"$c cannot complete return before reconciliation");
    }
    change_order(['id'=>'ZERO-REJECTED','operation'=>'return_request','reasonCode'=>'DEFECT'],$buyer);
    a_return_reject(['code'=>'ZERO-REJECTED','note'=>'Test decision'], $admin);
    $r = $history()['ZERO-REJECTED'];
    zero_check($r['return']['status'] === 'REJECTED' && !$r['returnEligible'] && ($r['withinReturnWindow'] ?? null) === true, 'Rejected return retains status and disables submit within window');
    zero_rejected(fn()=>change_order(['id'=>'ZERO-REJECTED','operation'=>'return_request','reasonCode'=>'DEFECT'],$buyer),409,'RETURN_REQUEST_REJECTED','Rejected return API still rejected');
    $r = $history()['ZERO-EXPIRED'];
    zero_check(!$r['returnEligible'] && ($r['withinReturnWindow'] ?? null) === false,'Expired delivered order not eligible');
    zero_rejected(fn()=>a_pay_confirm(['paymentId'=>9898,'amount'=>0],$admin),409,'COD_COLLECTION_NOT_REQUIRED','Free COD stale confirm command cannot create fake receipt');
    zero_rejected(fn()=>a_pay_reject(['paymentId'=>9898,'reason'=>'Test reason'], $admin),409,'COD_COLLECTION_NOT_REQUIRED','Free COD stale reject command cannot create failed collection');
    $freePayment = one('SELECT payment_status,paid_at FROM Payments WHERE payment_id=9898');
    zero_check($freePayment['payment_status'] === 'PENDING' && $freePayment['paid_at'] === null,'Free COD rejected writes leave no fake receipt or failure');
    $_GET = [];
    query("UPDATE Payments SET payment_status='FAILED' WHERE payment_id=9895");
    zero_check(order_detail('ZERO-MISMATCH-A',$admin)['cod_status'] === 'PENDING_RECONCILIATION', 'Mismatched FAILED COD still classified for review');
    zero_rejected(fn()=>a_return_approve(['code'=>'ZERO-MISMATCH-A'],$admin),409,null,'Mismatched FAILED COD cannot complete return');
    $rec = a_reconcile();
    $mismatch = array_column($rec['checks']['amount_mismatch'],'order_code');
    zero_check(in_array('ZERO-MISMATCH-A',$mismatch,true) && in_array('ZERO-MISMATCH-B',$mismatch,true),'Mismatched total or payment remains visible in reconciliation');
} finally {
    if (preg_match('/^sportzone_zero_cod_[a-f0-9]{12}$/D', $testDb)) $server->exec("DROP DATABASE `$testDb`");
}
exit($failed ? 1 : 0);
