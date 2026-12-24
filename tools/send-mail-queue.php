<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../api/core/bootstrap.php';
require_once __DIR__ . '/../api/core/mailer.php';

function mail_process_queue(int $limit = 20, int $maxAttempts = 5, bool $dryRun = false, ?callable $deliver = null): array {
    global $config;
    if ($limit < 1 || $limit > 100) {
        throw new InvalidArgumentException('Invalid --limit value (must be 1..100).');
    }
    if ($maxAttempts < 1 || $maxAttempts > 20) {
        throw new InvalidArgumentException('Invalid --max-attempts value (must be 1..20).');
    }

    $lockName = 'sz_mail_outbox_' . substr(hash('sha256', (string)($config['db_name'] ?? '')), 0, 32);
    $got = (int)(one('SELECT GET_LOCK(?, 0) AS got', [$lockName])['got'] ?? 0);
    if ($got !== 1) {
        return ['locked' => false, 'dry_run' => $dryRun, 'pending' => 0, 'sent' => 0, 'failed' => 0, 'retried' => 0];
    }

    try {
        $rows = query(
            "SELECT mail_id, recipient_email, subject, html_body, text_body, attempts
             FROM Mail_Outbox
             WHERE status='PENDING' AND attempts < ?
             ORDER BY mail_id ASC
             LIMIT $limit",
            [$maxAttempts]
        )->fetchAll();

        if ($dryRun) {
            return ['locked' => true, 'dry_run' => true, 'pending' => count($rows), 'sent' => 0, 'failed' => 0, 'retried' => 0];
        }

        $sender = $deliver ?? 'mail_deliver_now';
        $sent = 0;
        $failed = 0;
        $retried = 0;

        foreach ($rows as $row) {
            $id = (int)$row['mail_id'];
            $attempts = (int)$row['attempts'] + 1;
            // Persist attempt count before I/O so crashes cannot cause an infinite loop.
            query('UPDATE Mail_Outbox SET attempts=? WHERE mail_id=?', [$attempts, $id]);

            $ok = false;
            $error = '';
            try {
                $ok = (bool)$sender(
                    (string)$row['recipient_email'],
                    (string)$row['subject'],
                    (string)$row['html_body'],
                    (string)$row['text_body']
                );
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }

            if ($ok) {
                query("UPDATE Mail_Outbox SET status='SENT', sent_at=UTC_TIMESTAMP(), last_error=NULL WHERE mail_id=?", [$id]);
                $sent++;
            } else {
                $status = $attempts >= $maxAttempts ? 'FAILED' : 'PENDING';
                $msg = mb_substr($error !== '' ? $error : 'Delivery failed', 0, 500, 'UTF-8');
                query('UPDATE Mail_Outbox SET status=?, last_error=? WHERE mail_id=?', [$status, $msg, $id]);
                if ($status === 'FAILED') {
                    $failed++;
                } else {
                    $retried++;
                }
            }
        }

        return ['locked' => true, 'dry_run' => false, 'pending' => count($rows), 'sent' => $sent, 'failed' => $failed, 'retried' => $retried];
    } finally {
        query('SELECT RELEASE_LOCK(?)', [$lockName]);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $limit = 20;
    $maxAttempts = 5;
    $dryRun = false;
    $usage = "Usage: php tools/send-mail-queue.php [--dry-run] [--limit=20] [--max-attempts=5]\n";

    foreach (array_slice($argv ?? [], 1) as $arg) {
        if ($arg === '--dry-run') {
            $dryRun = true;
        } elseif (strpos($arg, '--limit=') === 0) {
            $val = substr($arg, strlen('--limit='));
            if (filter_var($val, FILTER_VALIDATE_INT) === false) {
                fwrite(STDERR, "Invalid --limit value: $val\n" . $usage);
                exit(2);
            }
            $limit = (int)$val;
        } elseif (strpos($arg, '--max-attempts=') === 0) {
            $val = substr($arg, strlen('--max-attempts='));
            if (filter_var($val, FILTER_VALIDATE_INT) === false) {
                fwrite(STDERR, "Invalid --max-attempts value: $val\n" . $usage);
                exit(2);
            }
            $maxAttempts = (int)$val;
        } elseif ($arg === '--help' || $arg === '-h') {
            echo $usage;
            exit(0);
        } else {
            fwrite(STDERR, "Unknown option: $arg\n" . $usage);
            exit(2);
        }
    }

    try {
        $result = mail_process_queue($limit, $maxAttempts, $dryRun);
        if (!$result['locked']) {
            echo "Mail queue worker is already running for this database.\n";
            exit(0);
        }
        if ($dryRun) {
            echo "Mail queue [DRY-RUN]: pending={$result['pending']}\n";
        } else {
            echo "Mail queue [APPLY]: processed={$result['pending']}, sent={$result['sent']}, retried={$result['retried']}, failed={$result['failed']}\n";
        }
        exit(0);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n" . $usage);
        exit(2);
    } catch (Throwable $e) {
        fwrite(STDERR, "Mail queue failed: " . $e->getMessage() . "\n");
        exit(1);
    }
}
