<?php
// Trạng thái cửa hàng trả về cho giao diện.

function state(bool $consumeMergeWarning = true): array {
    global $config;
    $u=account(false); $cart=cart_rows($u); $code=$_SESSION['coupon']??''; $warning=$u ? ($_SESSION['cart_merge_warning'] ?? '') : '';
    if ($consumeMergeWarning) unset($_SESSION['cart_merge_warning']);
    try {
        $t=coupon_calc($cart,$code,$u);
    } catch (CouponUnavailable $e) {
        $warning=trim($warning . ' ' . $e->getMessage());
        $_SESSION['coupon']='';
        $code='';
        $t=coupon_calc($cart,'',$u);
    }
    $addr=$u?one('SELECT address_line FROM User_Addresses WHERE user_id=? AND is_default=1',[$u['user_id']]):null;
    $reviews = query(
        "SELECT r.rating, r.comment, r.created_at, o.user_id=? AS is_mine, u.full_name, p.slug
         FROM Reviews r
         JOIN Order_Items oi ON oi.order_item_id = r.order_item_id
         JOIN Orders o ON o.order_id = oi.order_id
         JOIN Users u ON u.user_id = o.user_id
         JOIN Product_Variants v ON v.variant_id = oi.variant_id
         JOIN Products p ON p.product_id = v.product_id
         WHERE r.status = 'APPROVED'
         ORDER BY r.review_id", [$u['user_id'] ?? null]
    )->fetchAll();
    // Giữ các dòng đã lưu của chính tài khoản, kể cả khi sản phẩm không còn
    // trong danh mục. Chỉ cần tên/mã để khách nhận biết và gỡ, không công bố
    // giá, tồn kho hay ảnh của hàng ẩn.
    $wishItems = $u ? query(
        "SELECT p.slug AS id,p.name
         FROM Wishlists w JOIN Products p ON p.product_id=w.product_id
         WHERE w.user_id=? ORDER BY w.created_at DESC,p.product_id",
        [$u['user_id']]
    )->fetchAll() : [];
    $wish = array_column($wishItems, 'id');
    return ['publicOffers'=>public_offers($u),
        'cartLimit'=>['lines'=>CART_MAX_LINES,'units'=>CART_MAX_UNITS],
        'checkoutDraftScope'=>$u ? hash('sha256', 'sportzone-checkout-draft-v1:' . (int)$u['user_id'] . ':' . $_SESSION['csrf']) : null,
        'csrf'=>$_SESSION['csrf'],'user'=>$u?['id'=>(int)$u['user_id'],'email'=>$u['email'],'name'=>$u['full_name'],'phone'=>$u['phone']??'','address'=>$addr['address_line']??'','role'=>$u['role'],'emailVerified'=>$u['email_verified_at']!==null]:null,'categories'=>categories(),'products'=>catalog(),'cart'=>$cart,'cartFingerprint'=>cart_fingerprint($cart,$code,$t),'wishlist'=>$wish,'wishlistItems'=>$wishItems,'coupon'=>$code,'totals'=>$t,'warning'=>$warning,'orders'=>$u?order_list($u):[],'reviews'=>array_map(fn($r)=>['product'=>$r['slug'],'isMine'=>(bool)$r['is_mine'],'name'=>$r['full_name'],'rating'=>(int)$r['rating'],'text'=>$r['comment'],'date'=>str_replace(' ','T',$r['created_at']).'Z'],$reviews),'bank'=>$config['bank'],'vnpay'=>['enabled'=>vnpay_ready(),'sandbox'=>strpos($config['vnpay']['payment_url'],'https://sandbox.')===0],'vietqr'=>['enabled'=>qr_ready(),'automatic'=>$config['vietqr']['provider']==='payos','bankName'=>$config['vietqr']['bank_name']]];
}

// Không công bố mã riêng của khách. coupon_calc vẫn xét điều kiện đơn hàng khi áp mã.
function public_offers(?array $user): array {
    global $config;
    $codes = array_values(array_unique(array_filter(array_map('trim', explode(',', (string)($config['public_coupon_codes'] ?? ''))))));
    if (!$codes) return [];
    $marks = implode(',', array_fill(0, count($codes), '?'));
    $rows = query("SELECT c.code,c.discount_type,c.discount_value,c.min_order_value,c.max_discount_amount,c.expiry_date
        FROM Coupons c
        WHERE c.code IN ($marks) AND c.is_active=1 AND c.starts_at<=UTC_TIMESTAMP() AND c.expiry_date>UTC_TIMESTAMP()
          AND (c.usage_limit IS NULL OR c.usage_limit > (SELECT COUNT(*) FROM Coupon_Usage u
            WHERE u.coupon_id=c.coupon_id AND u.status IN ('RESERVED','USED')))
          AND c.per_user_limit > (SELECT COUNT(*) FROM Coupon_Usage u
            WHERE u.coupon_id=c.coupon_id AND u.status IN ('RESERVED','USED') AND u.user_id=?)",
        [...$codes, $user['user_id'] ?? null])->fetchAll();
    $byCode = array_column($rows, null, 'code');
    $money = static fn($amount) => number_format((int)$amount, 0, ',', '.').'đ';
    $offers = [];
    foreach ($codes as $code) {
        if (!isset($byCode[$code])) continue;
        $c = $byCode[$code];
        $benefit = match ($c['discount_type']) {
            'PERCENT' => 'Giảm '.str_replace('.', ',', (string)(float)$c['discount_value']).'%',
            'FIXED' => 'Giảm '.$money($c['discount_value']),
            'FREE_SHIPPING' => 'Miễn phí vận chuyển',
        };
        $terms = [];
        if ($c['max_discount_amount'] !== null && $c['discount_type'] !== 'FREE_SHIPPING') {
            $terms[] = 'Tối đa '.$money($c['max_discount_amount']);
        }
        if ($c['min_order_value'] > 0) $terms[] = 'Đơn từ '.$money($c['min_order_value']);
        $offers[] = ['code'=>$code, 'benefit'=>$benefit, 'terms'=>implode(' · ', $terms),
            'expiresAt'=>str_replace(' ', 'T', $c['expiry_date']).'Z'];
    }
    return $offers;
}
