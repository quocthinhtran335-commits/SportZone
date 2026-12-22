<?php
// Chỉ chạy bằng PHP CLI trên máy chủ; không có endpoint tạo admin công khai.
if(PHP_SAPI!=='cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/api/core/bootstrap.php';
$action=$argv[1]??''; $email=$argv[2]??'';
if(!in_array($action,['admin','reset-password'],true)||!filter_var($email,FILTER_VALIDATE_EMAIL)) { fwrite(STDERR,"Dùng: php tools/account.php admin email\nhoặc php tools/account.php reset-password email\n"); exit(1); }
$u=one('SELECT user_id FROM Users WHERE email=?',[$email]);
if(!$u) { fwrite(STDERR,"Hãy đăng ký tài khoản trên web trước.\n"); exit(1); }
if($action==='admin') {
    $uid = (int)$u['user_id'];
    try {
        transaction(function () use ($uid) {
            $locked = one('SELECT role,status,email_verified_at FROM Users WHERE user_id=? FOR UPDATE', [$uid]);
            if (!$locked || $locked['status'] !== 'ACTIVE') fail('Tài khoản không còn hoạt động.', 409);
            if ($locked['email_verified_at'] === null) fail('Hãy xác thực email trước khi cấp quyền quản trị.', 409);
            if ($locked['role'] === 'ADMIN') return;
            query("UPDATE Users SET role='ADMIN' WHERE user_id=?", [$uid]);
            user_revoke_auth_state($uid);
            revoke_email_verification_tokens($uid);
        });
    } catch (ApiError $e) {
        fwrite(STDERR, $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
else {
    fwrite(STDOUT,"Nhập mật khẩu mới (8–72 byte; sẽ hiện trên màn hình máy chủ): "); $password=rtrim(fgets(STDIN),"\r\n");
    if(strlen($password)<8||strlen($password)>72) { fwrite(STDERR,"Độ dài không hợp lệ.\n"); exit(1); }
    $hash=password_hash($password,PASSWORD_DEFAULT);
    $uid=(int)$u['user_id'];
    transaction(function() use ($uid,$hash) {
        $locked=one('SELECT user_id FROM Users WHERE user_id=? FOR UPDATE',[$uid]);
        if(!$locked) fail('Không tìm thấy tài khoản.',404);
        query('UPDATE Users SET password_hash=? WHERE user_id=?',[$hash,$uid]);
        user_revoke_auth_state($uid);
    });
}
echo "Đã cập nhật tài khoản.\n";
