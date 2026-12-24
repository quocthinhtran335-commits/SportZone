<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../../api/core/bootstrap.php';
require __DIR__ . '/../../api/core/auth.php';
require __DIR__ . '/../../tools/send-mail-queue.php';
require __DIR__ . '/../../tools/cleanup.php';

function check(bool $condition, string $name): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $name);
    }
    echo 'PASS: ' . $name . PHP_EOL;
}

$testDb = 'sportzone_mail_outbox_' . bin2hex(random_bytes(6));
$server = new PDO(
    "mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'],
    $config['db_password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;
$config['app_url'] = 'http://localhost/SportZone';
$config['mail'] = [
    'driver' => 'log',
    'from' => 'no-reply@sportzone.local',
    'from_name' => 'SportZone',
    'async' => true,
];

$mailDir = dirname(__DIR__, 2) . '/storage/mail';
$beforeFiles = is_dir($mailDir) ? (glob($mailDir . '/*.eml') ?: []) : [];

try {
    $schemaPath = dirname(__DIR__, 2) . '/database/01_install_new.sql';
    $sql = file_get_contents($schemaPath);
    if ($sql === false) {
        throw new RuntimeException('Cannot read 01_install_new.sql');
    }
    $sql = preg_replace('/^\s*(CREATE\s+DATABASE|USE)\b[^;]*;\s*$/im', '', $sql) ?? $sql;
    db()->exec($sql);

    // 1. Auth flows enqueue into Mail_Outbox without writing .eml synchronously.
    $signup = auth_signup('outbox-user@example.com', 'Passw0rd!', 'Outbox Tester');
    check($signup['sent'] === true && $signup['mailFailed'] === false, 'auth_signup queues verification email successfully');

    $resent = auth_resend_verification('outbox-user@example.com');
    check($resent === true, 'auth_resend_verification queues verification email successfully');

    $reset = auth_request_password_reset('outbox-user@example.com');
    check($reset === true, 'auth_request_password_reset queues reset email successfully');

    $afterEnqueueFiles = is_dir($mailDir) ? (glob($mailDir . '/*.eml') ?: []) : [];
    check(count(array_diff($afterEnqueueFiles, $beforeFiles)) === 0, 'async mode writes 0 .eml files synchronously');

    $queued = query('SELECT mail_id, recipient_email, status, attempts, sent_at FROM Mail_Outbox ORDER BY mail_id ASC')->fetchAll();
    check(count($queued) === 3, 'Mail_Outbox contains 3 queued emails');
    foreach ($queued as $row) {
        check(
            $row['recipient_email'] === 'outbox-user@example.com'
            && $row['status'] === 'PENDING'
            && (int)$row['attempts'] === 0
            && $row['sent_at'] === null,
            'queued row #' . $row['mail_id'] . ' starts PENDING with 0 attempts'
        );
    }

    // 2. Dry-run reports pending count without sending or incrementing attempts.
    $dry = mail_process_queue(20, 5, true);
    check(
        $dry['locked'] === true
        && $dry['dry_run'] === true
        && $dry['pending'] === 3
        && $dry['sent'] === 0
        && $dry['failed'] === 0
        && $dry['retried'] === 0,
        'mail_process_queue dry-run reports 3 pending without modifying queue'
    );
    check((int)one('SELECT SUM(attempts) AS s FROM Mail_Outbox')['s'] === 0, 'dry-run does not increment attempts');
    check(count(array_diff(is_dir($mailDir) ? (glob($mailDir . '/*.eml') ?: []) : [], $beforeFiles)) === 0, 'dry-run writes no .eml files');

    // 3. Apply delivers real .eml files and marks rows SENT.
    $applied = mail_process_queue(20, 5, false);
    check(
        $applied['locked'] === true
        && $applied['dry_run'] === false
        && $applied['pending'] === 3
        && $applied['sent'] === 3
        && $applied['failed'] === 0
        && $applied['retried'] === 0,
        'mail_process_queue delivers all 3 queued emails'
    );
    $deliveredFiles = array_values(array_diff(is_dir($mailDir) ? (glob($mailDir . '/*.eml') ?: []) : [], $beforeFiles));
    check(count($deliveredFiles) === 3, '3 .eml files written by mail queue worker');

    $sentRows = query('SELECT status, attempts, sent_at, last_error FROM Mail_Outbox')->fetchAll();
    foreach ($sentRows as $row) {
        check(
            $row['status'] === 'SENT'
            && (int)$row['attempts'] === 1
            && $row['sent_at'] !== null
            && $row['last_error'] === null,
            'delivered row marked SENT with attempts=1 and sent_at set'
        );
    }

    // 4. Retry-to-FAILED when delivery keeps returning false.
    $retryId = mail_enqueue('retry@example.com', 'Retry test', '<p>hi</p>', 'hi');
    $r1 = mail_process_queue(20, 2, false, static fn(): bool => false);
    $row1 = one('SELECT status, attempts, last_error FROM Mail_Outbox WHERE mail_id=?', [$retryId]);
    check(
        $r1['retried'] === 1 && $r1['failed'] === 0 && $row1['status'] === 'PENDING' && (int)$row1['attempts'] === 1,
        'first failed attempt keeps row PENDING with attempts=1'
    );

    $r2 = mail_process_queue(20, 2, false, static fn(): bool => false);
    $row2 = one('SELECT status, attempts, last_error FROM Mail_Outbox WHERE mail_id=?', [$retryId]);
    check(
        $r2['retried'] === 0 && $r2['failed'] === 1 && $row2['status'] === 'FAILED' && (int)$row2['attempts'] === 2 && ($row2['last_error'] ?? '') !== '',
        'second failed attempt marks row FAILED with attempts=2'
    );

    $r3 = mail_process_queue(20, 2, false, static fn(): bool => true);
    check($r3['pending'] === 0 && $r3['sent'] === 0, 'FAILED row is not retried on subsequent run');

    // 5. Exception thrown by sender callback is captured in last_error.
    $excId = mail_enqueue('exc@example.com', 'Exception test', '<p>err</p>', 'err');
    $re = mail_process_queue(20, 2, false, static function (): bool {
        throw new RuntimeException('SMTP connection timed out');
    });
    $excRow = one('SELECT status, attempts, last_error FROM Mail_Outbox WHERE mail_id=?', [$excId]);
    check(
        $re['retried'] === 1
        && $excRow['status'] === 'PENDING'
        && (int)$excRow['attempts'] === 1
        && ($excRow['last_error'] ?? '') === 'SMTP connection timed out',
        'sender exception is persisted in last_error'
    );

    // 6. cleanup_mail_outbox removes only old SENT/FAILED rows, preserving old PENDING and recent SENT/FAILED.
    $oldSentId = mail_enqueue('old-sent@example.com', 'Old sent', '<p>1</p>', '1');
    $oldFailedId = mail_enqueue('old-failed@example.com', 'Old failed', '<p>2</p>', '2');
    $oldPendingId = mail_enqueue('old-pending@example.com', 'Old pending', '<p>3</p>', '3');
    query("UPDATE Mail_Outbox SET status='SENT', sent_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 20 DAY), updated_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 20 DAY) WHERE mail_id=?", [$oldSentId]);
    query("UPDATE Mail_Outbox SET status='FAILED', updated_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 20 DAY) WHERE mail_id=?", [$oldFailedId]);
    query("UPDATE Mail_Outbox SET status='PENDING', updated_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 20 DAY) WHERE mail_id=?", [$oldPendingId]);

    $wouldDelete = cleanup_mail_outbox(false, 14);
    check($wouldDelete === 2, 'cleanup_mail_outbox dry-run counts only old SENT and FAILED rows');
    $deleted = cleanup_mail_outbox(true, 14);
    check($deleted === 2, 'cleanup_mail_outbox apply deletes only old SENT and FAILED rows');

    check(one('SELECT mail_id FROM Mail_Outbox WHERE mail_id=?', [$oldSentId]) === null, 'old SENT row deleted');
    check(one('SELECT mail_id FROM Mail_Outbox WHERE mail_id=?', [$oldFailedId]) === null, 'old FAILED row deleted');
    check(one('SELECT mail_id FROM Mail_Outbox WHERE mail_id=?', [$oldPendingId]) !== null, 'old PENDING row preserved');
    check(one('SELECT mail_id FROM Mail_Outbox WHERE mail_id=?', [$retryId]) !== null, 'recent FAILED row preserved');
    check((int)one("SELECT COUNT(*) AS n FROM Mail_Outbox WHERE status='SENT'")['n'] === 3, 'recent SENT rows preserved');

    echo "ALL MAIL OUTBOX TESTS PASSED\n";
} finally {
    $afterAllFiles = is_dir($mailDir) ? (glob($mailDir . '/*.eml') ?: []) : [];
    foreach (array_diff($afterAllFiles, $beforeFiles) as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    $server->exec("DROP DATABASE IF EXISTS `$testDb`");
}
