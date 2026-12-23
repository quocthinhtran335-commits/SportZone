<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../api/core/bootstrap.php';
require_once __DIR__ . '/../api/core/order-cancellation.php';
require_once __DIR__ . '/../api/payments/qr-payment.php';

// Lần tra cứu kế tiếp = lần gắn cờ gần nhất + 15 phút. Dùng updated_at sẵn có,
// ưu tiên đơn đến hạn trước để một nhóm đơn mơ hồ không chặn cả hàng đợi.
function payos_expiry_candidates(int $limit): array {
    if ($limit < 1 || $limit > 100) throw new InvalidArgumentException('Giới hạn lô: 1–100.');
    return query("SELECT p.order_id,p.payment_id,p.updated_at,p.failure_reason,q.provider_order_code,q.payment_link_id,q.expires_at,
                  CASE WHEN p.failure_reason LIKE 'PayOS cần đối soát: QR quá hạn:%'
                              OR p.failure_reason LIKE 'PayOS cần đối soát giao dịch:%'
                       THEN DATE_ADD(p.updated_at, INTERVAL 15 MINUTE) ELSE q.expires_at END AS due_at
             FROM QR_Payments q JOIN Payments p ON p.payment_id=q.payment_id JOIN Orders o ON o.order_id=p.order_id
             LEFT JOIN Shipments s ON s.order_id=o.order_id
            WHERE o.order_status='PENDING' AND o.delivered_at IS NULL AND o.cancelled_at IS NULL
              AND p.payment_status='PENDING' AND p.payment_method='BANK_TRANSFER'
              AND q.provider='PAYOS' AND q.expires_at<=UTC_TIMESTAMP()
              AND (s.shipment_id IS NULL OR (s.shipping_status IN ('PENDING','CANCELLED') AND s.shipped_at IS NULL AND s.delivered_at IS NULL))
              AND NOT EXISTS (SELECT 1 FROM Payments x WHERE x.order_id=o.order_id AND x.payment_status='SUCCESS')
           HAVING due_at<=UTC_TIMESTAMP() ORDER BY due_at,p.payment_id LIMIT $limit")->fetchAll();
}

function payos_expire_one(array $candidate, bool $apply = false): array {
    $oid = $candidate['order_id'];
    $pid = $candidate['payment_id'];
    // Không tạo hay hủy liên kết trên PayOS. GET trước cả transaction và mọi khóa.
    $fetched = (int)$candidate['provider_order_code'] > 0 ? payos_fetch_lookup($candidate) : ['ok' => false];

    return transaction(function () use ($oid, $pid, $candidate, $apply, $fetched) {
        $skip = ['skip', 'Trạng thái đã thay đổi.'];
        $order = one('SELECT * FROM Orders WHERE order_id=? FOR UPDATE', [$oid]);
        if (!$order || $order['order_status'] !== 'PENDING' || $order['delivered_at'] || $order['cancelled_at']) return $skip;

        $payments = query('SELECT * FROM Payments WHERE order_id=? ORDER BY payment_id FOR UPDATE', [$oid])->fetchAll();
        $payment = null;
        foreach ($payments as $p) {
            if ($p['payment_status'] === 'SUCCESS') return $skip;
            if ($p['payment_id'] === $pid) $payment = $p;
        }
        if (!$payment || $payment['payment_method'] !== 'BANK_TRANSFER' || $payment['payment_status'] !== 'PENDING'
            || $payment['updated_at'] !== $candidate['updated_at'] || $payment['failure_reason'] !== $candidate['failure_reason']) return $skip;

        $qr = one("SELECT * FROM QR_Payments WHERE payment_id=? AND provider='PAYOS' AND expires_at<=UTC_TIMESTAMP() FOR UPDATE", [$pid]);
        if (!$qr || $qr['expires_at'] !== $candidate['expires_at'] || $qr['provider_order_code'] !== $candidate['provider_order_code']
            || $qr['payment_link_id'] !== $candidate['payment_link_id']) return $skip;
        $ship = one('SELECT * FROM Shipments WHERE order_id=? FOR UPDATE', [$oid]);
        if ($ship && (!in_array($ship['shipping_status'], ['PENDING', 'CANCELLED'], true) || $ship['shipped_at'] || $ship['delivered_at'])) return $skip;

        if (count($payments) !== 1 || $payment['paid_at'] !== null || $payment['transaction_id'] !== null) {
            [$action, $detail] = ['review', 'Đơn có nhiều lần thanh toán hoặc đã có dấu vết nhận tiền.'];
        } else {
            [$action, $detail] = payos_expiry_decision($order, $payment, $qr, $fetched);
        }
        if ($action === 'cancel') {
            $resources = lock_cancel_resources_in_tx($order);
            if (!$resources['items'] || ($order['coupon_id'] !== null && $resources['coupon_status'] !== 'RESERVED')) {
                [$action, $detail] = ['review', 'Thiếu dòng hàng hoặc trạng thái mã giảm giá bất thường.'];
            }
        }
        if (!$apply) return [$action, $detail];

        if ($action === 'paid') {
            if (payos_apply_lookup_in_tx($order, $payment, $qr, $fetched) !== null) {
                return ['review', 'Cần kiểm tra lại giao dịch.'];
            }
        } elseif ($action === 'cancel') {
            restore_cancel_resources_in_tx($order, $resources, null);
            query("UPDATE Shipments SET shipping_status='CANCELLED' WHERE order_id=? AND shipping_status='PENDING'", [$oid]);
            query("UPDATE Payments SET payment_status='CANCELLED',failure_reason=NULL WHERE payment_id=? AND payment_status='PENDING'", [$pid]);
            query("UPDATE Orders SET order_status='CANCELLED',cancelled_at=UTC_TIMESTAMP(),cancel_reason=? WHERE order_id=?", [$detail, $oid]);
            query("INSERT INTO Order_Tracking (order_id,status_update,note,changed_by) VALUES (?,'CANCELLED',?,NULL)",
                  [$oid, 'Hệ thống hủy đơn, hoàn kho: ' . $detail]);
        } else {
            // Preserve signed same-identity receipt ambiguity discovered at
            // expiry, even on an incomplete transaction list. This path only
            // observes evidence: it cannot recognize money or recover a QR.
            payos_apply_lookup_in_tx($order, $payment, $qr, $fetched, true);
            $payment = one('SELECT * FROM Payments WHERE payment_id=? FOR UPDATE', [$pid]);
            if (payos_has_transfer_issue($payment)) {
                // Advance the retry window without replacing receipt evidence.
                query('UPDATE Payments SET updated_at=UTC_TIMESTAMP() WHERE payment_id=?', [$pid]);
            } else {
                payos_flag_reconciliation_in_tx($order, $payment, $qr, 'QR quá hạn: ' . $detail);
            }
        }
        return [$action, $detail];
    });
}

function payos_expire_cli(array $args): int {
    $usage = "php tools/expire-payos.php [--dry-run | --apply] [--limit=20]\n";
    $limit = 20;
    $apply = in_array('--apply', $args, true);
    foreach ($args as $arg) {
        if ($arg === '--help' || $arg === '-h') { echo $usage; return 0; }
        if (preg_match('/^--limit=([1-9][0-9]?|100)$/D', $arg, $m)) { $limit = (int)$m[1]; continue; }
        if ($arg !== '--apply' && !($arg === '--dry-run' && !$apply)) { fwrite(STDERR, $usage); return 2; }
    }
    if (!is_callable($GLOBALS['payos_http_transport'] ?? null) && (!payos_ready() || !extension_loaded('curl'))) {
        fwrite(STDERR, "Cần cấu hình PayOS và bật cURL trước khi tra cứu.\n");
        return 1;
    }
    echo 'SportZone PayOS [' . ($apply ? 'APPLY' : 'DRY-RUN') . "]\n";
    $errors = 0;
    foreach (payos_expiry_candidates($limit) as $candidate) {
        try {
            [$action, $detail] = payos_expire_one($candidate, $apply);
            echo '#' . $candidate['payment_id'] . " $action: $detail\n";
        } catch (Throwable $e) {
            ++$errors;
            fwrite(STDERR, '#' . $candidate['payment_id'] . ' lỗi xử lý: ' . get_class($e) . ' ' . $e->getCode() . "\n");
        }
    }
    return $errors ? 1 : 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try { exit(payos_expire_cli(array_slice($argv, 1))); }
    catch (Throwable $e) { fwrite(STDERR, "Không đọc được danh sách đơn PayOS.\n"); exit(1); }
}
