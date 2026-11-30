<?php
// Đặt hàng (checkout).

function checkout_order(array $d,array $u): string {
    global $config;
    $key=strval_input($d,'key',80,16); if(!preg_match('/^[a-zA-Z0-9_-]+$/',$key)) fail('Mã yêu cầu không hợp lệ.');
    $name=strval_input($d,'name',100); $phone=strval_input($d,'phone',11,9); if(!preg_match('/^[0-9]{9,11}$/',$phone)) fail('Số điện thoại không hợp lệ.');
    $address=strval_input($d,'address',250,10); $note=strval_input($d,'note',300,0); $method=$d['payment']??'';
    if(!in_array($method,['cod','bank','vietqr'],true)||($method==='bank'&&!$config['bank']['enabled'])) fail('Phương thức thanh toán chưa được hỗ trợ.');
    if($method==='vietqr'&&!qr_ready()) fail('VietQR chưa được cấu hình đầy đủ. Vui lòng chọn phương thức khác.');
    return transaction(function()use($d,$u,$key,$name,$phone,$address,$note,$method) {
        lock_user((int)$u['user_id']);
        $existing=one('SELECT order_code,user_id FROM Orders WHERE checkout_key=?',[$key]);
        if($existing) { if((int)$existing['user_id']!==(int)$u['user_id']) fail('Mã yêu cầu đã được sử dụng.',409); return $existing['order_code']; }
        $rows=query('SELECT variant_id,quantity FROM Cart_Items WHERE user_id=? ORDER BY variant_id FOR UPDATE',[$u['user_id']])->fetchAll();
        if(!$rows) fail('Giỏ hàng đang trống.'); $items=[];
        foreach($rows as $r) {
            $v=one('SELECT v.*,p.name,p.status,c.is_active AS category_active FROM Product_Variants v JOIN Products p ON p.product_id=v.product_id JOIN Categories c ON c.category_id=p.category_id WHERE v.variant_id=? FOR UPDATE',[$r['variant_id']]);
            $qty=(int)$r['quantity'];
            if(!$v||!$v['is_active']||!$v['category_active']||$v['status']!=='ACTIVE'||$qty<1||$qty>10||$qty>(int)$v['stock_quantity']) fail('Sản phẩm hết hàng hoặc không còn bán. Vui lòng kiểm tra giỏ.');
            $items[]=array_merge($v,['qty'=>$qty,'price'=>(int)$v['price']]);
        }
        $code=$_SESSION['coupon']??''; $t=coupon_calc($items,$code,$u,true);
        // Khách phải xác nhận lại nếu giá/coupon thay đổi kể từ lúc xem giỏ.
        if(!isset($d['expectedTotal']) || (int)$d['expectedTotal']!==$t['total']) fail('Tổng tiền đã thay đổi. Tải lại trang và kiểm tra trước khi đặt hàng.',409);
        if($method==='vietqr'&&($t['total']<1||$t['total']>2000000000)) fail('Số tiền ngoài phạm vi thanh toán QR của cửa hàng. Vui lòng chọn COD.');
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
        global $config;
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
    $u=account(); $id=checkout_order($d,$u); $_SESSION['coupon']='';
    $saved=one('SELECT p.payment_method,p.request_key FROM Payments p JOIN Orders o ON o.order_id=p.order_id WHERE o.order_code=? ORDER BY p.payment_id DESC LIMIT 1',[$id]);
    $qr=preg_match('/^(vietqr|payos)-/',$saved['request_key'])===1;
    return ['id'=>$id,'payment'=>$qr?'VIETQR':$saved['payment_method']];
}