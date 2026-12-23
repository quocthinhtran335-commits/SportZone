<?php
// Trạng thái nghiệp vụ thu COD, không thay đổi trạng thái giao dịch thanh toán.
// Cả tiền đơn và bản ghi COD phải bằng 0; thiếu dữ liệu hoặc lệch tiền vẫn cần đối soát.
function cod_no_collection_needed(array $order, ?array $payment): bool {
    return ($payment['payment_method'] ?? '') === 'COD'
        && isset($order['final_amount'], $payment['amount'])
        && is_numeric($order['final_amount']) && is_numeric($payment['amount'])
        && (float)$order['final_amount'] === 0.0 && (float)$payment['amount'] === 0.0;
}

function cod_collection_status(?array $payment, array $order = []): ?string {
    if (($payment['payment_method'] ?? '') !== 'COD') return null;
    if (cod_no_collection_needed($order, $payment)) return 'NOT_REQUIRED';
    if (isset($order['final_amount'], $payment['amount']) && is_numeric($order['final_amount'])
        && is_numeric($payment['amount']) && (float)$order['final_amount'] !== (float)$payment['amount']) {
        return 'PENDING_RECONCILIATION';
    }
    $ps = $payment['payment_status'] ?? '';
    if ($ps === 'SUCCESS') return 'COLLECTED';
    if (in_array($ps, ['FAILED', 'CANCELLED'], true)) return 'NOT_COLLECTED';
    return 'PENDING_RECONCILIATION';
}

// Các truy vấn danh sách dùng bí danh o (Orders), p (Payments).
const COD_NO_COLLECTION_SQL = "(p.payment_method='COD' AND o.final_amount=0 AND p.amount=0)";
const COD_COLLECTION_STATUS_SQL = "CASE WHEN p.payment_method='COD' THEN CASE
    WHEN o.final_amount=0 AND p.amount=0 THEN 'NOT_REQUIRED'
    WHEN p.amount<>o.final_amount THEN 'PENDING_RECONCILIATION'
    WHEN p.payment_status='SUCCESS' THEN 'COLLECTED'
    WHEN p.payment_status IN ('FAILED','CANCELLED') THEN 'NOT_COLLECTED'
    ELSE 'PENDING_RECONCILIATION' END ELSE NULL END AS cod_status";
