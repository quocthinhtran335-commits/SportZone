<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/migrate.php';
require __DIR__ . '/../api/payments/qr-payment.php';

$args = array_slice($argv ?? [], 1);
$migrate = false;
$webhook = null;
$usage = "Usage: php tools/qr-setup.php [--migrate] [--webhook https://public.example/api/payments/payos-webhook.php]\n";
try {
    for ($i = 0; $i < count($args); $i++) {
        switch ($args[$i]) {
            case '--help':
            case '-h':
                echo $usage;
                exit(0);
            case '--migrate':
                if ($migrate) throw new InvalidArgumentException('Duplicate --migrate.');
                $migrate = true;
                break;
            case '--webhook':
                if ($webhook !== null) throw new InvalidArgumentException('Duplicate --webhook.');
                $webhook = $args[++$i] ?? '';
                if (!filter_var($webhook, FILTER_VALIDATE_URL)
                    || strtolower((string)parse_url($webhook, PHP_URL_SCHEME)) !== 'https'
                    || config_is_localhost_url($webhook)) {
                    throw new InvalidArgumentException('Provide a public HTTPS webhook URL.');
                }
                break;
            default:
                throw new InvalidArgumentException('Unknown option.');
        }
    }
    if ($migrate) {
        // Preserve --migrate's QR-only scope, while using the same database
        // lock and exact version/checksum as the standard migration runner.
        $pdo = db();
        $versions = array_values(array_filter(migrate_discover(),
            static fn(array $m): bool => $m['version'] === '03_vietqr_payos.sql'));
        if (!$versions) throw new RuntimeException('QR migration file not found.');
        migrate_with_lock($pdo, static fn(): array => migrate_apply_locked($pdo, 'apply', $versions));
        echo "QR_Payments schema ready (existing orders unchanged).\n";
    }
    echo 'VietQR: ' . (qr_ready() ? 'READY' : 'Missing configuration') . PHP_EOL;
    echo 'Provider: ' . $config['vietqr']['provider'] . PHP_EOL;
    echo 'PayOS credentials: ' . (payos_ready() ? 'READY (values hidden)' : 'Not configured') . PHP_EOL;
    if ($webhook !== null) {
        $r = payos_http('POST', '/confirm-webhook', ['webhookUrl' => $webhook]);
        if (($r['code'] ?? '') !== '00') throw new RuntimeException('PayOS did not confirm the webhook.');
        echo "PayOS confirmed the webhook.\n";
    }
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL . $usage);
    exit(1);
} catch (Throwable $e) {
    // Never print provider responses or connection details from this CLI.
    fwrite(STDERR, "QR setup failed. Check database configuration, migration status, or PayOS settings.\n");
    exit(1);
}
