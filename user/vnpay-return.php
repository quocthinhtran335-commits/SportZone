<?php
declare(strict_types=1);
ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
require __DIR__ . '/../api/core/bootstrap.php';
require __DIR__ . '/../api/payments/vnpay.php';
$target = 'payment.html?provider=vnpay&result=invalid';
try {
    $params = vnpay_verified($_GET);
    if ($params) {
        $row = one("SELECT o.order_code,p.amount FROM Payments p JOIN Orders o ON o.order_id=p.order_id WHERE p.request_key=? AND p.payment_method='VN_PAY'", [$params['vnp_TxnRef']]);
        if ($row && (int)$params['vnp_Amount'] === vnpay_amount((string)$row['amount'])) {
            $result = $params['vnp_ResponseCode'] === '00' && $params['vnp_TransactionStatus'] === '00' ? 'pending'
                : ($params['vnp_ResponseCode'] === '24' ? 'cancelled' : 'failed');
            $target = 'payment.html?provider=vnpay&order=' . rawurlencode($row['order_code']) . '&result=' . $result;
        }
    }
} catch (Throwable $e) {
    error_log('SportZone VNPAY return: ' . $e->getMessage());
    $target = 'payment.html?provider=vnpay&result=unavailable';
}
header('Location: ' . $target, true, 303);
exit;
