<?php
// Tính giảm giá theo mã giảm giá.

// Chỉ lỗi điều kiện ưu đãi được phép xóa mã và yêu cầu xác nhận lại.
class CouponUnavailable extends ApiError {}

function coupon_calc(array $items,string $code,?array $u,bool $lock=false): array {
    $sub=0;
    foreach ($items as $r) {
        // Dòng không mua được vẫn hiện để sửa/xóa nhưng không làm tăng ưu đãi.
        if (cart_can_buy($r, (int)$r['qty'])) $sub += $r['price'] * $r['qty'];
    }
    $shipping=$sub===0||$sub>=1000000?0:30000; $discount=0; $c=null;
    if($code!=='') {
        $forUpdate=$lock?' FOR UPDATE':'';
        $c=one('SELECT * FROM Coupons WHERE code=?'.$forUpdate,[$code]);
        if(!$c || !$c['is_active'] || strtotime($c['starts_at'].' UTC')>time() || strtotime($c['expiry_date'].' UTC')<=time()) throw new CouponUnavailable('Mã giảm giá không hợp lệ hoặc đã hết hạn.');
        if($sub<(int)$c['min_order_value']) throw new CouponUnavailable('Đơn hàng chưa đạt giá trị tối thiểu của mã giảm giá.');
        $usage=one("SELECT COUNT(*) AS n FROM Coupon_Usage WHERE coupon_id=? AND status IN ('RESERVED','USED')".$forUpdate,[$c['coupon_id']]);
        if($c['usage_limit']!==null && (int)$usage['n']>=(int)$c['usage_limit']) throw new CouponUnavailable('Mã giảm giá đã hết lượt sử dụng.',$lock?409:422);
        if($u) {
            $used=one("SELECT COUNT(*) AS n FROM Coupon_Usage WHERE coupon_id=? AND user_id=? AND status IN ('RESERVED','USED')".$forUpdate,[$c['coupon_id'],$u['user_id']]);
            if((int)$used['n']>=(int)$c['per_user_limit']) throw new CouponUnavailable('Bạn đã dùng hết lượt của mã giảm giá này.',$lock?409:422);
        }
        if($c['discount_type']==='FREE_SHIPPING') {
            if ($shipping === 0) throw new CouponUnavailable('Đơn hàng đã được miễn phí vận chuyển, không cần áp dụng mã này.', $lock ? 409 : 422);
            $shipping=0;
        }
        else { $discount=$c['discount_type']==='PERCENT'?(int)round($sub*(float)$c['discount_value']/100):(int)$c['discount_value']; if($c['max_discount_amount']!==null) $discount=min($discount,(int)$c['max_discount_amount']); $discount=min($discount,$sub); }
    }
    return ['sub'=>$sub,'discount'=>$discount,'shipping'=>$shipping,'total'=>$sub-$discount+$shipping,'couponId'=>$c['coupon_id']??null];
}

function coupon_apply(array $d): void {
    throttle('coupon-ip', client_ip(), 60, 15);
    $u=account(false);
    if ($u) {
        $actor = 'user:' . (int)$u['user_id'];
    } else {
        $_SESSION['coupon_guest_token'] ??= bin2hex(random_bytes(32));
        $actor = 'guest:' . $_SESSION['coupon_guest_token'];
    }
    throttle('coupon-actor', $actor, 20, 15);
    global $config;
    $code=strtoupper(strval_input($d,'code',50,0));
    try {
        coupon_calc(cart_rows($u),$code,$u);
    } catch (CouponUnavailable $e) {
        $public = array_map(static fn($v): string => strtoupper(trim($v)), explode(',', (string)($config['public_coupon_codes']??'')));
        // Chỉ tiết lộ lý do cụ thể cho mã đã công khai của cửa hàng.
        if (!in_array($code,$public,true)) throw new CouponUnavailable('Không thể áp dụng mã giảm giá này cho giỏ hàng.');
        throw $e;
    }
    $_SESSION['coupon']=$code;
}
