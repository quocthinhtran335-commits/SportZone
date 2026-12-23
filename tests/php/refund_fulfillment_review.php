<?php
// Backend refund/fulfillment regression; fixture-only MariaDB, no providers.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/core/bootstrap.php';
foreach (['lib','orders-read','orders-actions'] as $module) require __DIR__ . '/../../api/admin/' . $module . '.php';
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}
function rejected(callable $fn, int $status, string $code, string $label): void {
    try { $fn(); } catch (ApiError $e) { check($e->getCode() === $status && ($code === '' || $e->apiCode === $code), $label); return; }
    throw new RuntimeException('FAIL: accepted ' . $label);
}
$dbName = 'sportzone_fulfill_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4", $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $dbName;
try {
    db()->exec(preg_replace('/^(?:CREATE DATABASE|USE) [^\n]*\n/m', '', file_get_contents(__DIR__ . '/../../database/01_install_new.sql')));
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (9951,'fulfill-admin@example.test','x','Admin','ADMIN','ACTIVE',UTC_TIMESTAMP()),
        (9952,'fulfill-staff@example.test','x','Staff','STAFF','ACTIVE',UTC_TIMESTAMP()),
        (9953,'fulfill-customer@example.test','x','Buyer','CUSTOMER','ACTIVE',UTC_TIMESTAMP())");
    query("INSERT INTO Categories (category_id,name,slug) VALUES (9951,'Kiểm thử','fulfill-review')");
    query("INSERT INTO Products (product_id,category_id,name,slug,status) VALUES (9951,9951,'Giày thử','fulfill-review-shoe','ACTIVE')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,price,stock_quantity) VALUES (9951,9951,'REF-42','42',100000,10)");
    $admin = ['user_id'=>9951,'role'=>'ADMIN']; $staff = ['user_id'=>9952,'role'=>'STAFF'];
    function fixture(int $id, string $status='PENDING', int $amount=530000, string $method='BANK_TRANSFER', string $pay='SUCCESS'): string {
        $code = 'SZ-RF-' . $id;
        query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,total_amount,shipping_fee,order_status,recipient_name,recipient_phone,shipping_address,delivered_at)
            VALUES (?,?,?,9953,?,0,?,'Khách thử','0900000000','Địa chỉ thử',?)", [$id,$code,'checkout-'.$id,$amount,$status,$status==='DELIVERED'?gmdate('Y-m-d H:i:s'):null]);
        query("INSERT INTO Payments (payment_id,order_id,request_key,payment_method,payment_status,amount,paid_at) VALUES (?,?,?,?,?,?,?)",
            [$id,$id,'pay-'.$id,$method,$pay,$amount,$pay==='SUCCESS'?gmdate('Y-m-d H:i:s'):null]);
        query("INSERT INTO Order_Items (order_item_id,order_id,variant_id,product_name_snapshot,sku_snapshot,size_snapshot,color_snapshot,quantity,unit_price)
            VALUES (?,?,9951,'Giày thử','REF-42','42','DEFAULT',1,?)", [$id,$id,$amount]);
        return $code;
    }
    function request(int $id, int $amount, string $key, ?int $source=null): array {
        $r=['paymentId'=>$id,'amount'=>$amount,'method'=>'BANK_TRANSFER','reason'=>'Thử hoàn tiền fixture','key'=>$key];
        if ($source !== null) $r['retryRefundId']=$source;
        return $r;
    }
    function createRefund(int $id, int $amount, string $key, string $status, array $admin, ?int $source=null): array {
        $out=a_refund_create(request($id,$amount,$key,$source),$admin);
        $r=one('SELECT * FROM Refunds WHERE request_key=?',['adm-'.$key]);
        if ($status!=='PENDING') a_refund_update(['refundId'=>(int)$r['refund_id'],'status'=>$status],$admin);
        return $r;
    }
    $before=fixture(9951);
    $stale=order_detail($before,$staff);
    check($stale['allowed']['confirm'], 'Mở đơn chờ trước hoàn tiền, có thể xác nhận');
    createRefund(9951,530000,'review-full-before-confirm','SUCCESS',$admin);
    foreach ([$admin,$staff] as $actor) {
        $d=order_detail($before,$actor);
        check(!$d['allowed']['confirm'] && $d['allowed']['confirm_blocked']!==null, 'Đã hoàn đủ: cờ xác nhận bị chặn cho '.$actor['role']);
        rejected(fn()=>a_order_confirm(['code'=>$before],$actor),409,'ORDER_REFUND_RECONCILIATION_REQUIRED','Đã hoàn đủ: API xác nhận từ view cũ bị chặn '.$actor['role']);
    }
    check(order_detail($before,$admin)['allowed']['cancel'], 'Đã hoàn đủ vẫn có thể hủy đơn trước giao');
    a_order_cancel(['code'=>$before,'reason'=>'Hoàn đủ rồi'], $admin);
    check((int)one("SELECT COUNT(*) n FROM Refunds WHERE order_id=9951 AND status IN ('PENDING','SUCCESS')")['n']===1,'Hủy đơn đã hoàn đủ không tạo khoản hoàn trùng');

    $after=fixture(9952);
    a_order_confirm(['code'=>$after], $staff);
    check(in_array('PICKED_UP',order_detail($after,$staff)['allowed']['ship'],true), 'Có thể bàn giao trước khi có khoản hoàn');
    createRefund(9952,300000,'review-part-done-one','SUCCESS',$admin);
    check(in_array('PICKED_UP',order_detail($after,$staff)['allowed']['ship'],true), 'Hoàn một phần vẫn có thể bàn giao');
    $pend=createRefund(9952,230000,'review-rest-pending','PENDING',$admin);
    foreach ([$admin,$staff] as $actor) {
        $d=order_detail($after,$actor);
        check(!in_array('PICKED_UP',$d['allowed']['ship'],true)&&!empty($d['allowed']['ship_blocked']), 'Đã/đang hoàn đủ chặn bàn giao '.$actor['role']);
        rejected(fn()=>a_ship_update(['code'=>$after,'status'=>'PICKED_UP','carrier'=>'GHN'],$actor),409,'ORDER_REFUND_RECONCILIATION_REQUIRED','API bàn giao từ view cũ bị chặn '.$actor['role']);
        $_GET=['stage'=>'prepare'];
        $s=array_column(a_shipments($actor)['rows'],null,'order_code')[$after];
        check(!in_array('PICKED_UP',$s['next'],true)&&!empty($s['ship_blocked'])&&!isset($s['refund_committed'])&&!isset($s['payment_amount']), 'Danh sách vận chuyển khớp, không lộ số tiền hoàn '.$actor['role']);
    }
    a_refund_update(['refundId'=>(int)$pend['refund_id'],'status'=>'FAILED'],$admin);
    check(in_array('PICKED_UP',order_detail($after,$staff)['allowed']['ship'],true),'Khoản hoàn thất bại giải phóng quyền bàn giao');
    createRefund(9952,230000,'review-rest-cancelled','CANCELLED',$admin);
    check(in_array('PICKED_UP',order_detail($after,$staff)['allowed']['ship'],true),'Khoản hoàn đã hủy không cản bàn giao');
    createRefund(9952,230000,'review-rest-done','SUCCESS',$admin);
    rejected(fn()=>a_ship_update(['code'=>$after,'status'=>'PICKED_UP','carrier'=>'GHN'],$staff),409,'ORDER_REFUND_RECONCILIATION_REQUIRED','Sau xác nhận, hoàn đủ SUCCESS chặn bàn giao');
    check(one('SELECT order_status FROM Orders WHERE order_id=9952')['order_status']==='PROCESSING'&&!one('SELECT shipment_id FROM Shipments WHERE order_id=9952'),'Không tạo vận đơn hoặc đổi trạng thái khi bị chặn');

    $fullPending=fixture(9953);
    $p=createRefund(9953,530000,'review-pending-before-confirm','PENDING',$admin);
    rejected(fn()=>a_order_confirm(['code'=>$fullPending],$staff),409,'ORDER_REFUND_RECONCILIATION_REQUIRED','Đang chờ hoàn toàn bộ chặn cả xác nhận');
    a_refund_update(['refundId'=>(int)$p['refund_id'],'status'=>'CANCELLED'],$admin);
    check(a_order_confirm(['code'=>$fullPending],$staff)['order']['order_status']==='PROCESSING','Hủy yêu cầu hoàn giải phóng quyền xác nhận');
    $free=fixture(9954,'PENDING',0,'COD','PENDING');
    check(a_order_confirm(['code'=>$free],$staff)['order']['order_status']==='PROCESSING','Đơn miễn phí không bị chặn bởi hoàn đủ');
    check(a_ship_update(['code'=>$free,'status'=>'PICKED_UP','carrier'=>'GHN'],$staff)['order']['order_status']==='SHIPPING','Đơn miễn phí vẫn bàn giao');

    $return=fixture(9955,'DELIVERED',530000);
    query("INSERT INTO Returns (return_id,order_id,reason,status) VALUES (9955,9955,'[DEFECT] Hàng lỗi','REQUESTED')");
    query("INSERT INTO Return_Items (return_item_id,return_id,order_id,order_item_id,quantity,refund_amount) VALUES (9955,9955,9955,9955,1,530000)");
    // Refund issued by return flow, then a failed transfer.
    a_return_approve(['code'=>$return],$admin);
    $orig=one('SELECT * FROM Refunds WHERE return_id=9955'); $source=(int)$orig['refund_id'];
    a_refund_update(['refundId'=>$source,'status'=>'FAILED'],$admin);
    $req=request(9955,200000,'review-linked-retry-one',$source);
    $r=a_refund_create($req,$admin);
    $row=one("SELECT * FROM Refunds WHERE request_key='adm-review-linked-retry-one'");
    $child=(int)$row['refund_id'];
    check((int)$row['return_id']===9955,'Khoản hoàn thay thế có cùng hồ sơ trả hàng');
    check((int)($row['retry_of_refund_id']??0)===$source,'Khoản hoàn thay thế lưu đúng nguồn');
    check($r['returns'][0]['refund_pending']===200000,'Khoản hoàn thay thế xuất hiện chờ hoàn trên hồ sơ');
    check(a_refund_create($req,$admin)['duplicate']===true,'Cùng khóa/nguồn/số tiền là lần gửi lại');
    rejected(fn()=>a_refund_create(array_replace($req,['amount'=>100000]),$admin),409,'REFUND_REQUEST_CONFLICT','Cùng khóa nhưng khác tiền bị từ chối');
    rejected(fn()=>a_refund_create(array_replace($req,['retryRefundId'=>$child]),$admin),409,'REFUND_REQUEST_CONFLICT','Cùng khóa nhưng khác nguồn bị từ chối');
    rejected(fn()=>a_refund_create(request(9953,100000,'review-cross-payment',$source),$admin),409,'REFUND_RETRY_INVALID','Không thể nối khoản hoàn của đơn/thanh toán khác');
    rejected(fn()=>a_refund_create(request(9955,100000,'review-pending-source',$child),$admin),409,'REFUND_RETRY_INVALID','Không thể thử lại khoản còn PENDING');
    a_refund_update(['refundId'=>$child,'status'=>'FAILED'],$admin);
    createRefund(9955,100000,'review-child-retry-success','SUCCESS',$admin,$child);
    check(order_detail($return,$admin)['returns'][0]['refund']===100000,'Thử lại lần hai: khoản đã hoàn ở đúng hồ sơ');
    // A failed child may be retried partially, but cannot be over-replaced.
    rejected(fn()=>a_refund_create(request(9955,100001,'review-child-over-cap',$child),$admin),409,'REFUND_RETRY_LIMIT','Không hoàn vượt phần nguồn thất bại chưa thay thế');
    createRefund(9955,100000,'review-child-retry-rest','SUCCESS',$admin,$child);
    createRefund(9955,330000,'review-root-retry-rest','SUCCESS',$admin,$source);
    $latest=order_detail($return,$admin);
    check($latest['returns'][0]['refund']===530000 && $latest['payments'][0]['refundable']===0,'Hoàn đủ trên hồ sơ và thanh toán sau nhiều lần thử');
    rejected(fn()=>a_refund_create(request(9955,1,'review-no-more-refund',$source),$admin),409,'','Không tạo khoản hoàn vượt tiền đã thu');

    // Lineage-specific cap, independent of the larger paid amount.
    $partial=fixture(9956,'DELIVERED',530000);
    $root=createRefund(9956,70000,'review-small-manual-root','FAILED',$admin);
    $rid=(int)$root['refund_id'];
    $replacement=createRefund(9956,50000,'review-cancelled-replacement','CANCELLED',$admin,$rid);
    $partialDetail=order_detail($partial,$admin);
    $byId=array_column($partialDetail['refunds'],null,'refund_id');
    check($byId[$rid]['retryable']===70000 && $byId[(int)$replacement['refund_id']]['retryable']===50000,
        'Hủy lần thử giải phóng hạn mức của chính nguồn và nguồn cha');
    createRefund(9956,50000,'review-retry-after-cancel','SUCCESS',$admin,(int)$replacement['refund_id']);
    rejected(fn()=>a_refund_create(request(9956,20001,'review-over-root-cap',$rid),$admin),409,'REFUND_RETRY_LIMIT',
        'Khoản thay thế cháu vẫn tiêu hạn mức nguồn gốc dù tiền thanh toán còn dư');
    createRefund(9956,20000,'review-small-root-rest','SUCCESS',$admin,$rid);
    $d=order_detail($partial,$admin);$byId=array_column($d['refunds'],null,'refund_id');
    check($d['payments'][0]['refundable']===460000 && $byId[$rid]['retryable']===0
        && $byId[(int)$replacement['refund_id']]['retryable']===0, 'Không hiển thị thử lại khi đã hết hạn mức riêng, vẫn còn khoản hoàn riêng khác');

    $shipped=fixture(9957,'PROCESSING',530000);
    a_ship_update(['code'=>$shipped,'status'=>'PICKED_UP','carrier'=>'GHN'],$staff);
    createRefund(9957,530000,'review-refunded-in-flight','SUCCESS',$admin);
    // Do not prevent staff from recording actual carrier status after handover.
    a_ship_update(['code'=>$shipped,'status'=>'FAILED','note'=>'Giao thất bại thử'], $staff);
    $d=order_detail($shipped,$staff);
    check(!in_array('IN_TRANSIT',$d['allowed']['ship'],true)&&!empty($d['allowed']['ship_blocked']),
        'Đã hoàn đủ sau bàn giao: ghi nhận giao thất bại nhưng không giao lại');
    rejected(fn()=>a_ship_update(['code'=>$shipped,'status'=>'IN_TRANSIT'],$staff),409,'ORDER_REFUND_RECONCILIATION_REQUIRED','API giao lại bị chặn');
    check(in_array('RETURNED',order_detail($shipped,$admin)['allowed']['ship'],true),'ADMIN vẫn có đường hoàn hàng về kho');
} finally {
    if (preg_match('/^sportzone_fulfill_test_[a-f0-9]{12}$/D',$dbName)) $server->exec("DROP DATABASE IF EXISTS `$dbName`");
}
