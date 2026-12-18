<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/api/core/bootstrap.php';
require_once __DIR__ . '/migrate.php';

function backfill_validate_scope(mixed $before, bool $all): ?string {
    if (($before !== null) === $all) {
        throw new InvalidArgumentException('Chon dung mot pham vi: --before="YYYY-MM-DD HH:MM:SS" (UTC) hoac --all.');
    }
    if ($before === null) return null;
    if (!is_string($before)) throw new InvalidArgumentException('Gia tri --before khong hop le.');
    $before = trim($before);
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $before, new DateTimeZone('UTC'));
    if (!$dt || $dt->format('Y-m-d H:i:s') !== $before) {
        throw new InvalidArgumentException('Gia tri --before phai dung dinh dang UTC "YYYY-MM-DD HH:MM:SS".');
    }
    return $before;
}

function backfill_parse_args(array $args): array {
    $confirm = false;
    $force = false;
    $before = null;
    $all = false;
    $help = false;

    $count = count($args);
    for ($i = 0; $i < $count; $i++) {
        $arg = $args[$i];
        if ($arg === '--confirm') {
            $confirm = true;
        } elseif ($arg === '--force') {
            $force = true;
        } elseif ($arg === '--help' || $arg === '-h') {
            $help = true;
        } elseif ($arg === '--all') {
            $all = true;
        } elseif (str_starts_with($arg, '--before=')) {
            if ($before !== null) throw new InvalidArgumentException('Chi truyen mot --before.');
            $before = substr($arg, 9);
        } elseif ($arg === '--before') {
            if ($before !== null) throw new InvalidArgumentException('Chi truyen mot --before.');
            if ($i + 1 >= $count) {
                throw new InvalidArgumentException('Thieu gia tri cho --before="YYYY-MM-DD HH:MM:SS".');
            }
            $before = $args[++$i];
        } else {
            throw new InvalidArgumentException("Tham so khong hop le: $arg");
        }
    }

    if (!$help) $before = backfill_validate_scope($before, $all);

    return [
        'confirm' => $confirm,
        'force' => $force,
        'before' => $before,
        'all' => $all,
        'help' => $help,
    ];
}

function backfill_legacy_emails(array $options = []): array {
    $confirm = !empty($options['confirm']);
    $force = !empty($options['force']);
    $before = backfill_validate_scope($options['before'] ?? null, !empty($options['all']));
    $pdo = $options['pdo'] ?? db();
    if ($confirm) {
        return migrate_with_lock($pdo, static fn(): array => backfill_run($pdo, $before, true, $force));
    }
    return backfill_run($pdo, $before, false, $force);
}

function backfill_run(PDO $pdo, ?string $before, bool $confirm, bool $force): array {
    if ($confirm) migrate_ensure_table($pdo);

    $existing = null;
    if (migrate_table_exists($pdo)) {
        $existingStmt = $pdo->prepare('SELECT version, applied_at FROM schema_migrations WHERE version = ?');
        $existingStmt->execute(['backfill_legacy_verified_emails']);
        $existing = $existingStmt->fetch() ?: null;
    }

    if ($confirm && $existing !== null && !$force) {
        throw new RuntimeException(
            'Backfill legacy emails da duoc thuc hien truoc do luc '
            . $existing['applied_at']
            . ' UTC. Truyen --force neu thuc su muon chay lai.'
        );
    }

    $where = 'email_verified_at IS NULL';
    $params = [];
    if ($before !== null) {
        $where .= ' AND created_at <= ?';
        $params[] = $before;
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) AS n FROM Users WHERE $where");
    $countStmt->execute($params);
    $pending = (int)$countStmt->fetchColumn();

    if (!$confirm) {
        return [
            'dry_run' => true,
            'pending' => $pending,
            'updated' => 0,
            'already_recorded' => $existing !== null,
            'recorded_at' => $existing['applied_at'] ?? null,
            'before' => $before,
        ];
    }

    $checksum = hash('sha256', 'backfill_legacy_verified_emails|' . ($before ?? 'all'));
    $pdo->beginTransaction();
    try {
        $updStmt = $pdo->prepare("UPDATE Users SET email_verified_at = COALESCE(created_at, UTC_TIMESTAMP()) WHERE $where");
        $updStmt->execute($params);
        $updated = $updStmt->rowCount();

        $recStmt = $pdo->prepare(
            'INSERT INTO schema_migrations (version, checksum, applied_at) VALUES (?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE checksum = VALUES(checksum), applied_at = VALUES(applied_at)'
        );
        $recStmt->execute(['backfill_legacy_verified_emails', $checksum]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'dry_run' => false,
        'pending' => $pending,
        'updated' => $updated,
        'already_recorded' => $existing !== null,
        'before' => $before,
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $opts = backfill_parse_args(array_slice($argv ?? [], 1));
        if ($opts['help']) {
            echo "Dung: php tools/backfill-legacy-emails.php (--before=\"YYYY-MM-DD HH:MM:SS\" | --all) [--confirm] [--force]\n";
            echo "Mac dinh (khong co --confirm) chi chay dry-run va dem so tai khoan chua xac thuc.\n";
            exit(0);
        }
        $res = backfill_legacy_emails($opts);
        if ($res['dry_run']) {
            echo '[DRY-RUN] So tai khoan co email_verified_at IS NULL'
                . ($res['before'] !== null ? " (created_at <= {$res['before']} UTC)" : '')
                . ": {$res['pending']}\n";
            if ($res['already_recorded']) {
                echo "[INFO] schema_migrations da ghi nhan 'backfill_legacy_verified_emails' luc {$res['recorded_at']} UTC.\n";
            }
            echo "Chay voi --confirm de thuc hien cap nhat.\n";
        } else {
            echo "[OK] Da cap nhat email_verified_at cho {$res['updated']} tai khoan va ghi nhan 'backfill_legacy_verified_emails'.\n";
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
