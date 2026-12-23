<?php
declare(strict_types=1);
// PayOS: ký, gọi API, tạo/khôi phục liên kết thanh toán và xử lý webhook.

function payos_ready(): bool {
    global $config;
    foreach (['client_id', 'api_key', 'checksum_key'] as $key) {
        if (trim($config['payos'][$key] ?? '') === '') return false;
    }
    $url = $config['payos']['return_url'] ?? '';
    return (bool)filter_var($url, FILTER_VALIDATE_URL) && in_array(parse_url($url, PHP_URL_SCHEME), ['http','https'], true);
}

// payOS signs sorted key=value pairs, WITHOUT URL encoding (unlike VNPAY).
function payos_signature(array $data): string {
    global $config;
    ksort($data, SORT_STRING); $parts = [];
    foreach ($data as $key => $value) {
        if (is_array($value) || is_object($value) || is_float($value)) throw new InvalidArgumentException('Unsupported signature value');
        if ($value === null || $value === 'null' || $value === 'undefined') $value = '';
        if (is_bool($value)) $value = $value ? 'true' : 'false';
        $parts[] = $key . '=' . $value;
    }
    return hash_hmac('sha256', implode('&', $parts), $config['payos']['checksum_key']);
}

function payos_verify(array $data, $signature): bool {
    global $config;
    if (trim($config['payos']['checksum_key'] ?? '') === '' || !is_string($signature) || !preg_match('/^[0-9a-f]{64}$/Di', $signature)) return false;
    try { return hash_equals(payos_signature($data), strtolower($signature)); }
    catch (InvalidArgumentException $e) { return false; }
}

function payos_http(string $method, string $path, ?array $data = null, int $timeoutSeconds = 15): array {
    global $config;
    if (PHP_SAPI === 'cli' && is_callable($GLOBALS['payos_http_transport'] ?? null)) {
        return ($GLOBALS['payos_http_transport'])($method, $path, $data);
    }
    if (!payos_ready()) fail('Chưa cấu hình đầy đủ PayOS.', 409);
    $ch = curl_init('https://api-merchant.payos.vn' . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => $timeoutSeconds, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-client-id: ' . $config['payos']['client_id'], 'x-api-key: ' . $config['payos']['api_key']],
    ]);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $raw = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($raw === false || $status < 200 || $status >= 300) fail('Chưa kết nối được PayOS. Đơn đã lưu; hãy thử lại trên chính đơn này.', 409);
    $result = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($result)) fail('Phản hồi PayOS không hợp lệ.', 409);
    return $result;
}

// The remote response never changes local order/payment state; webhook verification still applies.
function payos_cancel_link_best_effort(array $qr): void {
    if (($qr['provider'] ?? null) !== 'PAYOS' || db()->inTransaction()) return;
    $id = $qr['payment_link_id'] ?? null;
    if (!is_string($id) || !preg_match('/^[a-zA-Z0-9-]{16,100}$/D', $id)) {
        $id = (string)($qr['provider_order_code'] ?? '');
        if (!preg_match('/^[0-9]{1,16}$/D', $id) || (int)$id < 1) return;
    }
    try {
        $response = payos_http('POST', '/v2/payment-requests/' . rawurlencode($id) . '/cancel', [
            'cancellationReason' => 'Order cancelled in SportZone',
        ], 5);
        if (($response['code'] ?? null) !== '00') {
            error_log('SportZone PayOS: payment link cancellation was not confirmed (payment #' . (int)$qr['payment_id'] . ').');
        }
    } catch (Throwable $e) {
        // Avoid provider body/error detail and never send the customer's own cancellation text.
        error_log('SportZone PayOS: payment link cancellation could not be completed (payment #' . (int)$qr['payment_id'] . ').');
    }
}

const PAYOS_TRANSFER_ISSUE = 'PayOS cần đối soát giao dịch: ';

function payos_has_transfer_issue(array $p): bool {
    return str_starts_with((string)($p['failure_reason'] ?? ''), PAYOS_TRANSFER_ISSUE);
}

function payos_needs_reconciliation(array $p): bool {
    return payos_has_transfer_issue($p) || str_starts_with((string)($p['failure_reason'] ?? ''), 'PayOS cần đối soát:');
}

// The caller holds the order/payment locks. Keep each distinct, identity-verified
// provider observation in history, even if a valid payment is recorded later.
function payos_flag_transfer_in_tx(array $o, array $p, string $detail, int $amount, string $ref, string $date): string {
    $reason = PAYOS_TRANSFER_ISSUE . 'Thanh toán #' . (int)$p['payment_id'] . '. ' . $detail . ' Số tiền: ' . $amount . ' VND. Mã giao dịch: ' . $ref . '. Thời điểm: ' . $date . '.';
    if (!one('SELECT 1 FROM Order_Tracking WHERE order_id=? AND note=? LIMIT 1', [$o['order_id'], $reason])) {
        query('UPDATE Payments SET failure_reason=?,updated_at=UTC_TIMESTAMP() WHERE payment_id=?', [$reason, $p['payment_id']]);
        query('INSERT INTO Order_Tracking (order_id,status_update,note) VALUES (?,?,?)', [$o['order_id'], $o['order_status'], $reason]);
    }
    return 'reconcile';
}

function payos_payment_time(string $date): ?DateTimeImmutable {
    if (!preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $date)) return null;
    $paid = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date, new DateTimeZone('Asia/Ho_Chi_Minh'));
    return $paid && $paid->format('Y-m-d H:i:s') === $date ? $paid : null;
}

function payos_mark_paid_in_tx(array $o, array $p, string $ref, string $date, string $notePrefix = 'PayOS xác nhận đã nhận tiền VietQR.'): string {
    if (!preg_match('/^[A-Za-z0-9._\/-]{1,120}$/D', $ref)) fail('Invalid transaction reference', 422);
    $transactionId = 'payos:' . $ref;
    if ($p['payment_status'] === 'SUCCESS') {
        if ($p['transaction_id'] !== $transactionId) fail('Additional transfer needs reconciliation', 409);
        return 'duplicate';
    }
    if (one("SELECT payment_id FROM Payments WHERE (payment_method='BANK_TRANSFER' AND transaction_id=?) OR (order_id=? AND payment_status='SUCCESS')", [$transactionId, $o['order_id']])) {
        fail('Transaction already recorded', 409);
    }
    $paid = payos_payment_time($date);
    if (!$paid) fail('Invalid transaction date', 422);
    query("UPDATE Payments SET payment_status='SUCCESS',paid_at=?,transaction_id=?,failure_reason=? WHERE payment_id=?", [
        $paid->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $transactionId,
        payos_has_transfer_issue($p) ? $p['failure_reason'] : null, $p['payment_id'],
    ]);
    $note = $notePrefix . ' Mã giao dịch: ' . $ref . '.';
    if (in_array($o['order_status'], ['CANCELLED', 'RETURNED'], true)) {
        $lateKey = 'payos-late-' . $p['payment_id'];
        if (!one('SELECT 1 FROM Refunds WHERE request_key=?', [$lateKey])) {
            query("INSERT INTO Refunds (payment_id,order_id,request_key,refund_method,amount,reason,status) VALUES (?,?,?,'BANK_TRANSFER',?,?,'PENDING')", [
                $p['payment_id'], $o['order_id'], $lateKey, $p['amount'], 'Nhận chuyển khoản PayOS sau khi đơn đã hủy / trả hàng.',
            ]);
        }
        $note .= ' Cần hoàn tiền cho khách.';
    }
    query('INSERT INTO Order_Tracking (order_id,status_update,note) VALUES (?,?,?)', [$o['order_id'], $o['order_status'], $note]);
    return 'paid';
}

function payos_flag_reconciliation_in_tx(array $order, array $payment, array $qr, string $detail): void {
    if (payos_has_transfer_issue($payment)) return;
    $reason = mb_substr('PayOS cần đối soát: ' . $detail, 0, 500, 'UTF-8');
    query('UPDATE Payments SET failure_reason=?,updated_at=UTC_TIMESTAMP() WHERE payment_id=?', [$reason, $payment['payment_id']]);
    if (($payment['failure_reason'] ?? '') !== $reason) {
        query('INSERT INTO Order_Tracking (order_id,status_update,note) VALUES (?,?,?)', [
            $order['order_id'], $order['order_status'], $reason,
        ]);
    }
}

function payos_fetch_lookup(array $qr): array {
    try {
        $lookup = payos_http('GET', '/v2/payment-requests/' . (int)$qr['provider_order_code']);
        return ['ok' => true, 'lookup' => $lookup];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

// GET /v2/payment-requests/{id}: chữ ký bao gồm cả danh sách transactions.
// Theo PayOS PHP SDK CryptoProvider::createSignatureFromObj: sắp xếp khóa của
// từng phần tử, không đổi thứ tự giao dịch. Không nới kiểm tra scalar của webhook.
function payos_verify_lookup(array $lookup): bool {
    $data = $lookup['data'] ?? null;
    if (($lookup['code'] ?? null) !== '00' || !is_array($data) || !is_array($data['transactions'] ?? null)) return false;
    $transactions = [];
    foreach ($data['transactions'] as $index => $tx) {
        if ($index !== count($transactions) || !is_array($tx)) return false;
        ksort($tx, SORT_STRING);
        $transactions[] = $tx;
    }
    $data['transactions'] = json_encode($transactions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $data['transactions'] !== false && payos_verify($data, $lookup['signature'] ?? null);
}

function payos_matches_transfer(array $tx, array $qr, int $expectedAmount): bool {
    $ref = $tx['reference'] ?? null;
    $date = $tx['transactionDateTime'] ?? null;
    $description = $tx['description'] ?? null;
    if (($tx['accountNumber'] ?? '') !== $qr['account_no'] || qr_amount($tx['amount'] ?? null) !== $expectedAmount
        || (isset($tx['currency']) && $tx['currency'] !== 'VND')
        || !is_string($ref) || !preg_match('/^[A-Za-z0-9._\/-]{1,120}$/D', $ref)
        || !is_string($description) || $qr['description'] === '' || stripos($description, $qr['description']) === false
        || !is_string($date) || !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $date)) return false;
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date, new DateTimeZone('Asia/Ho_Chi_Minh'));
    return $parsed && $parsed->format('Y-m-d H:i:s') === $date;
}

// Chỉ CLI xử lý quá hạn mới có nhánh hủy. Luồng phục hồi liên kết (231)
// không được suy ra quyền hủy từ việc khách mở lại trang thanh toán.
function payos_expiry_decision(array $order, array $payment, array $qr, array $fetched): array {
    if (empty($fetched['ok'])) return ['review', 'Không tra cứu được PayOS.'];
    $lookup = $fetched['lookup'];
    if (!payos_verify_lookup($lookup)) return ['review', 'Thiếu dữ liệu hoặc chữ ký tra cứu không hợp lệ.'];
    $d = $lookup['data'];
    $id = $d['id'] ?? $d['paymentLinkId'] ?? null;
    $amount = qr_amount($payment['amount']);
    if (!is_string($id) || !preg_match('/^[a-zA-Z0-9-]{16,100}$/D', $id)
        || (isset($d['paymentLinkId']) && $d['paymentLinkId'] !== $id)
        || ($qr['payment_link_id'] !== null && $qr['payment_link_id'] !== $id)
        || qr_amount($d['orderCode'] ?? null) !== (int)$qr['provider_order_code']
        || !$amount || $amount !== qr_amount($order['final_amount']) || $amount !== qr_amount($d['amount'] ?? null)
        || (isset($d['currency']) && $d['currency'] !== 'VND')
        || (isset($d['bin']) && $d['bin'] !== $qr['bank_id'])
        || (isset($d['accountNumber']) && $d['accountNumber'] !== $qr['account_no'])) {
        return ['review', 'Sai liên kết, mã đơn, tài khoản hoặc số tiền.'];
    }

    $status = $d['status'] ?? null;
    $paid = qr_amount($d['amountPaid'] ?? null);
    $remaining = qr_amount($d['amountRemaining'] ?? null);
    if (in_array($status, ['CANCELLED', 'EXPIRED'], true) && $qr['payment_link_id'] === $id
        && !payos_has_transfer_issue($payment) && $paid === 0 && $remaining === $amount && $d['transactions'] === []) {
        return ['cancel', 'PayOS xác nhận liên kết đã đóng và chưa thu tiền.'];
    }
    if ($status === 'PAID' && $paid === $amount && $remaining === 0 && count($d['transactions']) === 1
        && payos_matches_transfer($d['transactions'][0], $qr, $amount)) {
        $ref = 'payos:' . $d['transactions'][0]['reference'];
        if (!one("SELECT payment_id FROM Payments WHERE payment_method='BANK_TRANSFER' AND transaction_id=?", [$ref])
            && !one('SELECT payment_id FROM QR_Payments WHERE payment_link_id=? AND payment_id<>?', [$id, $payment['payment_id']])) {
            return ['paid', 'Đã xác minh giao dịch thu đủ tiền.'];
        }
    }
    return ['review', 'Liên kết chưa đóng hoặc bằng chứng thu tiền chưa khớp.'];
}

// A signed same-link lookup may signal received funds without a transaction
// that is complete enough to recognize any receipt. Keep this distinct from
// technical/unlinked recovery failures. Never invent a reference or paid_at.
function payos_flag_lookup_uncertainty_in_tx(array $order, array $payment, array $qr, string $linkId, array $data): void {
    $paid = qr_amount($data['amountPaid'] ?? null);
    $remaining = qr_amount($data['amountRemaining'] ?? null);
    $status = strtoupper((string)($data['status'] ?? ''));
    if (!in_array($status, ['PENDING', 'PAID', 'CANCELLED', 'EXPIRED', 'PROCESSING', 'UNDERPAID'], true)) $status = 'UNKNOWN';
    $reason = PAYOS_TRANSFER_ISSUE . 'Thanh toán #' . (int)$payment['payment_id']
        . '. Dữ liệu tra cứu có dấu hiệu nhận tiền hoặc chưa nhất quán (trạng thái ' . $status
        . '; số tiền PayOS báo đã thu: ' . ($paid === null ? 'không rõ' : $paid . ' VND')
        . '; còn lại: ' . ($remaining === null ? 'không rõ' : $remaining . ' VND')
        . '; số dòng giao dịch: ' . count($data['transactions'])
        . '). Chưa ghi nhận khoản thu từ dữ liệu này; tạm dừng yêu cầu thanh toán thêm.';
    if (empty($qr['payment_link_id'])) {
        // Identity checks have already passed. Keep only the ID for later
        // verified webhooks, not the uncertain QR or checkout URL.
        query('UPDATE QR_Payments SET payment_link_id=? WHERE payment_id=?', [$linkId, $payment['payment_id']]);
    }
    if (!one('SELECT 1 FROM Order_Tracking WHERE order_id=? AND note=? LIMIT 1', [$order['order_id'], $reason])) {
        query('UPDATE Payments SET failure_reason=?,updated_at=UTC_TIMESTAMP() WHERE payment_id=?', [$reason, $payment['payment_id']]);
        query('INSERT INTO Order_Tracking (order_id,status_update,note) VALUES (?,?,?)', [$order['order_id'], $order['order_status'], $reason]);
    } elseif (!payos_has_transfer_issue($payment)) {
        query('UPDATE Payments SET failure_reason=?,updated_at=UTC_TIMESTAMP() WHERE payment_id=?', [$reason, $payment['payment_id']]);
    }
}

// Observation-only is used for a lookup which raced a newly saved link, or by
// the expiry worker on its review path. It can record evidence to stop asking
// for money, but cannot grant paid status, overwrite a link, or recover a QR.
function payos_apply_lookup_in_tx(array $order, array $payment, array $qr, array $fetched, bool $observationOnly = false): ?string {
    $unverifiedMsg = 'Liên kết PayOS đã tồn tại nhưng thiếu bằng chứng xác minh giao dịch. Đơn đã được đưa vào danh sách cần đối soát; không tạo giao dịch thanh toán mới.';
    $technicalReview = static function (string $detail) use ($order, $payment, $qr, $observationOnly, $unverifiedMsg): string {
        if (!$observationOnly) payos_flag_reconciliation_in_tx($order, $payment, $qr, $detail);
        return $unverifiedMsg;
    };
    if (!($fetched['ok'] ?? false)) {
        return $technicalReview('Không tra cứu được liên kết PayOS (' . (string)($fetched['error'] ?? '') . ')');
    }
    $lookup = $fetched['lookup'] ?? null;
    $d = $lookup['data'] ?? null;
    if (($lookup['code'] ?? '') !== '00' || !is_array($d)) {
        return $technicalReview('Phản hồi tra cứu PayOS không hợp lệ.');
    }
    if (!payos_verify_lookup($lookup)) {
        return $technicalReview('Chữ ký phản hồi tra cứu liên kết PayOS không hợp lệ.');
    }

    $linkId = $d['id'] ?? ($d['paymentLinkId'] ?? null);
    if (!is_string($linkId) || !preg_match('/^[a-zA-Z0-9-]{16,100}$/D', $linkId)) {
        return $technicalReview('Thiếu mã liên kết PayOS hợp lệ khi tra cứu.');
    }
    if ((!empty($qr['payment_link_id']) && $qr['payment_link_id'] !== $linkId)
        || (isset($d['paymentLinkId']) && $d['paymentLinkId'] !== $linkId)) {
        return $technicalReview('Mã liên kết PayOS khi tra cứu không khớp mã đã lưu.');
    }
    if (one('SELECT payment_id FROM QR_Payments WHERE payment_link_id=? AND payment_id<>?', [$linkId, $payment['payment_id']])) {
        return $technicalReview('Mã liên kết PayOS đã gắn với một thanh toán khác.');
    }

    $expectedAmount = (int)$payment['amount'];
    if (qr_amount($d['orderCode'] ?? null) !== (int)$qr['provider_order_code']
        || qr_amount($d['amount'] ?? null) !== $expectedAmount
        || qr_amount($d['amount'] ?? null) !== qr_amount($order['final_amount'])
        || (array_key_exists('currency', $d) && $d['currency'] !== null && $d['currency'] !== '' && $d['currency'] !== 'VND')
        || (isset($d['bin']) && $d['bin'] !== $qr['bank_id'])
        || (isset($d['accountNumber']) && $d['accountNumber'] !== $qr['account_no'])) {
        return $technicalReview('Thông tin đơn hoặc số tiền trên liên kết PayOS không khớp.');
    }

    $status = strtoupper((string)($d['status'] ?? ''));

    $paid = qr_amount($d['amountPaid'] ?? null);
    $remaining = qr_amount($d['amountRemaining'] ?? null);
    $noFundsReported = $paid === 0 && $remaining === $expectedAmount && $d['transactions'] === [];
    $receiptUncertain = ($paid !== null && $paid > 0)
        || ($remaining !== null && $remaining !== $expectedAmount)
        || $d['transactions'] !== [] || $status === 'PAID';

    // A signed lookup can get here before the corresponding webhook. A
    // recipient/description/reference-verified partial or extra transfer is
    // already evidence to stop soliciting payment, even when the remote link
    // is still PENDING. Retain only the verified identity for future webhooks.
    // Do not trust unverified transactions or recognize any collected amount.
    $observations = [];
    foreach ($d['transactions'] as $transfer) {
        $actual = qr_amount($transfer['amount'] ?? null);
        if ($actual !== null && $actual > 0 && payos_matches_transfer($transfer, $qr, $actual)) {
            $observations[$transfer['reference'] . ':' . $actual] = $transfer;
        }
    }
    $multiple = count(array_unique(array_column($observations, 'reference'))) > 1;
    $discrepancy = false;
    foreach ($observations as $transfer) {
        $actual = qr_amount($transfer['amount']);
        if (!$multiple && $actual === $expectedAmount) continue;
        $discrepancy = true;
        $detail = $actual !== $expectedAmount ? 'Số tiền thực nhận không khớp đơn hàng.' : 'Có nhiều khoản chuyển cho cùng một đơn hàng.';
        payos_flag_transfer_in_tx($order, $payment, $detail, $actual, $transfer['reference'], $transfer['transactionDateTime']);
    }
    if ($discrepancy) {
        if (empty($qr['payment_link_id'])) {
            query('UPDATE QR_Payments SET payment_link_id=? WHERE payment_id=?', [$linkId, $payment['payment_id']]);
        }
        return $unverifiedMsg;
    }

    // Case 1 — Verified PAID via one matching transaction
    if ($status === 'PAID' && !$observationOnly) {
        $transactions = $d['transactions'] ?? null;
        if ($paid !== $expectedAmount
            || $remaining !== 0
            || !is_array($transactions) || count($transactions) !== 1
            || !payos_matches_transfer($transactions[0], $qr, $expectedAmount)
            || (isset($d['bin']) && $d['bin'] !== $qr['bank_id'])
            || (isset($d['accountNumber']) && $d['accountNumber'] !== $qr['account_no'])) {
            payos_flag_lookup_uncertainty_in_tx($order, $payment, $qr, $linkId, $d);
            return $unverifiedMsg;
        }
        $verifiedTx = $transactions[0];
        $ref = $verifiedTx['reference'];
        if (one("SELECT payment_id FROM Payments WHERE payment_method='BANK_TRANSFER' AND transaction_id=? AND payment_id<>?", ['payos:' . $ref, $payment['payment_id']])) {
            payos_flag_lookup_uncertainty_in_tx($order, $payment, $qr, $linkId, $d);
            return $unverifiedMsg;
        }
        $qrPayload = (is_string($d['qrCode'] ?? null) && strlen($d['qrCode']) >= 20 && strlen($d['qrCode']) <= 4000) ? $d['qrCode'] : $qr['qr_payload'];
        query('UPDATE QR_Payments SET payment_link_id=?,qr_payload=?,checkout_url=? WHERE payment_id=?', [
            $linkId, $qrPayload, 'https://pay.payos.vn/web/' . $linkId, $payment['payment_id'],
        ]);
        payos_mark_paid_in_tx($order, $payment, $verifiedTx['reference'], $verifiedTx['transactionDateTime'], 'Khôi phục giao dịch PayOS theo mã đối soát và xác nhận đã nhận tiền VietQR.');
        return null;
    }
    // Even if the individual transaction list is incomplete, a signed
    // aggregate (or contradictory status/remaining/index) is enough to stop
    // soliciting another payment, while not enough to mark any receipt.
    if ($receiptUncertain) {
        payos_flag_lookup_uncertainty_in_tx($order, $payment, $qr, $linkId, $d);
        return $unverifiedMsg;
    }
    if ($observationOnly) return $unverifiedMsg;

    // Case 2 — Verified PENDING, explicitly unpaid, with complete QR evidence
    if ($status === 'PENDING'
        && $noFundsReported
        && (empty($qr['payment_link_id']) || (empty($qr['expires_at']) || strtotime($qr['expires_at'] . ' UTC') > time()))
        && !payos_has_transfer_issue($payment)
        && ($d['bin'] ?? '') === $qr['bank_id']
        && ($d['accountNumber'] ?? '') === $qr['account_no']
        && is_string($d['qrCode'] ?? null) && strlen($d['qrCode']) >= 20 && strlen($d['qrCode']) <= 4000
        && is_string($d['description'] ?? null) && strlen($d['description']) <= 100 && stripos($d['description'], $qr['description']) !== false) {
        query('UPDATE QR_Payments SET payment_link_id=?,description=?,qr_payload=?,checkout_url=? WHERE payment_id=?', [
            $linkId, $d['description'], $d['qrCode'], 'https://pay.payos.vn/web/' . $linkId, $payment['payment_id'],
        ]);
        query('UPDATE Payments SET failure_reason=NULL WHERE payment_id=?', [$payment['payment_id']]);
        query('INSERT INTO Order_Tracking (order_id,status_update,note) VALUES (?,?,?)', [
            $order['order_id'], $order['order_status'], 'Khôi phục liên kết PayOS theo mã đơn đối soát.',
        ]);
        return null;
    }

    // Case 3 — Missing / mismatched / unverified evidence (or CANCELLED/EXPIRED)
    return $technicalReview('Trạng thái PayOS (' . ($status !== '' ? $status : 'UNKNOWN') . ') thiếu bằng chứng chưa thu tiền, tài khoản nhận hoặc mã QR.');
}

function payos_recover_link(array $order, array $payment, array $qr): ?string {
    return payos_apply_lookup_in_tx($order, $payment, $qr, payos_fetch_lookup($qr));
}

function payos_prepare_remote(array $order, array $payment, array $qr): array {
    global $config;
    $return = $config['payos']['return_url'];
    $return .= (strpos($return, '?') === false ? '?' : '&') . 'order=' . rawurlencode($order['order_code']);
    $request = ['amount' => (int)$payment['amount'], 'cancelUrl' => $return, 'description' => $qr['description'],
        'orderCode' => (int)$qr['provider_order_code'], 'returnUrl' => $return];
    $request['signature'] = payos_signature($request);
    $request['expiredAt'] = strtotime($qr['expires_at'] . ' UTC');
    $result = payos_http('POST', '/v2/payment-requests', $request);
    if (($result['code'] ?? '') === '231') {
        return ['outcome' => 'lookup', 'fetched' => payos_fetch_lookup($qr)];
    }
    $d = $result['data'] ?? null;
    if (($result['code'] ?? '') !== '00' || !is_array($d) || !payos_verify($d, $result['signature'] ?? null)) fail('PayOS chưa tạo được QR hợp lệ. Kiểm tra cấu hình kênh thanh toán rồi thử lại.', 409);
    if (qr_amount($d['orderCode'] ?? null) !== (int)$qr['provider_order_code'] || qr_amount($d['amount'] ?? null) !== (int)$payment['amount']
        || ($d['currency'] ?? '') !== 'VND' || ($d['bin'] ?? '') !== $qr['bank_id'] || ($d['accountNumber'] ?? '') !== $qr['account_no']
        || !is_string($d['qrCode'] ?? null) || strlen($d['qrCode']) < 20 || strlen($d['qrCode']) > 4000
        || !preg_match('/^[a-zA-Z0-9-]{16,100}$/D', $d['paymentLinkId'] ?? '')
        || !is_string($d['description'] ?? null) || strlen($d['description']) > 100) fail('Thông tin nhận tiền PayOS không khớp cấu hình cửa hàng.', 409);
    return ['outcome' => 'created', 'data' => $d];
}

function payos_apply_created_in_tx(array $payment, array $d): void {
    // Bank/account are configured by the owner; signed provider payload is the QR source.
    query('UPDATE QR_Payments SET payment_link_id=?,description=?,qr_payload=?,checkout_url=? WHERE payment_id=?', [
        $d['paymentLinkId'], $d['description'], $d['qrCode'], 'https://pay.payos.vn/web/' . $d['paymentLinkId'], $payment['payment_id'],
    ]);
    if (!payos_has_transfer_issue($payment)) {
        query('UPDATE Payments SET failure_reason=NULL WHERE payment_id=?', [$payment['payment_id']]);
    }
}

function payos_create_link(array $order, array $payment, array $qr): ?string {
    $remote = payos_prepare_remote($order, $payment, $qr);
    if ($remote['outcome'] === 'lookup') {
        return payos_apply_lookup_in_tx($order, $payment, $qr, $remote['fetched']);
    }
    payos_apply_created_in_tx($payment, $remote['data']);
    return null;
}

function payos_webhook(array $payload): string {
    $d = $payload['data'] ?? null;
    if (!is_array($d) || !payos_verify($d, $payload['signature'] ?? null)) fail('Invalid signature', 401);
    if (($d['code'] ?? '') !== '00') return 'ignored';
    $code = qr_amount($d['orderCode'] ?? null);
    $amount = qr_amount($d['amount'] ?? null);
    if ($code === null || $amount === null || ($d['currency'] ?? '') !== 'VND') fail('Invalid payment data', 422);
    $first = one("SELECT q.payment_id,p.order_id FROM QR_Payments q JOIN Payments p ON p.payment_id=q.payment_id WHERE q.provider_order_code=? AND q.provider='PAYOS'", [$code]);
    // Acknowledge signed registration probes / unrelated payments; never create an order.
    if (!$first) return 'ignored';
    if ($amount < 1) fail('Invalid payment data', 422);
    return transaction(function () use ($d, $amount, $first) {
        $o = one('SELECT * FROM Orders WHERE order_id=? FOR UPDATE', [$first['order_id']]);
        $p = one('SELECT * FROM Payments WHERE payment_id=? FOR UPDATE', [$first['payment_id']]);
        $q = one('SELECT * FROM QR_Payments WHERE payment_id=?', [$p['payment_id']]);
        if (!$q['payment_link_id']) fail('Payment link not ready; retry webhook', 409);
        if (!is_string($d['paymentLinkId'] ?? null) || !hash_equals($q['payment_link_id'], $d['paymentLinkId'])
            || ($d['accountNumber'] ?? '') !== $q['account_no']) fail('Payment identity mismatch', 422);
        $ref = $d['reference'] ?? null;
        if (!is_string($ref) || !preg_match('/^[A-Za-z0-9._\/-]{1,120}$/D', $ref)) fail('Invalid transaction reference', 422);
        $date = $d['transactionDateTime'] ?? null;
        if (!is_string($date) || !payos_payment_time($date)) fail('Invalid transaction date', 422);

        if ($amount !== qr_amount($p['amount']) || $amount !== qr_amount($o['final_amount'])) {
            return payos_flag_transfer_in_tx($o, $p, 'Số tiền thực nhận không khớp đơn hàng.', $amount, $ref, $date);
        }
        if ($p['payment_status'] === 'SUCCESS' && $p['transaction_id'] !== 'payos:' . $ref) {
            return payos_flag_transfer_in_tx($o, $p, 'Giao dịch đến sau khi đã ghi nhận khoản thu khác.', $amount, $ref, $date);
        }
        return payos_mark_paid_in_tx($o, $p, $ref, $date);
    });
}
