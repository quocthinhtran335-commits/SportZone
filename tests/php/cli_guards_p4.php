<?php
declare(strict_types=1);
// Chỉ dùng schema, SQL và ảnh tạm tự tạo; không gọi dịch vụ bên ngoài.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../../tools/migrate.php';
require_once __DIR__ . '/../../tools/backfill-legacy-emails.php';

function cli_check(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $name);
    echo 'PASS: ' . $name . PHP_EOL;
}

function cli_reject(callable $fn, string $contains, string $name): void {
    try {
        $fn();
    } catch (Throwable $e) {
        cli_check(str_contains($e->getMessage(), $contains), $name . ' (' . $e->getMessage() . ')');
        return;
    }
    cli_check(false, $name);
}

function cli_run_script(string $path, array $args, array $env): array {
    $proc = proc_open([PHP_BINARY, $path, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($proc)) throw new RuntimeException('Cannot launch test PHP.');
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $out, $err];
}

$dbNames = ['sportzone_cli_p4_' . bin2hex(random_bytes(6)), 'sportzone_cli_p4_' . bin2hex(random_bytes(6))];
$tmp = sys_get_temp_dir() . '/sportzone_cli_p4_' . bin2hex(random_bytes(8));
$dsn = 'mysql:host=' . $config['db_host'] . ';port=' . $config['db_port'];
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$server = new PDO($dsn, $config['db_user'], $config['db_password'], $options);
$created = [];
try {
    foreach ($dbNames as $name) {
        $server->exec("CREATE DATABASE `$name`");
        $created[] = $name;
    }
    $connect = fn(string $name) => new PDO($dsn . ';dbname=' . $name, $config['db_user'], $config['db_password'], $options);
    [$db, $peer, $another] = [$connect($dbNames[0]), $connect($dbNames[0]), $connect($dbNames[1])];
    mkdir($tmp, 0700);
    mkdir("$tmp/database");
    file_put_contents("$tmp/database/03_test.sql", 'CREATE TABLE once_only (n INT); INSERT INTO once_only VALUES (1);');
    $migration = ['pdo' => $peer, 'dir' => "$tmp/database"];

    $locked = $db->prepare('SELECT GET_LOCK(?, 0)');
    $locked->execute([migrate_lock_name($db)]);
    cli_check($locked->fetchColumn() == 1, 'first connection holds the same schema lock');
    $locked->closeCursor();
    cli_reject(fn() => migrate_run($migration), 'migration lock', 'same schema cannot run migration apply concurrently');
    cli_reject(fn() => migrate_run(['mode' => 'baseline'] + $migration), 'migration lock', 'same schema cannot run migration baseline concurrently');
    cli_reject(fn() => backfill_legacy_emails(['pdo' => $peer, 'all' => true, 'confirm' => true]), 'migration lock', 'confirmed backfill shares the schema lock');
    cli_check(!migrate_table_exists($peer), 'lock contention prevented any DDL');
    $another->exec("CREATE TABLE Users (created_at DATETIME, email_verified_at DATETIME NULL)");
    cli_check(backfill_legacy_emails(['pdo' => $another, 'all' => true])['pending'] === 0
        && !migrate_table_exists($another), 'backfill preview never creates the migration table');
    cli_check(migrate_run(['pdo' => $another, 'dir' => "$tmp/database"])['applied'] === ['03_test.sql'], 'another schema can migrate independently');
    $release = $db->prepare('SELECT RELEASE_LOCK(?)');
    $release->execute([migrate_lock_name($db)]);
    $release->closeCursor();

    cli_check(migrate_run($migration)['applied'] === ['03_test.sql'], 'migration succeeds when lock freed');
    cli_check(migrate_run($migration)['skipped'] === ['03_test.sql'], 'later migration skips recorded work');
    cli_check((int)$peer->query('SELECT COUNT(*) FROM once_only')->fetchColumn() === 1, 'migration data written once');

    file_put_contents("$tmp/database/04_test_error.sql", 'INSERT INTO no_such_fixture_table VALUES (1);');
    cli_reject(fn() => migrate_run($migration), 'no_such_fixture_table', 'migration propagates SQL failure');
    cli_check(migrate_run(['mode' => 'baseline', 'pdo' => $db, 'dir' => "$tmp/database"])['baselined'] === ['04_test_error.sql'], 'different connection can lock schema after failure');

    cli_reject(fn() => backfill_parse_args(['--confirm']), 'pham vi', 'no implicit all for backfill CLI');
    cli_reject(fn() => backfill_parse_args(['--before=2026-01-01 00:00:00', '--all']), 'pham vi', 'backfill refuses conflicting scopes');
    cli_reject(fn() => backfill_parse_args(['--before=2026-02-30 00:00:00']), 'dinh dang UTC', 'backfill refuses impossible UTC date');
    cli_reject(fn() => backfill_legacy_emails(['pdo' => $peer]), 'pham vi', 'backfill library requires scope too');
    $db->exec("CREATE TABLE Users (created_at DATETIME, email_verified_at DATETIME NULL);
        INSERT INTO Users VALUES ('2026-01-01 00:00:00',NULL), ('2026-01-02 00:00:00',NULL)");
    $opts = ['pdo' => $peer] + backfill_parse_args(['--before', '2026-01-01 00:00:00']);
    cli_check(backfill_legacy_emails($opts)['pending'] === 1, 'backfill dry-run scopes cutoff inclusively');
    cli_check((int)$peer->query('SELECT COUNT(*) FROM Users WHERE email_verified_at IS NOT NULL')->fetchColumn() === 0, 'dry-run unchanged');
    $opts['confirm'] = true;
    cli_check(backfill_legacy_emails($opts)['updated'] === 1, 'confirm updates only selected users');
    cli_check((int)$peer->query('SELECT COUNT(*) FROM Users WHERE email_verified_at IS NULL')->fetchColumn() === 1, 'newer users stay unverified');

    // Execute the actual CLI against an isolated directory and a fixture schema.
    foreach (['tools', 'images', 'api', 'api/core'] as $path) mkdir("$tmp/$path");
    copy(__DIR__ . '/../../tools/cleanup.php', "$tmp/tools/cleanup.php");
    $bootstrap = realpath(__DIR__ . '/../../api/core/bootstrap.php');
    // Fixture scope wins even when the repository has a config.local.php.
    file_put_contents("$tmp/api/core/bootstrap.php", '<?php require ' . var_export($bootstrap, true)
        . '; $config["db_name"] = ' . var_export($dbNames[0], true) . ';');
    $images = "$tmp/images";
    foreach (['admin-fixture-orphan.png', 'fixture-orphan.png', 'fixture-keep.png'] as $image) file_put_contents("$images/$image", 'fixture');
    $db->exec("CREATE TABLE Product_Images (image_url VARCHAR(255)); CREATE TABLE Brands (logo_url VARCHAR(255));
        INSERT INTO Product_Images VALUES ('images/fixture-keep.png')");
    $env = array_merge(getenv(), ['DB_HOST' => $config['db_host'], 'DB_PORT' => (string)$config['db_port'],
        'DB_USER' => $config['db_user'], 'DB_PASSWORD' => $config['db_password'], 'DB_NAME' => $dbNames[0]]);
    $script = "$tmp/tools/cleanup.php";
    [$code, , $error] = cli_run_script($script, ['--images', '--all-images', '--apply'], $env);
    cli_check($code !== 0 && str_contains($error, '--confirm-all-images') && count(glob("$images/*")) === 3, 'all-images refuses deletion without confirmation');
    [$code, , $error] = cli_run_script($script, ['--all-images', '--confirm-all-images', '--apply'], $env);
    cli_check($code !== 0 && str_contains($error, 'explicit') && count(glob("$images/*")) === 3, 'all-images needs an explicit image target');
    [$code, $result] = cli_run_script($script, ['--images', '--image-age-hours=0'], $env);
    cli_check($code === 0 && str_contains($result, 'orphans: 1 (dry-run)') && count(glob("$images/*")) === 3, 'normal preview remains non-destructive and only includes admin uploads');
    $wide = ['--images', '--image-age-hours=0', '--all-images', '--confirm-all-images'];
    [$code, $result] = cli_run_script($script, $wide, $env);
    cli_check($code === 0 && str_contains($result, 'orphans: 2 (dry-run)') && count(glob("$images/*")) === 3, 'explicit expanded scope still defaults to dry-run');
    [$code, $result] = cli_run_script($script, [...$wide, '--apply'], $env);
    cli_check($code === 0 && str_contains($result, 'deleted: 2') && glob("$images/*") === ["$images/fixture-keep.png"], 'explicit apply removes only fixture orphans');
} finally {
    foreach ($created as $name) $server->exec("DROP DATABASE IF EXISTS `$name`");
    if (is_dir($tmp)) {
        $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iter as $entry) {
            if ($entry->isDir()) rmdir($entry->getPathname());
            else unlink($entry->getPathname());
        }
        rmdir($tmp);
    }
}
