<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../api/core/bootstrap.php';
require __DIR__ . '/../api/payments/vnpay.php';
$v = $config['vnpay'];
$sandbox = strpos($v['payment_url'], 'https://sandbox.') === 0;
$results = [
    'Payment configuration enabled' => !empty($v['enabled']),
    'TmnCode configured' => trim($v['tmn_code']) !== '',
    'HashSecret configured (value hidden)' => trim($v['hash_secret']) !== '',
    'Gateway configuration ready' => vnpay_ready(),
];
try { db()->query('SELECT 1'); $results['Database connection'] = true; }
catch (Throwable $e) { $results['Database connection'] = false; }
$url = parse_url($v['return_url']);
$public = ($url['scheme'] ?? '') === 'https'
    && !in_array(strtolower($url['host'] ?? ''), ['', 'localhost', '127.0.0.1', '::1', 'ten-mien-cua-ban'], true);
$results['Browser return URL configured'] = (bool)filter_var($v['return_url'], FILTER_VALIDATE_URL)
    && in_array($url['scheme'] ?? '', 
    $sandbox ? ['http', 'https'] : ['https'], true);
foreach ($results as $label => $ok) echo ($ok ? '[OK] ' : '[MISSING] ') . $label . PHP_EOL;
echo 'Mode: ' . ($sandbox ? 'Sandbox (test transactions only)' : 'Production') . PHP_EOL;
if (!$public) echo "[SETUP] Local browser return is configured. Use a public HTTPS endpoint for VNPAY IPN.\n";
echo "IPN must be registered with VNPAY: /SportZone/api/payments/vnpay-ipn.php\n";
echo "This check does not make a payment or verify the merchant account with VNPAY.\n";
exit(in_array(false, $results, true) ? 1 : 0);
