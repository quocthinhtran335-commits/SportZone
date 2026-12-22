<?php
// Đặt hàng (checkout).

const CHECKOUT_PENDING_CAP = 5;
const CHECKOUT_UNPAID_ONLINE_CAP = 2;

// Keep checkout_order's existing string result for internal callers.
function checkout_order(array $d,array $u,?bool &$created = null): string {
    $created = false;
    $key=strval_input($d,'key',80,16); if(!preg_match('/^[a-zA-Z0-9_-]+$/',$key)) fail('Mã yêu cầu không hợp lệ.');
    $name=strval_input($d,'name',100); $phone=strval_input($d,'phone',11,9); if(!preg_match('/^[0-9]{9,11}$/',$phone)) fail('Số điện thoại không hợp lệ.');
    $address=strval_input($d,'address',250,10); $note=strval_input($d,'note',300,0); $method=$d['payment']??'';
    if(!in_array($method,['cod','bank','vietqr'],true)) fail('Phương thức thanh toán chưa được hỗ trợ.');
    $expectedFingerprint=$d['expectedCartFingerprint']??null;
    $expectedTotal=$d['expectedTotal']??null;
    $validTotal=(is_int($expectedTotal) || is_string($expectedTotal)) && filter_var($expectedTotal,FILTER_VALIDATE_INT)!==false;
    if (!is_string($expectedFingerprint) || preg_match('/^[a-f0-9]{64}$/iD',$expectedFingerprint)!==1 || !$validTotal) {
        fail('Giỏ hàng hoặc tổng tiền đã thay đổi. Hãy tải lại trang và xác nhận lại.',409,'CART_CHANGED');
    }
    $expectedFingerprint = strtolower($expectedFingerprint);
    $expectedTotal = (int)$expectedTotal;
    // The confirmed cart includes coupon, line identity/quantity, shipping and amounts.
    // Do not consult the current session coupon/cart for an already completed retry.
    $fingerprint = hash('sha256', json_encode([
        'v1', $expectedFingerprint, $expectedTotal, $name, $phone, $address, $note, $method,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    [$orderCode, $created] = transaction(function()use($u,$key,$name,$phone,$address,$note,$method,$expectedFingerprint,$expectedTotal,$fingerprint) {
        global $config;
        lock_user((int)$u['user_id']);
        $existing=one('SELECT order_code,user_id,checkout_request_fingerprint FROM Orders WHERE checkout_key=? FOR UPDATE',[$key]);
        if($existing) {
            if((int)$existing['user_id']!==(int)$u['user_id'] || !is_string($existing['checkout_request_fingerprint'])
                || !hash_equals($existing['checkout_request_fingerprint'],$fingerprint)) {
                fail('Mã yêu cầu đã được sử dụng cho dữ liệu khác hoặc cho một đơn cũ. Hãy kiểm tra mục Đơn hàng trước khi thử lại.',409,'CHECKOUT_REQUEST_CONFLICT');
            }
            return [$existing['order_code'], false];
        }

        // Cùng khóa tài khoản khi tạo đơn; đọc dữ liệu mới nhất, chỉ đến ngưỡng cần kiểm tra.
        // Đơn còn PENDING vẫn giữ hàng cho tới khi hệ thống xử lý hoặc hủy đơn.
        $pending = query("SELECT order_id FROM Orders WHERE user_id=? AND order_status='PENDING'
            ORDER BY created_at DESC LIMIT " . CHECKOUT_PENDING_CAP . ' FOR UPDATE', [$u['user_id']])->fetchAll();
        if (count($pending) >= CHECKOUT_PENDING_CAP) {
            fail('Bạn đang có ' . CHECKOUT_PENDING_CAP . ' đơn chờ xử lý. Hãy kiểm tra mục Đơn hàng trước khi đặt thêm.', 409, 'CHECKOUT_PENDING_LIMIT');
        }
        if ($method !== 'cod') {
            $online = 0;
            foreach ($pending as $row) {
                $last = one('SELECT payment_method,payment_status FROM Payments WHERE order_id=? ORDER BY payment_id DESC LIMIT 1 FOR UPDATE', [$row['order_id']]);
                if ($last && $last['payment_method'] !== 'COD' && $last['payment_status'] === 'PENDING') $online++;
            }
            if ($online >= CHECKOUT_UNPAID_ONLINE_CAP) {
                fail('Bạn đang có ' . CHECKOUT_UNPAID_ONLINE_CAP . ' đơn chuyển khoản/QR chờ thanh toán. Hãy kiểm tra mục Đơn hàng.', 409, 'CHECKOUT_UNPAID_ONLINE_LIMIT');
            }
        }

        if($method==='bank'&&!$config['bank']['enabled']) fail('Phương thức thanh toán chưa được hỗ trợ.');
        if($method==='vietqr'&&!qr_ready()) fail('VietQR chưa được cấu hình đầy đủ. Vui lòng chọn phương thức khác.');
        $rows=query('SELECT variant_id,quantity FROM Cart_Items WHERE user_id=? ORDER BY variant_id FOR UPDATE',[$u['user_id']])->fetchAll();
        if(!$rows) fail('Giỏ hàng đã thay đổi hoặc đang trống. Hãy tải lại trang và xác nhận lại.',409,'CART_CHANGED');
        $size=cart_size($rows);
        if ($size['lines'] > CART_MAX_LINES || $size['units'] > CART_MAX_UNITS) fail(cart_limit_message(), 409, 'CART_LIMIT');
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
        if(!hash_equals($actualFingerprint,$expectedFingerprint)||$expectedTotal!==$t['total']) fail('Giỏ hàng, mã giảm giá hoặc tổng tiền đã thay đổi. Hãy tải lại trang, kiểm tra nội dung và xác nhận lại trước khi đặt hàng.',409,'CART_CHANGED');
        if ($t['total'] > PAYMENT_MAX_VND) {
            fail('Tổng thanh toán vượt giới hạn ' . number_format(PAYMENT_MAX_VND, 0, ',', '.') . 'đ. Vui lòng giảm số lượng hoặc tách đơn.');
        }
        if ($method === 'vietqr' && $t['total'] < 1) fail('Thanh toán QR cần tối thiểu 1đ. Vui lòng chọn COD.');
        if ($method === 'bank' && $t['total'] < 1) fail('Chuyển khoản cần tối thiểu 1đ. Vui lòng chọn COD.');
        $orderCode='SZ-'.gmdate('ymd').'-'.strtoupper(bin2hex(random_bytes(5)));
        query('INSERT INTO Orders (order_code,checkout_key,checkout_request_fingerprint,user_id,coupon_id,coupon_code_snapshot,total_amount,discount_amount,shipping_fee,recipient_name,recipient_phone,shipping_address,customer_note) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',[$orderCode,$key,$fingerprint,$u['user_id'],$t['couponId'],$code?:null,$t['sub'],$t['discount'],$t['shipping'],$name,$phone,$address,$note]);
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
        return [$orderCode, true];
    });
    return $orderCode;
}

// Đặt hàng và trả về mã đơn cùng hình thức thanh toán để giao diện chuyển trang.
function checkout_place(array $d): array {
    throttle('checkout-ip', client_ip(), 60, 15);
    $u=account();
    throttle('checkout-user', 'user:' . (int)$u['user_id'], 10, 15);
    $id=checkout_order($d,$u,$created);
    if ($created) $_SESSION['coupon']='';
    // The request method has been validated against the original confirmation on replays.
    return ['id'=>$id,'payment'=>match($d['payment']) {
        'vietqr' => 'VIETQR',
        'bank' => 'BANK_TRANSFER',
        'cod' => 'COD',
    }];
}
