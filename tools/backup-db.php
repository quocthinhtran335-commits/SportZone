<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../api/core/bootstrap.php';

function backup_find_mysqldump(): ?string {
    $candidates = [];
    if (PHP_OS_FAMILY === 'Windows') {
        $candidates[] = 'C:\\xampp\\mysql\\bin\\mysqldump.exe';
    }
    $pathEnv = getenv('PATH') ?: '';
    $exeName = PHP_OS_FAMILY === 'Windows' ? 'mysqldump.exe' : 'mysqldump';
    foreach (explode(PATH_SEPARATOR, $pathEnv) as $dir) {
        $dir = trim($dir, " \t\"'");
        if ($dir !== '') {
            $candidates[] = rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $exeName;
        }
    }
    foreach ($candidates as $path) {
        if (is_file($path) && (PHP_OS_FAMILY === 'Windows' || is_executable($path))) {
            return $path;
        }
    }
    return null;
}

function backup_ini_escape(string $value): string {
    if (preg_match('/[\r\n\0]/', $value)) {
        throw new RuntimeException('Invalid control character in database configuration.');
    }
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
}

// Keep the same exclusively created handle throughout, including gzip finalization.
function backup_write($handle, $encoder, string $chunk, bool $finish = false): void {
    $data = $encoder ? @deflate_add($encoder, $chunk, $finish ? ZLIB_FINISH : ZLIB_NO_FLUSH) : $chunk;
    if ($data === false || ($data !== '' && @fwrite($handle, $data) !== strlen($data))) {
        throw new RuntimeException('Failed writing backup data.');
    }
}

function backup_verify(string $path, bool $gzip, int $rawBytes, string $digest): int {
    clearstatcache(true, $path);
    $size = @filesize($path);
    if (!$size || (!$gzip && $size !== $rawBytes)) {
        throw new RuntimeException('Backup size verification failed.');
    }
    $file = @fopen($path, 'rb');
    if (!$file) {
        throw new RuntimeException('Cannot reopen backup for verification.');
    }
    try {
        $decoder = $gzip ? inflate_init(ZLIB_ENCODING_GZIP) : null;
        $hash = hash_init('sha256');
        $bytes = 0;
        while (!feof($file)) {
            $chunk = @fread($file, 8192);
            if ($chunk === false || ($chunk === '' && !feof($file))) {
                throw new RuntimeException('Read failed during backup verification.');
            }
            if ($chunk === '') break;
            $data = $gzip ? @inflate_add($decoder, $chunk, ZLIB_NO_FLUSH) : $chunk;
            if ($data === false) {
                throw new RuntimeException('Gzip verification failed.');
            }
            $bytes += strlen($data);
            hash_update($hash, $data);
        }
        // A truncated gzip trailer can still yield every original SQL byte.
        if ($gzip && (inflate_get_status($decoder) !== ZLIB_STREAM_END || inflate_get_read_len($decoder) !== $size)) {
            throw new RuntimeException('Gzip stream verification failed.');
        }
        if ($bytes !== $rawBytes || hash_final($hash) !== $digest) {
            throw new RuntimeException('Backup content verification failed.');
        }
    } finally {
        fclose($file);
    }
    return $size;
}

function backup_require_private_permissions(string $path): void {
    if (PHP_OS_FAMILY === 'Windows') {
        // PHP chmod does not enforce POSIX modes here. Secure the Windows
        // user/temp and backup directories with appropriate OS ACLs.
        return;
    }
    if (!@chmod($path, 0600)) {
        throw new RuntimeException('Cannot restrict permissions on a backup temporary file.');
    }
    clearstatcache(true, $path);
    $mode = @fileperms($path);
    if ($mode === false || ($mode & 0777) !== 0600) {
        throw new RuntimeException('Cannot verify private backup temporary file permissions.');
    }
}

// The readable prefix is not sufficient to identify a database: sanitizing
// names can map different databases to the same filename. Also keep servers
// on different host/port pairs separate. `~` cannot occur in the old sanitized
// format, so legacy files with an ambiguous identity are never auto-pruned.
function backup_file_stem(string $host, string $port, string $name): string {
    $readable = substr(preg_replace('/[^A-Za-z0-9_.-]/', '_', $name) ?: 'database', 0, 64);
    return $readable . '~sz2_' . hash('sha256', $host . "\0" . $port . "\0" . $name);
}

function backup_prune(string $dir, string $stem, string $newName, int $keepDays): int {
    if ($keepDays === 0) return 0;
    $cutoff = time() - ($keepDays * 86400);
    $pattern = '/\A' . preg_quote($stem, '/') . '_[0-9]{8}_[0-9]{6}_[a-f0-9]{24}\.sql(?:\.gz)?\z/';
    $pruned = 0;
    foreach (@scandir($dir) ?: [] as $name) {
        if ($name === $newName || preg_match($pattern, $name) !== 1) continue;
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        clearstatcache(true, $path);
        // lstat checks the entry itself, not a symlink target. Only unlink an
        // eligible regular file in this directory; do not resolve and unlink a
        // target path. .part, legacy names and arbitrary SQL files never match.
        $stat = @lstat($path);
        if ($stat !== false && !is_link($path) && ($stat['mode'] & 0170000) === 0100000
            && $stat['mtime'] < $cutoff && @unlink($path)) {
            $pruned++;
        }
    }
    return $pruned;
}

$keepDays = 14;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--keep-days=') === 0) {
        $val = substr($arg, strlen('--keep-days='));
        if (filter_var($val, FILTER_VALIDATE_INT) === false || (int)$val < 0) {
            fwrite(STDERR, "Invalid --keep-days value: $val\n");
            exit(1);
        }
        $keepDays = (int)$val;
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php tools/backup-db.php [--keep-days=14]\n";
        echo "Use --keep-days=0 to disable pruning; only backups managed for the same database are pruned.\n";
        exit(0);
    } else {
        fwrite(STDERR, "Unknown option: $arg\n");
        exit(1);
    }
}

$mysqldump = backup_find_mysqldump();
if ($mysqldump === null) {
    fwrite(STDERR, "Error: mysqldump executable not found.\n");
    exit(1);
}

$dbHost = (string)($config['db_host'] ?? '127.0.0.1');
$dbPort = (string)($config['db_port'] ?? '3306');
$dbName = (string)($config['db_name'] ?? 'sports_shop_db');
$dbUser = (string)($config['db_user'] ?? 'root');
$dbPass = (string)($config['db_password'] ?? '');

if ($dbName === '' || str_starts_with($dbName, '-') || preg_match('/[\r\n\x00]/', $dbName)) {
    fwrite(STDERR, "Error: invalid database name.\n");
    exit(1);
}

$backupDir = __DIR__ . '/../storage/backups';
if (!is_dir($backupDir) && !@mkdir($backupDir, 0755, true) && !is_dir($backupDir)) {
    fwrite(STDERR, "Error: cannot create storage/backups directory.\n");
    exit(1);
}
$realBackupDir = realpath($backupDir);
if ($realBackupDir === false) {
    fwrite(STDERR, "Error: cannot resolve storage/backups directory.\n");
    exit(1);
}

$useGzip = function_exists('deflate_init') && function_exists('inflate_init');
$backupStem = backup_file_stem($dbHost, $dbPort, $dbName);
$defaultsFile = tempnam(sys_get_temp_dir(), 'sz_mycnf_');
if ($defaultsFile === false) {
    fwrite(STDERR, "Error: cannot create temporary defaults file.\n");
    exit(1);
}
$success = false;
$process = null;
$pipes = [];
$outHandle = null;
$partPath = null;

try {
    backup_require_private_permissions($defaultsFile);
    $filename = $backupStem . '_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(12))
        . ($useGzip ? '.sql.gz' : '.sql');
    $outPath = $realBackupDir . DIRECTORY_SEPARATOR . $filename;
    $cnf = "[client]\n"
        . 'user=' . backup_ini_escape($dbUser) . "\n"
        . 'password=' . backup_ini_escape($dbPass) . "\n"
        . 'host=' . backup_ini_escape($dbHost) . "\n"
        . 'port=' . backup_ini_escape($dbPort) . "\n";
    if (file_put_contents($defaultsFile, $cnf) !== strlen($cnf)) {
        throw new RuntimeException('Cannot write temporary MySQL defaults file.');
    }

    $cmd = [
        $mysqldump,
        '--defaults-extra-file=' . $defaultsFile,
        '--single-transaction',
        '--routines',
        '--triggers',
        '--default-character-set=utf8mb4',
        '--',
        $dbName,
    ];

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        // Never log raw diagnostics, which may echo connection details.
        2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
    ];

    $outHandle = @fopen($outPath . '.part', 'xb');
    if (!$outHandle) {
        throw new RuntimeException('Cannot create exclusive backup temporary file.');
    }
    $partPath = $outPath . '.part';
    backup_require_private_permissions($partPath);
    $encoder = $useGzip ? deflate_init(ZLIB_ENCODING_GZIP, ['level' => 9]) : null;
    if ($encoder === false) {
        throw new RuntimeException('Cannot initialize gzip backup stream.');
    }
    $hash = hash_init('sha256');

    $process = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Failed to launch mysqldump.');
    }

    fclose($pipes[0]);
    $pipes[0] = null;

    $rawBytes = 0;
    while (!feof($pipes[1])) {
        $chunk = fread($pipes[1], 65536);
        if ($chunk === false) {
            throw new RuntimeException('Failed reading mysqldump output.');
        }
        if ($chunk !== '') {
            backup_write($outHandle, $encoder, $chunk);
            hash_update($hash, $chunk);
            $rawBytes += strlen($chunk);
        }
    }

    fclose($pipes[1]);
    $pipes[1] = null;
    if ($encoder) {
        backup_write($outHandle, $encoder, '', true);
    }
    if (!@fflush($outHandle) || !@fclose($outHandle)) {
        throw new RuntimeException('Failed flushing or closing backup output.');
    }
    $outHandle = null;

    $exitCode = proc_close($process);
    $process = null;
    if ($exitCode !== 0) {
        throw new RuntimeException("mysqldump exited with code $exitCode.");
    }
    if ($rawBytes <= 0) {
        throw new RuntimeException('Backup output is empty.');
    }
    $fileSize = backup_verify($partPath, $useGzip, $rawBytes, hash_final($hash));

    // link + unlink is an atomic no-replace publish. PHP rename() can silently
    // overwrite an existing destination on POSIX, even after a file_exists check.
    if (!@link($partPath, $outPath)) {
        throw new RuntimeException('Cannot publish backup without overwriting an existing file.');
    }
    clearstatcache(true, $outPath);
    if (!is_file($outPath) || @filesize($outPath) !== $fileSize) {
        throw new RuntimeException('Final backup verification failed.');
    }

    $pruned = backup_prune($realBackupDir, $backupStem, $filename, $keepDays);

    $success = true;
    echo "Backup created: $outPath\n";
    echo "Size: $fileSize bytes\n";
    echo "Pruned old backups: $pruned\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Backup error: ' . $e->getMessage() . "\n");
} finally {
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) {
            @fclose($pipe);
        }
    }
    if (is_resource($outHandle)) {
        @fclose($outHandle);
    }
    if (is_resource($process)) {
        @proc_close($process);
    }
    @unlink($defaultsFile);
    if ($partPath !== null) {
        @unlink($partPath);
    }
}

exit($success ? 0 : 1);
