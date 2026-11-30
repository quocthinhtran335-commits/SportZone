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

if ($dbName === '') {
    fwrite(STDERR, "Error: database name is empty.\n");
    exit(1);
}

$backupDir = __DIR__ . '/../storage/backups';
if (!is_dir($backupDir) && !@mkdir($backupDir, 0755, true)) {
    fwrite(STDERR, "Error: cannot create storage/backups directory.\n");
    exit(1);
}
$realBackupDir = realpath($backupDir);
if ($realBackupDir === false) {
    fwrite(STDERR, "Error: cannot resolve storage/backups directory.\n");
    exit(1);
}

$useGzip = function_exists('gzopen');
$safeDbName = preg_replace('/[^A-Za-z0-9_.-]/', '_', $dbName) ?: 'database';
$filename = $safeDbName . '_' . gmdate('Ymd_His') . ($useGzip ? '.sql.gz' : '.sql');
$outPath = $realBackupDir . DIRECTORY_SEPARATOR . $filename;

$defaultsFile = tempnam(sys_get_temp_dir(), 'sz_mycnf_');
if ($defaultsFile === false) {
    fwrite(STDERR, "Error: cannot create temporary defaults file.\n");
    exit(1);
}
$stderrFile = tempnam(sys_get_temp_dir(), 'sz_dump_err_');
if ($stderrFile === false) {
    @unlink($defaultsFile);
    fwrite(STDERR, "Error: cannot create temporary stderr file.\n");
    exit(1);
}

$success = false;
$process = null;
$pipes = [];
$outHandle = null;

try {
    @chmod($defaultsFile, 0600);
    @chmod($stderrFile, 0600);
    $cnf = "[client]\n"
        . 'user=' . backup_ini_escape($dbUser) . "\n"
        . 'password=' . backup_ini_escape($dbPass) . "\n"
        . 'host=' . backup_ini_escape($dbHost) . "\n"
        . 'port=' . backup_ini_escape($dbPort) . "\n";
    if (file_put_contents($defaultsFile, $cnf) === false) {
        throw new RuntimeException('Cannot write temporary MySQL defaults file.');
    }

    $cmd = [
        $mysqldump,
        '--defaults-extra-file=' . $defaultsFile,
        '--single-transaction',
        '--routines',
        '--triggers',
        '--default-character-set=utf8mb4',
        $dbName,
    ];

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['file', $stderrFile, 'w'],
    ];

    $process = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Failed to launch mysqldump.');
    }

    fclose($pipes[0]);
    $pipes[0] = null;

    $outHandle = $useGzip ? @gzopen($outPath, 'wb9') : @fopen($outPath, 'wb');
    if ($outHandle === false) {
        $outHandle = null;
        throw new RuntimeException('Cannot open backup output file for writing.');
    }

    $rawBytes = 0;
    while (!feof($pipes[1])) {
        $chunk = fread($pipes[1], 65536);
        if ($chunk === false) {
            throw new RuntimeException('Failed reading mysqldump output.');
        }
        if ($chunk !== '') {
            $written = $useGzip ? gzwrite($outHandle, $chunk) : fwrite($outHandle, $chunk);
            if ($written === false || $written !== strlen($chunk)) {
                throw new RuntimeException('Failed writing backup data.');
            }
            $rawBytes += strlen($chunk);
        }
    }

    fclose($pipes[1]);
    $pipes[1] = null;
    if ($useGzip) {
        gzclose($outHandle);
    } else {
        fclose($outHandle);
    }
    $outHandle = null;

    $exitCode = proc_close($process);
    $process = null;
    $stderr = is_file($stderrFile) ? (string)file_get_contents($stderrFile) : '';
    if ($exitCode !== 0) {
        $msg = trim($stderr);
        throw new RuntimeException($msg !== '' ? "mysqldump exited with code $exitCode: $msg" : "mysqldump exited with code $exitCode.");
    }

    clearstatcache(true, $outPath);
    $fileSize = is_file($outPath) ? (int)filesize($outPath) : 0;
    if ($rawBytes <= 0 || $fileSize <= 0) {
        throw new RuntimeException('Backup output is empty.');
    }

    $realOutPath = realpath($outPath);
    $pruned = 0;
    $cutoff = time() - ($keepDays * 86400);
    $prefix = rtrim($realBackupDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    foreach (array_merge(glob($realBackupDir . DIRECTORY_SEPARATOR . '*.sql.gz') ?: [], glob($realBackupDir . DIRECTORY_SEPARATOR . '*.sql') ?: []) as $oldFile) {
        $realOld = realpath($oldFile);
        if ($realOld === false || !is_file($realOld) || strpos($realOld, $prefix) !== 0) {
            continue;
        }
        if ($realOutPath !== false && $realOld === $realOutPath) {
            continue;
        }
        $mtime = @filemtime($realOld);
        if ($mtime !== false && $mtime < $cutoff && @unlink($realOld)) {
            $pruned++;
        }
    }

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
        if ($useGzip) {
            @gzclose($outHandle);
        } else {
            @fclose($outHandle);
        }
    }
    if (is_resource($process)) {
        @proc_close($process);
    }
    @unlink($defaultsFile);
    @unlink($stderrFile);
    if (!$success && is_file($outPath)) {
        @unlink($outPath);
    }
}

exit($success ? 0 : 1);
