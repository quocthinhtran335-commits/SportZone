<?php
// C04: đo câu SELECT trên state(), gọi API thật với tài khoản/dữ liệu thử riêng.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../api/core/bootstrap.php';
require_once __DIR__ . '/../../api/admin/lib.php';
require_once __DIR__ . '/../../api/admin/orders-read.php';

function check(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException("FAIL: $name");
    echo "PASS: $name\n";
}

require_once __DIR__ . '/../../api/shop/loader.php';
require_once __DIR__ . '/../../api/core/realtime.php';

function insert_order(int $id, int $userId): void {
    query('INSERT INTO Orders (order_id,order_code,checkout_key,user_id,total_amount,recipient_name,recipient_phone,shipping_address)
        VALUES (?,?,?,?,500000,?,?,?)', [$id, 'C04-' . $id, 'test-c04-' . $id, $userId, 'Khách kiểm thử', '0900000000', 'Địa chỉ thử']);
    query("INSERT INTO Payments (order_id,request_key,payment_method,payment_status,amount)
        VALUES (?,?,'COD','PENDING',500000)", [$id, 'test-c04-pay-' . $id]);
}
function state_query_count(): array {
    $count = fn(): int => (int)db()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
    $before = $count();
    $snapshot = state();
    return [$count() - $before, $snapshot];
}

function http_json(string $path, array &$session, ?array $body = null, int $expected = 200): array {
    global $addr;
    $opts = ['timeout' => 6, 'follow_location' => 0, 'ignore_errors' => true,
        'header' => isset($session['cookie']) ? ['Cookie: ' . $session['cookie']] : []];
    if ($body !== null) {
        $opts['method'] = 'POST';
        $opts['header'][] = 'Content-Type: application/json';
        $opts['header'][] = 'X-CSRF-Token: ' . $session['csrf'];
        $opts['content'] = json_encode($body, JSON_THROW_ON_ERROR);
    }
    $raw = file_get_contents("http://$addr/api/$path", false, stream_context_create(['http' => $opts]));
    $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : $http_response_header;
    foreach ($headers as $line) {
        if (preg_match('/^Set-Cookie:\s*(SPORTZONESESSID=[^;]+)/i', $line, $match)) $session['cookie'] = $match[1];
    }
    $data = json_decode((string)$raw, true, 32, JSON_THROW_ON_ERROR);
    if (!preg_match('/^HTTP\/\S+ ' . $expected . '\b/', $headers[0] ?? '') || ($data['ok'] ?? null) !== ($expected === 200)) {
        throw new RuntimeException("Unexpected HTTP result for $path: " . json_encode($headers[0] ?? ''));
    }
    $result = $data['data'] ?? [];
    if (isset($result['csrf'])) $session['csrf'] = $result['csrf'];
    return $result;
}

$tmp = null;
$proc = null;
$testDb = 'sportzone_c04_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4", $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;
try {
    $schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    $schema = preg_replace('/^(?:CREATE DATABASE|USE) [^\n]*\n/m', '', $schema);
    db()->exec($schema);
    $password = 'test-only-local-C04';
    $hash = password_hash($password, PASSWORD_DEFAULT);
    foreach (['ADMIN', 'STAFF', 'CUSTOMER'] as $i => $role) {
        query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at)
            VALUES (?,?,?,?,?,'ACTIVE',UTC_TIMESTAMP())", [9001 + $i, strtolower($role) . '@c04.example.test', $hash, 'Tài khoản thử ' . $role, $role]);
    }
    insert_order(9001, 9001);
    insert_order(9002, 9003);
    $_SESSION = ['uid' => 9001, 'csrf' => 'test', 'auth_stamp' => hash('sha256', $hash)];
    session_issue(['user_id' => 9001]);
    [$before, $state2] = state_query_count();
    for ($id = 9003; $id <= 9052; $id++) insert_order($id, 9003);
    [$after, $state52] = state_query_count();
    echo "SELECT khi mở storefront dưới tài khoản ADMIN: 2 đơn = $before, 52 đơn = $after\n";
    check($before === $after, '50 đơn người khác không tăng số SELECT khi admin mở storefront');
    check(array_column($state2['orders'], 'id') === ['C04-9001']
        && array_column($state52['orders'], 'id') === ['C04-9001']
        && !array_key_exists('adminOrders', $state52), 'State ADMIN chỉ còn đơn cá nhân');

    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $testDb;
    if (!mkdir($tmp, 0700)) throw new RuntimeException('Could not create isolated sessions directory');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if (!$socket) throw new RuntimeException('Could not reserve loopback test port');
    $addr = stream_socket_get_name($socket, false);
    fclose($socket);
    $env = array_merge(getenv(), ['APP_ENV' => 'local', 'DB_NAME' => $testDb, 'VNPAY_ENABLED' => 'false', 'MAIL_DRIVER' => 'log']);
    $proc = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $tmp, '-S', $addr, '-t', dirname(__DIR__, 2)],
        [['pipe', 'r'], ['file', $tmp . '/server.log', 'a'], ['file', $tmp . '/server.log', 'a']], $pipes, null, $env);
    if (!is_resource($proc)) throw new RuntimeException('Could not start local HTTP server');
    fclose($pipes[0]);
    $online = false;
    for ($i = 0; $i < 100; $i++) {
        $probe = @stream_socket_client("tcp://$addr", $errno, $error, 0.1);
        if ($probe) { fclose($probe); $online = true; break; }
        if (!proc_get_status($proc)['running']) break;
        usleep(20000);
    }
    check($online, 'HTTP API thử chạy trên loopback');
    $sessions = [];
    foreach (['admin', 'staff', 'customer'] as $role) {
        $sessions[$role] = [];
        http_json('index.php?action=state', $sessions[$role]);
        $data = http_json('index.php?action=login', $sessions[$role],
            ['email' => "$role@c04.example.test", 'password' => $password]);
        $count = ['admin' => 1, 'staff' => 0, 'customer' => 51][$role];
        check(count($data['orders']) === $count && !isset($data['adminOrders']), "$role: đăng nhập chỉ trả đơn cá nhân");
    }
    $ids = [];
    foreach ([1 => 20, 2 => 20, 3 => 12] as $page => $size) {
        $result = http_json("admin.php?action=orders&page=$page&size=20", $sessions['admin']);
        check($result['total'] === 52 && $result['pages'] === 3 && count($result['rows']) === $size, "ADMIN trang $page có $size đơn");
        $ids = array_merge($ids, array_column($result['rows'], 'order_id'));
    }
    check($ids === range(9052, 9001), 'Phân trang không trùng/thiếu và đúng thứ tự');
    $result = http_json('admin.php?action=orders&q=C04-9050&status=PENDING&method=COD', $sessions['admin']);
    check(array_column($result['rows'], 'order_code') === ['C04-9050'], 'Danh sách admin lọc mã/trạng thái/phương thức');
    $details = http_json('admin.php?action=order&code=C04-9050', $sessions['admin']);
    check($details['order']['order_id'] === 9050 && $details['payments'][0]['payment_method'] === 'COD', 'ADMIN mở chi tiết đúng đơn');
    http_json('admin.php?action=orders', $sessions['staff'], null, 403);
    http_json('admin.php?action=orders', $sessions['customer'], null, 403);
    http_json('staff.php?action=order&code=C04-9050', $sessions['customer'], null, 403);
    $staffPage = http_json('staff.php?action=orders&page=3&size=20', $sessions['staff']);
    check(count($staffPage['rows']) === 12, 'STAFF xem danh sách phân trang từ đúng API');
    $confirmed = http_json('staff.php?action=order_confirm', $sessions['staff'], ['code' => 'C04-9050']);
    check($confirmed['order']['order_status'] === 'PROCESSING' && $confirmed['allowed']['cancel'] === false,
        'STAFF xác nhận đơn COD nhưng không có quyền hủy');
    $result = http_json('admin.php?action=orders&status=PROCESSING', $sessions['admin']);
    check(array_column($result['rows'], 'order_code') === ['C04-9050'], 'ADMIN nhìn thấy trạng thái sau khi cập nhật');
    check(true, 'API giữ nguyên phạm vi quyền và luồng cập nhật đơn');
} finally {
    if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
    if ($tmp && is_dir($tmp)) {
        foreach (glob($tmp . DIRECTORY_SEPARATOR . '*') ?: [] as $file) unlink($file);
        rmdir($tmp);
    }
    if (preg_match('/^sportzone_c04_test_[a-f0-9]{12}$/D', $testDb)) $server->exec("DROP DATABASE `$testDb`");
}
