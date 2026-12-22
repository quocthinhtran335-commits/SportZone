<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../api/core/bootstrap.php';

function request_guard_check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}

function request_guard_fails(int $expected, callable $fn, string $label): void {
    try {
        $fn();
    } catch (ApiError $e) {
        request_guard_check($e->getCode() === $expected, $label);
        return;
    }
    throw new RuntimeException('FAIL: expected HTTP ' . $expected . ' for ' . $label);
}

$originalServer = $_SERVER;
$originalConfig = $config;
$input = tempnam(sys_get_temp_dir(), 'sz_request_');
if ($input === false) throw new RuntimeException('Cannot create a temporary request body.');

try {
    foreach ([16 * 1024, 256 * 1024] as $limit) {
        $_SERVER = [];
        $a = ['label' => str_repeat('é', intdiv($limit, 2) - 8)];
        $body = str_pad(json_encode($a, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $limit);
        request_guard_check(strlen($body) === $limit, "$limit-byte UTF-8 fixture");
        file_put_contents($input, $body);
        request_guard_check(read_json_body($limit, $input) === $a, "accepts exactly $limit bytes");

        file_put_contents($input, $body . ' ');
        request_guard_fails(413, fn() => read_json_body($limit, $input), "rejects body over $limit bytes before decoding");

        $_SERVER = ['CONTENT_LENGTH' => (string)($limit + 1)];
        file_put_contents($input, '{}');
        request_guard_fails(413, fn() => read_json_body($limit, $input), "rejects declared length over $limit early");
    }

    $_SERVER = [];
    file_put_contents($input, 'null');
    request_guard_fails(422, fn() => read_json_body(16 * 1024, $input), 'rejects non-array JSON as before');
    file_put_contents($input, '{');
    try {
        read_json_body(16 * 1024, $input);
        throw new RuntimeException('FAIL: expected malformed JSON to throw');
    } catch (JsonException) {
        request_guard_check(true, 'malformed JSON still throws JsonException');
    }

    $v4 = ['trusted_proxies' => ['192.0.2.10']];
    $v6 = ['trusted_proxies' => ['2001:db8::2']];
    $_SERVER = ['HTTPS' => 'on', 'REMOTE_ADDR' => '192.0.2.11'];
    request_guard_check(config_is_https_request(), 'direct HTTPS works without any configured proxy');
    $_SERVER = ['SERVER_PORT' => 443];
    request_guard_check(config_is_https_request(), 'direct port 443 still works');
    $_SERVER = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_PROTO' => 'https'];
    request_guard_check(!config_is_https_request(), 'forwarded protocol is ignored by default');
    request_guard_check(config_is_https_request($v4), 'configured IPv4 proxy may report HTTPS');
    request_guard_check(!config_is_https_request(['trusted_proxies' => '192.0.2.10']), 'misconfigured proxy list fails closed');
    $_SERVER['REMOTE_ADDR'] = '192.0.2.11';
    request_guard_check(!config_is_https_request($v4), 'an unrelated peer is not a trusted proxy');
    $_SERVER = ['REMOTE_ADDR' => '2001:0db8:0:0:0:0:0:2', 'HTTP_X_FORWARDED_PROTO' => 'HTTPS'];
    request_guard_check(config_is_https_request($v6), 'equivalent IPv6 address spelling is accepted');
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
    request_guard_check(!config_is_https_request($v6), 'trusted proxy reporting HTTP does not indicate HTTPS');
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https, https';
    request_guard_check(!config_is_https_request($v6), 'a proxy must report a single unambiguous scheme');

    $config['trusted_proxies'] = ['192.0.2.10', '2001:db8:0:0:0:0:0:2'];
    $_SERVER = ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_FOR' => '203.0.113.4'];
    request_guard_check(client_ip() === '198.51.100.7', 'a direct connection uses its remote address');
    $_SERVER = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7, 2001:db8::2'];
    request_guard_check(client_ip() === '198.51.100.7', 'a configured proxy chain resolves to the client address');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.8';
    request_guard_check(client_ip() === '198.51.100.8', 'distinct normal clients behind a proxy have distinct addresses');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = 'not-an-address';
    request_guard_check(client_ip() === '192.0.2.10', 'malformed forwarding metadata falls back to remote address');
    $_SERVER = ['REMOTE_ADDR' => '::ffff:192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '::ffff:198.51.100.8'];
    request_guard_check(client_ip() === '198.51.100.8', 'mapped IPv4 and native IPv4 use the same canonical address');
    $_SERVER = [];
    request_guard_check(client_ip() === 'local', 'missing peer address is safe for CLI');

} finally {
    $_SERVER = $originalServer;
    $config = $originalConfig;
    unlink($input);
}
