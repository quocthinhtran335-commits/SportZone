<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../../api/core/auth.php';
require __DIR__ . '/../../api/admin/lib.php';
require __DIR__ . '/../../api/admin/users.php';

$testDb = 'sportzone_admin_role_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;

function review_role_check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    echo 'PASS: ' . $message . PHP_EOL;
}

function review_role_reject(callable $fn, int $status, string $code, string $message): void {
    try { $fn(); }
    catch (ApiError $e) {
        review_role_check($e->getCode() === $status && $e->apiCode === $code, $message);
        return;
    }
    throw new RuntimeException('FAIL: unexpected success: ' . $message);
}

try {
    $sql = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    db()->exec(preg_replace('/^(CREATE DATABASE|USE )[^
]*
/m', '', $sql));

    $fixtureHash = password_hash('DisposableFixtureOnly!', PASSWORD_DEFAULT);
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (101,'primary-admin@example.test',?,'Primary admin fixture','ADMIN','ACTIVE',UTC_TIMESTAMP()),
        (102,'second-admin@example.test',?,'Second admin fixture','ADMIN','ACTIVE',UTC_TIMESTAMP()),
        (103,'new-customer@example.test',?,'Customer fixture','CUSTOMER','ACTIVE',NULL)",
        [$fixtureHash, $fixtureHash, $fixtureHash]);
    $actor = ['user_id' => 101, 'role' => 'ADMIN'];
    $other = ['user_id' => 102, 'role' => 'ADMIN'];

    review_role_reject(fn() => a_user_update(['id' => 103, 'role' => 'STAFF'], $actor), 409,
        'EMAIL_UNVERIFIED', 'promotion asks for verified email');
    review_role_check(one('SELECT role,email_verified_at FROM Users WHERE user_id=103') === [
        'role' => 'CUSTOMER', 'email_verified_at' => null,
    ], 'rejected promotion leaves both the account role and verification untouched');

    $oldVerify = auth_issue_token(103);
    auth_verify_email($oldVerify);
    $pendingVerify = auth_issue_token(103);
    $pendingReset = auth_issue_reset_token(103);
    $_SESSION = [];
    session_issue(['user_id' => 103]);

    $out = a_user_update(['id' => 103, 'role' => 'STAFF'], $actor);
    review_role_check(($out['user']['role'] ?? null) === 'STAFF', 'promotion of an already verified customer succeeds');
    review_role_check(!session_check(103), 'role change removes the old active session');
    review_role_check((int)one("SELECT COUNT(*) AS n FROM Auth_Tokens WHERE user_id=103 AND purpose IN ('VERIFY_EMAIL','RESET_PASSWORD')
        AND token_hash IN (?,?) AND revoked_at IS NOT NULL", [
        hash('sha256', $pendingVerify), hash('sha256', $pendingReset),
    ])['n'] === 2, 'both pending token types are revoked on effective role change');

    a_user_update(['id' => 102, 'status' => 'BANNED'], $actor);
    review_role_reject(fn() => a_user_update(['id' => 103, 'status' => 'BANNED'], $other), 403,
        'ADMIN_ACCESS_CHANGED', 'user update checks the current role and status under lock');
    review_role_reject(fn() => a_user_reset_password(['id' => 103], $other), 403,
        'ADMIN_ACCESS_CHANGED', 'password reset checks the same active administrator set');
    $target = one('SELECT status,password_hash FROM Users WHERE user_id=103');
    review_role_check($target['status'] === 'ACTIVE' && hash_equals($fixtureHash, $target['password_hash']),
        'denied admin operations leave account status and password untouched');
} finally {
    if (preg_match('/^sportzone_admin_role_[a-f0-9]{12}$/D', $testDb)) $server->exec("DROP DATABASE `$testDb`");
}
