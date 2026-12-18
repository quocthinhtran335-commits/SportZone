<?php
require_once __DIR__ . '/../core/image-url.php';
require_once __DIR__ . '/../core/order-cancellation.php';
// Danh sách đơn, theo dõi đơn, lý do trả hàng và thao tác đơn của khách.

function order_track(string $code,array $u): array {
    $o=one('SELECT order_id,user_id,order_status,created_at FROM Orders WHERE order_code=?',[$code]);
    if(!$o||((int)$o['user_id']!==(int)$u['user_id']&&$u['role']!=='ADMIN')) fail('Không tìm thấy đơn hàng.',404);
    $ship=one('SELECT * FROM Shipments WHERE order_id=?',[$o['order_id']]);
    $rows=query('SELECT status_update,note,created_at FROM Order_Tracking WHERE order_id=? ORDER BY tracking_id',[$o['order_id']])->fetchAll();
    $iso=fn($v)=>$v?str_replace(' ','T',$v).'Z':null;
    return [
        'id'=>$code,
        'status'=>$o['order_status'],
        'createdAt'=>$iso($o['created_at']),
        'shipment'=>$ship?[
            'status'=>$ship['shipping_status'],
            'carrier'=>$ship['carrier_name'],
            'trackingNumber'=>$ship['tracking_number'],
            'shippedAt'=>$iso($ship['shipped_at']),
            'estimatedDeliveryAt'=>$iso($ship['estimated_delivery_at']),
            'deliveredAt'=>$iso($ship['delivered_at']),
        ]:null,
        'timeline'=>array_map(fn($r)=>[
            'status'=>$r['status_update'],
            'note'=>$r['note'],
            'at'=>$iso($r['created_at']),
        ],$rows),
    ];
}

function order_list(array $u): array {
    // Tách các quan hệ một-nhiều: không nhân dòng hàng khi một đơn có nhiều lần hoàn.
    $userId = $u['user_id'];
    $rows = query("SELECT o.*, p.payment_method, p.payment_status, p.request_key,
            s.delivered_at AS shipment_delivered_at, r.status AS return_status, r.reason, r.admin_note
        FROM Orders o
        LEFT JOIN Shipments s ON s.order_id = o.order_id
        LEFT JOIN (
            SELECT pp.order_id, COALESCE(MAX(CASE WHEN pp.payment_status='SUCCESS' THEN pp.payment_id END),
                                         MAX(pp.payment_id)) AS payment_id
            FROM Orders own JOIN Payments pp ON pp.order_id = own.order_id
            WHERE own.user_id = ? GROUP BY pp.order_id
        ) chosen ON chosen.order_id = o.order_id
        LEFT JOIN Payments p ON p.payment_id = chosen.payment_id
        LEFT JOIN (
            SELECT rr.order_id, MAX(rr.return_id) AS return_id
            FROM Orders own JOIN Returns rr ON rr.order_id = own.order_id
            WHERE own.user_id = ? GROUP BY rr.order_id
        ) latest ON latest.order_id = o.order_id
        LEFT JOIN Returns r ON r.return_id = latest.return_id
        WHERE o.user_id = ? ORDER BY o.order_id", [$userId, $userId, $userId])->fetchAll();
    if (!$rows) return [];

    // Cột đầu tiên (order_id) là khóa nhóm; chỉ đọc dữ liệu của tài khoản hiện tại.
    $itemsByOrder = query("SELECT oi.order_id, oi.order_item_id, oi.product_name_snapshot,
            oi.size_snapshot, oi.color_snapshot, oi.quantity, oi.unit_price, p.slug,
            (SELECT image_url FROM Product_Images i WHERE i.product_id=p.product_id
             ORDER BY is_primary DESC, sort_order, image_id LIMIT 1) AS image
        FROM Orders o
        JOIN Order_Items oi ON oi.order_id = o.order_id
        JOIN Product_Variants v ON v.variant_id = oi.variant_id
        JOIN Products p ON p.product_id = v.product_id
        WHERE o.user_id = ? ORDER BY oi.order_id, oi.order_item_id",
        [$userId])->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_ASSOC);
    $refunds = query("SELECT f.order_id,
            SUM(CASE WHEN f.status='SUCCESS' THEN f.amount ELSE 0 END) AS done,
            SUM(CASE WHEN f.status='PENDING' THEN f.amount ELSE 0 END) AS pending
        FROM Orders o JOIN Refunds f ON f.order_id = o.order_id
        WHERE o.user_id = ? GROUP BY f.order_id",
        [$userId])->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);

    $out=[]; $statuses=['PENDING'=>0,'PROCESSING'=>1,'SHIPPING'=>2,'DELIVERED'=>3,'CANCELLED'=>0,'RETURNED'=>3];
    foreach($rows as $o) {
        $codStatus=null;
        if($o['payment_method']==='COD') {
            if($o['payment_status']==='SUCCESS') $codStatus='COLLECTED';
            elseif(in_array($o['payment_status'],['FAILED','CANCELLED'],true)) $codStatus='NOT_COLLECTED';
            else $codStatus='PENDING_RECONCILIATION';
        }
        $orderId = $o['order_id'];
        $ret = $o['return_status'] === null ? null : [
            'status'=>$o['return_status'], 'reason'=>$o['reason'], 'note'=>$o['admin_note'],
            'refund'=>(int)($refunds[$orderId]['done'] ?? 0),
            'refundPending'=>(int)($refunds[$orderId]['pending'] ?? 0), 'codStatus'=>$codStatus,
        ];
        $deliveredAt = $o['delivered_at'] ?: $o['shipment_delivered_at'];
        $returnEligible=$o['order_status']==='DELIVERED' && $deliveredAt!==null && strtotime($deliveredAt.' UTC')+7*86400>=time();
        $items = $itemsByOrder[$orderId] ?? [];
        $out[]=['id'=>$o['order_code'],'user'=>(int)$o['user_id'],'date'=>str_replace(' ','T',$o['created_at']).'Z','deliveredAt'=>$deliveredAt?str_replace(' ','T',$deliveredAt).'Z':null,'returnEligible'=>$returnEligible,'status'=>$statuses[$o['order_status']],'statusCode'=>$o['order_status'],'cancelled'=>$o['order_status']==='CANCELLED','paid'=>$o['payment_status']==='SUCCESS','payment'=>preg_match('/^(vietqr|payos)-/',$o['request_key']??'')?'vietqr':(['COD'=>'cod','BANK_TRANSFER'=>'bank','VN_PAY'=>'vnpay'][$o['payment_method']]??'bank'),'paymentStatus'=>$o['payment_status'],'codStatus'=>$codStatus,'name'=>$o['recipient_name'],'phone'=>$o['recipient_phone'],'address'=>$o['shipping_address'],'note'=>$o['customer_note'],'coupon'=>$o['coupon_code_snapshot']??'','sub'=>(int)$o['total_amount'],'discount'=>(int)$o['discount_amount'],'shipping'=>(int)$o['shipping_fee'],'total'=>(int)$o['final_amount'],'return'=>$ret,'items'=>array_map(fn($i)=>['orderItemId'=>(int)$i['order_item_id'],'id'=>$i['slug'],'name'=>$i['product_name_snapshot'],'size'=>$i['size_snapshot'].($i['color_snapshot']==='DEFAULT'?'':' / '.$i['color_snapshot']),'qty'=>(int)$i['quantity'],'price'=>(int)$i['unit_price'],'image'=>product_image_url_or_placeholder($i['image'])],$items)];
    }
    return $out;
}

function return_reasons(): array {
    return ['DEFECT'=>'Hàng lỗi / hư hỏng','NOT_AS_DESCRIBED'=>'Không giống mô tả','WRONG_SIZE'=>'Sai kích thước / không vừa','CHANGED_MIND'=>'Đổi ý, không còn nhu cầu','OTHER'=>'Lý do khác'];
}

function change_order(array $d,array $u): void {
    $code=strval_input($d,'id',40); $action=$d['operation']??'';
    if(!in_array($action,['cancel','advance','return_request'],true)) fail('Thao tác không hợp lệ.');
    $cancelLinks = transaction(function()use($code,$action,$u,$d) {
        $cancelLinks = [];
        lock_user((int)$u['user_id']);
        $o=one('SELECT * FROM Orders WHERE order_code=? FOR UPDATE',[$code]);
        if(!$o||($u['role']!=='ADMIN'&&(int)$o['user_id']!==(int)$u['user_id'])) fail('Không tìm thấy đơn hàng.',404);
        $pays=query('SELECT * FROM Payments WHERE order_id=? ORDER BY payment_id FOR UPDATE',[$o['order_id']])->fetchAll();
        if(!$pays) fail('Đơn chưa có thông tin thanh toán.');
        $p=null;
        foreach($pays as $x) { if($x['payment_status']==='SUCCESS'){ $p=$x; break; } $p=$x; }
        if($action!=='cancel'&&$action!=='return_request'&&$u['role']!=='ADMIN') fail('Chỉ quản trị viên được xác nhận đơn và thanh toán.',403);
        if(in_array($o['order_status'],['CANCELLED','RETURNED'],true)) fail('Đơn không còn được xử lý.');
        $status=$o['order_status']; $note='';
        if($action==='cancel') {
            if(!in_array($status,['PENDING','PROCESSING'],true)) fail('Chỉ hủy đơn trước khi giao.');
            foreach($pays as $x) {
                if($x['payment_status']==='SUCCESS') fail('Đơn đã thu tiền: liên hệ cửa hàng để hoàn tiền trước khi hủy.');
            }
            $ship=one('SELECT * FROM Shipments WHERE order_id=? FOR UPDATE',[$o['order_id']]);
            if($ship && !in_array($ship['shipping_status'],['PENDING','CANCELLED'],true)) fail('Vận đơn đã được bàn giao cho đơn vị vận chuyển, không thể tự hủy.');
            if($ship && $ship['shipping_status']==='PENDING') {
                query("UPDATE Shipments SET shipping_status='CANCELLED' WHERE shipment_id=?",[$ship['shipment_id']]);
            }
            foreach ($pays as $x) {
                if ($x['payment_status'] !== 'PENDING' || $x['payment_method'] !== 'BANK_TRANSFER') continue;
                $qr = one("SELECT payment_id,provider,payment_link_id,provider_order_code FROM QR_Payments WHERE payment_id=? AND provider='PAYOS' FOR UPDATE", [$x['payment_id']]);
                if ($qr) $cancelLinks[] = $qr;
            }
            $resources=lock_cancel_resources_in_tx($o);
            restore_cancel_resources_in_tx($o,$resources,(int)$u['user_id']);
            query("UPDATE Payments SET payment_status='CANCELLED' WHERE order_id=? AND payment_status='PENDING'",[$o['order_id']]);
            query('UPDATE Orders SET cancelled_at=UTC_TIMESTAMP(),cancel_reason=? WHERE order_id=?',['Hủy theo yêu cầu',$o['order_id']]);
            $status='CANCELLED';
            $note=$ship && $ship['shipping_status']==='PENDING'?'Hủy đơn, hủy vận đơn chờ lấy hàng và hoàn kho':'Hủy đơn và hoàn kho';
        } elseif($action==='return_request') {
            if($status!=='DELIVERED') fail('Chỉ gửi yêu cầu hoàn hàng cho đơn đã giao.');
            $deliveredAt=$o['delivered_at']?:(one('SELECT delivered_at FROM Shipments WHERE order_id=?',[$o['order_id']])['delivered_at']??null);
            if(!$deliveredAt) fail('Đơn hàng chưa có ngày giao để kiểm tra thời hạn đổi trả. Vui lòng liên hệ cửa hàng để kiểm tra và hỗ trợ.');
            if(strtotime($deliveredAt.' UTC')+7*86400<time()) fail('Đã quá thời hạn 7 ngày đổi trả kể từ khi giao hàng.');
            $reasons=return_reasons(); $rc=$d['reasonCode']??''; if(!is_string($rc)||!isset($reasons[$rc])) fail('Hãy chọn lý do hoàn hàng.');
            $rn=trim((string)($d['reasonNote']??'')); if(mb_strlen($rn)>300) $rn=mb_substr($rn,0,300);
            if(one("SELECT return_id FROM Returns WHERE order_id=? AND status IN ('REQUESTED','APPROVED','RECEIVED')",[$o['order_id']])) fail('Đơn này đang có yêu cầu hoàn hàng chưa hoàn tất.');
            query('INSERT INTO Returns (order_id,reason) VALUES (?,?)',[$o['order_id'],'['.$rc.'] '.$reasons[$rc].($rn!==''?' — '.$rn:'')]);
            $rid=(int)db()->lastInsertId();
            $items=query('SELECT * FROM Order_Items WHERE order_id=?',[$o['order_id']])->fetchAll();
            foreach($items as $i){$amt=max(0,(int)$i['quantity']*(int)$i['unit_price']-(int)$i['discount_amount']); query('INSERT INTO Return_Items (return_id,order_id,order_item_id,quantity,refund_amount) VALUES (?,?,?,?,?)',[$rid,$o['order_id'],$i['order_item_id'],$i['quantity'],$amt]);}
            $note='Khách gửi yêu cầu hoàn hàng: '.$reasons[$rc];
        } else {
            $next=['PENDING'=>'PROCESSING','PROCESSING'=>'SHIPPING','SHIPPING'=>'DELIVERED'];
            if(!isset($next[$status])) fail('Đơn đã hoàn tất.');
            if($p['payment_method']!=='COD'&&$p['payment_status']!=='SUCCESS') fail('Cần xác nhận đã nhận chuyển khoản trước khi xử lý.');
            $status=$next[$status]; $note='Quản trị viên cập nhật trạng thái';
            query("UPDATE Coupon_Usage SET status='USED' WHERE order_id=? AND status='RESERVED'",[$o['order_id']]);
            if($status==='DELIVERED') {
                $ship = one('SELECT shipment_id,shipping_status,delivered_at FROM Shipments WHERE order_id=? FOR UPDATE', [$o['order_id']]);
                if ($ship && in_array($ship['shipping_status'], ['RETURNED', 'CANCELLED'], true)) {
                    fail('Vận đơn đã hủy hoặc đã hoàn. Vui lòng kiểm tra vận chuyển trước khi xác nhận đã giao.', 409);
                }
                $delivered = $ship['delivered_at'] ?? one('SELECT UTC_TIMESTAMP() AS delivered_at')['delivered_at'];
                if ($ship) {
                    query("UPDATE Shipments SET shipping_status='DELIVERED',delivered_at=? WHERE shipment_id=?", [$delivered, $ship['shipment_id']]);
                } else {
                    // Luồng cũ có thể đã chuyển sang SHIPPING mà chưa nhập hãng vận chuyển.
                    query("INSERT INTO Shipments (order_id,carrier_name,shipping_status,delivered_at) VALUES (?,?,'DELIVERED',?)",
                        [$o['order_id'], 'Không ghi nhận', $delivered]);
                }
                query('UPDATE Orders SET delivered_at=? WHERE order_id=?', [$delivered, $o['order_id']]);
            }
        }
        query('UPDATE Orders SET order_status=? WHERE order_id=?',[$status,$o['order_id']]);
        query('INSERT INTO Order_Tracking (order_id,status_update,note,changed_by) VALUES (?,?,?,?)',[$o['order_id'],$status,$note,$u['user_id']]);
        return $cancelLinks;
    });
    if ($cancelLinks && !db()->inTransaction()) {
        foreach ($cancelLinks as $qr) payos_cancel_link_best_effort($qr);
    }
}
