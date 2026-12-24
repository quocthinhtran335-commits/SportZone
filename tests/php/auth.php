<?php
// Kiểm thử xác thực email + một phiên/tài khoản trên database tạm, không chạm database cửa hàng.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/core/bootstrap.php';
require __DIR__ . '/../../api/core/auth.php';
require __DIR__ . '/../../api/shop/account.php';

$testDb = 'sportzone_auth_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4", $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;
$config['mail'] = ['driver' => 'log', 'from' => 'no-reply@sportzone.local', 'from_name' => 'SportZone'];
$config['app_url'] = 'http://localhost/SportZone';

db()->exec(<<<SQL
CREATE TABLE Users (
    user_id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(254) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(100) NOT NULL,
    phone VARCHAR(20),
    role ENUM('CUSTOMER','STAFF','ADMIN') NOT NULL DEFAULT 'CUSTOMER',
    status ENUM('ACTIVE','BANNED') NOT NULL DEFAULT 'ACTIVE',
    email_verified_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;
CREATE TABLE Auth_Tokens (
    token_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    purpose ENUM('VERIFY_EMAIL','RESET_PASSWORD','REFRESH_SESSION') NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    used_at DATETIME,
    revoked_at DATETIME,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_token_user FOREIGN KEY (user_id) REFERENCES Users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE User_Sessions (
    user_id INT PRIMARY KEY,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    ip VARCHAR(45),
    user_agent VARCHAR(255),
    created_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    CONSTRAINT fk_session_user FOREIGN KEY (user_id) REFERENCES Users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE Api_Rate_Limits (
    bucket_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    attempts INT NOT NULL DEFAULT 0,
    window_start DATETIME NOT NULL
) ENGINE=InnoDB;
SQL);

$mailDir = dirname(__DIR__, 2) . '/storage/mail';
$before = is_dir($mailDir) ? (glob($mailDir . '/*.eml') ?: []) : [];

function check(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $name);
    echo 'PASS: ' . $name . PHP_EOL;
}
function rejected(callable $fn, string $code, string $name): void {
    try { $fn(); } catch (ApiError $e) { check($e->apiCode === $code, $name); return; }
    throw new RuntimeException('FAIL: accepted ' . $name);
}

try {
    $created = auth_signup('user@example.com', 'Passw0rd!', 'Người Kiểm Thử');
    check($created['sent'] === true && ($created['duplicate'] ?? null) === false, 'đăng ký mới gửi được email xác thực');
    check((int)one('SELECT COUNT(*) n FROM Users')['n'] === 1, 'đăng ký tạo đúng một tài khoản');
    check(one('SELECT email_verified_at FROM Users WHERE user_id=?', [$created['id']])['email_verified_at'] === null, 'tài khoản mới chưa xác thực');

    $newMails = array_values(array_diff(glob($mailDir . '/*.eml') ?: [], $before));
    check(count($newMails) === 1, 'email xác thực được ghi ra storage/mail');
    $raw = file_get_contents($newMails[0]);
    $body = '';
    foreach (preg_split('/Content-Transfer-Encoding: base64\r?\n\r?\n/', $raw) as $i => $part) {
        if ($i === 0) continue;
        $chunk = preg_split('/\r?\n--/', $part)[0];
        $body .= base64_decode(preg_replace('/\s+/', '', $chunk), true) ?: '';
    }
    check((bool)preg_match('/verify-email\.html\?token=[a-f0-9]{64}/', $body), 'email chứa liên kết xác thực');

    // Đăng ký trùng email khi tài khoản chưa xác thực: không báo lỗi 409, không ghi đè mật khẩu, gửi hướng dẫn đặt lại mật khẩu (không gửi link kích hoạt mật khẩu cũ)
    $beforeDupUnverified = glob($mailDir . '/*.eml') ?: [];
    $dupUnverified = auth_signup('USER@example.com', 'OtherPass123!', 'Trùng');
    check(($dupUnverified['duplicate'] ?? false) === true && $dupUnverified['sent'] === true, 'đăng ký trùng email chưa xác thực không ném lỗi và gửi thông báo an toàn');
    check((int)one('SELECT COUNT(*) n FROM Users')['n'] === 1, 'đăng ký trùng không tạo thêm bản ghi Users');
    check(password_verify('Passw0rd!', one('SELECT password_hash FROM Users WHERE user_id=?', [$created['id']])['password_hash']), 'đăng ký trùng không ghi đè mật khẩu cũ');
    $dupUnverifiedMails = array_values(array_diff(glob($mailDir . '/*.eml') ?: [], $beforeDupUnverified));
    check(count($dupUnverifiedMails) === 1, 'ghi đúng 1 email cảnh báo đăng ký trùng chưa xác thực');
    $dupUnverifiedBody = '';
    foreach (preg_split('/Content-Transfer-Encoding: base64\r?\n\r?\n/', (string)file_get_contents($dupUnverifiedMails[0])) as $i => $part) {
        if ($i === 0) continue;
        $chunk = preg_split('/\r?\n--/', $part)[0];
        $dupUnverifiedBody .= base64_decode(preg_replace('/\s+/', '', $chunk), true) ?: '';
    }
    check(str_contains($dupUnverifiedBody, 'forgot-password.html') && !str_contains($dupUnverifiedBody, 'verify-email.html?token='), 'email đăng ký trùng chưa xác thực dẫn tới forgot-password.html, không gửi token verify');

    rejected(fn() => auth_verify_email(str_repeat('a', 64)), 'TOKEN_INVALID', 'token sai bị từ chối');

    $token = auth_issue_token($created['id']);
    $verified = auth_verify_email($token);
    check($verified['email'] === 'user@example.com', 'token hợp lệ xác thực đúng tài khoản');
    check(one('SELECT email_verified_at FROM Users WHERE user_id=?', [$created['id']])['email_verified_at'] !== null, 'email_verified_at được ghi');
    rejected(fn() => auth_verify_email($token), 'TOKEN_USED', 'token không dùng lại được');

    $beforeNotice = glob($mailDir . '/*.eml') ?: [];
    $dupVerified = auth_signup('USER@example.com', 'AnotherPass123!', 'Trùng Đã Xác Thực');
    check(($dupVerified['duplicate'] ?? false) === true && $dupVerified['sent'] === true, 'đăng ký trùng email đã xác thực gửi email thông báo');
    $noticeMails = array_values(array_diff(glob($mailDir . '/*.eml') ?: [], $beforeNotice));
    check(count($noticeMails) === 1, 'ghi đúng 1 email thông báo tài khoản đã tồn tại');
    $noticeRaw = (string)file_get_contents($noticeMails[0]);
    $noticeBody = '';
    foreach (preg_split('/Content-Transfer-Encoding: base64\r?\n\r?\n/', $noticeRaw) as $i => $part) {
        if ($i === 0) continue;
        $chunk = preg_split('/\r?\n--/', $part)[0];
        $noticeBody .= base64_decode(preg_replace('/\s+/', '', $chunk), true) ?: '';
    }
    check(str_contains($noticeBody, 'login.html') && str_contains($noticeBody, 'forgot-password.html'), 'email thông báo có liên kết đăng nhập và quên mật khẩu');

    // Public signup responses must not reveal whether a duplicate email belongs
    // to a banned account. Banned accounts still receive no email artifact.
    $publicNewEmail = 'public-new-' . bin2hex(random_bytes(4)) . '@example.com';
    $publicNewBefore = glob($mailDir . '/*.eml') ?: [];
    $publicNewResponse = account_signup([
        'email' => $publicNewEmail,
        'password' => 'PublicPass123!',
        'confirm' => 'PublicPass123!',
        'name' => 'Public New',
    ]);
    check($publicNewResponse['verifySent'] === true, 'account_signup email mới trả verifySent=true');
    check(count(array_diff(glob($mailDir . '/*.eml') ?: [], $publicNewBefore)) === 1, 'account_signup email mới ghi đúng một email');

    $publicActiveBefore = glob($mailDir . '/*.eml') ?: [];
    $publicActiveResponse = account_signup([
        'email' => 'USER@example.com',
        'password' => 'AnotherPublicPass123!',
        'confirm' => 'AnotherPublicPass123!',
        'name' => 'Public Active Duplicate',
    ]);
    check($publicActiveResponse['verifySent'] === true, 'account_signup email trùng ACTIVE trả verifySent=true');
    check(count(array_diff(glob($mailDir . '/*.eml') ?: [], $publicActiveBefore)) === 1, 'account_signup email trùng ACTIVE ghi đúng một email');

    $bannedEmail = 'banned-public-' . bin2hex(random_bytes(4)) . '@example.com';
    query("INSERT INTO Users (email,password_hash,full_name,status,email_verified_at) VALUES (?,?,?,'BANNED',NULL)", [
        $bannedEmail,
        password_hash('BannedPass123!', PASSWORD_DEFAULT),
        'Banned Fixture',
    ]);
    $publicBannedBefore = glob($mailDir . '/*.eml') ?: [];
    $publicBannedResponse = account_signup([
        'email' => $bannedEmail,
        'password' => 'BannedAttempt123!',
        'confirm' => 'BannedAttempt123!',
        'name' => 'Public Banned Attempt',
    ]);
    check($publicBannedResponse['verifySent'] === true, 'account_signup email trùng BANNED trả verifySent=true');
    check($publicBannedResponse['verifySent'] === $publicNewResponse['verifySent']
        && $publicBannedResponse['verifySent'] === $publicActiveResponse['verifySent'],
        'account_signup không phân biệt trạng thái email qua verifySent');
    check(count(array_diff(glob($mailDir . '/*.eml') ?: [], $publicBannedBefore)) === 0, 'account_signup email trùng BANNED không ghi email');

    $tokenOld = auth_issue_token($created['id']);
    $tokenNew = auth_issue_token($created['id']);
    rejected(fn() => auth_verify_email($tokenOld), 'TOKEN_REVOKED', 'gửi lại làm token cũ mất hiệu lực');
    check($tokenNew !== $tokenOld, 'token gửi lại là token mới');

    query('UPDATE Auth_Tokens SET expires_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE token_hash=?', [hash('sha256', $tokenNew)]);
    rejected(fn() => auth_verify_email($tokenNew), 'TOKEN_EXPIRED', 'token hết hạn bị từ chối');

    check(auth_request_password_reset('user@example.com') === true, 'gửi email đặt lại mật khẩu');
    $resetRow = one("SELECT token_hash FROM Auth_Tokens WHERE user_id=? AND purpose='RESET_PASSWORD' AND used_at IS NULL AND revoked_at IS NULL", [$created['id']]);
    check($resetRow !== null, 'tạo token đặt lại mật khẩu');
    $resetRaw = null;
    // The raw token is returned only in the link sent by the log driver; extract it for the integration check.
    $resetMails = array_values(array_diff(glob($mailDir . '/*.eml') ?: [], $before));
    $resetBody = '';
    foreach ($resetMails as $mailFile) {
        $rawMail = (string)file_get_contents($mailFile);
        foreach (preg_split('/Content-Transfer-Encoding: base64\r?\n\r?\n/', $rawMail) as $i => $part) {
            if ($i === 0) continue;
            $chunk = preg_split('/\r?\n--/', $part)[0];
            $resetBody .= base64_decode(preg_replace('/\s+/', '', $chunk), true) ?: '';
        }
    }
    check((bool)preg_match('/reset-password\.html\?token=([a-f0-9]{64})/', $resetBody, $match), 'email chứa liên kết đặt lại mật khẩu');
    $resetRaw = $match[1];
    $resetResult = auth_reset_password($resetRaw, 'NewPassw0rd!');
    check($resetResult['email'] === 'user@example.com' && password_verify('NewPassw0rd!', one('SELECT password_hash FROM Users WHERE user_id=?', [$created['id']])['password_hash']), 'đổi mật khẩu bằng token');
    rejected(fn() => auth_reset_password($resetRaw, 'AnotherPass!'), 'TOKEN_USED', 'token đặt lại không dùng lại được');

    $_SESSION = [];
    session_issue(['user_id' => $created['id']]);
    $first = $_SESSION['sid'];
    check(session_check($created['id']) === true, 'phiên hiện tại hợp lệ');
    session_issue(['user_id' => $created['id']]);
    $second = $_SESSION['sid'];
    check($first !== $second, 'đăng nhập mới sinh token phiên mới');
    check((int)one('SELECT COUNT(*) n FROM User_Sessions WHERE user_id=?', [$created['id']])['n'] === 1, 'mỗi tài khoản chỉ có một phiên');
    $_SESSION['sid'] = $first;
    check(session_check($created['id']) === false, 'phiên cũ bị từ chối sau khi đăng nhập mới');
    session_revoke($created['id']);
    check((int)one('SELECT COUNT(*) n FROM User_Sessions WHERE user_id=?', [$created['id']])['n'] === 0, 'đăng xuất xoá phiên');

    $fixtureId = $created['id'];
    query("UPDATE Users SET role='STAFF' WHERE user_id=?", [$fixtureId]);
    session_issue(['user_id' => $fixtureId]);
    query('UPDATE User_Sessions SET last_seen_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE) WHERE user_id=?', [$fixtureId]);
    check(!session_check($fixtureId), 'staff idle deadline ends the session');
    session_issue(['user_id' => $fixtureId]);
    query('UPDATE User_Sessions SET created_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 12 HOUR) WHERE user_id=?', [$fixtureId]);
    check(!session_check($fixtureId), 'activity does not extend the staff absolute deadline');
    query("UPDATE Users SET role='CUSTOMER' WHERE user_id=?", [$fixtureId]);
    session_issue(['user_id' => $fixtureId]);
    query('UPDATE User_Sessions SET last_seen_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 45 MINUTE) WHERE user_id=?', [$fixtureId]);
    $_SESSION['sid_seen'] = time() - 65;
    check(session_check($fixtureId) && (int)one('SELECT TIMESTAMPDIFF(MINUTE,last_seen_at,UTC_TIMESTAMP()) AS age FROM User_Sessions WHERE user_id=?', [$fixtureId])['age'] < 1,
        'customer session uses its own idle limit and refreshes activity');
    query('UPDATE User_Sessions SET created_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY) WHERE user_id=?', [$fixtureId]);
    check(!session_check($fixtureId), 'customer absolute deadline is independent of activity');
    session_revoke($fixtureId);

    $resetOld = auth_issue_reset_token($fixtureId);
    $resetNew = auth_issue_reset_token($fixtureId);
    check($resetNew !== $resetOld && (int)one("SELECT COUNT(*) AS n FROM Auth_Tokens WHERE user_id=? AND purpose='RESET_PASSWORD' AND used_at IS NULL AND revoked_at IS NULL", [$fixtureId])['n'] === 1,
        'only the newest issued reset token is active');


    check(auth_resend_verification('missing@example.com') === false, 'gửi lại cho email lạ không tiết lộ tài khoản');

    // Đặt lại mật khẩu qua email cho tài khoản chưa xác thực: xác thực email luôn và thu hồi token VERIFY_EMAIL cũ
    $unv = auth_signup('unverified-reset@example.com', 'OldSquatPass1!', 'Unverified Owner');
    $unvVerifyTok = auth_issue_token($unv['id']);
    $beforeUnvReset = glob($mailDir . '/*.eml') ?: [];
    check(auth_request_password_reset('unverified-reset@example.com') === true, 'gửi email đặt lại mật khẩu cho tài khoản chưa xác thực');
    $unvResetMails = array_values(array_diff(glob($mailDir . '/*.eml') ?: [], $beforeUnvReset));
    $unvResetBody = '';
    foreach ($unvResetMails as $mailFile) {
        foreach (preg_split('/Content-Transfer-Encoding: base64\r?\n\r?\n/', (string)file_get_contents($mailFile)) as $i => $part) {
            if ($i === 0) continue;
            $chunk = preg_split('/\r?\n--/', $part)[0];
            $unvResetBody .= base64_decode(preg_replace('/\s+/', '', $chunk), true) ?: '';
        }
    }
    check((bool)preg_match('/reset-password\.html\?token=([a-f0-9]{64})/', $unvResetBody, $unvMatch), 'email đặt lại mật khẩu cho tài khoản chưa xác thực có token');
    auth_reset_password($unvMatch[1], 'OwnerPass999!');
    check(one('SELECT email_verified_at FROM Users WHERE user_id=?', [$unv['id']])['email_verified_at'] !== null, 'đặt lại mật khẩu tự xác thực email tài khoản');
    rejected(fn() => auth_verify_email($unvVerifyTok), 'TOKEN_REVOKED', 'đặt lại mật khẩu thu hồi token xác thực cũ');

    // Cả email không tồn tại và mật khẩu sai phải nhận lỗi chung, không tạo phiên.
    $_SERVER['REMOTE_ADDR'] = '192.0.2.17';
    $loginError = static function (string $email): array {
        try {
            account_login(['email' => $email, 'password' => 'wrong-fixture-password']);
        } catch (ApiError $e) {
            return [$e->getCode(), $e->getMessage(), $e->apiCode];
        }
        throw new RuntimeException('Unexpected successful fixture login');
    };
    $unknown = $loginError('no-account@example.test');
    check($unknown[0] === 401 && $unknown === $loginError('user@example.com') && !isset($_SESSION['uid']),
        'P4: email không tồn tại và mật khẩu sai cùng lỗi 401 và không tạo phiên');
    check((int)one('SELECT attempts FROM Api_Rate_Limits WHERE bucket_key=?', [hash('sha256', 'auth-email|user@example.com')])['attempts'] === 1,
        'failed sign-in records a normalized email limit independent of IP');
    // Seed the policy boundary directly, without a burst of login requests.
    query('UPDATE Api_Rate_Limits SET attempts=25 WHERE bucket_key=?', [hash('sha256', 'auth-email|user@example.com')]);
    check($loginError('USER@example.com')[0] === 429, 'the account-wide limit blocks the next attempt at the seeded boundary');
    throttle_clear('auth-email', 'user@example.com');

    check(RATE_LIMIT_RETENTION_MINUTES > RATE_LIMIT_MAX_WINDOW_MINUTES,
        'P4: thời hạn dọn luôn dài hơn cửa sổ throttle lớn nhất');
    $badWindow = false;
    try {
        throttle('fixture-invalid-window', 'test', 5, RATE_LIMIT_MAX_WINDOW_MINUTES + 1);
    } catch (LogicException $e) {
        $badWindow = true;
    }
    check($badWindow, 'P4: không chấp nhận cửa sổ throttle vượt giới hạn cấu hình');

    // Kiểm thử giới hạn đăng nhập theo tổ hợp email + IP và throttle_clear()
    for ($i = 0; $i < 10; $i++) {
        throttle('auth-email-ip', 'user@example.com|203.0.113.9', 10);
    }
    $blockedAttacker = false;
    try {
        throttle('auth-email-ip', 'user@example.com|203.0.113.9', 10);
    } catch (ApiError $e) {
        $blockedAttacker = $e->getCode() === 429;
    }
    check($blockedAttacker, 'IP kẻ tấn công thử sai >10 lần bị chặn 429');
    throttle('auth-email-ip', 'user@example.com|198.51.100.5', 10);
    check(true, 'IP khác của chủ tài khoản không bị khóa lây');
    throttle_clear('auth-email-ip', 'user@example.com|203.0.113.9');
    check(one('SELECT bucket_key FROM Api_Rate_Limits WHERE bucket_key=?', [hash('sha256', 'auth-email-ip|user@example.com|203.0.113.9')]) === null, 'throttle_clear xóa bộ đếm cặp email+IP');

    echo 'Tất cả kiểm thử xác thực email/phiên đăng nhập đã đạt.' . PHP_EOL;
} finally {
    foreach (array_diff(glob($mailDir . '/*.eml') ?: [], $before) as $file) @unlink($file);
    if (preg_match('/^sportzone_auth_test_[a-f0-9]{12}$/D', $testDb)) $server->exec("DROP DATABASE `$testDb`");
}
