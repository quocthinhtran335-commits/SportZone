<?php
// Trạng thái cửa hàng trả về cho giao diện.

function state(): array {
    global $config;
    $u=account(false); $cart=cart_rows($u); $code=$_SESSION['coupon']??''; $warning='';
    try { $t=coupon_calc($cart,$code,$u); } catch(RuntimeException $e) { $warning=$e->getMessage(); $_SESSION['coupon']=''; $code=''; $t=coupon_calc($cart,'',$u); }
    $addr=$u?one('SELECT address_line FROM User_Addresses WHERE user_id=? AND is_default=1',[$u['user_id']]):null;
    $reviews = query(
        "SELECT r.*, u.user_id, u.full_name, p.slug
         FROM Reviews r
         JOIN Order_Items oi ON oi.order_item_id = r.order_item_id
         JOIN Orders o ON o.order_id = oi.order_id
         JOIN Users u ON u.user_id = o.user_id
         JOIN Product_Variants v ON v.variant_id = oi.variant_id
         JOIN Products p ON p.product_id = v.product_id
         WHERE r.status = 'APPROVED'
         ORDER BY r.review_id"
    )->fetchAll();
    $wish = $u ? array_column(
        query(
            "SELECT p.slug
             FROM Wishlists w
             JOIN Products p ON p.product_id = w.product_id
             JOIN Categories c ON c.category_id = p.category_id
             WHERE w.user_id = ? AND p.status = 'ACTIVE' AND c.is_active = 1
             ORDER BY w.created_at DESC, p.product_id",
            [$u['user_id']]
        )->fetchAll(),
        'slug'
    ) : [];
    return ['csrf'=>$_SESSION['csrf'],'user'=>$u?['id'=>(int)$u['user_id'],'email'=>$u['email'],'name'=>$u['full_name'],'phone'=>$u['phone']??'','address'=>$addr['address_line']??'','role'=>$u['role'],'emailVerified'=>$u['email_verified_at']!==null]:null,'categories'=>categories(),'products'=>catalog(),'cart'=>$cart,'cartFingerprint'=>cart_fingerprint($cart,$code,$t),'wishlist'=>$wish,'coupon'=>$code,'totals'=>$t,'warning'=>$warning,'orders'=>$u?order_list($u):[],'adminOrders'=>$u&&$u['role']==='ADMIN'?order_list($u,true):[],'contacts'=>$u&&$u['role']==='ADMIN'?query('SELECT * FROM Contact_Messages ORDER BY contact_id DESC LIMIT 100')->fetchAll():[],'reviews'=>array_map(fn($r)=>['product'=>$r['slug'],'user'=>(int)$r['user_id'],'name'=>$r['full_name'],'rating'=>(int)$r['rating'],'text'=>$r['comment'],'date'=>str_replace(' ','T',$r['created_at']).'Z'],$reviews),'bank'=>$config['bank'],'vnpay'=>['enabled'=>vnpay_ready(),'sandbox'=>strpos($config['vnpay']['payment_url'],'https://sandbox.')===0],'vietqr'=>['enabled'=>qr_ready(),'automatic'=>$config['vietqr']['provider']==='payos','bankName'=>$config['vietqr']['bank_name']]];
}
