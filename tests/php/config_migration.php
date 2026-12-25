<?php
// Kiểm thử config_validate() + migrate_run() + backfill trên database tạm, không chạm database cửa hàng.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../api/core/bootstrap.php';
require_once __DIR__ . '/../../tools/migrate.php';
require_once __DIR__ . '/../../tools/backfill-legacy-emails.php';

function check(bool $condition, string $name): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $name);
    }
    echo 'PASS: ' . $name . PHP_EOL;
}

function throws_runtime(callable $fn, string $name): void {
    try {
        $fn();
    } catch (RuntimeException $e) {
        check(true, $name);
        return;
    }
    throw new RuntimeException('FAIL: expected RuntimeException for ' . $name);
}

$origServer = $_SERVER;
try {
    // 1. Helper checks: localhost URLs & HTTPS request detection
    check(config_is_localhost_url(''), 'empty URL treated as localhost/invalid');
    check(config_is_localhost_url('http://localhost/SportZone'), 'localhost URL detected');
    check(config_is_localhost_url('https://127.0.0.1/SportZone'), '127.0.0.1 URL detected');
    check(config_is_localhost_url('https://[::1]/SportZone'), 'IPv6 ::1 URL detected');
    check(config_is_localhost_url('https://shop.local'), '*.local URL detected');
    check(config_is_localhost_url('https://app.localhost'), '*.localhost URL detected');
    check(config_is_localhost_url('https://ten-mien-cua-ban.vn'), 'placeholder domain detected');
    check(!config_is_localhost_url('https://shop.sportzone.vn'), 'public domain accepted');

    $_SERVER = [];
    check(!config_is_https_request(), 'empty $_SERVER is not HTTPS');
    $_SERVER = ['HTTPS' => 'off', 'SERVER_PORT' => '80'];
    check(!config_is_https_request(), 'HTTPS=off port 80 is not HTTPS');
    $_SERVER = ['HTTPS' => 'on'];
    check(config_is_https_request(), 'HTTPS=on detected as HTTPS');
    $_SERVER = ['SERVER_PORT' => '443'];
    check(config_is_https_request(), 'SERVER_PORT=443 string detected as HTTPS');
    $_SERVER = ['SERVER_PORT' => 443];
    check(config_is_https_request(), 'SERVER_PORT=443 int detected as HTTPS');
    $_SERVER = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_PROTO' => 'https'];
    check(!config_is_https_request(), 'forwarded protocol ignored without a configured proxy');
    check(config_is_https_request(['trusted_proxies' => ['192.0.2.10']]), 'forwarded HTTPS accepted from the configured proxy');

    // 2. Local config validation allows dev defaults even with $checkRequest=true
    $localCfg = [
        'app_env' => 'local',
        'app_url' => 'http://localhost/SportZone',
        'db_password' => '',
        'mail' => ['driver' => 'log', 'from' => 'no-reply@sportzone.local'],
        'vietqr' => ['enabled' => true, 'provider' => 'vietqr', 'bank_id' => '', 'bank_name' => '', 'account_no' => '', 'account_name' => ''],
        'vnpay' => ['enabled' => true, 'tmn_code' => '', 'hash_secret' => '', 'payment_url' => 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html', 'return_url' => 'http://localhost/return'],
    ];
    $_SERVER = ['HTTPS' => 'off', 'SERVER_PORT' => '80'];
    check(config_validate($localCfg, true) === [], 'local env skips production constraints');
    config_assert_valid($localCfg, true);
    check(true, 'config_assert_valid passes in local env');

    // 3. Valid production configuration
    // Presence-only fixtures. This test never connects to the example services.
    $fixture = '<synthetic-test-fixture-not-a-credential>';
    $validProd = [
        'app_env' => 'production',
        'app_url' => 'https://shop.example.com',
        'db_password' => $fixture,
        'mail' => [
            'driver' => 'smtp',
            'host' => 'smtp.example.com',
            'port' => 587,
            'username' => 'mailer@example.com',
            'password' => $fixture,
            'encryption' => 'tls',
            'from' => 'no-reply@example.com',
            'from_name' => 'SportZone',
        ],
        'vietqr' => [
            'enabled' => true,
            'provider' => 'payos',
            'bank_id' => $fixture,
            'bank_name' => $fixture,
            'account_no' => $fixture,
            'account_name' => $fixture,
        ],
        'payos' => [
            'client_id' => $fixture,
            'api_key' => $fixture,
            'checksum_key' => $fixture,
            'return_url' => 'https://shop.example.com/user/payment.php',
        ],
        'vnpay' => [
            'enabled' => true,
            'tmn_code' => $fixture,
            'hash_secret' => $fixture,
            'payment_url' => 'https://gateway.example.com/pay',
            'return_url' => 'https://shop.example.com/user/vnpay-return.php',
        ],
    ];

    check(config_validate($validProd, false) === [], 'valid production config passes without request check');
    $_SERVER = ['HTTPS' => 'on'];
    check(config_validate($validProd, true) === [], 'valid production config passes on HTTPS request');
    config_assert_valid($validProd, true);
    check(true, 'config_assert_valid passes on valid production config');
    $_SERVER = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_PROTO' => 'https', 'SERVER_PORT' => '80'];
    check(config_validate($validProd, true) === ['HTTPS request is required in production'], 'production ignores forwarded HTTPS without a trusted proxy');
    $prodProxy = $validProd + ['trusted_proxies' => ['192.0.2.10']];
    check(config_validate($prodProxy, true) === [], 'production detects proxy HTTPS from the config being validated');

    $prodMailDriver = $validProd;
    $prodMailDriver['mail'] = ['driver' => 'mail', 'from' => 'no-reply@sportzone.vn'];
    check(config_validate($prodMailDriver, false) === [], 'production mail.driver=mail with valid from passes');

    // 4. Negative production checks
    $_SERVER = ['HTTPS' => 'off', 'SERVER_PORT' => '80'];
    check(count(config_validate($validProd, true)) > 0, 'production rejects non-HTTPS request when checkRequest=true');
    throws_runtime(fn() => config_assert_valid($validProd, true), 'config_assert_valid throws on non-HTTPS request');

    $cases = [
        'http app_url' => static function (array $c): array { $c['app_url'] = 'http://shop.sportzone.vn'; return $c; },
        'localhost app_url' => static function (array $c): array { $c['app_url'] = 'https://localhost/SportZone'; return $c; },
        'placeholder app_url' => static function (array $c): array { $c['app_url'] = 'https://ten-mien-cua-ban.vn'; return $c; },
        'empty db_password' => static function (array $c): array { $c['db_password'] = '   '; return $c; },
        'mail.driver=log' => static function (array $c): array { $c['mail']['driver'] = 'log'; return $c; },
        'smtp missing host' => static function (array $c): array { $c['mail']['host'] = ''; return $c; },
        'smtp missing username' => static function (array $c): array { $c['mail']['username'] = ''; return $c; },
        'smtp missing password' => static function (array $c): array { $c['mail']['password'] = ''; return $c; },
        'smtp .local from' => static function (array $c): array { $c['mail']['from'] = 'no-reply@sportzone.local'; return $c; },
        'mail driver .local from' => static function (array $c): array { $c['mail'] = ['driver' => 'mail', 'from' => 'no-reply@sportzone.local']; return $c; },
        'vietqr missing bank_id' => static function (array $c): array { $c['vietqr']['bank_id'] = ''; return $c; },
        'payos missing client_id' => static function (array $c): array { $c['payos']['client_id'] = ''; return $c; },
        'payos missing api_key' => static function (array $c): array { $c['payos']['api_key'] = ''; return $c; },
        'payos missing checksum_key' => static function (array $c): array { $c['payos']['checksum_key'] = ''; return $c; },
        'payos http return_url' => static function (array $c): array { $c['payos']['return_url'] = 'http://shop.sportzone.vn/user/payment.php'; return $c; },
        'payos localhost return_url' => static function (array $c): array { $c['payos']['return_url'] = 'https://localhost/SportZone/user/payment.php'; return $c; },
        'vnpay missing tmn_code' => static function (array $c): array { $c['vnpay']['tmn_code'] = ''; return $c; },
        'vnpay missing hash_secret' => static function (array $c): array { $c['vnpay']['hash_secret'] = ''; return $c; },
        'vnpay http return_url' => static function (array $c): array { $c['vnpay']['return_url'] = 'http://shop.sportzone.vn/user/vnpay-return.php'; return $c; },
        'vnpay localhost return_url' => static function (array $c): array { $c['vnpay']['return_url'] = 'https://127.0.0.1/user/vnpay-return.php'; return $c; },
        'vnpay sandbox payment_url' => static function (array $c): array { $c['vnpay']['payment_url'] = 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html'; return $c; },
    ];
    foreach ($cases as $label => $mutator) {
        $mutated = $mutator($validProd);
        $errs = config_validate($mutated, false);
        check(count($errs) > 0, 'production rejects ' . $label);
    }
} finally {
    $_SERVER = $origServer;
}

// 5. Migration runner + backfill integration tests on temporary MySQL DBs
$testDb = 'sportzone_mig_test_' . bin2hex(random_bytes(6));
$testDbBase = 'sportzone_mig_test_' . bin2hex(random_bytes(6));
$server = new PDO(
    "mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'],
    $config['db_password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$server->exec("CREATE DATABASE `$testDbBase` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;

try {
    $installSql = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    if ($installSql === false) {
        throw new RuntimeException('Cannot read 01_install_new.sql');
    }
    $installSql = preg_replace('/^CREATE DATABASE[^\n]*\n/m', '', $installSql);
    $installSql = preg_replace('/^USE [^\n]*\n/m', '', $installSql);
    db()->exec($installSql);

    // Insert a newly registered unverified user and an admin user before running migrations
    query(
        "INSERT INTO Users (email, password_hash, full_name, role, status, email_verified_at) VALUES
        ('unverified@example.com', 'hash1', 'Unverified Customer', 'CUSTOMER', 'ACTIVE', NULL),
        ('admin-audit@example.com', 'hash2', 'Admin Tester', 'ADMIN', 'ACTIVE', UTC_TIMESTAMP())"
    );
    $unverifiedId = (int)one("SELECT user_id FROM Users WHERE email='unverified@example.com'")['user_id'];
    $adminId = (int)one("SELECT user_id FROM Users WHERE email='admin-audit@example.com'")['user_id'];

    $discovered = migrate_discover();
    $expectedVersions = array_column($discovered, 'version');
    check(
        $expectedVersions === [
            '03_vietqr_payos.sql',
            '04_email_verification_sessions.sql',
            '05_wishlist.sql',
            '06_migrations_and_ops.sql',
            '07_inventory_requests.sql',
            '08_review_schema.sql',
            '09_inventory_count_version.sql',
            '10_refund_retry_source.sql',
            '11_mail_outbox.sql',
        ],
        'migrate_discover finds numbered upgrade SQL files 03..11'
    );

    // So sánh cài mới với nâng cấp DB có dữ liệu nhưng chưa có bảng yêu cầu C09.
    $requestSchema = one('SHOW CREATE TABLE Inventory_Requests')['Create Table'];
    query('DROP TABLE Inventory_Requests');
    $mailOutboxSchema = one('SHOW CREATE TABLE Mail_Outbox')['Create Table'];
    query('DROP TABLE Mail_Outbox');

    // Emulate an existing installation without revision 08, then confirm
    // upgrading creates the same structures as the fresh installer.
    $reviewIndexes = query("SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX
        FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND INDEX_NAME IN ('idx_refund_order','idx_qr_provider_expiry')
        ORDER BY TABLE_NAME, SEQ_IN_INDEX")->fetchAll();
    check(count($reviewIndexes) === 4, 'fresh installer creates both new composite indexes');
    query('ALTER TABLE Refunds ADD INDEX idx_refund_fixture_fk (order_id), DROP INDEX idx_refund_order');
    query('ALTER TABLE QR_Payments DROP INDEX idx_qr_provider_expiry');
    query('ALTER TABLE Orders DROP COLUMN checkout_request_fingerprint');

    // Nâng cấp từ schema 09 không có nguồn khoản hoàn thử lại.
    $retryColumn = one("SELECT COLUMN_TYPE,IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='Refunds' AND COLUMN_NAME='retry_of_refund_id'");
    $retryFk = one("SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='Refunds' AND CONSTRAINT_NAME='fk_refund_retry'");
    check(($retryColumn['IS_NULLABLE'] ?? '') === 'YES' && ($retryFk['REFERENCED_COLUMN_NAME'] ?? '') === 'refund_id',
        'fresh installer defines nullable refund retry source FK');
    query('ALTER TABLE Refunds DROP FOREIGN KEY fk_refund_retry');
    query('ALTER TABLE Refunds DROP COLUMN retry_of_refund_id');

    // First run applies all discovered migrations
    $run1 = migrate_run(['mode' => 'apply']);
    check($run1['applied'] === $expectedVersions, 'first migrate_run applies all discovered migrations');
    check($run1['skipped'] === [], 'first migrate_run skips none');
    check(one('SHOW CREATE TABLE Inventory_Requests')['Create Table'] === $requestSchema, 'migrations 07 + 09 match the fresh-install Inventory_Requests schema');
    check(one('SHOW CREATE TABLE Mail_Outbox')['Create Table'] === $mailOutboxSchema, 'migration 11 matches the fresh-install Mail_Outbox schema');

    $actualReviewIndexes = query("SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX
        FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND INDEX_NAME IN ('idx_refund_order','idx_qr_provider_expiry')
        ORDER BY TABLE_NAME, SEQ_IN_INDEX")->fetchAll();
    check($actualReviewIndexes === $reviewIndexes, 'migration 08 matches fresh-install index definitions');
    $fingerprint = one("SELECT IS_NULLABLE, CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='Orders' AND COLUMN_NAME='checkout_request_fingerprint'");
    check(($fingerprint['IS_NULLABLE'] ?? '') === 'YES'
        && (int)($fingerprint['CHARACTER_MAXIMUM_LENGTH'] ?? 0) === 64, 'migration 08 adds nullable checkout replay fingerprint');

    check(one("SELECT COLUMN_TYPE,IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='Refunds' AND COLUMN_NAME='retry_of_refund_id'") === $retryColumn
        && one("SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='Refunds' AND CONSTRAINT_NAME='fk_refund_retry'") === $retryFk,
        'migration 10 matches fresh-install refund retry provenance');

    $recordedRows = query('SELECT version, checksum FROM schema_migrations ORDER BY version ASC')->fetchAll();
    check(array_column($recordedRows, 'version') === $expectedVersions, 'schema_migrations recorded all versions');
    foreach ($recordedRows as $row) {
        check((bool)preg_match('/^[a-f0-9]{64}$/D', $row['checksum']), 'schema_migrations stores sha256 checksum for ' . $row['version']);
    }

    // Critical check: migration 04 must NOT verify unverified users
    $uAfter1 = one('SELECT email_verified_at FROM Users WHERE user_id=?', [$unverifiedId]);
    check($uAfter1 !== null && $uAfter1['email_verified_at'] === null, 'unverified user email_verified_at remains NULL after migration');

    // Verify Admin_Audit_Logs FK and Chat_Sessions index
    query(
        "INSERT INTO Admin_Audit_Logs (actor_user_id, actor_role, action, target_type, target_id, summary) VALUES (?, 'ADMIN', 'test_action', 'user', ?, 'fk test')",
        [$adminId, (string)$unverifiedId]
    );
    check((int)one('SELECT COUNT(*) AS n FROM Admin_Audit_Logs WHERE actor_user_id=?', [$adminId])['n'] === 1, 'Admin_Audit_Logs FK to Users.user_id works');
    $chatIdx = one("SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Chat_Sessions' AND INDEX_NAME = 'idx_chat_session_updated'");
    check((int)($chatIdx['n'] ?? 0) === 2, 'Chat_Sessions has composite index idx_chat_session_updated(status, updated_at)');

    // Second run must be a no-op
    $run2 = migrate_run(['mode' => 'apply']);
    check($run2['applied'] === [], 'second migrate_run is a no-op');
    check($run2['skipped'] === $expectedVersions, 'second migrate_run skips all previously applied migrations');
    check((int)one('SELECT COUNT(*) AS n FROM schema_migrations')['n'] === count($expectedVersions), 'schema_migrations row count unchanged after second run');
    $uAfter2 = one('SELECT email_verified_at FROM Users WHERE user_id=?', [$unverifiedId]);
    check($uAfter2 !== null && $uAfter2['email_verified_at'] === null, 'unverified user email_verified_at still NULL after second migration run');

    // Status mode check
    $statusRes = migrate_run(['mode' => 'status']);
    $statuses = array_column($statusRes['items'], 'status', 'version');
    foreach ($expectedVersions as $v) {
        check(($statuses[$v] ?? '') === 'applied', "status mode reports applied for $v");
    }

    // Backfill dry-run, confirm, and duplicate guard
    $dry = backfill_legacy_emails(['confirm' => false, 'all' => true]);
    check($dry['dry_run'] === true && $dry['pending'] === 1 && $dry['updated'] === 0, 'backfill dry-run counts 1 unverified user without updating');
    check(one('SELECT email_verified_at FROM Users WHERE user_id=?', [$unverifiedId])['email_verified_at'] === null, 'backfill dry-run leaves email_verified_at NULL');

    $done = backfill_legacy_emails(['confirm' => true, 'all' => true]);
    check($done['dry_run'] === false && $done['updated'] === 1, 'backfill --confirm updates legacy unverified account');
    check(one('SELECT email_verified_at FROM Users WHERE user_id=?', [$unverifiedId])['email_verified_at'] !== null, 'backfill --confirm sets email_verified_at');
    check(one("SELECT version FROM schema_migrations WHERE version='backfill_legacy_verified_emails'") !== null, 'backfill recorded in schema_migrations');
    throws_runtime(fn() => backfill_legacy_emails(['confirm' => true, 'all' => true]), 'backfill refuses to run twice without --force');

    // Baseline mode test on second isolated DB
    $pdoBase = new PDO(
        "mysql:host={$config['db_host']};port={$config['db_port']};dbname={$testDbBase};charset=utf8mb4",
        $config['db_user'],
        $config['db_password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );
    $pdoBase->exec("SET time_zone = '+00:00'");
    $pdoBase->exec($installSql);
    $baseRes = migrate_run(['mode' => 'baseline', 'pdo' => $pdoBase]);
    check($baseRes['baselined'] === $expectedVersions, 'baseline mode records all unapplied versions without executing SQL');
    $afterBase = migrate_run(['mode' => 'apply', 'pdo' => $pdoBase]);
    check($afterBase['applied'] === [] && $afterBase['skipped'] === $expectedVersions, 'apply after baseline is a no-op');

    echo "All Phase 2 config & migration tests passed.\n";
} finally {
    if (preg_match('/^sportzone_mig_test_[a-f0-9]{12}$/D', $testDb)) {
        $server->exec("DROP DATABASE IF EXISTS `$testDb`");
    }
    if (preg_match('/^sportzone_mig_test_[a-f0-9]{12}$/D', $testDbBase)) {
        $server->exec("DROP DATABASE IF EXISTS `$testDbBase`");
    }
}
