<?php
// Tài khoản khách: đăng ký, đăng nhập, hồ sơ, đánh giá sản phẩm và liên hệ.
// Mỗi hàm nhận dữ liệu JSON đã giải mã ($d) từ api/index.php.

function account_signup(array $d): array {
    $email=strtolower(strval_input($d,'email',254));
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)) fail('Email không hợp lệ.');
    $password=$d['password']??''; if(!is_string($password)||strlen($password)<8||strlen($password)>72) fail('Mật khẩu phải có 8–72 byte.');
    $name=strval_input($d,'name',100);
    if($password!==($d['confirm']??null)) fail('Hai mật khẩu chưa khớp.');
    throttle('signup-ip',client_ip(),20);
    throttle('signup-email',$email,5);
    $result = auth_signup($email,$password,$name);
    return [
        'verifySent' => array_key_exists('mailFailed', $result)
            ? !$result['mailFailed']
            : (bool)($result['sent'] ?? false),
        'email' => $email,
    ];
}

function account_login(array $d): void {
    $email=strtolower(strval_input($d,'email',254));
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)) fail('Email không hợp lệ.');
    $password=$d['password']??''; if(!is_string($password)||strlen($password)<8||strlen($password)>72) fail('Mật khẩu phải có 8–72 byte.');
    $ip=client_ip();
    $emailIp=$email.'|'.$ip;
    throttle('auth-ip',$ip,60);
    throttle('auth-email-ip',$emailIp,10);
    throttle('auth-email',$email,25);
    $u=one('SELECT * FROM Users WHERE email=?',[$email]);
    // Chuỗi bcrypt giả, không gắn với tài khoản. Dùng cùng cost mặc định
    // với mật khẩu mới trên bản PHP hiện tại (10 trước PHP 8.4, 12 từ PHP 8.4).
    $hash = $u['password_hash'] ?? sprintf('$2y$%02d$U71.qlJpW6t5dcI6CAAYUOJJfklOawedvUrJrrEjgB5KgjuK2Irzq', PASSWORD_BCRYPT_DEFAULT_COST);
    $verified = password_verify($password, $hash);
    if (!$u || !$verified || $u['status'] !== 'ACTIVE') fail('Email hoặc mật khẩu không đúng, hoặc tài khoản bị khóa.',401);
    if($u['email_verified_at']===null) fail('Tài khoản chưa xác thực email. Hãy mở liên kết trong email xác thực hoặc gửi lại email xác thực.',403,'EMAIL_UNVERIFIED');
    // An admin update or reset may have revoked this login since the password
    // check. Issue the session under the same user lock as those operations.
    $sessionBefore = $_SESSION ?? [];
    try {
        transaction(function () use ($u, $sessionBefore) {
            // transaction() may rerun the closure after an InnoDB deadlock.
            $_SESSION = $sessionBefore;
            $fresh = one('SELECT role,status,password_hash,email_verified_at FROM Users WHERE user_id=? FOR UPDATE', [$u['user_id']]);
            if (!$fresh || $fresh['role'] !== $u['role'] || $fresh['status'] !== 'ACTIVE'
                || !hash_equals($u['password_hash'], $fresh['password_hash'])) {
                fail('Thông tin tài khoản đã thay đổi. Vui lòng đăng nhập lại.', 401);
            }
            if ($fresh['email_verified_at'] === null) fail('Tài khoản chưa xác thực email.', 403, 'EMAIL_UNVERIFIED');
            merge_guest($u);
            session_issue($u);
        });
    } catch (Throwable $e) {
        $_SESSION = $sessionBefore;
        throw $e;
    }
    if (!session_regenerate_id(true)) {
        $issuedToken = $_SESSION['sid'];
        $_SESSION = $sessionBefore;
        session_revoke((int)$u['user_id'], $issuedToken);
        fail('Không tạo được phiên đăng nhập. Vui lòng thử lại.', 503);
    }
    $_SESSION['uid'] = (int)$u['user_id'];
    $_SESSION['auth_stamp'] = hash('sha256', $u['password_hash']);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $_SESSION['coupon'] = '';
    throttle_clear('auth-email-ip',$emailIp);
    throttle_clear('auth-email',$email);
}

function account_profile_update(array $d): void {
    $u=account(); $name=strval_input($d,'name',100); $phone=strval_input($d,'phone',11,9); $address=strval_input($d,'address',250,10);
    if(!preg_match('/^[0-9]{9,11}$/',$phone)) fail('Số điện thoại không hợp lệ.');
    transaction(function()use($u,$name,$phone,$address){
        lock_user((int)$u['user_id']);
        query('UPDATE Users SET full_name=?,phone=? WHERE user_id=?',[$name,$phone,$u['user_id']]);
        $old=one('SELECT address_id FROM User_Addresses WHERE user_id=? AND is_default=1',[$u['user_id']]);
        if($old) query('UPDATE User_Addresses SET recipient_name=?,recipient_phone=?,address_line=? WHERE address_id=?',[$name,$phone,$address,$old['address_id']]);
        else query("INSERT INTO User_Addresses (user_id,recipient_name,recipient_phone,province_city,ward_commune,address_line,is_default) VALUES (?,?,?,'','',?,1)",[$u['user_id'],$name,$phone,$address]);
    });
}

function account_review_save(array $d): void {
    $u=account(); $slug=strval_input($d,'product',255); $rating=int_input($d,'rating',1,5); $comment=strval_input($d,'text',1000,10);
    transaction(function()use($u,$slug,$rating,$comment) {
        lock_user((int)$u['user_id']);
        $item=one("SELECT oi.order_item_id FROM Order_Items oi JOIN Orders o ON o.order_id=oi.order_id JOIN Product_Variants v ON v.variant_id=oi.variant_id JOIN Products p ON p.product_id=v.product_id WHERE o.user_id=? AND o.order_status='DELIVERED' AND p.slug=? ORDER BY oi.order_item_id LIMIT 1",[$u['user_id'],$slug]);
        if(!$item) fail('Chỉ được đánh giá sản phẩm trong đơn đã giao.',403);
        query("INSERT INTO Reviews (order_item_id,rating,comment,status) VALUES (?,?,?,'APPROVED') ON DUPLICATE KEY UPDATE rating=VALUES(rating),comment=VALUES(comment),updated_at=CURRENT_TIMESTAMP",[$item['order_item_id'],$rating,$comment]);
    });
}

function account_contact_send(array $d): void {
    throttle('contact',client_ip(),10);
    $name=strval_input($d,'name',100); $email=strval_input($d,'email',254); $message=strval_input($d,'message',1000,10);
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)) fail('Email không hợp lệ.');
    query('INSERT INTO Contact_Messages (full_name,email,message) VALUES (?,?,?)',[$name,$email,$message]);
}