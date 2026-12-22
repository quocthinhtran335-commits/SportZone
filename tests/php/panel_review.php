<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../../api/core/bootstrap.php';
require_once __DIR__ . '/../../api/core/realtime.php';
require_once __DIR__ . '/../../api/admin/lib.php';
require_once __DIR__ . '/../../api/admin/catalog.php';

function panel_check(bool $passed, string $label): void {
    if (!$passed) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}

function panel_request(string $addr, string $path, array &$session, string $method = 'GET',
    ?array $json = null, bool $csrf = true): array {
    $headers = [];
    if (isset($session['cookie'])) $headers[] = 'Cookie: ' . $session['cookie'];
    if ($csrf && $method === 'POST' && isset($session['csrf'])) $headers[] = 'X-CSRF-Token: ' . $session['csrf'];
    $http = ['method' => $method, 'timeout' => 5, 'follow_location' => 0, 'ignore_errors' => true];
    if ($json !== null) {
        $http['content'] = json_encode($json, JSON_THROW_ON_ERROR);
        $headers[] = 'Content-Type: application/json';
    }
    $http['header'] = $headers;
    $body = file_get_contents('http://' . $addr . '/api/' . $path, false, stream_context_create(['http' => $http]));
    $response = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : $http_response_header;
    foreach ($response as $line) {
        if (preg_match('/^Set-Cookie:\s*(SPORTZONESESSID=[^;]+)/i', $line, $m)) $session['cookie'] = $m[1];
    }
    $data = json_decode((string)$body, true);
    if (is_array($data) && isset($data['data']['csrf'])) $session['csrf'] = $data['data']['csrf'];
    return [(int)(explode(' ', $response[0] ?? '')[1] ?? 0), $response, $body, $data];
}

// This fixture does not run against a project DB, copied data, public host or local override.
if (!in_array($config['db_host'], ['127.0.0.1', 'localhost'], true) || is_file(__DIR__ . '/../../api/core/config.local.php')) {
    throw new RuntimeException('Use an isolated loopback test DB and fresh checkout for this suite.');
}
$testDb = 'sz_panel_review_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4", $config['db_user'], $config['db_password']);
$server->exec("CREATE DATABASE $testDb CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;
$proc = null;
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $testDb;
try {
    $schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    db()->exec(preg_replace('/^(?:CREATE DATABASE|USE) [^\n]*\n/m', '', $schema));
    $password = 'local-panel-fixture-plain';
    $hash = password_hash($password, PASSWORD_DEFAULT);
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at)
           VALUES (9301,'admin@panel.example.test',?,'Synthetic Admin','ADMIN','ACTIVE',UTC_TIMESTAMP())", [$hash]);

    $fixture = ['categoryId' => (int)one('SELECT MIN(category_id) id FROM Categories')['id'], 'name' => 'Review Fixture',
        'targetGroup' => 'UNISEX', 'status' => 'ACTIVE', 'variants' => [['sku' => 'REVIEW-PANEL-1', 'price' => 200000]],
        'images' => [['url' => 'images/test-before.jpg', 'primary' => true]]];
    $actor = ['user_id' => 9301, 'role' => 'ADMIN'];
    $events = [];
    $config['realtime']['publish_handler'] = function (int $id) use (&$events): void {
        $events[] = [$id, db()->inTransaction(), product_primary_image_url($id)];
    };
    $created = a_product_save($fixture, $actor);
    $id = $fixture['id'] = $created['product']['product_id'];
    $fixture['variants'][0]['id'] = $created['variants'][0]['variant_id'];
    $fixture['images'][0]['id'] = $created['images'][0]['image_id'];
    $duplicate = $fixture;
    $duplicate['images'][] = $fixture['images'][0];
    try {
        a_product_save($duplicate, $actor);
        throw new LogicException('Expected duplicated image ID to be rejected');
    } catch (ApiError $e) {
        panel_check($e->getCode() === 422 && count(product_detail($id)['images']) === 1
            && product_primary_image_url($id) === 'images/test-before.jpg', 'Duplicate image IDs are rejected without modifying existing images');
    }
    a_product_save($fixture, $actor);
    panel_check(!$events, 'Identical image does not emit a new event');
    $fixture['images'][0]['url'] = 'images/test-after.jpg';
    a_product_save($fixture, $actor);
    panel_check($events === [[$id, false, 'images/test-after.jpg']], 'New primary image emits once, after commit');
    try {
        a_product_status(['id' => $id, 'status' => 'HIDDEN'], ['user_id' => 2147483647, 'role' => 'ADMIN']);
        throw new LogicException('Synthetic audit failure should reject the status change');
    } catch (PDOException $e) {
        panel_check(product_detail($id)['product']['status'] === 'ACTIVE', 'Failed audit rolls back the product status');
    }
    a_product_status(['id' => $id, 'status' => 'HIDDEN'], $actor);
    panel_check(product_detail($id)['product']['status'] === 'HIDDEN'
        && (int)one("SELECT COUNT(*) n FROM Admin_Audit_Logs WHERE action='product_status'")['n'] === 1,
        'Product status and audit commit together');

    if (!mkdir($tmp, 0700)) throw new RuntimeException('Cannot create isolated HTTP fixture directory');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if (!$socket) throw new RuntimeException('Cannot reserve loopback port');
    $addr = stream_socket_get_name($socket, false);
    fclose($socket);
    $env = array_replace(getenv(), ['APP_ENV' => 'local', 'DB_NAME' => $testDb, 'MAIL_DRIVER' => 'log']);
    $proc = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $tmp, '-S', $addr, '-t', dirname(__DIR__, 2)],
        [['pipe', 'r'], ['file', $tmp . '/server.log', 'a'], ['file', $tmp . '/server.log', 'a']], $pipes, null, $env);
    if (!is_resource($proc)) throw new RuntimeException('Cannot start loopback PHP');
    fclose($pipes[0]);
    $probe = false;
    for ($i = 0; $i < 100; $i++) {
        $probe = @stream_socket_client("tcp://$addr", $errno, $error, 0.1);
        if ($probe !== false) { fclose($probe); break; }
        if (!proc_get_status($proc)['running']) break;
        usleep(20000);
    }
    if ($probe === false) throw new RuntimeException('Cannot connect to loopback PHP');
    $session = [];
    panel_request($addr, 'admin.php?action=me', $session);
    [$status] = panel_request($addr, 'index.php?action=login', $session, 'POST',
        ['email' => 'admin@panel.example.test', 'password' => $password]);
    panel_check($status === 200, 'Fixture admin signs in through the normal storefront API');
    $path = 'admin.php?action=export&type=cashflow&from=2026-12-01&to=2026-12-31';
    [$status, $headers] = panel_request($addr, $path, $session);
    panel_check($status === 405 && in_array('Allow: POST', $headers, true), 'Admin CSV endpoint declares POST only');
    [$status, , , $result] = panel_request($addr, $path, $session, 'POST', csrf: false);
    panel_check($status === 403 && $result['code'] === 'CSRF_INVALID', 'CSV export requires the current session CSRF token');
    [$status, $headers, $data] = panel_request($addr, $path, $session, 'POST');
    panel_check($status === 200 && str_starts_with($data, "\xEF\xBB\xBF")
        && in_array('Content-Disposition: attachment; filename="sportzone-cashflow-2026-12-01_2026-12-31.csv"', $headers, true),
        'Authorized export downloads named UTF-8 CSV');
    query('UPDATE Api_Rate_Limits SET attempts=10 WHERE bucket_key=?', [hash('sha256', 'admin-csv-export|9301')]);
    [$status] = panel_request($addr, $path, $session, 'POST');
    panel_check($status === 429, 'Export rate limit reaches the per-admin threshold');
    panel_check((int)one("SELECT COUNT(*) n FROM Admin_Audit_Logs WHERE action='csv_export'")['n'] === 1,
        'Only the accepted export wrote an audit event');
} finally {
    if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
    if (is_dir($tmp)) {
        foreach (glob($tmp . '/*') ?: [] as $file) unlink($file);
        rmdir($tmp);
    }
    $server->exec("DROP DATABASE $testDb");
}
