<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/api/core/bootstrap.php';

function migrate_table_exists(?PDO $pdo = null): bool {
    $pdo = $pdo ?? db();
    $stmt = $pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schema_migrations'");
    return (int)$stmt->fetchColumn() > 0;
}

function migrate_ensure_table(?PDO $pdo = null): void {
    $pdo = $pdo ?? db();
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `schema_migrations` (
            `version` VARCHAR(100) PRIMARY KEY,
            `checksum` CHAR(64) NOT NULL,
            `applied_at` DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
}

function migrate_discover(?string $dir = null): array {
    $dir = $dir ?? (dirname(__DIR__) . '/database/migrations');
    if (!is_dir($dir)) {
        throw new RuntimeException('Migrations directory not found: ' . $dir);
    }
    $files = scandir($dir);
    if ($files === false) {
        throw new RuntimeException('Unable to read migrations directory: ' . $dir);
    }
    $migrations = [];
    foreach ($files as $file) {
        if (preg_match('/^(?:0[3-9]|[1-9]\d)_.*\.sql$/', $file) !== 1) {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $file;
        if (!is_file($path)) {
            continue;
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Unable to read migration file: ' . $path);
        }
        $normalized = str_replace("\r\n", "\n", $raw);
        $migrations[] = [
            'version' => $file,
            'path' => $path,
            'checksum' => hash('sha256', $normalized),
        ];
    }
    usort($migrations, static fn(array $a, array $b): int => strcmp($a['version'], $b['version']));
    return $migrations;
}

function migrate_split_sql(string $sql): array {
    if (str_starts_with($sql, "\xEF\xBB\xBF")) {
        $sql = substr($sql, 3);
    }
    // Respect $config['db_name'] by stripping hardcoded USE sports_shop_db statements.
    $sql = preg_replace('/^\s*USE\s+`?sports_shop_db`?\s*;\s*(?:\r?\n|$)/mi', '', $sql) ?? $sql;

    $statements = [];
    $buffer = '';
    $len = strlen($sql);
    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $inLineComment = false;
    $inBlockComment = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = $i + 1 < $len ? $sql[$i + 1] : '';

        if ($inLineComment) {
            if ($ch === "\n") {
                $inLineComment = false;
                $buffer .= "\n";
            }
            continue;
        }
        if ($inBlockComment) {
            if ($ch === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }

        if (!$inSingle && !$inDouble && !$inBacktick) {
            if ($ch === '-' && $next === '-') {
                $third = $i + 2 < $len ? $sql[$i + 2] : '';
                if ($third === '' || $third === ' ' || $third === "\t" || $third === "\r" || $third === "\n") {
                    $inLineComment = true;
                    $i++;
                    continue;
                }
            }
            if ($ch === '#') {
                $inLineComment = true;
                continue;
            }
            if ($ch === '/' && $next === '*' && ($i + 2 >= $len || $sql[$i + 2] !== '!')) {
                $inBlockComment = true;
                $i++;
                continue;
            }
        }

        if ($ch === "'" && !$inDouble && !$inBacktick) {
            $buffer .= $ch;
            if ($inSingle) {
                if ($next === "'") {
                    $buffer .= $next;
                    $i++;
                } else {
                    $inSingle = false;
                }
            } else {
                $inSingle = true;
            }
            continue;
        }

        if ($ch === '"' && !$inSingle && !$inBacktick) {
            $buffer .= $ch;
            if ($inDouble) {
                if ($next === '"') {
                    $buffer .= $next;
                    $i++;
                } else {
                    $inDouble = false;
                }
            } else {
                $inDouble = true;
            }
            continue;
        }

        if ($ch === '`' && !$inSingle && !$inDouble) {
            $buffer .= $ch;
            if ($inBacktick) {
                if ($next === '`') {
                    $buffer .= $next;
                    $i++;
                } else {
                    $inBacktick = false;
                }
            } else {
                $inBacktick = true;
            }
            continue;
        }

        if (($inSingle || $inDouble) && $ch === '\\') {
            $buffer .= $ch;
            if ($next !== '') {
                $buffer .= $next;
                $i++;
            }
            continue;
        }

        if (!$inSingle && !$inDouble && !$inBacktick && $ch === ';') {
            $stmt = trim($buffer);
            if ($stmt !== '') {
                $statements[] = $stmt;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $tail = trim($buffer);
    if ($tail !== '') {
        $statements[] = $tail;
    }
    return $statements;
}

function migrate_recorded(?PDO $pdo = null): array {
    $pdo = $pdo ?? db();
    if (!migrate_table_exists($pdo)) {
        return [];
    }
    $rows = $pdo->query('SELECT version, checksum, applied_at FROM schema_migrations ORDER BY version ASC')->fetchAll();
    $map = [];
    foreach ($rows as $row) {
        $map[$row['version']] = $row;
    }
    return $map;
}

// Khóa theo tên schema trên cùng máy chủ MySQL/MariaDB; không phụ thuộc thư mục checkout.
function migrate_lock_name(PDO $pdo): string {
    $schema = $pdo->query('SELECT IF(@@lower_case_table_names = 0, DATABASE(), LOWER(DATABASE()))')->fetchColumn();
    if (!is_string($schema) || $schema === '') {
        throw new RuntimeException('No database selected for migration.');
    }
    return 'sportzone:migrate:' . substr(hash('sha256', $schema), 0, 40);
}

function migrate_with_lock(PDO $pdo, callable $fn): array {
    $name = migrate_lock_name($pdo);
    $request = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $request->execute([$name]);
    $result = $request->fetchColumn();
    $request->closeCursor();
    if ((string)$result !== '1') {
        throw new RuntimeException('Cannot acquire migration lock for this database. Wait for the other migration/backfill to finish and retry.');
    }
    try {
        return $fn();
    } finally {
        try {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$name]);
            $release->closeCursor();
        } catch (PDOException $e) {
            // MySQL releases locks when the connection is lost. Keep the original failure, if any.
            error_log('SportZone: could not explicitly release migration lock.');
        }
    }
}

function migrate_run(array $options = []): array {
    $mode = (string)($options['mode'] ?? 'apply');
    if (!in_array($mode, ['apply', 'status', 'baseline'], true)) {
        throw new InvalidArgumentException('Unsupported migration mode: ' . $mode);
    }
    $pdo = $options['pdo'] ?? db();
    $dir = $options['dir'] ?? null;
    $discovered = migrate_discover(is_string($dir) ? $dir : null);

    if ($mode === 'status') {
        $recorded = migrate_recorded($pdo);
        $items = [];
        $seen = [];
        foreach ($discovered as $m) {
            $v = $m['version'];
            $seen[$v] = true;
            if (isset($recorded[$v])) {
                $match = hash_equals($recorded[$v]['checksum'], $m['checksum']);
                $items[] = [
                    'version' => $v,
                    'status' => $match ? 'applied' : 'checksum_mismatch',
                    'applied_at' => $recorded[$v]['applied_at'],
                    'checksum' => $m['checksum'],
                    'recorded_checksum' => $recorded[$v]['checksum'],
                ];
            } else {
                $items[] = [
                    'version' => $v,
                    'status' => 'pending',
                    'applied_at' => null,
                    'checksum' => $m['checksum'],
                    'recorded_checksum' => null,
                ];
            }
        }
        foreach ($recorded as $v => $row) {
            if (!isset($seen[$v])) {
                $items[] = [
                    'version' => $v,
                    'status' => 'recorded_extra',
                    'applied_at' => $row['applied_at'],
                    'checksum' => $row['checksum'],
                    'recorded_checksum' => $row['checksum'],
                ];
            }
        }
        return ['mode' => 'status', 'items' => $items, 'total' => count($discovered)];
    }

    return migrate_with_lock($pdo, static fn(): array => migrate_apply_locked($pdo, $mode, $discovered));
}

function migrate_apply_locked(PDO $pdo, string $mode, array $discovered): array {
    migrate_ensure_table($pdo);
    $recorded = migrate_recorded($pdo);
    $insert = $pdo->prepare('INSERT INTO schema_migrations (version, checksum, applied_at) VALUES (?, ?, UTC_TIMESTAMP())');

    if ($mode === 'baseline') {
        $baselined = [];
        $skipped = [];
        foreach ($discovered as $m) {
            $v = $m['version'];
            if (isset($recorded[$v])) {
                $skipped[] = $v;
                continue;
            }
            $insert->execute([$v, $m['checksum']]);
            $baselined[] = $v;
        }
        return ['mode' => 'baseline', 'baselined' => $baselined, 'skipped' => $skipped, 'total' => count($discovered)];
    }

    $applied = [];
    $skipped = [];
    foreach ($discovered as $m) {
        $v = $m['version'];
        if (isset($recorded[$v])) {
            if (!hash_equals($recorded[$v]['checksum'], $m['checksum'])) {
                throw new RuntimeException("Checksum mismatch for already applied migration: $v");
            }
            $skipped[] = $v;
            continue;
        }
        $sql = file_get_contents($m['path']);
        if ($sql === false) {
            throw new RuntimeException('Unable to read migration file: ' . $m['path']);
        }
        foreach (migrate_split_sql($sql) as $stmt) {
            $pdo->exec($stmt);
        }
        $insert->execute([$v, $m['checksum']]);
        $applied[] = $v;
    }

    return ['mode' => 'apply', 'applied' => $applied, 'skipped' => $skipped, 'total' => count($discovered)];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $args = array_slice($argv ?? [], 1);
    $mode = 'apply';
    foreach ($args as $arg) {
        if ($arg === '--status') {
            if ($mode !== 'apply') {
                fwrite(STDERR, "Chi chon mot che do (--status hoac --baseline).\n");
                exit(1);
            }
            $mode = 'status';
        } elseif ($arg === '--baseline') {
            if ($mode !== 'apply') {
                fwrite(STDERR, "Chi chon mot che do (--status hoac --baseline).\n");
                exit(1);
            }
            $mode = 'baseline';
        } elseif ($arg === '--help' || $arg === '-h') {
            echo "Dung: php tools/migrate.php [--status | --baseline]\n";
            exit(0);
        } else {
            fwrite(STDERR, "Tham so khong hop le: $arg\nDung: php tools/migrate.php [--status | --baseline]\n");
            exit(1);
        }
    }

    try {
        $result = migrate_run(['mode' => $mode]);
        if ($mode === 'status') {
            foreach ($result['items'] as $item) {
                $when = $item['applied_at'] ?? '-';
                echo sprintf("[%s] %s (%s)\n", strtoupper($item['status']), $item['version'], $when);
            }
        } elseif ($mode === 'baseline') {
            echo 'Baselined: ' . ($result['baselined'] ? implode(', ', $result['baselined']) : 'none') . PHP_EOL;
            echo 'Skipped: ' . ($result['skipped'] ? implode(', ', $result['skipped']) : 'none') . PHP_EOL;
        } else {
            echo 'Applied: ' . ($result['applied'] ? implode(', ', $result['applied']) : 'none') . PHP_EOL;
            echo 'Skipped: ' . ($result['skipped'] ? implode(', ', $result['skipped']) : 'none') . PHP_EOL;
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
