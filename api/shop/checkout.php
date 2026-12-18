<?php
// Đặt hàng (checkout).

const CHECKOUT_PENDING_CAP = 5;

function checkout_order(array $d,array $u): string {
    $key=strval_input($d,'key',80,16); if(!preg_match('/^[a-zA-Z0-9_-]+$/',$key)) fail('Mã yêu cầu không hợp lệ.');
    return transaction(function()use($d,$u,$key) {
        global $config;
        lock_user((int)$u['user_id']);
        $existing=one('SELECT order_code,user_id FROM Orders WHERE checkout_key=? FOR UPDATE',[$key]);
        if($existing) { if((int)$existing['user_id']!==(int)$u['user_id']) fail('Mã yêu cầu đã được sử dụng.',409); return $existing['order_code']; }

        // Cùng khóa tài khoản khi tạo đơn; đọc dữ liệu mới nhất, chỉ đến ngưỡng cần kiểm tra.
        // Đơn còn PENDING vẫn giữ hàng cho tới khi hệ thống xử lý hoặc hủy đơn.
        $pending = query("SELECT order_id FROM Orders WHERE user_id=? AND order_status='PENDING'
            ORDER BY created_at DESC LIMIT " . CHECKOUT_PENDING_CAP . ' FOR UPDATE', [$u['user_id']])->fetchAll();
        if (count($pending) >= CHECKOUT_PENDING_CAP) {
            fail('Bạn đang có ' . CHECKOUT_PENDING_CAP . ' đơn chờ xử lý. Hãy kiểm tra mục Đơn hàng trước khi đặt thêm.', 409, 'CHECKOUT_PENDING_LIMIT');
        }

        $name=strval_input($d,'name',100); $phone=strval_input($d,'phone',11,9); if(!preg_match('/^[0-9]{9,11}$/',$phone)) fail('Số điện thoại không hợp lệ.');
        $address=strval_input($d,'address',250,10); $note=strval_input($d,'note',300,0); $method=$d['payment']??'';
        if(!in_array($method,['cod','bank','vietqr'],true)||($method==='bank'&&!$config['bank']['enabled'])) fail('Phương thức thanh toán chưa được hỗ trợ.');
        if($method==='vietqr'&&!qr_ready()) fail('VietQR chưa được cấu hình đầy đủ. Vui lòng chọn phương thức khác.');
        $rows=query('SELECT variant_id,quantity FROM Cart_Items WHERE user_id=? ORDER BY variant_id FOR UPDATE',[$u['user_id']])->fetchAll();
        if(!$rows) fail('Giỏ hàng đã thay đổi hoặc đang trống. Hãy tải lại trang và xác nhận lại.',409,'CART_CHANGED');
        $items=[];
        foreach($rows as $r) {
            $v=one('SELECT v.*,p.name,p.status,c.is_active AS category_active FROM Product_Variants v JOIN Products p ON p.product_id=v.product_id JOIN Categories c ON c.category_id=p.category_id WHERE v.variant_id=? FOR UPDATE',[$r['variant_id']]);
            $qty=(int)$r['quantity'];
            if(!$v || !cart_can_buy($v, $qty)) fail('Sản phẩm hết hàng hoặc không còn bán. Vui lòng kiểm tra giỏ.',409,'CART_CHANGED');
            $items[]=array_merge($v,['qty'=>$qty,'price'=>(int)$v['price']]);
        }
        $code=$_SESSION['coupon']??'';
        try {
            $t=coupon_calc($items,$code,$u,true);
        } catch (CouponUnavailable $e) {
            $_SESSION['coupon']='';
            fail($e->getMessage(), 409, 'CART_CHANGED');
        }
        $actualFingerprint=cart_fingerprint($items,$code,$t);
        $expectedFingerprint=$d['expectedCartFingerprint']??null;
        $expectedTotal=$d['expectedTotal']??null;
        $fingerprintOk=is_string($expectedFingerprint)&&preg_match('/^[a-f0-9]{64}$/i',$expectedFingerprint)===1&&hash_equals($actualFingerprint,strtolower($expectedFingerprint));
        $totalOk=filter_var($expectedTotal,FILTER_VALIDATE_INT)!==false&&(int)$expectedTotal===$t['total'];
        if(!$fingerprintOk||!$totalOk) fail('Giỏ hàng, mã giảm giá hoặc tổng tiền đã thay đổi. Hãy tải lại trang, kiểm tra nội dung và xác nhận lại trước khi đặt hàng.',409,'CART_CHANGED');
        if ($t['total'] > PAYMENT_MAX_VND) {
            fail('Tổng thanh toán vượt giới hạn ' . number_format(PAYMENT_MAX_VND, 0, ',', '.') . 'đ. Vui lòng giảm số lượng hoặc tách đơn.');
        }
        if ($method === 'vietqr' && $t['total'] < 1) fail('Thanh toán QR cần tối thiểu 1đ. Vui lòng chọn COD.');
        if ($method === 'bank' && $t['total'] < 1) fail('Chuyển khoản cần tối thiểu 1đ. Vui lòng chọn COD.');
        $orderCode='SZ-'.gmdate('ymd').'-'.strtoupper(bin2hex(random_bytes(5)));
        query('INSERT INTO Orders (order_code,checkout_key,user_id,coupon_id,coupon_code_snapshot,total_amount,discount_amount,shipping_fee,recipient_name,recipient_phone,shipping_address,customer_note) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',[$orderCode,$key,$u['user_id'],$t['couponId'],$code?:null,$t['sub'],$t['discount'],$t['shipping'],$name,$phone,$address,$note]);
        $oid=(int)db()->lastInsertId();
        $discounts=[]; $remaining=$t['discount'];
        foreach($items as $i=>$v) {
            $gross=$v['price']*$v['qty'];
            $share=$t['sub']>0?(int)floor($t['discount']*$gross/$t['sub']):0;
            $share=max(0,min($gross,$share,$remaining));
            $discounts[$i]=$share;
            $remaining-=$share;
        }
        if($remaining>0) {
            foreach($items as $i=>$v) {
                $headroom=($v['price']*$v['qty'])-$discounts[$i];
                if($headroom<=0) continue;
                $add=min($headroom,$remaining);
                $discounts[$i]+=$add;
                $remaining-=$add;
                if($remaining===0) break;
            }
        }
        foreach($items as $i=>$v) {
            $discount=$discounts[$i];
            query('INSERT INTO Order_Items (order_id,variant_id,product_name_snapshot,sku_snapshot,size_snapshot,color_snapshot,quantity,unit_price,discount_amount) VALUES (?,?,?,?,?,?,?,?,?)',[$oid,$v['variant_id'],$v['name'],$v['sku'],$v['size'],$v['color'],$v['qty'],$v['price'],$discount]); $iid=(int)db()->lastInsertId();
            $changed=query('UPDATE Product_Variants SET stock_quantity=stock_quantity-? WHERE variant_id=? AND stock_quantity>=?',[$v['qty'],$v['variant_id'],$v['qty']]); if($changed->rowCount()!==1) fail('Không đủ tồn kho.',409);
            query("INSERT INTO Inventory_Movements (variant_id,order_item_id,movement_type,quantity_change,event_key,created_by) VALUES (?,?,'SALE',?,?,?)",[$v['variant_id'],$iid,-$v['qty'],'sale-'.$iid,$u['user_id']]);
        }
        if($t['couponId']) query("INSERT INTO Coupon_Usage (coupon_id,user_id,order_id,status) VALUES (?,?,?,'RESERVED')",[$t['couponId'],$u['user_id'],$oid]);
        $payKey=$method==='vietqr'?($config['vietqr']['provider']==='payos'?'payos-':'vietqr-').$key:'payment-'.$key;
        query("INSERT INTO Payments (order_id,request_key,payment_method,amount) VALUES (?,?,?,?)",[$oid,$payKey,$method==='cod'?'COD':'BANK_TRANSFER',$t['total']]);
        if($method==='vietqr') qr_snapshot((int)db()->lastInsertId(),$orderCode);
        query("INSERT INTO Order_Tracking (order_id,status_update,note,changed_by) VALUES (?,'PENDING','Khách tạo đơn',?)",[$oid,$u['user_id']]);
        query('DELETE FROM Cart_Items WHERE user_id=?',[$u['user_id']]);
        return $orderCode;
    });
}

// Đặt hàng và trả về mã đơn cùng hình thức thanh toán để giao diện chuyển trang.
function checkout_place(array $d): array {
    throttle('checkout-ip', client_ip(), 60, 15);
    $u=account();
    throttle('checkout-user', 'user:' . (int)$u['user_id'], 10, 15);
    $id=checkout_order($d,$u); $_SESSION['coupon']='';
    $saved=one('SELECT p.payment_method,p.request_key FROM Payments p JOIN Orders o ON o.order_id=p.order_id WHERE o.order_code=? ORDER BY p.payment_id DESC LIMIT 1',[$id]);
    $qr=preg_match('/^(vietqr|payos)-/',$saved['request_key'])===1;
    return ['id'=>$id,'payment'=>$qr?'VIETQR':$saved['payment_method']];
}
