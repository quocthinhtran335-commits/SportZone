<?php
declare(strict_types=1);
// Đăng ký, xác thực email và gửi lại email xác thực.
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/mailer.php';

const AUTH_VERIFY_TTL_HOURS = 24;
const AUTH_RESET_TTL_MINUTES = 60;

// Chỉ gọi sau khi đã ghi token (nếu cần); gửi thư không cần giữ khóa phiên.
function auth_deliver_mail(string $email, string $subject, string $html, string $text): bool {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    return mail_send($email, $subject, $html, $text);
}

function auth_signup(string $email, string $pw, string $name): array {
    $email = strtolower(trim($email));
    $hash = password_hash($pw, PASSWORD_DEFAULT);
    try {
        query('INSERT INTO Users (email,password_hash,full_name,email_verified_at) VALUES (?,?,?,NULL)',
            [$email, $hash, $name]);
    } catch (PDOException $e) {
        // UNIQUE index là nguồn quyết định: tránh rò rỉ email đã đăng ký qua HTTP 409.
        if ((int)($e->errorInfo[1] ?? 0) === 1062) {
            $u = one('SELECT user_id,email,full_name,status,email_verified_at FROM Users WHERE email=?', [$email]);
            if (!$u || $u['status'] !== 'ACTIVE') {
                // The banned-account path intentionally sends no mail, but must not
                // expose that fact through the public signup response.
                return [
                    'id' => $u ? (int)$u['user_id'] : 0,
                    'email' => $email,
                    'sent' => false,
                    'mailFailed' => false,
                    'duplicate' => true,
                ];
            }
            $sent = false;
            try {
                $sent = $u['email_verified_at'] === null
                    ? auth_send_unverified_duplicate_notice($u['email'], $u['full_name'])
                    : auth_send_existing_account_notice($u['email'], $u['full_name']);
            } catch (Throwable $mailErr) {
                error_log('SportZone duplicate signup mail: ' . $mailErr->getMessage());
            }
            return ['id' => (int)$u['user_id'], 'email' => $u['email'], 'sent' => $sent, 'mailFailed' => !$sent, 'duplicate' => true];
        }
        throw $e;
    }
    $id = (int)db()->lastInsertId();
    $sent = false;
    try { $sent = auth_send_verification($id, $email, $name); }
    catch (Throwable $e) { error_log('SportZone verify mail: ' . $e->getMessage()); }
    return ['id' => $id, 'email' => $email, 'sent' => $sent, 'mailFailed' => !$sent, 'duplicate' => false];
}

function auth_issue_token(int $userId, bool $onlyUnverified = false): ?string {
    return transaction(function () use ($userId, $onlyUnverified) {
        // Serialize with verification/reset consumption and admin auth revocation.
        $u = one('SELECT status,email_verified_at FROM Users WHERE user_id=? FOR UPDATE', [$userId]);
        if (!$u || $u['status'] !== 'ACTIVE' || ($onlyUnverified && $u['email_verified_at'] !== null)) return null;
        revoke_email_verification_tokens($userId);
        $raw = bin2hex(random_bytes(32));
        query("INSERT INTO Auth_Tokens (user_id,purpose,token_hash,expires_at) VALUES (?,'VERIFY_EMAIL',?,DATE_ADD(UTC_TIMESTAMP(), INTERVAL " . AUTH_VERIFY_TTL_HOURS . " HOUR))",
            [$userId, hash('sha256', $raw)]);
        return $raw;
    });
}

function auth_verify_link(string $raw): string {
    global $config;
    return rtrim((string)$config['app_url'], '/') . '/user/verify-email.html?token=' . rawurlencode($raw);
}

function auth_send_verification(int $userId, string $email, string $name): bool {
    $raw = auth_issue_token($userId, true);
    if ($raw === null) return false;
    [$subject, $html, $text] = auth_verification_mail($name, auth_verify_link($raw));
    return auth_deliver_mail($email, $subject, $html, $text);
}

function auth_verify_email(string $raw): array {
    $raw = strtolower(trim($raw));
    if (!preg_match('/^[a-f0-9]{64}$/D', $raw)) fail('Liên kết xác thực không hợp lệ.', 400, 'TOKEN_INVALID');
    return transaction(function () use ($raw) {
        $hash = hash('sha256', $raw);
        // Take the user lock before any token row lock, as in issuance.
        $owner = one("SELECT user_id FROM Auth_Tokens WHERE token_hash=? AND purpose='VERIFY_EMAIL'", [$hash]);
        if ($owner) lock_user((int)$owner['user_id']);
        $t = $owner ? one("SELECT * FROM Auth_Tokens WHERE token_hash=? AND purpose='VERIFY_EMAIL' FOR UPDATE", [$hash]) : null;
        if (!$t) fail('Liên kết xác thực không hợp lệ.', 400, 'TOKEN_INVALID');
        if ($t['used_at'] !== null) fail('Liên kết này đã được sử dụng. Bạn có thể đăng nhập ngay.', 409, 'TOKEN_USED');
        if ($t['revoked_at'] !== null) fail('Liên kết đã bị thay thế bởi email mới hơn. Hãy dùng liên kết trong email gần nhất.', 409, 'TOKEN_REVOKED');
        if (strtotime($t['expires_at'] . ' UTC') <= time()) fail('Liên kết xác thực đã hết hạn. Hãy yêu cầu gửi lại email.', 410, 'TOKEN_EXPIRED');
        $u = one('SELECT user_id,email,full_name,status,email_verified_at FROM Users WHERE user_id=? FOR UPDATE', [$t['user_id']]);
        if (!$u) fail('Tài khoản không tồn tại.', 404, 'USER_MISSING');
        if ($u['status'] !== 'ACTIVE') fail('Tài khoản đang bị khóa. Vui lòng liên hệ cửa hàng.', 403, 'USER_BANNED');
        query('UPDATE Auth_Tokens SET used_at=UTC_TIMESTAMP() WHERE token_id=?', [$t['token_id']]);
        $already = $u['email_verified_at'] !== null;
        if (!$already) query('UPDATE Users SET email_verified_at=UTC_TIMESTAMP() WHERE user_id=?', [$u['user_id']]);
        return ['email' => $u['email'], 'already' => $already];
    });
}

function auth_resend_verification(string $email): bool {
    $u = one('SELECT user_id,email,full_name,status,email_verified_at FROM Users WHERE email=?', [$email]);
    if (!$u || $u['status'] !== 'ACTIVE' || $u['email_verified_at'] !== null) return false;
    try { return auth_send_verification((int)$u['user_id'], $u['email'], $u['full_name']); }
    catch (Throwable $e) { error_log('SportZone resend verify: ' . $e->getMessage()); return false; }
}

function auth_verification_mail(string $name, string $link): array {
    $safeName = htmlspecialchars($name !== '' ? $name : 'bạn', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeLink = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $hours = AUTH_VERIFY_TTL_HOURS;
    $subject = 'Xác thực email tài khoản SportZone';
    $text = "Chào $name,\n\nCảm ơn bạn đã đăng ký SportZone. Mở liên kết sau để xác thực email:\n$link\n\nLiên kết có hiệu lực $hours giờ và chỉ dùng được một lần.\nNếu bạn không tạo tài khoản, hãy bỏ qua email này.\n\nSportZone";
    $html = '<!doctype html><html lang="vi"><body style="margin:0;background:#f2f1ec;font-family:Arial,Helvetica,sans-serif;color:#18211e">'
        . '<div style="max-width:560px;margin:0 auto;padding:28px 18px">'
        . '<div style="background:#18211e;color:#fff;border-radius:16px 16px 0 0;padding:22px 26px;font-size:20px;font-weight:700;letter-spacing:1px">SPORT<span style="color:#d3f45b">ZONE</span></div>'
        . '<div style="background:#fff;border-radius:0 0 16px 16px;padding:28px 26px">'
        . '<h1 style="font-size:20px;margin:0 0 12px">Xác thực email của bạn</h1>'
        . '<p style="margin:0 0 10px">Chào ' . $safeName . ',</p>'
        . '<p style="margin:0 0 18px">Cảm ơn bạn đã đăng ký SportZone. Bấm nút bên dưới để hoàn tất xác thực email.</p>'
        . '<p style="margin:0 0 22px"><a href="' . $safeLink . '" style="display:inline-block;background:#18211e;color:#d3f45b;text-decoration:none;font-weight:700;padding:13px 22px;border-radius:10px">Xác thực email</a></p>'
        . '<p style="margin:0 0 8px;font-size:13px;color:#5b615c">Liên kết có hiệu lực ' . $hours . ' giờ và chỉ dùng được một lần.</p>'
        . '<p style="margin:0 0 18px;font-size:13px;color:#5b615c;word-break:break-all">Nếu nút không hoạt động, mở: ' . $safeLink . '</p>'
        . '<p style="margin:0;font-size:13px;color:#5b615c">Nếu bạn không tạo tài khoản, hãy bỏ qua email này.</p>'
        . '</div></div></body></html>';
    return [$subject, $html, $text];
}

function auth_existing_account_mail(string $name, string $loginLink, string $forgotLink): array {
    $safeName = htmlspecialchars($name !== '' ? $name : 'bạn', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeLogin = htmlspecialchars($loginLink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeForgot = htmlspecialchars($forgotLink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $subject = 'Thông báo đăng ký tài khoản SportZone';
    $text = "Chào $name,\n\nEmail này vừa được dùng để đăng ký tài khoản SportZone, nhưng bạn đã có tài khoản đang hoạt động.\n"
        . "Bạn có thể đăng nhập tại: $loginLink\n"
        . "Nếu quên mật khẩu, hãy đặt lại tại: $forgotLink\n\n"
        . "Nếu không phải bạn thực hiện yêu cầu này, hãy bỏ qua email này.\n\nSportZone";
    $html = '<!doctype html><html lang="vi"><body style="margin:0;background:#f2f1ec;font-family:Arial,Helvetica,sans-serif;color:#18211e">'
        . '<div style="max-width:560px;margin:0 auto;padding:28px 18px">'
        . '<div style="background:#18211e;color:#fff;border-radius:16px 16px 0 0;padding:22px 26px;font-size:20px;font-weight:700;letter-spacing:1px">SPORT<span style="color:#d3f45b">ZONE</span></div>'
        . '<div style="background:#fff;border-radius:0 0 16px 16px;padding:28px 26px">'
        . '<h1 style="font-size:20px;margin:0 0 12px">Email này đã có tài khoản SportZone</h1>'
        . '<p style="margin:0 0 10px">Chào ' . $safeName . ',</p>'
        . '<p style="margin:0 0 18px">Chúng tôi nhận được yêu cầu đăng ký mới bằng địa chỉ email này, nhưng tài khoản của bạn đã được tạo và kích hoạt trước đó.</p>'
        . '<p style="margin:0 0 22px"><a href="' . $safeLogin . '" style="display:inline-block;background:#18211e;color:#d3f45b;text-decoration:none;font-weight:700;padding:13px 22px;border-radius:10px">Đăng nhập ngay</a></p>'
        . '<p style="margin:0 0 8px;font-size:13px;color:#5b615c">Nếu bạn quên mật khẩu, hãy đặt lại tại: <a href="' . $safeForgot . '">' . $safeForgot . '</a></p>'
        . '<p style="margin:0;font-size:13px;color:#5b615c">Nếu bạn không thực hiện yêu cầu này, có thể bỏ qua email này.</p>'
        . '</div></div></body></html>';
    return [$subject, $html, $text];
}

function auth_send_existing_account_notice(string $email, string $name): bool {
    global $config;
    $base = rtrim((string)$config['app_url'], '/');
    [$subject, $html, $text] = auth_existing_account_mail($name, $base . '/user/login.html', $base . '/user/forgot-password.html');
    return auth_deliver_mail($email, $subject, $html, $text);
}

function auth_unverified_duplicate_mail(string $name, string $forgotLink): array {
    $safeName = htmlspecialchars($name !== '' ? $name : 'bạn', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeForgot = htmlspecialchars($forgotLink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $subject = 'Thông báo đăng ký tài khoản SportZone';
    $text = "Chào $name,\n\nEmail này vừa được dùng để đăng ký tài khoản SportZone, nhưng trước đó đã có một đăng ký chưa xác thực cho địa chỉ này.\n"
        . "Để bảo vệ tài khoản của bạn, hệ thống không kích hoạt mật khẩu cũ qua liên kết xác thực thông thường.\n"
        . "Nếu đây là bạn, hãy tự đặt mật khẩu mới và kích hoạt tài khoản tại: $forgotLink\n\n"
        . "Nếu không phải bạn thực hiện yêu cầu này, hãy bỏ qua email này.\n\nSportZone";
    $html = '<!doctype html><html lang="vi"><body style="margin:0;background:#f2f1ec;font-family:Arial,Helvetica,sans-serif;color:#18211e">'
        . '<div style="max-width:560px;margin:0 auto;padding:28px 18px">'
        . '<div style="background:#18211e;color:#fff;border-radius:16px 16px 0 0;padding:22px 26px;font-size:20px;font-weight:700;letter-spacing:1px">SPORT<span style="color:#d3f45b">ZONE</span></div>'
        . '<div style="background:#fff;border-radius:0 0 16px 16px;padding:28px 26px">'
        . '<h1 style="font-size:20px;margin:0 0 12px">Email này đã có yêu cầu đăng ký trước đó</h1>'
        . '<p style="margin:0 0 10px">Chào ' . $safeName . ',</p>'
        . '<p style="margin:0 0 18px">Địa chỉ email này đã có một tài khoản chưa xác thực trước đó. Để bảo mật và tránh kích hoạt nhầm mật khẩu lạ, vui lòng tự đặt lại mật khẩu mới trước khi đăng nhập.</p>'
        . '<p style="margin:0 0 22px"><a href="' . $safeForgot . '" style="display:inline-block;background:#18211e;color:#d3f45b;text-decoration:none;font-weight:700;padding:13px 22px;border-radius:10px">Đặt mật khẩu của bạn</a></p>'
        . '<p style="margin:0 0 8px;font-size:13px;color:#5b615c">Nếu nút không hoạt động, mở: <a href="' . $safeForgot . '">' . $safeForgot . '</a></p>'
        . '<p style="margin:0;font-size:13px;color:#5b615c">Nếu không phải bạn thực hiện yêu cầu này, có thể bỏ qua email này.</p>'
        . '</div></div></body></html>';
    return [$subject, $html, $text];
}

function auth_send_unverified_duplicate_notice(string $email, string $name): bool {
    global $config;
    $base = rtrim((string)$config['app_url'], '/');
    [$subject, $html, $text] = auth_unverified_duplicate_mail($name, $base . '/user/forgot-password.html');
    return auth_deliver_mail($email, $subject, $html, $text);
}

function auth_reset_link(string $raw): string {
    global $config;
    return rtrim((string)$config['app_url'], '/') . '/user/reset-password.html?token=' . rawurlencode($raw);
}

function auth_issue_reset_token(int $userId): ?string {
    return transaction(function () use ($userId) {
        $u = one('SELECT status FROM Users WHERE user_id=? FOR UPDATE', [$userId]);
        if (!$u || $u['status'] !== 'ACTIVE') return null;
        revoke_password_reset_tokens($userId);
        $raw = bin2hex(random_bytes(32));
        query("INSERT INTO Auth_Tokens (user_id,purpose,token_hash,expires_at) VALUES (?,'RESET_PASSWORD',?,DATE_ADD(UTC_TIMESTAMP(), INTERVAL " . AUTH_RESET_TTL_MINUTES . " MINUTE))",
            [$userId, hash('sha256', $raw)]);
        return $raw;
    });
}

function auth_reset_mail(string $name, string $link): array {
    $safeName = htmlspecialchars($name !== '' ? $name : 'bạn', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeLink = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $subject = 'Đặt lại mật khẩu SportZone';
    $text = "Chào $name,\n\nChúng tôi nhận được yêu cầu đặt lại mật khẩu SportZone. Mở liên kết sau để tạo mật khẩu mới:\n$link\n\nLiên kết có hiệu lực " . AUTH_RESET_TTL_MINUTES . " phút và chỉ dùng được một lần. Nếu bạn không yêu cầu, hãy bỏ qua email này.\n\nSportZone";
    $html = '<!doctype html><html lang="vi"><body style="margin:0;background:#f2f1ec;font-family:Arial,Helvetica,sans-serif;color:#18211e">'
        . '<div style="max-width:560px;margin:0 auto;padding:28px 18px">'
        . '<div style="background:#18211e;color:#fff;border-radius:16px 16px 0 0;padding:22px 26px;font-size:20px;font-weight:700;letter-spacing:1px">SPORT<span style="color:#d3f45b">ZONE</span></div>'
        . '<div style="background:#fff;border-radius:0 0 16px 16px;padding:28px 26px">'
        . '<h1 style="font-size:20px;margin:0 0 12px">Đặt lại mật khẩu</h1>'
        . '<p style="margin:0 0 10px">Chào ' . $safeName . ',</p>'
        . '<p style="margin:0 0 18px">Bấm nút bên dưới để tạo mật khẩu mới cho tài khoản SportZone của bạn.</p>'
        . '<p style="margin:0 0 22px"><a href="' . $safeLink . '" style="display:inline-block;background:#18211e;color:#d3f45b;text-decoration:none;font-weight:700;padding:13px 22px;border-radius:10px">Đặt lại mật khẩu</a></p>'
        . '<p style="margin:0 0 8px;font-size:13px;color:#5b615c">Liên kết có hiệu lực ' . AUTH_RESET_TTL_MINUTES . ' phút và chỉ dùng được một lần.</p>'
        . '<p style="margin:0 0 18px;font-size:13px;color:#5b615c;word-break:break-all">Nếu nút không hoạt động, mở: ' . $safeLink . '</p>'
        . '<p style="margin:0;font-size:13px;color:#5b615c">Nếu bạn không yêu cầu đặt lại mật khẩu, hãy bỏ qua email này.</p>'
        . '</div></div></body></html>';
    return [$subject, $html, $text];
}

function auth_request_password_reset(string $email): bool {
    $u = one('SELECT user_id,email,full_name,status FROM Users WHERE email=?', [$email]);
    if (!$u || $u['status'] !== 'ACTIVE') return false;
    try {
        $raw = auth_issue_reset_token((int)$u['user_id']);
        if ($raw === null) return false;
        [$subject, $html, $text] = auth_reset_mail($u['full_name'], auth_reset_link($raw));
        return auth_deliver_mail($u['email'], $subject, $html, $text);
    } catch (Throwable $e) {
        error_log('SportZone password reset mail: ' . $e->getMessage());
        return false;
    }
}

function auth_reset_password(string $raw, string $password): array {
    $raw = strtolower(trim($raw));
    if (!preg_match('/^[a-f0-9]{64}$/D', $raw)) fail('Liên kết đặt lại mật khẩu không hợp lệ.', 400, 'TOKEN_INVALID');
    return transaction(function () use ($raw, $password) {
        $hash = hash('sha256', $raw);
        // Take the user lock before any token row lock, as in issuance.
        $owner = one("SELECT user_id FROM Auth_Tokens WHERE token_hash=? AND purpose='RESET_PASSWORD'", [$hash]);
        if ($owner) lock_user((int)$owner['user_id']);
        $t = $owner ? one("SELECT * FROM Auth_Tokens WHERE token_hash=? AND purpose='RESET_PASSWORD' FOR UPDATE", [$hash]) : null;
        if (!$t) fail('Liên kết đặt lại mật khẩu không hợp lệ.', 400, 'TOKEN_INVALID');
        if ($t['used_at'] !== null) fail('Liên kết này đã được sử dụng. Hãy yêu cầu liên kết mới.', 409, 'TOKEN_USED');
        if ($t['revoked_at'] !== null) fail('Liên kết đã bị thay thế bởi yêu cầu mới. Hãy dùng email gần nhất.', 409, 'TOKEN_REVOKED');
        if (strtotime($t['expires_at'] . ' UTC') <= time()) fail('Liên kết đặt lại mật khẩu đã hết hạn. Hãy yêu cầu email mới.', 410, 'TOKEN_EXPIRED');
        $u = one('SELECT user_id,email,full_name,status FROM Users WHERE user_id=? FOR UPDATE', [$t['user_id']]);
        if (!$u || $u['status'] !== 'ACTIVE') fail('Tài khoản không thể đặt lại mật khẩu.', 403, 'USER_BANNED');
        query('UPDATE Users SET password_hash=?, email_verified_at=COALESCE(email_verified_at, UTC_TIMESTAMP()) WHERE user_id=?', [password_hash($password, PASSWORD_DEFAULT), $u['user_id']]);
        revoke_email_verification_tokens((int)$u['user_id']);
        query('UPDATE Auth_Tokens SET used_at=UTC_TIMESTAMP() WHERE token_id=?', [$t['token_id']]);
        user_revoke_auth_state((int)$u['user_id'], (int)$t['token_id']);
        return ['email' => $u['email']];
    });
}
