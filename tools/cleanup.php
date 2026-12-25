<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../api/core/bootstrap.php';

function cleanup_rate_limits(bool $apply = false): int {
    $where = 'window_start < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . RATE_LIMIT_RETENTION_MINUTES . ' MINUTE)';
    if (!$apply) {
        return (int)one("SELECT COUNT(*) AS n FROM Api_Rate_Limits WHERE $where")['n'];
    }
    return query("DELETE FROM Api_Rate_Limits WHERE $where")->rowCount();
}

function cleanup_auth_tokens(bool $apply = false): int {
    $where = 'expires_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)';
    if (!$apply) {
        return (int)one("SELECT COUNT(*) AS n FROM Auth_Tokens WHERE $where")['n'];
    }
    return query("DELETE FROM Auth_Tokens WHERE $where")->rowCount();
}

function cleanup_expired_user_sessions(bool $apply = false): int {
    $expiry = session_expiry_sql('u.role', 'User_Sessions.created_at', 'User_Sessions.last_seen_at');
    $where = "EXISTS (SELECT 1 FROM Users u WHERE u.user_id=User_Sessions.user_id AND $expiry)";
    if (!$apply) {
        return (int)one("SELECT COUNT(*) AS n FROM User_Sessions WHERE $where")['n'];
    }

    $total = 0;
    do {
        $deleted = query("DELETE FROM User_Sessions WHERE $where ORDER BY user_id ASC LIMIT 500")->rowCount();
        $total += $deleted;
    } while ($deleted === 500);
    return $total;
}

function cleanup_chats(bool $apply = false, array $retention = []): int {
    $guestDays = max(0, (int)($retention['guest_days'] ?? $retention['guestDays'] ?? $retention['guest'] ?? 30));
    $closedDays = max(0, (int)($retention['closed_days'] ?? $retention['closedDays'] ?? $retention['closed'] ?? 30));
    $userDays = max(0, (int)($retention['user_days'] ?? $retention['userDays'] ?? $retention['user'] ?? 90));

    $where = "(user_id IS NULL AND COALESCE(updated_at, created_at) < DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$guestDays} DAY))"
        . " OR (status = 'CLOSED' AND COALESCE(updated_at, created_at) < DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$closedDays} DAY))"
        . " OR (user_id IS NOT NULL AND status = 'OPEN' AND COALESCE(updated_at, created_at) < DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$userDays} DAY))";

    if (!$apply) {
        return (int)one("SELECT COUNT(*) AS n FROM Chat_Sessions WHERE $where")['n'];
    }

    $total = 0;
    do {
        $deleted = query("DELETE FROM Chat_Sessions WHERE $where ORDER BY session_id ASC LIMIT 500")->rowCount();
        $total += $deleted;
    } while ($deleted === 500);

    return $total;
}

function cleanup_normalize_image_name(string $url): ?string {
    $trimmed = trim($url);
    if ($trimmed === '') {
        return null;
    }
    $isRemote = (bool)preg_match('#^https?://#i', $trimmed);
    $path = parse_url($trimmed, PHP_URL_PATH);
    if (!is_string($path) || $path === '') {
        return null;
    }
    $path = str_replace('\\', '/', $path);
    if ($isRemote && stripos($path, '/images/') === false) {
        return null;
    }
    $path = ltrim($path, './');
    if (preg_match('#(?:^|/)images/([^/]+)$#i', $path, $m)) {
        $name = $m[1];
    } elseif (strpos($path, '/') === false) {
        $name = $path;
    } else {
        $name = basename($path);
    }
    if ($name === '' || $name === '.' || $name === '..') {
        return null;
    }
    return PHP_OS_FAMILY === 'Windows' ? strtolower($name) : $name;
}

// Static category covers in assets/js/modules/products.js have no DB row.
function cleanup_static_category_covers(): array {
    return [
        'running-white-01.jpg',
        'basketball-nike-ja9746-400.png',
        'football-nike-vapor-16.png',
        'volleyball-white-01.jpg',
        'badminton-racket-01.png',
        'running-apparel-white-01.jpg',
        'volleyball-clothing-01.jpg',
        'football-clothing-01.jpg',
    ];
}

function cleanup_orphan_images(bool $apply = false, int $minAgeHours = 24, bool $allImages = false, ?string $imagesDir = null): array {
    $dir = $imagesDir ?? (__DIR__ . '/../images');
    $realDir = realpath($dir);
    if ($realDir === false || !is_dir($realDir)) {
        return ['scanned' => 0, 'orphans' => [], 'deleted' => 0];
    }

    $referenced = [];
    foreach (cleanup_static_category_covers() as $cover) {
        $referenced[cleanup_normalize_image_name($cover)] = true;
    }
    $rows = query('SELECT image_url AS url FROM Product_Images UNION ALL SELECT logo_url AS url FROM Brands WHERE logo_url IS NOT NULL')->fetchAll();
    foreach ($rows as $row) {
        $name = cleanup_normalize_image_name((string)($row['url'] ?? ''));
        if ($name !== null) {
            $referenced[$name] = true;
        }
    }

    $minAgeHours = max(0, $minAgeHours);
    $cutoff = time() - ($minAgeHours * 3600);
    $prefix = rtrim($realDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    $entries = scandir($realDir);
    if ($entries === false) {
        return ['scanned' => 0, 'orphans' => [], 'deleted' => 0];
    }

    $scanned = 0;
    $orphans = [];
    $deleted = 0;

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || $entry === '.htaccess') {
            continue;
        }
        $fullPath = $realDir . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($fullPath) || is_link($fullPath)) {
            continue;
        }
        $realFile = realpath($fullPath);
        if ($realFile === false || !is_file($realFile) || strpos($realFile, $prefix) !== 0) {
            continue;
        }

        $scanned++;

        if (!$allImages && strpos($entry, 'admin-') !== 0) {
            continue;
        }
        if ($minAgeHours > 0) {
            $mtime = @filemtime($realFile);
            if ($mtime === false || $mtime > $cutoff) {
                continue;
            }
        }

        $lookupKey = PHP_OS_FAMILY === 'Windows' ? strtolower($entry) : $entry;
        if (isset($referenced[$lookupKey])) {
            continue;
        }

        $orphans[] = $entry;
        if ($apply && @unlink($realFile)) {
            $deleted++;
        }
    }

    return [
        'scanned' => $scanned,
        'orphans' => $orphans,
        'deleted' => $deleted,
    ];
}

function cleanup_mail_logs(bool $apply = false, int $maxDays = 7, ?string $mailDir = null): int {
    $dir = $mailDir ?? (__DIR__ . '/../storage/mail');
    $realDir = realpath($dir);
    if ($realDir === false || !is_dir($realDir)) {
        return 0;
    }

    $maxDays = max(0, $maxDays);
    $cutoff = time() - ($maxDays * 86400);
    $prefix = rtrim($realDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $count = 0;

    foreach (glob($realDir . DIRECTORY_SEPARATOR . '*.eml') ?: [] as $file) {
        if (is_link($file)) {
            continue;
        }
        $realFile = realpath($file);
        if ($realFile === false || !is_file($realFile) || strpos($realFile, $prefix) !== 0) {
            continue;
        }
        if ($maxDays > 0) {
            $mtime = @filemtime($realFile);
            if ($mtime === false || $mtime > $cutoff) {
                continue;
            }
        }
        if ($apply) {
            // Delete the scanned entry, never the target of a substituted link.
            if (!is_link($file) && @unlink($file)) {
                $count++;
            }
        } else {
            $count++;
        }
    }

    return $count;
}

function cleanup_mail_outbox(bool $apply = false, int $maxDays = 14): int {
    $maxDays = max(0, $maxDays);
    $where = "status IN ('SENT','FAILED') AND updated_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$maxDays} DAY)";
    if (!$apply) {
        return (int)one("SELECT COUNT(*) AS n FROM Mail_Outbox WHERE $where")['n'];
    }

    $total = 0;
    do {
        $deleted = query("DELETE FROM Mail_Outbox WHERE $where ORDER BY mail_id ASC LIMIT 500")->rowCount();
        $total += $deleted;
    } while ($deleted === 500);

    return $total;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $args = array_slice($argv ?? [], 1);
    $apply = false;
    $dryRun = false;
    $all = false;
    $allImages = false;
    $confirmAllImages = false;
    $imageAgeHours = 24;
    $targets = [
        'rate_limits' => false,
        'tokens' => false,
        'chats' => false,
        'sessions' => false,
        'images' => false,
        'mail_logs' => false,
        'mail_outbox' => false,
    ];

    foreach ($args as $arg) {
        if ($arg === '--apply') {
            $apply = true;
        } elseif ($arg === '--dry-run') {
            $dryRun = true;
        } elseif ($arg === '--all') {
            $all = true;
        } elseif ($arg === '--rate-limits') {
            $targets['rate_limits'] = true;
        } elseif ($arg === '--tokens') {
            $targets['tokens'] = true;
        } elseif ($arg === '--chats') {
            $targets['chats'] = true;
        } elseif ($arg === '--sessions') {
            $targets['sessions'] = true;
        } elseif ($arg === '--images') {
            $targets['images'] = true;
        } elseif ($arg === '--mail-logs') {
            $targets['mail_logs'] = true;
        } elseif ($arg === '--mail-outbox') {
            $targets['mail_outbox'] = true;
        } elseif ($arg === '--all-images') {
            $allImages = true;
        } elseif ($arg === '--confirm-all-images') {
            $confirmAllImages = true;
        } elseif (strpos($arg, '--image-age-hours=') === 0) {
            $val = substr($arg, strlen('--image-age-hours='));
            if (filter_var($val, FILTER_VALIDATE_INT) === false || (int)$val < 0) {
                fwrite(STDERR, "Invalid --image-age-hours value: $val\n");
                exit(1);
            }
            $imageAgeHours = (int)$val;
        } elseif ($arg === '--help' || $arg === '-h') {
            echo "Usage: php tools/cleanup.php [--dry-run|--apply] [--all] [--rate-limits] [--tokens] [--chats] [--sessions] [--images] [--mail-logs] [--mail-outbox] [--image-age-hours=24] [--all-images --confirm-all-images]\n";
            exit(0);
        } else {
            fwrite(STDERR, "Unknown option: $arg\n");
            exit(1);
        }
    }

    if ($allImages && (!$confirmAllImages || (!$all && !$targets['images']))) {
        fwrite(STDERR, "--all-images requires --confirm-all-images and an explicit --images or --all target. It still defaults to dry-run.\n");
        exit(1);
    }
    if (!$allImages && $confirmAllImages) {
        fwrite(STDERR, "--confirm-all-images requires --all-images.\n");
        exit(1);
    }

    if ($dryRun) {
        $apply = false;
    }

    if ($all || !in_array(true, $targets, true)) {
        foreach ($targets as $k => $_) {
            $targets[$k] = true;
        }
    }

    $mode = $apply ? 'APPLY' : 'DRY-RUN';
    echo "SportZone cleanup [$mode]\n";

    try {
        if ($targets['rate_limits']) {
            $n = cleanup_rate_limits($apply);
            echo ($apply ? "Deleted" : "Would delete") . " Api_Rate_Limits: $n\n";
        }
        if ($targets['tokens']) {
            $n = cleanup_auth_tokens($apply);
            echo ($apply ? "Deleted" : "Would delete") . " Auth_Tokens: $n\n";
        }
        if ($targets['sessions']) {
            $n = cleanup_expired_user_sessions($apply);
            echo ($apply ? "Deleted" : "Would delete") . " expired User_Sessions: $n\n";
        }
        if ($targets['chats']) {
            $retention = is_array($config['chat_retention'] ?? null) ? $config['chat_retention'] : [];
            $n = cleanup_chats($apply, $retention);
            echo ($apply ? "Deleted" : "Would delete") . " Chat_Sessions: $n\n";
        }
        if ($targets['images']) {
            $res = cleanup_orphan_images($apply, $imageAgeHours, $allImages);
            echo "Images scanned: {$res['scanned']}, orphans: " . count($res['orphans'])
                . ($apply ? ", deleted: {$res['deleted']}" : ' (dry-run)') . "\n";
        }
        if ($targets['mail_logs']) {
            $n = cleanup_mail_logs($apply, 7);
            echo ($apply ? "Deleted" : "Would delete") . " mail logs (*.eml): $n\n";
        }
        if ($targets['mail_outbox']) {
            $n = cleanup_mail_outbox($apply);
            echo ($apply ? "Deleted" : "Would delete") . " Mail_Outbox: $n\n";
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "Cleanup failed: " . $e->getMessage() . "\n");
        exit(1);
    }

    exit(0);
}
