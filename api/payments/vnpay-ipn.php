<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require __DIR__ . '/../core/bootstrap.php';
apply_security_headers(true);
header('Content-Type: application/json; charset=utf-8');
require __DIR__ . '/vnpay.php';
try {
    $result = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
        ? vnpay_ipn($_GET) : ['RspCode' => '99', 'Message' => 'Unsupported method'];
} catch (Throwable $e) {
    error_log('SportZone VNPAY IPN: ' . $e->getMessage());
    $result = ['RspCode' => '99', 'Message' => 'Please retry'];
}
echo json_encode($result, JSON_UNESCAPED_UNICODE);
