<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require __DIR__ . '/../core/bootstrap.php';
apply_security_headers(true);
header('Content-Type: application/json; charset=utf-8');
require __DIR__ . '/qr-payment.php';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('POST required', 405);
    $raw = file_get_contents('php://input', false, null, 0, 32769);
    if (strlen($raw) > 32768) fail('Payload too large', 413);
    $payload = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($payload)) fail('Invalid payload', 400);
    $result = payos_webhook($payload);
    echo json_encode(['ok' => true, 'result' => $result]);
} catch (Throwable $e) {
    $status = $e instanceof JsonException ? 400 : (($e instanceof RuntimeException && !($e instanceof PDOException) && $e->getCode() >= 400 && $e->getCode() < 500) ? $e->getCode() : 500);
    http_response_code($status);
    error_log('SportZone PayOS webhook: ' . $e->getMessage());
    echo json_encode(['ok' => false, 'error' => $status === 500 ? 'Please retry' : 'Webhook rejected']);
}
