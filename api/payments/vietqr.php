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
    if ($prepare) {
        throttle('qr-prepare-ip', client_ip(), 90, 10);
        throttle('qr-prepare-user', (string)$user['user_id'], 30, 10);
    }
    $o = one('SELECT * FROM Orders WHERE order_code=? AND user_id=?', [$code, $user['user_id']]);
    if (!$o) fail('Không tìm thấy đơn hàng.', 404);
    $p = one("SELECT * FROM Payments WHERE order_id=? ORDER BY (payment_status='SUCCESS') DESC,payment_id DESC LIMIT 1", [$o['order_id']]);
    $q = $p ? one('SELECT * FROM QR_Payments WHERE payment_id=?', [$p['payment_id']]) : null;
    if (!$q) fail('Đơn hàng không dùng thanh toán VietQR.', 409);
    $expired = $q['expires_at'] !== null && strtotime($q['expires_at'] . ' UTC') <= time();
    // A verified transfer discrepancy is different from a failed link-creation
    // lookup. Stop requesting further money, while keeping the order and its
    // provider identity available for reconciliation and later status checks.
    $reviewRequired = $q['provider'] === 'PAYOS' && payos_has_transfer_issue($p);
    $canPay = $p['payment_status'] === 'PENDING' && !in_array($o['order_status'], ['CANCELLED', 'RETURNED'], true) && !$expired && !$reviewRequired;

    if ($prepare && $canPay && $q['provider'] === 'PAYOS' && !$q['payment_link_id']) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $initial = [
            'paymentId' => (int)$p['payment_id'], 'amount' => qr_amount($p['amount']),
            'orderAmount' => qr_amount($o['final_amount']), 'providerCode' => (string)$q['provider_order_code'],
            'bankId' => $q['bank_id'], 'accountNo' => $q['account_no'],
        ];
        if ($initial['amount'] === null || $initial['amount'] !== $initial['orderAmount']) {
            fail('Số tiền thanh toán không khớp đơn hàng.', 409, 'QR_PAYMENT_CHANGED');
        }
        $remote = payos_prepare_remote($o, $p, $q);
        $result = transaction(function () use ($code, $user, $remote, $initial) {
            $o = one('SELECT * FROM Orders WHERE order_code=? AND user_id=? FOR UPDATE', [$code, $user['user_id']]);
            if (!$o) fail('Không tìm thấy đơn hàng.', 404);
            $p = one("SELECT * FROM Payments WHERE order_id=? ORDER BY (payment_status='SUCCESS') DESC,payment_id DESC LIMIT 1 FOR UPDATE", [$o['order_id']]);
            $q = $p ? one('SELECT * FROM QR_Payments WHERE payment_id=? FOR UPDATE', [$p['payment_id']]) : null;
            if (!$q) fail('Đơn hàng không dùng thanh toán VietQR.', 409);
            $expired = $q['expires_at'] !== null && strtotime($q['expires_at'] . ' UTC') <= time();
            $isPending = $p['payment_status'] === 'PENDING' && !in_array($o['order_status'], ['CANCELLED', 'RETURNED'], true);
            $samePayment = (int)$p['payment_id'] === $initial['paymentId']
                && qr_amount($p['amount']) === $initial['amount'] && qr_amount($o['final_amount']) === $initial['orderAmount']
                && $q['provider'] === 'PAYOS' && (string)$q['provider_order_code'] === $initial['providerCode']
                && $q['bank_id'] === $initial['bankId'] && $q['account_no'] === $initial['accountNo'];
            if (!$samePayment) fail('Thông tin thanh toán đã thay đổi. Vui lòng tải lại đơn hàng.', 409, 'QR_PAYMENT_CHANGED');
            $cancelLink = null;
            // Another request may already have saved a verified link; do not apply stale 231 recovery.
            if ($isPending && !$q['payment_link_id'] && ($remote['outcome'] === 'created' || !$expired)) {
                // A verified create result remains useful for reconciliation even if the QR
                // expired during I/O. The response will still hide expired payment options.
                if ($remote['outcome'] === 'created') {
                    payos_apply_created_in_tx($p, $remote['data']);
                } else {
                    $reconcileError = payos_apply_lookup_in_tx($o, $p, $q, $remote['fetched']);
                }
                $p = one('SELECT * FROM Payments WHERE payment_id=? FOR UPDATE', [$p['payment_id']]);
                $q = one('SELECT * FROM QR_Payments WHERE payment_id=? FOR UPDATE', [$p['payment_id']]);
                // Technical recovery failures still return 409. An authenticated
                // receipt discrepancy instead returns a non-payable status.
                if (isset($reconcileError) && !payos_has_transfer_issue($p)) {
                    return ['__reconcileError' => $reconcileError];
                }
            } elseif ($isPending && $remote['outcome'] === 'lookup') {
                // Another request saved the link, or the QR expired while GET
                // was in flight. Ignore stale technical failures, but not
                // authenticated receipt uncertainty for the same identity.
                payos_apply_lookup_in_tx($o, $p, $q, $remote['fetched'], true);
                $p = one('SELECT * FROM Payments WHERE payment_id=? FOR UPDATE', [$p['payment_id']]);
                $q = one('SELECT * FROM QR_Payments WHERE payment_id=? FOR UPDATE', [$p['payment_id']]);
            } elseif ($o['order_status'] === 'CANCELLED' && $p['payment_status'] === 'CANCELLED'
                && $remote['outcome'] === 'created') {
                // A signed create response arrived after local cancellation; the first cancel may have raced it.
                $linkId = $remote['data']['paymentLinkId'];
                if (!$q['payment_link_id']) {
                    // Retain only the signed identity for any late transfer; never serve this QR.
                    query('UPDATE QR_Payments SET payment_link_id=? WHERE payment_id=?', [$linkId, $p['payment_id']]);
                    $q['payment_link_id'] = $linkId;
                }
                $cancelLink = array_replace($q, ['payment_link_id' => $linkId]);
            }
            return ['o' => $o, 'p' => $p, 'q' => $q, 'cancelLink' => $cancelLink];
        });
        if (isset($result['__reconcileError'])) {
            fail($result['__reconcileError'], 409, 'PAYOS_NEEDS_RECONCILIATION');
        }
        if ($result['cancelLink'] !== null) payos_cancel_link_best_effort($result['cancelLink']);
        $o = $result['o'];
        $p = $result['p'];
        $q = $result['q'];
        $expired = $q['expires_at'] !== null && strtotime($q['expires_at'] . ' UTC') <= time();
        $reviewRequired = $q['provider'] === 'PAYOS' && payos_has_transfer_issue($p);
        $canPay = $p['payment_status'] === 'PENDING' && !in_array($o['order_status'], ['CANCELLED', 'RETURNED'], true) && !$expired && !$reviewRequired;
    }

    // VietQR/banks remove punctuation. Show exactly the same note as the QR.
    if ($q['provider'] === 'VIETQR') $q['description'] = preg_replace('/[^A-Za-z0-9]/', '', $q['description']);
    return ['id' => $code, 'amount' => (int)$p['amount'], 'status' => $p['payment_status'], 'orderStatus' => $o['order_status'],
        'transactionId' => $p['transaction_id'], 'provider' => $q['provider'], 'automatic' => $q['provider'] === 'PAYOS',
        'reviewRequired' => $reviewRequired,
        'bankName' => $reviewRequired ? null : $q['bank_name'], 'accountNo' => $reviewRequired ? null : $q['account_no'],
        'accountName' => $reviewRequired ? null : $q['account_name'], 'description' => $reviewRequired ? null : $q['description'],
        'imageUrl' => $canPay && $q['provider'] === 'VIETQR' ? vietqr_image($q, (int)$p['amount']) : null,
        'qrPayload' => $canPay && $q['provider'] === 'PAYOS' ? $q['qr_payload'] : null,
        'checkoutUrl' => $canPay ? $q['checkout_url'] : null, 'expired' => $expired,
        'expiresAt' => $q['expires_at'] ? gmdate('c', strtotime($q['expires_at'] . ' UTC')) : null, 'serverTime' => gmdate('c')];
}
