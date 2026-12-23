<?php
// Chức năng 17: cập nhật vận chuyển (đồng bộ Shipments ↔ Orders).
// Nạp qua api/admin/orders-actions.php (dùng chung lock_order, lock_payments, cancel_in_tx).

function a_ship_update(array $d, array $admin): array {
    require_staff_or_admin_actor($admin);
    $code = str_in($d, 'code', 40, 1, 'Mã đơn');
    $target = enum_in($d, 'status', array_keys(SHIP_LABEL), 'Trạng thái vận chuyển');
    if ($target === 'RETURNED') {
        require_admin_actor($admin, 'Nhân viên không được chuyển trạng thái hoàn về kho (RETURNED). Chỉ quản trị viên được thực hiện.');
    }
    $carrier = str_opt($d, 'carrier', 100, 'Đơn vị vận chuyển');
    $tracking = str_opt($d, 'tracking', 100, 'Mã vận đơn');
    $eta = local_to_utc(str_opt($d, 'eta', 20, 'Dự kiến giao'), 'Dự kiến giao');
    $note = str_opt($d, 'note', 300, 'Ghi chú');
    $restock = bool_in($d, 'restockConfirmed');
    $method = enum_in($d + ['refundMethod' => 'BANK_TRANSFER'], 'refundMethod', ['ORIGINAL_PAYMENT', 'BANK_TRANSFER', 'CASH'], 'Hình thức hoàn tiền');
    tx(function () use ($code, $target, $carrier, $tracking, $eta, $note, $restock, $method, $admin) {
        $o = lock_order($code); $pays = lock_payments((int)$o['order_id']);
        $s = one('SELECT * FROM Shipments WHERE order_id=? FOR UPDATE', [$o['order_id']]);
        $cur = $s['shipping_status'] ?? null;
        $effectivePayment = eff_pay($pays);
        if ($target === 'PICKED_UP' && cod_payment_requires_reconciliation($o, $effectivePayment)) {
            fail('Đơn COD đã được đánh dấu chưa thu trước khi giao xong. Cần đối soát trước khi bàn giao vận chuyển.', 409, 'COD_RECONCILIATION_REQUIRED');
        }
        if ($target === 'PICKED_UP' || ($target === 'IN_TRANSIT' && $cur === 'FAILED')) {
            $refundBlocked = shipment_refund_blocked_reason($o, $effectivePayment, $cur, locked_payment_refund_committed($effectivePayment));
            if ($refundBlocked !== null) fail($refundBlocked, 409, 'ORDER_REFUND_RECONCILIATION_REQUIRED');
        }
        if (!in_array($target, ship_next($o['order_status'], $cur, ($admin['role'] ?? '') === 'ADMIN'), true))
            fail('Không thể chuyển vận chuyển sang "' . SHIP_LABEL[$target] . '" khi đơn đang "' . ORDER_LABEL[$o['order_status']] . '"' . ($cur ? ' và vận đơn "' . SHIP_LABEL[$cur] . '"' : '') . '.');
        $carrierFinal = $carrier ?? ($s['carrier_name'] ?? null);
        if ($carrierFinal === null) fail('Nhập đơn vị vận chuyển.');
        if ($target === 'FAILED' && $note === null) fail('Nhập lý do giao thất bại.');
        if ($target === 'RETURNED' && !$restock) fail('Hãy xác nhận đã nhận lại và kiểm tra hàng trước khi hoàn kho.');
        $recreating = $cur === 'CANCELLED';
        $trackingFinal = $tracking ?? ($recreating ? null : ($s['tracking_number'] ?? null));
        if ($trackingFinal !== null && one('SELECT shipment_id FROM Shipments WHERE carrier_name=? AND tracking_number=? AND order_id<>?', [$carrierFinal, $trackingFinal, $o['order_id']]))
            fail('Mã vận đơn "' . $trackingFinal . '" của ' . $carrierFinal . ' đã gắn với một đơn hàng khác.', 409);
        $etaFinal = $eta ?? ($recreating ? null : ($s['estimated_delivery_at'] ?? null));
        $now = one('SELECT UTC_TIMESTAMP() AS n')['n'];
        $shipped = $recreating ? null : ($s['shipped_at'] ?? null);
        $delivered = $recreating ? null : ($s['delivered_at'] ?? null);
        if (in_array($target, ['PICKED_UP', 'IN_TRANSIT', 'DELIVERED'], true) && !$shipped) $shipped = $now;
        if ($target === 'DELIVERED') $delivered = $now;
        if ($s) {
            query('UPDATE Shipments SET carrier_name=?,tracking_number=?,shipping_status=?,shipped_at=?,estimated_delivery_at=?,delivered_at=? WHERE shipment_id=?',
                [$carrierFinal, $trackingFinal, $target, $shipped, $etaFinal, $delivered, $s['shipment_id']]);
        } else {
            query('INSERT INTO Shipments (order_id,carrier_name,tracking_number,shipping_status,shipped_at,estimated_delivery_at,delivered_at) VALUES (?,?,?,?,?,?,?)',
                [$o['order_id'], $carrierFinal, $trackingFinal, $target, $shipped, $etaFinal, $delivered]);
        }
        $text = 'Vận chuyển: ' . SHIP_LABEL[$target] . ' · ' . $carrierFinal . ($trackingFinal ? ' · ' . $trackingFinal : '') . ($note ? ' — ' . $note : '');
        $orderStatus = $o['order_status'];
        if ($target === 'PICKED_UP' && $orderStatus === 'PROCESSING') { $orderStatus = 'SHIPPING'; }
        if ($target === 'DELIVERED') {
            $orderStatus = 'DELIVERED';
            query('UPDATE Orders SET delivered_at=? WHERE order_id=?', [$now, $o['order_id']]);
        }
        if ($target === 'RETURNED') {
            cancel_in_tx($o, $pays, 'Giao hàng thất bại, hàng đã hoàn về kho' . ($note ? ': ' . $note : ''), $method, $admin, $text . '.');
            $finalOrderStatus = 'CANCELLED';
        } else {
            if ($orderStatus !== $o['order_status']) query('UPDATE Orders SET order_status=? WHERE order_id=?', [$orderStatus, $o['order_id']]);
            track((int)$o['order_id'], $orderStatus, $text, (int)$admin['user_id']);
            $finalOrderStatus = $orderStatus;
        }
        audit_log($admin, 'ship_update', 'order', $code, 'Vận chuyển đơn ' . $code . ': ' . SHIP_LABEL[$target], [
            'order_id' => (int)$o['order_id'],
            'shipping_status' => $target,
            'from_shipping_status' => $cur,
            'order_status' => $finalOrderStatus,
            'carrier' => $carrierFinal,
            'tracking' => $trackingFinal,
            'note' => $note,
        ]);
    });
    return order_detail($code, $admin);
}
