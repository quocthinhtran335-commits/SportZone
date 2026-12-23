<?php
require_once __DIR__ . '/../core/image-url.php';
require_once __DIR__ . '/../core/cod-status.php';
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
    $rows = query("SELECT o.*, p.payment_method, p.payment_status, p.request_key, p.amount AS payment_amount,
            s.delivered_at AS shipment_delivered_at, r.return_id AS latest_return_id, r.status AS return_status, r.reason, r.admin_note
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
    // Tách khoản hoàn trực tiếp trên đơn và khoản thuộc hồ sơ trả hàng.
    // Vẫn truy vấn theo lô (không thêm SELECT theo từng đơn hoặc hồ sơ).
    $refundRows = query("SELECT f.order_id,f.return_id,
            SUM(CASE WHEN f.status='SUCCESS' THEN f.amount ELSE 0 END) AS done,
            SUM(CASE WHEN f.status='PENDING' THEN f.amount ELSE 0 END) AS pending
        FROM Orders o JOIN Refunds f ON f.order_id = o.order_id
        WHERE o.user_id = ? GROUP BY f.order_id,f.return_id",
        [$userId])->fetchAll();
    $refunds = []; $refundsByReturn = [];
    foreach ($refundRows as $r) {
        $oid = $r['order_id'];
        $refunds[$oid]['done'] = ($refunds[$oid]['done'] ?? 0) + (int)$r['done'];
        $refunds[$oid]['pending'] = ($refunds[$oid]['pending'] ?? 0) + (int)$r['pending'];
        if ($r['return_id'] !== null) $refundsByReturn[$oid][$r['return_id']] = $r;
    }

    $out=[]; $statuses=['PENDING'=>0,'PROCESSING'=>1,'SHIPPING'=>2,'DELIVERED'=>3,'CANCELLED'=>0,'RETURNED'=>3];
    foreach($rows as $o) {
        $codStatus = cod_collection_status([
            'payment_method' => $o['payment_method'], 'payment_status' => $o['payment_status'],
            'amount' => $o['payment_amount'],
        ], $o);
        $orderId = $o['order_id'];
        $paidAmount = $o['payment_status'] === 'SUCCESS' ? (int)$o['payment_amount'] : 0;
        $refunded = (int)($refunds[$orderId]['done'] ?? 0);
        $pendingRefund = (int)($refunds[$orderId]['pending'] ?? 0);
        // Hoàn tiền độc lập với yêu cầu trả hàng, dùng số tiền đã thu thực tế.
        // Đơn còn hoạt động có thể hoàn một phần nhưng không mặc nhiên nợ toàn bộ tiền.
        $refundSummary = [
            'paidAmount'=>$paidAmount, 'refunded'=>$refunded, 'pending'=>$pendingRefund,
            'remaining'=>in_array($o['order_status'], ['CANCELLED','RETURNED'], true)
                ? max(0, $paidAmount - $refunded - $pendingRefund) : 0,
        ];
        $ret = $o['return_status'] === null ? null : [
            'status'=>$o['return_status'], 'reason'=>$o['reason'], 'note'=>$o['admin_note'],
            'refund'=>(int)($refundsByReturn[$orderId][$o['latest_return_id']]['done'] ?? 0),
            'refundPending'=>(int)($refundsByReturn[$orderId][$o['latest_return_id']]['pending'] ?? 0), 'codStatus'=>$codStatus,
        ];
        $deliveredAt = $o['delivered_at'] ?: $o['shipment_delivered_at'];
        $withinReturnWindow = return_within_window($o['order_status'], $deliveredAt);
        $returnEligible = $withinReturnWindow && $o['payment_method'] !== null
            && return_existing_request_error($o['return_status']) === null;
        $items = $itemsByOrder[$orderId] ?? [];
        $out[]=['id'=>$o['order_code'],'user'=>(int)$o['user_id'],'date'=>str_replace(' ','T',$o['created_at']).'Z','deliveredAt'=>$deliveredAt?str_replace(' ','T',$deliveredAt).'Z':null,'returnEligible'=>$returnEligible,'withinReturnWindow'=>$withinReturnWindow,'status'=>$statuses[$o['order_status']],'statusCode'=>$o['order_status'],'cancelled'=>$o['order_status']==='CANCELLED','paid'=>$o['payment_status']==='SUCCESS','payment'=>preg_match('/^(vietqr|payos)-/',$o['request_key']??'')?'vietqr':(['COD'=>'cod','BANK_TRANSFER'=>'bank','VN_PAY'=>'vnpay'][$o['payment_method']]??'bank'),'paymentStatus'=>$o['payment_status'],'codStatus'=>$codStatus,'name'=>$o['recipient_name'],'phone'=>$o['recipient_phone'],'address'=>$o['shipping_address'],'note'=>$o['customer_note'],'coupon'=>$o['coupon_code_snapshot']??'','sub'=>(int)$o['total_amount'],'discount'=>(int)$o['discount_amount'],'shipping'=>(int)$o['shipping_fee'],'total'=>(int)$o['final_amount'],'return'=>$ret,'refundSummary'=>$refundSummary,'items'=>array_map(fn($i)=>['orderItemId'=>(int)$i['order_item_id'],'id'=>$i['slug'],'name'=>$i['product_name_snapshot'],'size'=>$i['size_snapshot'].($i['color_snapshot']==='DEFAULT'?'':' / '.$i['color_snapshot']),'qty'=>(int)$i['quantity'],'price'=>(int)$i['unit_price'],'image'=>product_image_url_or_placeholder($i['image'])],$items)];
    }
    return $out;
}

// Cờ lịch sử và API gửi yêu cầu dùng cùng quy tắc thời hạn và hồ sơ trước đó.
function return_within_window(string $status, ?string $deliveredAt): bool {
    if ($status !== 'DELIVERED' || !$deliveredAt) return false;
    $at = strtotime($deliveredAt . ' UTC');
    return $at !== false && $at + 7 * 86400 >= time();
}

function return_existing_request_error(?string $status): ?array {
    if (in_array($status, ['REQUESTED', 'APPROVED', 'RECEIVED'], true)) {
        return ['Đơn này đang có yêu cầu hoàn hàng chưa hoàn tất.', 422, null];
    }
    if ($status === 'REJECTED') {
        return ['Yêu cầu hoàn hàng của đơn này đã bị từ chối. Vui lòng liên hệ cửa hàng nếu cần kiểm tra lại.', 409, 'RETURN_REQUEST_REJECTED'];
    }
    return null;
}

function return_reasons(): array {
    return ['DEFECT'=>'Hàng lỗi / hư hỏng','NOT_AS_DESCRIBED'=>'Không giống mô tả','WRONG_SIZE'=>'Sai kích thước / không vừa','CHANGED_MIND'=>'Đổi ý, không còn nhu cầu','OTHER'=>'Lý do khác'];
}

function change_order(array $d,array $u): void {
    $code=strval_input($d,'id',40); $action=$d['operation']??'';
    if($action==='advance') fail('Hãy cập nhật đơn hàng và vận đơn từ bảng quản trị.',410,'LEGACY_ORDER_ADVANCE_RETIRED');
    if(!in_array($action,['cancel','return_request'],true)) fail('Thao tác không hợp lệ.');
    $cancelLinks = transaction(function()use($code,$action,$u,$d) {
        $cancelLinks = [];
        lock_user((int)$u['user_id']);
        $o=one('SELECT * FROM Orders WHERE order_code=? FOR UPDATE',[$code]);
        if(!$o||($u['role']!=='ADMIN'&&(int)$o['user_id']!==(int)$u['user_id'])) fail('Không tìm thấy đơn hàng.',404);
        $pays=query('SELECT * FROM Payments WHERE order_id=? ORDER BY payment_id FOR UPDATE',[$o['order_id']])->fetchAll();
        if(!$pays) fail('Đơn chưa có thông tin thanh toán.');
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
            if(!return_within_window($status,$deliveredAt)) fail('Đã quá thời hạn 7 ngày đổi trả kể từ khi giao hàng.');
            $reasons=return_reasons(); $rc=$d['reasonCode']??''; if(!is_string($rc)||!isset($reasons[$rc])) fail('Hãy chọn lý do hoàn hàng.');
            $rn=$d['reasonNote']??'';
            if (!is_string($rn)) fail('Ghi chú không hợp lệ.');
            $rn=mb_substr(trim($rn),0,300);
            $prior=one("SELECT status FROM Returns WHERE order_id=? ORDER BY return_id DESC LIMIT 1 FOR UPDATE",[$o['order_id']]);
            $error = return_existing_request_error($prior['status'] ?? null);
            if ($error !== null) {
                if ($error[2] === null) fail($error[0], $error[1]);
                fail($error[0], $error[1], $error[2]);
            }
            query('INSERT INTO Returns (order_id,reason) VALUES (?,?)',[$o['order_id'],'['.$rc.'] '.$reasons[$rc].($rn!==''?' — '.$rn:'')]);
            $rid=(int)db()->lastInsertId();
            $items=query('SELECT * FROM Order_Items WHERE order_id=?',[$o['order_id']])->fetchAll();
            foreach($items as $i){$amt=max(0,(int)$i['quantity']*(int)$i['unit_price']-(int)$i['discount_amount']); query('INSERT INTO Return_Items (return_id,order_id,order_item_id,quantity,refund_amount) VALUES (?,?,?,?,?)',[$rid,$o['order_id'],$i['order_item_id'],$i['quantity'],$amt]);}
            $note='Khách gửi yêu cầu hoàn hàng: '.$reasons[$rc];
        }
        query('UPDATE Orders SET order_status=? WHERE order_id=?',[$status,$o['order_id']]);
        query('INSERT INTO Order_Tracking (order_id,status_update,note,changed_by) VALUES (?,?,?,?)',[$o['order_id'],$status,$note,$u['user_id']]);
        return $cancelLinks;
    });
    if ($cancelLinks && !db()->inTransaction()) {
        foreach ($cancelLinks as $qr) payos_cancel_link_best_effort($qr);
    }
}
