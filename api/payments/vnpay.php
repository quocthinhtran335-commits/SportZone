<?php
declare(strict_types=1);
// LEGACY: VNPAY cũ. Giữ nguyên vị trí vì URL IPN/return đã đăng ký với VNPAY (vnpay-ipn.php, user/vnpay-return.php).

const VNPAY_TTL = 900;

function vnpay_ready(): bool {
    global $config;
    $v = $config['vnpay'] ?? [];
    return !empty($v['enabled']) && trim($v['tmn_code'] ?? '') !== '' && trim($v['hash_secret'] ?? '') !== ''
        && in_array($v['payment_url'] ?? '', [
            'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html',
            'https://pay.vnpay.vn/vpcpay.html',
        ], true)
        && filter_var($v['return_url'] ?? '', FILTER_VALIDATE_URL)
        && in_array(parse_url($v['return_url'], PHP_URL_SCHEME), ['http', 'https'], true);
}

function vnpay_query(array $params): string {
    ksort($params, SORT_STRING);
    return http_build_query($params, '', '&', PHP_QUERY_RFC1738);
}

function vnpay_signature(array $params): string {
    global $config;
    return hash_hmac('sha512', vnpay_query($params), $config['vnpay']['hash_secret']);
}

// Chỉ xác thực dữ liệu đã ký; Return URL không bao giờ cập nhật thanh toán.
function vnpay_verified(array $input): ?array {
    global $config;
    if (empty($config['vnpay']['hash_secret']) || empty($config['vnpay']['tmn_code'])) return null;
    $hash = $input['vnp_SecureHash'] ?? null;
    if (!is_string($hash) || !preg_match('/^[a-fA-F0-9]{128}$/D', $hash)) return null;
    $params = [];
    foreach ($input as $key => $value) {
        if (strpos((string)$key, 'vnp_') !== 0 || in_array($key, ['vnp_SecureHash', 'vnp_SecureHashType'], true)) continue;
        if (!is_string($value) || strlen($value) > 1024) return null;
        $params[$key] = $value;
    }
    if (!hash_equals(vnpay_signature($params), strtolower($hash))) return null;
    foreach (['vnp_TmnCode', 'vnp_TxnRef', 'vnp_Amount', 'vnp_ResponseCode', 'vnp_TransactionStatus'] as $key) {
        if (!isset($params[$key]) || $params[$key] === '') return null;
    }
    if (!hash_equals($config['vnpay']['tmn_code'], $params['vnp_TmnCode'])
        || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $params['vnp_TxnRef'])
        || !preg_match('/^[0-9]{1,15}$/D', $params['vnp_Amount'])
        || !preg_match('/^[0-9]{2}$/D', $params['vnp_ResponseCode'])
        || !preg_match('/^[0-9]{2}$/D', $params['vnp_TransactionStatus'])
        || (isset($params['vnp_CurrCode']) && $params['vnp_CurrCode'] !== 'VND')) return null;
    return $params;
}

function vnpay_amount(string $amount): int {
    // DECIMAL trong database; không dùng số thực để so khớp số tiền callback.
    if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/D', $amount, $m)) throw new RuntimeException('Invalid payment amount');
    return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
}

function vnpay_url(array $order, array $payment, string $ip): string {
    global $config;
    $created = strtotime($payment['created_at'] . ' UTC');
    $zone = new DateTimeZone('Asia/Ho_Chi_Minh');
    $date = (new DateTimeImmutable('@' . $created))->setTimezone($zone);
    $params = [
        'vnp_Version' => '2.1.0', 'vnp_Command' => 'pay',
        'vnp_TmnCode' => $config['vnpay']['tmn_code'],
        'vnp_Amount' => (string)vnpay_amount((string)$payment['amount']),
        'vnp_CurrCode' => 'VND', 'vnp_BankCode' => 'VNPAYQR',
        'vnp_TxnRef' => $payment['request_key'],
        'vnp_OrderInfo' => 'Thanh toan don hang ' . $order['order_code'],
        'vnp_OrderType' => 'other', 'vnp_Locale' => 'vn',
        'vnp_ReturnUrl' => $config['vnpay']['return_url'],
        'vnp_IpAddr' => filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '127.0.0.1',
        'vnp_CreateDate' => $date->format('YmdHis'),
        'vnp_ExpireDate' => $date->modify('+15 minutes')->format('YmdHis'),
    ];
    return $config['vnpay']['payment_url'] . '?' . vnpay_query($params) . '&vnp_SecureHash=' . vnpay_signature($params);
}

function vnpay_payment(array $data, array $user): array {
    global $config;
    $code = strval_input($data, 'id', 40);
    $order = one('SELECT * FROM Orders WHERE order_code=? AND user_id=?', [$code, $user['user_id']]);
    if (!$order) fail('Không tìm thấy đơn hàng.', 404);
    $payment = one("SELECT * FROM Payments WHERE order_id=? ORDER BY (payment_status='SUCCESS') DESC,payment_id DESC LIMIT 1", [$order['order_id']]);
    if (!$payment || $payment['payment_method'] !== 'VN_PAY') fail('Đơn hàng không sử dụng VNPAY.', 409);
    $expires = strtotime($payment['created_at'] . ' UTC') + VNPAY_TTL;
    $active = !in_array($order['order_status'], ['CANCELLED', 'RETURNED'], true);
    $canPay = vnpay_ready() && $active && $payment['payment_status'] === 'PENDING' && $expires > time();
    return [
        'id' => $code, 'amount' => (int)$payment['amount'], 'status' => $payment['payment_status'],
        'orderStatus' => $order['order_status'], 'transactionId' => $payment['transaction_id'],
        'expiresAt' => gmdate('c', $expires), 'serverTime' => gmdate('c'),
        'expired' => $expires <= time(), 'available' => vnpay_ready(),
        'sandbox' => strpos($config['vnpay']['payment_url'], 'https://sandbox.') === 0,
        'url' => $canPay ? vnpay_url($order, $payment, $_SERVER['REMOTE_ADDR'] ?? '') : null,
    ];
}

function vnpay_ipn(array $input): array {
    $params = vnpay_verified($input);
    if (!$params) return ['RspCode' => '97', 'Message' => 'Invalid signature'];
    $first = one("SELECT order_id,payment_id FROM Payments WHERE request_key=? AND payment_method='VN_PAY'", [$params['vnp_TxnRef']]);
    if (!$first) return ['RspCode' => '01', 'Message' => 'Order not found'];
    return transaction(function () use ($params, $first) {
        // Cùng thứ tự khóa với luồng hủy đơn / quản trị để tránh xử lý trùng.
        $order = one('SELECT * FROM Orders WHERE order_id=? FOR UPDATE', [$first['order_id']]);
        $payment = one('SELECT * FROM Payments WHERE payment_id=? FOR UPDATE', [$first['payment_id']]);
        if ((int)$params['vnp_Amount'] !== vnpay_amount((string)$payment['amount'])
            || (int)$params['vnp_Amount'] !== vnpay_amount((string)$order['final_amount'])) {
            return ['RspCode' => '04', 'Message' => 'Invalid amount'];
        }
        if ($payment['payment_status'] === 'SUCCESS') return ['RspCode' => '02', 'Message' => 'Already confirmed'];
        $success = $params['vnp_ResponseCode'] === '00' && $params['vnp_TransactionStatus'] === '00';
        if (!$success) {
            if ($payment['payment_status'] !== 'PENDING') return ['RspCode' => '02', 'Message' => 'Already confirmed'];
            query("UPDATE Payments SET payment_status='FAILED',failure_reason=? WHERE payment_id=?", [
                'VNPAY: ' . $params['vnp_ResponseCode'] . '/' . $params['vnp_TransactionStatus'], $payment['payment_id'],
            ]);
            $note = 'Thanh toán VNPAY chưa thành công (' . $params['vnp_ResponseCode'] . ').';
        } else {
            $txn = $params['vnp_TransactionNo'] ?? '';
            $payDate = $params['vnp_PayDate'] ?? '';
            $paid = DateTimeImmutable::createFromFormat('!YmdHis', $payDate, new DateTimeZone('Asia/Ho_Chi_Minh'));
            if (!preg_match('/^[0-9]{1,30}$/D', $txn) || (int)$txn === 0 || !$paid || $paid->format('YmdHis') !== $payDate) {
                return ['RspCode' => '99', 'Message' => 'Invalid transaction'];
            }
            if (one("SELECT payment_id FROM Payments WHERE (payment_method='VN_PAY' AND transaction_id=?) OR (order_id=? AND payment_status='SUCCESS')", [$txn, $order['order_id']])) {
                return ['RspCode' => '02', 'Message' => 'Already confirmed'];
            }
            query("UPDATE Payments SET payment_status='SUCCESS',transaction_id=?,paid_at=?,failure_reason=NULL WHERE payment_id=?", [
                $txn, $paid->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $payment['payment_id'],
            ]);
            $note = 'VNPAY xác nhận đã nhận tiền. Mã giao dịch: ' . $txn . '.';
            // Tiền đến sau khi hủy: giữ đơn đã hủy, ghi nhận khoản thu và yêu cầu hoàn.
            if (in_array($order['order_status'], ['CANCELLED', 'RETURNED'], true)) {
                query("INSERT INTO Refunds (payment_id,order_id,request_key,refund_method,amount,reason,status) VALUES (?,?,?,'ORIGINAL_PAYMENT',?,?,'PENDING')", [
                    $payment['payment_id'], $order['order_id'], 'vnpay-late-' . $payment['payment_id'],
                    $payment['amount'], 'VNPAY báo thành công sau khi đơn đã hủy / trả hàng.',
                ]);
                $note .= ' Đã tạo yêu cầu hoàn tiền, chờ cửa hàng xử lý.';
            }
        }
        query('INSERT INTO Order_Tracking (order_id,status_update,note) VALUES (?,?,?)', [$order['order_id'], $order['order_status'], $note]);
        return ['RspCode' => '00', 'Message' => 'Confirm success'];
    });
}
