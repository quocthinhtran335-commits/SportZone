<?php
declare(strict_types=1);
ini_set('display_errors','0');
require __DIR__.'/core/bootstrap.php';
apply_security_headers(true);
header('Content-Type: application/json; charset=utf-8');
start_app_session();
require __DIR__.'/shop/loader.php';
require __DIR__.'/core/auth.php';
require __DIR__.'/core/realtime.php';
try {
    $action=$_GET['action']??'state';
    if($action==='product_images' && $_SERVER['REQUEST_METHOD']==='GET') { echo json_encode(['ok'=>true,'data'=>product_images()],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); exit; }
    if($action==='state' && $_SERVER['REQUEST_METHOD']==='GET') { echo json_encode(['ok'=>true,'data'=>state()],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); exit; }
    if($_SERVER['REQUEST_METHOD']!=='POST') fail('Phương thức không được hỗ trợ.',405);
    if(!hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN']??'')) fail('Phiên làm việc thay đổi. Vui lòng tải lại trang.',403);
    $d=read_json_body(16 * 1024);
    switch($action) {
        case 'signup': echo json_encode(['ok'=>true,'data'=>account_signup($d)],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); exit;
        case 'login': account_login($d); break;
        case 'logout':
            if(isset($_SESSION['uid'], $_SESSION['sid']) && is_string($_SESSION['sid'])) session_revoke((int)$_SESSION['uid'], $_SESSION['sid']);
            $_SESSION=[]; session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32)); break;
        case 'profile': account_profile_update($d); break;
        case 'cart': cart_set($d); break;
        case 'coupon': coupon_apply($d); break;
        case 'checkout': echo json_encode(['ok'=>true,'data'=>checkout_place($d)]); exit;
        case 'qr_payment':
        case 'qr_prepare':
            echo json_encode(['ok'=>true,'data'=>qr_payment($d,account(),$action==='qr_prepare')],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); exit;
        case 'vnpay_payment':
            echo json_encode(['ok'=>true,'data'=>vnpay_payment($d,account())],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); exit;
        case 'order':
            $actor=account();
            throttle('order-action-ip',client_ip(),60,15);
            throttle('order-action-user','user:' . (int)$actor['user_id'],15,15);
            change_order($d,$actor);
            break;
        case 'review': account_review_save($d); break;
        case 'contact': account_contact_send($d); break;
        case 'verify_email':
            throttle('verify-token-ip',client_ip(),20);
            echo json_encode(['ok'=>true,'data'=>auth_verify_email(strval_input($d,'token',64,64))],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); exit;
        case 'resend_verification':
            $email=strtolower(strval_input($d,'email',254));
            if(!filter_var($email,FILTER_VALIDATE_EMAIL)) fail('Email không hợp lệ.');
            throttle('verify-ip',client_ip(),10);
            throttle('verify-email',$email,5);
            auth_resend_verification($email);
            echo json_encode(['ok'=>true,'data'=>['sent'=>true]],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); exit;
        case 'forgot_password':
            $email=strtolower(strval_input($d,'email',254));
            if(!filter_var($email,FILTER_VALIDATE_EMAIL)) fail('Email không hợp lệ.');
            throttle('reset-ip',client_ip(),10);
            throttle('reset-email',$email,5);
            // Always return the same response so callers cannot discover registered emails.
            auth_request_password_reset($email);
            echo json_encode(['ok'=>true,'data'=>['sent'=>true]],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); exit;
        case 'reset_password':
            throttle('reset-token-ip',client_ip(),20);
            $token=strval_input($d,'token',64,64);
            $password=$d['password']??'';
            if(!is_string($password)||strlen($password)<8||strlen($password)>72) fail('Mật khẩu phải có 8–72 byte.');
            if($password!==($d['confirm']??null)) fail('Hai mật khẩu chưa khớp.');
            auth_reset_password($token,$password);
            echo json_encode(['ok'=>true,'data'=>['reset'=>true]],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); exit;
        case 'wishlist':
            echo json_encode(['ok'=>true,'data'=>wishlist_toggle($d,account())],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); exit;
        case 'order_track':
            echo json_encode(['ok'=>true,'data'=>order_track(strval_input($d,'id',40),account())],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); exit;
        default: fail('Chức năng không tồn tại.',404);
    }
    // Sau đăng nhập, trang đích còn cần thông báo các dòng bị bỏ qua khi gộp giỏ.
    echo json_encode(['ok'=>true,'data'=>state($action !== 'login')],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
} catch(Throwable $e) {
    $code='';
    if($e instanceof RuntimeException && !($e instanceof PDOException) && $e->getCode()>=400 && $e->getCode()<500) { $status=$e->getCode(); $message=$e->getMessage(); if($e instanceof ApiError) $code=$e->apiCode; }
    elseif($e instanceof JsonException) { $status=400; $message='Dữ liệu JSON không hợp lệ.'; }
    else { $status=500; $message='Không xử lý được yêu cầu. Kiểm tra MySQL, file api/core/config.php và việc import SQL; xem nhật ký PHP nếu cần.'; error_log('SportZone: '.$e->getMessage()); }
    http_response_code($status); echo json_encode(['ok'=>false,'error'=>$message,'code'=>$code],JSON_UNESCAPED_UNICODE);
}
