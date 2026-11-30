<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$dbOk = false;
$storageOk = is_dir(__DIR__ . '/../images') && is_dir(__DIR__ . '/../storage');
$env = 'local';

try {
    require_once __DIR__ . '/core/bootstrap.php';
    if (function_exists('apply_security_headers')) {
        apply_security_headers(true);
    }
    if (isset($config) && is_array($config) && is_string($config['app_env'] ?? null) && $config['app_env'] !== '') {
        $env = $config['app_env'];
    }
    db()->query('SELECT 1');
    $dbOk = true;
} catch (Throwable $e) {
    $dbOk = false;
    error_log('SportZone health check failed');
}

$ok = $dbOk && $storageOk;
http_response_code($ok ? 200 : 503);
echo json_encode([
    'ok' => $ok,
    'status' => $ok ? 'ok' : 'degraded',
    'checks' => [
        'db' => $dbOk,
        'storage' => $storageOk,
    ],
    'env' => $env,
    'timestamp' => gmdate('c'),
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
