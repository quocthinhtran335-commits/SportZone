<?php
declare(strict_types=1);
// VietQR: trạng thái cấu hình, mã QR, số tiền và tạo yêu cầu thanh toán QR.

function qr_ready(): bool {
    global $config;
    $v = $config['vietqr'];
    return !empty($v['enabled']) && in_array($v['provider'], ['vietqr', 'payos'], true)
        && (bool)preg_match('/^[A-Za-z0-9]{2,20}$/D', $v['bank_id'])
        && (bool)preg_match('/^[A-Za-z0-9]{4,50}$/D', $v['account_no'])
        && trim($v['account_name']) !== '' && trim($v['bank_name']) !== ''
        && ($v['provider'] !== 'payos' || payos_ready());
}

function qr_snapshot(int $paymentId, string $code): void {
    global $config;
    $v = $config['vietqr']; $auto = $v['provider'] === 'payos';
    $reference = $auto ? random_int(1000000000000, 8999999999999) : null;
    query('INSERT INTO QR_Payments (payment_id,provider,provider_order_code,bank_id,bank_name,account_no,account_name,description,expires_at) VALUES (?,?,?,?,?,?,?,?,?)', [
        $paymentId, $auto ? 'PAYOS' : 'VIETQR', $reference, $v['bank_id'], $v['bank_name'], $v['account_no'], $v['account_name'],
        $auto ? 'SZ' . strtoupper(substr(hash('sha256', (string)$reference), 0, 7)) : preg_replace('/[^A-Za-z0-9]/', '', $code), $auto ? gmdate('Y-m-d H:i:s', time() + 900) : null,
    ]);
}

function vietqr_image(array $qr, int $amount): string {
    return 'https://img.vietqr.io/image/' . rawurlencode($qr['bank_id']) . '-' . rawurlencode($qr['account_no']) . '-compact.png?'
        . http_build_query(['amount' => $amount, 'addInfo' => $qr['description'], 'accountName' => $qr['account_name']], '', '&', PHP_QUERY_RFC3986);
}

function qr_amount($value): ?int {
    if (!is_int($value) && !is_string($value)) return null;
    return preg_match('/^[0-9]{1,16}(?:\.00)?$/D', (string)$value) ? (int)$value : null;
}

function qr_payment(array $data, array $user, bool $prepare = false): array {
    $code = strval_input($data, 'id', 40);
    $o = one('SELECT * FROM Orders WHERE order_code=? AND user_id=?', [$code, $user['user_id']]);
    if (!$o) fail('Không tìm thấy đơn hàng.', 404);
    $p = one("SELECT * FROM Payments WHERE order_id=? ORDER BY (payment_status='SUCCESS') DESC,payment_id DESC LIMIT 1", [$o['order_id']]);
    $q = $p ? one('SELECT * FROM QR_Payments WHERE payment_id=?', [$p['payment_id']]) : null;
    if (!$q) fail('Đơn hàng không dùng thanh toán VietQR.', 409);
    $expired = $q['expires_at'] !== null && strtotime($q['expires_at'] . ' UTC') <= time();
    $canPay = $p['payment_status'] === 'PENDING' && !in_array($o['order_status'], ['CANCELLED', 'RETURNED'], true) && !$expired;

    if ($prepare && $canPay && $q['provider'] === 'PAYOS' && !$q['payment_link_id']) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $remote = payos_prepare_remote($o, $p, $q);
        $result = transaction(function () use ($code, $user, $remote) {
            $o = one('SELECT * FROM Orders WHERE order_code=? AND user_id=? FOR UPDATE', [$code, $user['user_id']]);
            if (!$o) fail('Không tìm thấy đơn hàng.', 404);
            $p = one("SELECT * FROM Payments WHERE order_id=? ORDER BY (payment_status='SUCCESS') DESC,payment_id DESC LIMIT 1 FOR UPDATE", [$o['order_id']]);
            $q = $p ? one('SELECT * FROM QR_Payments WHERE payment_id=? FOR UPDATE', [$p['payment_id']]) : null;
            if (!$q) fail('Đơn hàng không dùng thanh toán VietQR.', 409);
            $expired = $q['expires_at'] !== null && strtotime($q['expires_at'] . ' UTC') <= time();
            $canPay = $p['payment_status'] === 'PENDING' && !in_array($o['order_status'], ['CANCELLED', 'RETURNED'], true) && !$expired;
            if ($canPay && $q['provider'] === 'PAYOS' && !$q['payment_link_id']) {
                if ($remote['outcome'] === 'created') {
                    payos_apply_created_in_tx($p, $remote['data']);
                } else {
                    $reconcileError = payos_apply_lookup_in_tx($o, $p, $q, $remote['fetched']);
                    if ($reconcileError !== null) {
                        return ['__reconcileError' => $reconcileError];
                    }
                }
                $p = one('SELECT * FROM Payments WHERE payment_id=? FOR UPDATE', [$p['payment_id']]);
                $q = one('SELECT * FROM QR_Payments WHERE payment_id=? FOR UPDATE', [$p['payment_id']]);
            }
            return ['o' => $o, 'p' => $p, 'q' => $q];
        });
        if (isset($result['__reconcileError'])) {
            fail($result['__reconcileError'], 409, 'PAYOS_NEEDS_RECONCILIATION');
        }
        $o = $result['o'];
        $p = $result['p'];
        $q = $result['q'];
        $expired = $q['expires_at'] !== null && strtotime($q['expires_at'] . ' UTC') <= time();
        $canPay = $p['payment_status'] === 'PENDING' && !in_array($o['order_status'], ['CANCELLED', 'RETURNED'], true) && !$expired;
    }

    // VietQR/banks remove punctuation. Show exactly the same note as the QR.
    if ($q['provider'] === 'VIETQR') $q['description'] = preg_replace('/[^A-Za-z0-9]/', '', $q['description']);
    return ['id' => $code, 'amount' => (int)$p['amount'], 'status' => $p['payment_status'], 'orderStatus' => $o['order_status'],
        'transactionId' => $p['transaction_id'], 'provider' => $q['provider'], 'automatic' => $q['provider'] === 'PAYOS',
        'bankName' => $q['bank_name'], 'accountNo' => $q['account_no'], 'accountName' => $q['account_name'], 'description' => $q['description'],
        'imageUrl' => $canPay && $q['provider'] === 'VIETQR' ? vietqr_image($q, (int)$p['amount']) : null,
        'qrPayload' => $canPay && $q['provider'] === 'PAYOS' ? $q['qr_payload'] : null,
        'checkoutUrl' => $canPay ? $q['checkout_url'] : null, 'expired' => $expired,
        'expiresAt' => $q['expires_at'] ? gmdate('c', strtotime($q['expires_at'] . ' UTC')) : null, 'serverTime' => gmdate('c')];
}
