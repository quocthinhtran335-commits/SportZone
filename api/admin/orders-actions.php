<?php
require_once __DIR__ . '/../core/order-cancellation.php';
// Xử lý thay đổi trạng thái đơn hàng và nạp các module thanh toán, vận chuyển, hoàn hàng.
// Quy tắc khóa dòng thống nhất: Orders → Payments → Shipments → Order_Items → Product_Variants → Coupons.
// Mọi thay đổi trạng thái đều ghi Order_Tracking trong cùng transaction.

// ── Kiểm tra quyền thao tác theo vai trò (defense-in-depth) ────────────────
if (!function_exists('require_admin_actor')) {
    function require_admin_actor(array $actor, string $msg = 'Thao tác này chỉ quản trị viên được thực hiện.'): void {
        if (($actor['role'] ?? '') !== 'ADMIN') fail($msg, 403);
    }
}
// ── Khóa đơn và các bản ghi liên quan (dùng trong transaction) ────────────
function lock_order(string $code): array {
    $o = one('SELECT * FROM Orders WHERE order_code=? FOR UPDATE', [$code]);
    if (!$o) fail('Không tìm thấy đơn hàng.', 404);
    return $o;
}
function lock_payments(int $orderId): array {
    return query('SELECT * FROM Payments WHERE order_id=? ORDER BY payment_id FOR UPDATE', [$orderId])->fetchAll();
}
function eff_pay(array $pays): ?array {
    // Cùng ưu tiên với eff_payment_sql(): SUCCESS mới nhất, nếu không thì lần thử mới nhất.
    foreach (array_reverse($pays) as $p) { if ($p['payment_status'] === 'SUCCESS') return $p; }
    return $pays ? end($pays) : null;
}

// Gọi sau khi đã khóa Orders và Payments. Đọc ledger hiện tại dưới khóa,
// không dựa trên snapshot cũ của giao dịch hoặc cờ trả về cho panel.
function locked_payment_refund_committed(?array $payment): int {
    if (!$payment || $payment['payment_status'] !== 'SUCCESS' || (int)$payment['amount'] <= 0) return 0;
    return (int)one("SELECT COALESCE(SUM(amount),0) AS s FROM Refunds
        WHERE payment_id=? AND status IN ('PENDING','SUCCESS') FOR UPDATE", [$payment['payment_id']])['s'];
}

// Hủy đơn: hoàn kho đúng một lần (event_key duy nhất), trả lượt coupon, đóng thanh toán chờ,
// và nếu đã thu tiền thì tạo yêu cầu hoàn tiền (không tự sửa payment thành FAILED).
function cancel_in_tx(array $o, array $pays, string $reason, string $refundMethod, array $admin, string $trackNote): void {
    require_admin_actor($admin, 'Chỉ quản trị viên được hủy đơn, hoàn kho và tạo hoàn tiền.');
    $oid = (int)$o['order_id'];
    $resources = lock_cancel_resources_in_tx($o);
    restore_cancel_resources_in_tx($o, $resources, (int)$admin['user_id']);
    query("UPDATE Payments SET payment_status='CANCELLED' WHERE order_id=? AND payment_status='PENDING'", [$oid]);
    $refundNote = '';
    foreach ($pays as $p) {
        if ($p['payment_status'] !== 'SUCCESS') continue;
        $committed = (int)one("SELECT COALESCE(SUM(amount),0) AS s FROM Refunds WHERE payment_id=? AND status IN ('PENDING','SUCCESS')", [$p['payment_id']])['s'];
        $remain = (int)$p['amount'] - $committed;
        if ($remain > 0) {
            query("INSERT INTO Refunds (payment_id,order_id,request_key,refund_method,amount,reason,status) VALUES (?,?,?,?,?,?,'PENDING')",
                [$p['payment_id'], $oid, 'cancel-refund-' . $oid, $refundMethod, $remain, mb_substr('Hoàn tiền do hủy đơn: ' . $reason, 0, 500, 'UTF-8')]);
            $refundNote = ' Đã tạo yêu cầu hoàn tiền ' . money_vn($remain) . ' (chờ xử lý).';
        }
    }
    query("UPDATE Orders SET order_status='CANCELLED',cancelled_at=UTC_TIMESTAMP(),cancel_reason=? WHERE order_id=?", [mb_substr($reason, 0, 500, 'UTF-8'), $oid]);
    track($oid, 'CANCELLED', $trackNote . ' Hoàn kho các sản phẩm.' . $refundNote, (int)$admin['user_id']);
}

// ── Xác nhận / hủy đơn ─────────────────────────────────────────────────────
function a_order_confirm(array $d, array $admin): array {
    require_staff_or_admin_actor($admin);
    $code = str_in($d, 'code', 40, 1, 'Mã đơn');
    tx(function () use ($code, $admin) {
        $o = lock_order($code); $pays = lock_payments((int)$o['order_id']);
        if ($o['order_status'] !== 'PENDING') fail('Chỉ xác nhận được đơn đang ở trạng thái "Chờ xác nhận".');
        $p = eff_pay($pays);
        if (!$p) fail('Đơn chưa có thông tin thanh toán.');
        if ($p['payment_method'] === 'COD' && $p['payment_status'] !== 'PENDING') {
            fail('Đơn COD đã được đánh dấu chưa thu hoặc không còn ở trạng thái chờ xác nhận. Cần đối soát trước khi xử lý.', 409, 'COD_RECONCILIATION_REQUIRED');
        }
        if ($p['payment_method'] !== 'COD' && $p['payment_status'] !== 'SUCCESS') fail('Đơn chuyển khoản: cần xác nhận đã nhận tiền (xác thực thanh toán) trước khi xử lý.');
        $refundBlocked = refund_fulfillment_blocked_reason($p, locked_payment_refund_committed($p));
        if ($refundBlocked !== null) fail($refundBlocked, 409, 'ORDER_REFUND_RECONCILIATION_REQUIRED');
        query("UPDATE Orders SET order_status='PROCESSING' WHERE order_id=?", [$o['order_id']]);
        query("UPDATE Coupon_Usage SET status='USED' WHERE order_id=? AND status='RESERVED'", [$o['order_id']]);
        track((int)$o['order_id'], 'PROCESSING', 'Cửa hàng xác nhận đơn, bắt đầu chuẩn bị hàng.', (int)$admin['user_id']);
        audit_log($admin, 'order_confirm', 'order', $code, 'Xác nhận đơn ' . $code, [
            'order_id' => (int)$o['order_id'],
            'from_status' => $o['order_status'],
            'to_status' => 'PROCESSING',
            'payment_method' => $p['payment_method'],
        ]);
    });
    return order_detail($code, $admin);
}

function a_order_cancel(array $d, array $admin): array {
    require_admin_actor($admin);
    $code = str_in($d, 'code', 40, 1, 'Mã đơn');
    $reason = str_in($d, 'reason', 400, 3, 'Lý do hủy');
    $method = enum_in($d + ['refundMethod' => 'BANK_TRANSFER'], 'refundMethod', ['ORIGINAL_PAYMENT', 'BANK_TRANSFER', 'CASH'], 'Hình thức hoàn tiền');
    $cancelLinks = tx(function () use ($code, $reason, $method, $admin) {
        $o = lock_order($code); $pays = lock_payments((int)$o['order_id']);
        $ship = one('SELECT * FROM Shipments WHERE order_id=? FOR UPDATE', [$o['order_id']]);
        if (!in_array($o['order_status'], ['PENDING', 'PROCESSING'], true)) fail('Chỉ hủy đơn trước khi bàn giao vận chuyển. Đơn đang giao: dùng "Giao thất bại → Hoàn về kho".');
        if ($ship && !in_array($ship['shipping_status'], ['PENDING', 'CANCELLED'], true)) fail('Vận đơn đã được bàn giao. Hãy cập nhật vận chuyển.');
        if ($ship && $ship['shipping_status'] === 'PENDING') query("UPDATE Shipments SET shipping_status='CANCELLED' WHERE shipment_id=?", [$ship['shipment_id']]);
        $cancelLinks = [];
        foreach ($pays as $p) {
            if ($p['payment_status'] !== 'PENDING' || $p['payment_method'] !== 'BANK_TRANSFER') continue;
            $qr = one("SELECT payment_id,provider,payment_link_id,provider_order_code FROM QR_Payments WHERE payment_id=? AND provider='PAYOS' FOR UPDATE", [$p['payment_id']]);
            if ($qr) $cancelLinks[] = $qr;
        }
        cancel_in_tx($o, $pays, $reason, $method, $admin, 'Quản trị viên hủy đơn: ' . $reason . '.');
        audit_log($admin, 'order_cancel', 'order', $code, 'Hủy đơn ' . $code . ': ' . $reason, [
            'order_id' => (int)$o['order_id'],
            'from_status' => $o['order_status'],
            'to_status' => 'CANCELLED',
            'reason' => $reason,
            'refund_method' => $method,
        ]);
        return $cancelLinks;
    });
    if ($cancelLinks) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        require_once __DIR__ . '/../payments/qr-payment.php';
        foreach ($cancelLinks as $qr) payos_cancel_link_best_effort($qr);
    }
    return order_detail($code, $admin);
}

// Nạp các nhóm thao tác tách riêng để giữ tương thích cho api/admin.php, api/staff.php và bộ test.
require_once __DIR__ . '/payments-actions.php';
require_once __DIR__ . '/shipments-actions.php';
require_once __DIR__ . '/returns-actions.php';
