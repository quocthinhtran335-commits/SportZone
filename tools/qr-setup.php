<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../api/core/bootstrap.php';
require __DIR__ . '/../api/payments/qr-payment.php';
if (in_array('--migrate', $argv, true)) {
    db()->exec(file_get_contents(__DIR__ . '/../database/migrations/03_vietqr_payos.sql'));
    echo "QR_Payments schema ready (existing orders unchanged).\n";
}
echo 'VietQR: ' . (qr_ready() ? 'READY' : 'Missing configuration') . PHP_EOL;
echo 'Provider: ' . $config['vietqr']['provider'] . PHP_EOL;
echo 'PayOS credentials: ' . (payos_ready() ? 'READY (values hidden)' : 'Not configured') . PHP_EOL;
if (isset($argv[1]) && $argv[1] === '--webhook') {
    $url = $argv[2] ?? '';
    if (!filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') fail('Provide a public HTTPS webhook URL.');
    $r = payos_http('POST', '/confirm-webhook', ['webhookUrl' => $url]);
    if (($r['code'] ?? '') !== '00') { fwrite(STDERR, "PayOS did not confirm the webhook.\n"); exit(1); }
    echo "PayOS confirmed the webhook.\n";
}
