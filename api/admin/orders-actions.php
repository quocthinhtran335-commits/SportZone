<?php
require_once __DIR__ . '/../core/order-cancellation.php';
// Xử lý thay đổi trạng thái đơn hàng, xác thực thanh toán, hoàn tiền, vận chuyển, hủy đơn & hoàn kho.
// Quy tắc khóa dòng thống nhất: Orders → Payments → Shipments → Order_Items → Product_Variants → Coupons.
// Mọi thay đổi trạng thái đều ghi Order_Tracking trong cùng transaction.

// ── Kiểm tra quyền thao tác theo vai trò (defense-in-depth) ────────────────
if (!function_exists('require_admin_actor')) {
    function require_admin_actor(array $actor, string $msg = 'Thao tác này chỉ quản trị viên được thực hiện.'): void {
        if (($actor['role'] ?? '') !== 'ADMIN') fail($msg, 403);
    }
}
if (!function_exists('require_staff_or_admin_actor')) {
    function require_staff_or_admin_actor(array $actor): void {
        if (!in_array($actor['role'] ?? '', ['STAFF', 'ADMIN'], true)) fail('Khu vực chỉ dành cho nhân viên và quản trị viên.', 403);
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
    $pick = null;
    foreach ($pays as $p) { if ($p['payment_status'] === 'SUCCESS') return $p; $pick = $p; }
    return $pick;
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
        if ($p['payment_method'] !== 'COD' && $p['payment_status'] !== 'SUCCESS') fail('Đơn chuyển khoản: cần xác nhận đã nhận tiền (xác thực thanh toán) trước khi xử lý.');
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
    return order_detail($code, (string)($admin['role'] ?? 'ADMIN'));
}

function a_order_cancel(array $d, array $admin): array {
    require_admin_actor($admin);
    $code = str_in($d, 'code', 40, 1, 'Mã đơn');
    $reason = str_in($d, 'reason', 400, 3, 'Lý do hủy');
    $method = enum_in($d + ['refundMethod' => 'BANK_TRANSFER'], 'refundMethod', ['ORIGINAL_PAYMENT', 'BANK_TRANSFER', 'CASH'], 'Hình thức hoàn tiền');
    tx(function () use ($code, $reason, $method, $admin) {
        $o = lock_order($code); $pays = lock_payments((int)$o['order_id']);
        $ship = one('SELECT * FROM Shipments WHERE order_id=? FOR UPDATE', [$o['order_id']]);
        if (!in_array($o['order_status'], ['PENDING', 'PROCESSING'], true)) fail('Chỉ hủy đơn trước khi bàn giao vận chuyển. Đơn đang giao: dùng "Giao thất bại → Hoàn về kho".');
        if ($ship && !in_array($ship['shipping_status'], ['PENDING', 'CANCELLED'], true)) fail('Vận đơn đã được bàn giao. Hãy cập nhật vận chuyển.');
        if ($ship && $ship['shipping_status'] === 'PENDING') query("UPDATE Shipments SET shipping_status='CANCELLED' WHERE shipment_id=?", [$ship['shipment_id']]);
        cancel_in_tx($o, $pays, $reason, $method, $admin, 'Quản trị viên hủy đơn: ' . $reason . '.');
        audit_log($admin, 'order_cancel', 'order', $code, 'Hủy đơn ' . $code . ': ' . $reason, [
            'order_id' => (int)$o['order_id'],
            'from_status' => $o['order_status'],
            'to_status' => 'CANCELLED',
            'reason' => $reason,
            'refund_method' => $method,
        ]);
    });
    return order_detail($code);
}

// ── Chức năng 16: xác thực thanh toán ─────────────────────────────────────
function a_pay_confirm(array $d, array $admin): array {
    require_admin_actor($admin);
    $pid = num_in($d, 'paymentId', 1, PHP_INT_MAX, 'Thanh toán');
    $amount = num_in($d, 'amount', 0, PAYMENT_MAX_VND, 'Số tiền đã nhận');
    $txn = str_opt($d, 'transactionId', 100, 'Mã giao dịch');
    if ($txn !== null && !preg_match('/^[A-Za-z0-9._\-\/]{3,100}$/', $txn)) fail('Mã giao dịch chỉ gồm chữ không dấu, số và các ký tự . _ - / (3–100 ký tự).');
    $first = one('SELECT order_id FROM Payments WHERE payment_id=?', [$pid]);
    if (!$first) fail('Không tìm thấy thanh toán.', 404);
    $code = tx(function () use ($pid, $first, $amount, $txn, $admin) {
        $o = one('SELECT * FROM Orders WHERE order_id=? FOR UPDATE', [$first['order_id']]);
        $pays = lock_payments((int)$o['order_id']);
        $p = null; foreach ($pays as $x) if ((int)$x['payment_id'] === $pid) $p = $x;
        if (!$p) fail('Không tìm thấy thanh toán.', 404);
        if (strpos($p['request_key'],'payos-') === 0) fail('PayOS được xác nhận tự động qua webhook.', 409);
        if ($p['payment_method'] === 'VN_PAY') fail('Giao dịch VNPAY được xác nhận tự động qua IPN.', 409);
        foreach ($pays as $x) if ($x['payment_status'] === 'SUCCESS') fail($x['payment_id'] == $pid ? 'Khoản thanh toán này đã được xác nhận trước đó.' : 'Đơn đã có một khoản thu thành công.', 409);
        $active = order_is_active($o['order_status']); $isCod = $p['payment_method'] === 'COD';
        if ($isCod) {
            if ($o['order_status'] !== 'DELIVERED') fail('Chỉ xác nhận thu COD sau khi đơn đã giao thành công.');
        } else {
            if ($txn === null) fail('Nhập mã giao dịch của ngân hàng để đối chiếu và chống ghi nhận trùng.');
        }
        if ($txn !== null && one('SELECT payment_id FROM Payments WHERE payment_method=? AND transaction_id=? AND payment_id<>?', [$p['payment_method'], $txn, $pid])) {
            fail('Mã giao dịch này đã được dùng cho một thanh toán khác.', 409);
        }
        if ($p['payment_status'] === 'CANCELLED' && $active) fail('Lần thanh toán này đã bị hủy.');
        if (!$active && $isCod) fail('Đơn đã hủy: không ghi nhận thu COD.');
        if ((int)$p['amount'] !== (int)$o['final_amount']) fail('Dữ liệu không khớp: số tiền cần thu (' . money_vn($p['amount']) . ') khác giá trị đơn (' . money_vn($o['final_amount']) . '). Kiểm tra trước khi xác nhận.', 409);
        if ($amount !== (int)$p['amount']) fail('Số tiền thực nhận (' . money_vn($amount) . ') không khớp số tiền cần thu (' . money_vn($p['amount']) . '). Không ghi nhận: hãy liên hệ khách để xử lý phần chênh lệch hoặc hoàn tiền.', 409);
        query("UPDATE Payments SET payment_status='SUCCESS',paid_at=UTC_TIMESTAMP(),transaction_id=?,failure_reason=NULL WHERE payment_id=?", [$txn, $pid]);
        $note = 'Xác nhận đã nhận ' . money_vn($amount) . ' (' . (PAY_LABEL[$p['payment_method']] ?? $p['payment_method']) . ($txn ? ', mã GD ' . $txn : '') . ').';
        if (!$active) $note .= ' Khoản thu đến sau khi đơn đã hủy — cần hoàn tiền cho khách.';
        track((int)$o['order_id'], $o['order_status'], $note, (int)$admin['user_id']);
        audit_log($admin, 'pay_confirm', 'payment', (string)$pid, 'Xác nhận thanh toán #' . $pid . ' đơn ' . $o['order_code'] . ' (' . money_vn($amount) . ')', [
            'order_id' => (int)$o['order_id'],
            'order_code' => $o['order_code'],
            'payment_id' => $pid,
            'payment_method' => $p['payment_method'],
            'amount' => $amount,
            'transaction_id' => $txn,
        ]);
        return $o['order_code'];
    });
    return order_detail($code);
}

function a_pay_reject(array $d, array $admin): array {
    require_admin_actor($admin);
    $pid = num_in($d, 'paymentId', 1, PHP_INT_MAX, 'Thanh toán');
    $reason = str_in($d, 'reason', 400, 3, 'Lý do');
    $first = one('SELECT order_id FROM Payments WHERE payment_id=?', [$pid]);
    if (!$first) fail('Không tìm thấy thanh toán.', 404);
    $code = tx(function () use ($pid, $first, $reason, $admin) {
        $o = one('SELECT * FROM Orders WHERE order_id=? FOR UPDATE', [$first['order_id']]);
        $pays = lock_payments((int)$o['order_id']);
        $p = null; foreach ($pays as $x) if ((int)$x['payment_id'] === $pid) $p = $x;
        if (!$p || $p['payment_status'] !== 'PENDING') fail('Chỉ từ chối được thanh toán đang chờ xác nhận.');
        if (strpos($p['request_key'],'payos-') === 0) {
            $qr = one('SELECT provider, payment_link_id FROM QR_Payments WHERE payment_id=?', [$pid]);
            $flagged = $qr && $qr['provider'] === 'PAYOS' && !$qr['payment_link_id']
                && is_string($p['failure_reason'] ?? null) && strpos($p['failure_reason'], 'PayOS cần đối soát:') === 0;
            if (!$flagged) fail('PayOS được xác nhận tự động qua webhook.', 409);
        }
        if ($p['payment_method'] === 'VN_PAY') fail('Giao dịch VNPAY được cập nhật tự động qua IPN.', 409);
        query("UPDATE Payments SET payment_status='FAILED',failure_reason=? WHERE payment_id=?", [$reason, $pid]);
        track((int)$o['order_id'], $o['order_status'], 'Không xác nhận được thanh toán (' . (PAY_LABEL[$p['payment_method']] ?? $p['payment_method']) . '): ' . $reason, (int)$admin['user_id']);
        audit_log($admin, 'pay_reject', 'payment', (string)$pid, 'Từ chối thanh toán #' . $pid . ' đơn ' . $o['order_code'] . ': ' . $reason, [
            'order_id' => (int)$o['order_id'],
            'order_code' => $o['order_code'],
            'payment_id' => $pid,
            'payment_method' => $p['payment_method'],
            'reason' => $reason,
        ]);
        return $o['order_code'];
    });
    return order_detail($code);
}

function a_payos_reconcile(array $d, array $admin): array {
    require_admin_actor($admin);
    if (!function_exists('payos_fetch_lookup')) {
        require_once __DIR__ . '/../payments/qr-payment.php';
    }
    $pid = num_in($d, 'paymentId', 1, PHP_INT_MAX, 'Thanh toán');
    $p = one('SELECT * FROM Payments WHERE payment_id=?', [$pid]);
    if (!$p) fail('Không tìm thấy thanh toán.', 404);
    $o = one('SELECT * FROM Orders WHERE order_id=?', [$p['order_id']]);
    if (!$o) fail('Không tìm thấy đơn hàng.', 404);
    $q = one('SELECT * FROM QR_Payments WHERE payment_id=?', [$pid]);
    if (!$q || $q['provider'] !== 'PAYOS') fail('Thanh toán này không sử dụng PayOS.', 409);
    if ($p['payment_status'] !== 'PENDING') fail('Chỉ đối soát được thanh toán đang chờ xác nhận.', 409);
    if (!order_is_active($o['order_status'])) fail('Không thể đối soát thanh toán trên đơn đã đóng.', 409);
    if (!empty($q['payment_link_id'])) fail('Liên kết PayOS đã tồn tại và sẵn sàng nhận webhook.', 409);

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $fetched = payos_fetch_lookup($q);

    $res = tx(function () use ($pid, $fetched, $admin) {
        $first = one('SELECT order_id FROM Payments WHERE payment_id=?', [$pid]);
        if (!$first) fail('Không tìm thấy thanh toán.', 404);
        $o = one('SELECT * FROM Orders WHERE order_id=? FOR UPDATE', [$first['order_id']]);
        $pays = lock_payments((int)$o['order_id']);
        $p = null;
        foreach ($pays as $x) {
            if ((int)$x['payment_id'] === $pid) $p = $x;
        }
        if (!$p) fail('Không tìm thấy thanh toán.', 404);
        $q = one('SELECT * FROM QR_Payments WHERE payment_id=? FOR UPDATE', [$pid]);
        if (!$q || $q['provider'] !== 'PAYOS') fail('Thanh toán này không sử dụng PayOS.', 409);
        if ($p['payment_status'] !== 'PENDING') fail('Chỉ đối soát được thanh toán đang chờ xác nhận.', 409);
        if (!order_is_active($o['order_status'])) fail('Không thể đối soát thanh toán trên đơn đã đóng.', 409);
        if (!empty($q['payment_link_id'])) fail('Liên kết PayOS đã tồn tại và sẵn sàng nhận webhook.', 409);

        $err = payos_apply_lookup_in_tx($o, $p, $q, $fetched);
        audit_log(
            $admin,
            'payos_reconcile',
            'payment',
            (string)$pid,
            ($err === null ? 'Đối soát PayOS thành công cho thanh toán #' : 'Đối soát PayOS chưa xác minh được thanh toán #') . $pid . ' đơn ' . $o['order_code'],
            [
                'order_id' => (int)$o['order_id'],
                'order_code' => $o['order_code'],
                'payment_id' => $pid,
                'resolved' => $err === null,
            ]
        );
        return ['code' => $o['order_code'], 'err' => $err];
    });
    if ($res['err'] !== null) {
        fail($res['err'], 409, 'PAYOS_NEEDS_RECONCILIATION');
    }
    return order_detail($res['code']);
}

// ── Hoàn tiền ──────────────────────────────────────────────────────────────
function a_refund_create(array $d, array $admin): array {
    require_admin_actor($admin);
    $pid = num_in($d, 'paymentId', 1, PHP_INT_MAX, 'Thanh toán');
    $amount = num_in($d, 'amount', 1, PAYMENT_MAX_VND, 'Số tiền hoàn');
    $method = enum_in($d, 'method', ['ORIGINAL_PAYMENT', 'BANK_TRANSFER', 'CASH'], 'Hình thức hoàn tiền');
    $reason = str_in($d, 'reason', 400, 3, 'Lý do hoàn tiền');
    $key = str_in($d, 'key', 80, 16, 'Mã yêu cầu');
    if (!preg_match('/^[A-Za-z0-9_-]+$/', $key)) fail('Mã yêu cầu không hợp lệ.');
    $requestKey = 'adm-' . $key;
    $findReplay = static function () use ($requestKey, $pid, $amount, $method, $reason): ?array {
        $saved = one(
            'SELECT payment_id,amount,refund_method,reason FROM Refunds WHERE request_key=? FOR UPDATE',
            [$requestKey]
        );
        if (!$saved) return null;
        // Refunds.amount là DECIMAL(15,2); số tiền VND đầu vào là số nguyên.
        if ((int)$saved['payment_id'] !== $pid || (string)$saved['amount'] !== $amount . '.00'
            || $saved['refund_method'] !== $method || $saved['reason'] !== $reason) {
            fail('Mã yêu cầu hoàn tiền đã được dùng với dữ liệu khác.', 409, 'REFUND_REQUEST_CONFLICT');
        }
        return $saved;
    };
    $first = one('SELECT order_id FROM Payments WHERE payment_id=?', [$pid]);
    $result = tx(function () use ($pid, $first, $amount, $method, $reason, $requestKey, $findReplay, $admin) {
        if (!$first) {
            $findReplay();
            fail('Không tìm thấy thanh toán.', 404);
        }
        $o = one('SELECT * FROM Orders WHERE order_id=? FOR UPDATE', [$first['order_id']]);
        $pays = lock_payments((int)$o['order_id']);
        if ($findReplay()) return ['code' => $o['order_code'], 'duplicate' => true];
        $p = null; foreach ($pays as $x) if ((int)$x['payment_id'] === $pid) $p = $x;
        if (!$p || $p['payment_status'] !== 'SUCCESS') fail('Chỉ hoàn tiền cho khoản thanh toán đã thu thành công.');
        $committed = (int)one("SELECT COALESCE(SUM(amount),0) AS s FROM Refunds WHERE payment_id=? AND status IN ('PENDING','SUCCESS')", [$pid])['s'];
        $remain = (int)$p['amount'] - $committed;
        if ($amount > $remain) fail('Số tiền hoàn vượt phần còn có thể hoàn (' . money_vn(max(0, $remain)) . ').', 409);
        try {
            query("INSERT INTO Refunds (payment_id,order_id,request_key,refund_method,amount,reason,status) VALUES (?,?,?,?,?,?,'PENDING')",
                [$pid, $o['order_id'], $requestKey, $method, $amount, $reason]);
        } catch (PDOException $e) {
            // Ở READ COMMITTED, thao tác trên đơn khác có thể ghi cùng khóa sau SELECT.
            if ((int)($e->errorInfo[1] ?? 0) !== 1062 || !$findReplay()) throw $e;
            return ['code' => $o['order_code'], 'duplicate' => true];
        }
        $refundId = (int)db()->lastInsertId();
        track((int)$o['order_id'], $o['order_status'], 'Tạo yêu cầu hoàn tiền ' . money_vn($amount) . ': ' . $reason, (int)$admin['user_id']);
        audit_log($admin, 'refund_create', 'refund', (string)$refundId, 'Tạo hoàn tiền ' . money_vn($amount) . ' cho đơn ' . $o['order_code'], [
            'refund_id' => $refundId,
            'payment_id' => $pid,
            'order_id' => (int)$o['order_id'],
            'order_code' => $o['order_code'],
            'amount' => $amount,
            'method' => $method,
            'reason' => $reason,
        ]);
        return ['code' => $o['order_code'], 'duplicate' => false];
    });
    return order_detail($result['code']) + ['duplicate' => $result['duplicate']];
}

function a_refund_update(array $d, array $admin): array {
    require_admin_actor($admin);
    $rid = num_in($d, 'refundId', 1, PHP_INT_MAX, 'Yêu cầu hoàn tiền');
    $status = enum_in($d, 'status', ['SUCCESS', 'FAILED', 'CANCELLED'], 'Trạng thái');
    $provider = str_opt($d, 'providerRefundId', 100, 'Mã giao dịch hoàn tiền');
    if ($provider !== null && !preg_match('/^[A-Za-z0-9._\-\/]{3,100}$/', $provider)) fail('Mã giao dịch hoàn tiền chỉ gồm chữ không dấu, số và các ký tự . _ - /.');
    $first = one('SELECT order_id,payment_id FROM Refunds WHERE refund_id=?', [$rid]);
    if (!$first) fail('Không tìm thấy yêu cầu hoàn tiền.', 404);
    $code = tx(function () use ($rid, $first, $status, $provider, $admin) {
        $o = one('SELECT * FROM Orders WHERE order_id=? FOR UPDATE', [$first['order_id']]);
        query('SELECT payment_id FROM Payments WHERE payment_id=? FOR UPDATE', [$first['payment_id']]);
        $r = one('SELECT * FROM Refunds WHERE refund_id=? FOR UPDATE', [$rid]);
        if (!$r || $r['status'] !== 'PENDING') fail('Yêu cầu hoàn tiền này đã được xử lý.');
        if ($provider !== null && one('SELECT refund_id FROM Refunds WHERE payment_id=? AND provider_refund_id=? AND refund_id<>?', [$r['payment_id'], $provider, $rid])) fail('Mã giao dịch hoàn tiền đã được dùng.', 409);
        if ($status === 'SUCCESS') query("UPDATE Refunds SET status='SUCCESS',refunded_at=UTC_TIMESTAMP(),provider_refund_id=? WHERE refund_id=?", [$provider, $rid]);
        else query('UPDATE Refunds SET status=? WHERE refund_id=?', [$status, $rid]);
        $lab = ['SUCCESS' => 'đã hoàn xong', 'FAILED' => 'hoàn tiền thất bại', 'CANCELLED' => 'đã hủy yêu cầu'][$status];
        track((int)$o['order_id'], $o['order_status'], 'Hoàn tiền ' . money_vn($r['amount']) . ': ' . $lab . ($provider ? ' (mã ' . $provider . ')' : '') . '.', (int)$admin['user_id']);
        audit_log($admin, 'refund_update', 'refund', (string)$rid, 'Cập nhật hoàn tiền #' . $rid . ' (' . $o['order_code'] . ') -> ' . $status, [
            'refund_id' => $rid,
            'payment_id' => (int)$r['payment_id'],
            'order_id' => (int)$o['order_id'],
            'order_code' => $o['order_code'],
            'from_status' => $r['status'],
            'to_status' => $status,
            'amount' => (int)$r['amount'],
            'provider_refund_id' => $provider,
        ]);
        return $o['order_code'];
    });
    return order_detail($code);
}

// ── Chức năng 17: cập nhật vận chuyển (đồng bộ Shipments ↔ Orders) ────────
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
    return order_detail($code, (string)($admin['role'] ?? 'ADMIN'));
}

// ── Hoàn hàng theo yêu cầu của khách ──────────────────────────────────────
// Khách gửi yêu cầu ở trang Đơn hàng của tôi (api/shop/checkout.php: return_request).
// Với đơn COD: phân biệt rõ đã thu (COLLECTED), chưa thu (NOT_COLLECTED) và chờ đối soát (PENDING_RECONCILIATION).
// Chỉ hoàn tất trả hàng khi đã xác định được tình trạng thu tiền.
function a_return_receive(array $d, array $admin): array {
    require_admin_actor($admin);
    $code = str_in($d, 'code', 40, 1, 'Mã đơn');
    $note = str_opt($d, 'note', 500, 'Ghi chú');
    tx(function () use ($code, $note, $admin) {
        $o = lock_order($code);
        $oid = (int)$o['order_id'];
        $pays = lock_payments($oid);
        $r = one("SELECT * FROM Returns WHERE order_id=? AND status='REQUESTED' ORDER BY return_id DESC LIMIT 1 FOR UPDATE", [$oid]);
        if (!$r) fail('Không có yêu cầu hoàn hàng mới đang chờ cho đơn này.', 409);
        if ($o['order_status'] !== 'DELIVERED') fail('Chỉ ghi nhận chờ đối soát cho đơn đã giao.');
        $p = eff_pay($pays);
        if (cod_collection_status($p) !== 'PENDING_RECONCILIATION') {
            fail('Chỉ ghi nhận chờ đối soát cho đơn COD chưa xác định tình trạng thu tiền.', 409);
        }
        $adminNote = $note ?? 'Đã nhận hàng trả — chờ đối soát thu tiền COD.';
        query("UPDATE Returns SET status='RECEIVED',admin_note=? WHERE return_id=?", [$adminNote, $r['return_id']]);
        track($oid, $o['order_status'], 'Đã nhận lại hàng trả — chờ đối soát thu tiền COD trước khi hoàn tất trả hàng.' . ($note ? ' Ghi chú: ' . $note : ''), (int)$admin['user_id']);
        audit_log($admin, 'return_receive', 'return', (string)$r['return_id'], 'Nhận hàng trả chờ đối soát COD đơn ' . $code, [
            'return_id' => (int)$r['return_id'],
            'order_id' => $oid,
            'order_code' => $code,
            'note' => $adminNote,
        ]);
    });
    return order_detail($code);
}

function a_return_reject(array $d, array $admin): array {
    require_admin_actor($admin);
    $code = str_in($d, 'code', 40, 1, 'Mã đơn');
    $note = str_in($d, 'note', 500, 1, 'Lý do từ chối');
    tx(function () use ($code, $note, $admin) {
        $o = lock_order($code);
        $r = one("SELECT * FROM Returns WHERE order_id=? AND status IN ('REQUESTED','RECEIVED') ORDER BY return_id DESC LIMIT 1 FOR UPDATE", [$o['order_id']]);
        if (!$r) fail('Không có yêu cầu hoàn hàng đang chờ cho đơn này.', 409);
        query("UPDATE Returns SET status='REJECTED',admin_note=? WHERE return_id=?", [$note, $r['return_id']]);
        track((int)$o['order_id'], $o['order_status'], 'Từ chối yêu cầu hoàn hàng: ' . $note, (int)$admin['user_id']);
        audit_log($admin, 'return_reject', 'return', (string)$r['return_id'], 'Từ chối hoàn hàng đơn ' . $code . ': ' . $note, [
            'return_id' => (int)$r['return_id'],
            'order_id' => (int)$o['order_id'],
            'order_code' => $code,
            'note' => $note,
        ]);
    });
    return order_detail($code);
}

function a_return_approve(array $d, array $admin): array {
    require_admin_actor($admin);
    $code = str_in($d, 'code', 40, 1, 'Mã đơn');
    tx(function () use ($code, $admin) {
        $o = lock_order($code); $oid = (int)$o['order_id'];
        $pays = lock_payments($oid);
        $r = one("SELECT * FROM Returns WHERE order_id=? AND status IN ('REQUESTED','RECEIVED') ORDER BY return_id DESC LIMIT 1 FOR UPDATE", [$oid]);
        if (!$r) fail('Không có yêu cầu hoàn hàng đang chờ cho đơn này.', 409);
        if ($o['order_status'] !== 'DELIVERED') fail('Chỉ duyệt hoàn hàng cho đơn đã giao.');
        $p = eff_pay($pays);
        if (!$p) fail('Đơn chưa có thông tin thanh toán để xác định tình trạng thu tiền.', 409);
        $codStatus = cod_collection_status($p);
        if ($codStatus === 'PENDING_RECONCILIATION') {
            fail('Đơn COD đang chờ đối soát thu tiền: hãy xác nhận đã thu hoặc xác nhận chưa thu tiền COD trước khi hoàn tất trả hàng.', 409);
        }
        // Nhập kho lại toàn bộ hàng trong đơn, ghi sổ kho RETURN (event_key chống ghi trùng).
        $items = query('SELECT ri.*,oi.variant_id FROM Return_Items ri JOIN Order_Items oi ON oi.order_item_id=ri.order_item_id WHERE ri.return_id=? ORDER BY oi.variant_id FOR UPDATE', [$r['return_id']])->fetchAll();
        foreach ($items as $i) {
            query('SELECT variant_id FROM Product_Variants WHERE variant_id=? FOR UPDATE', [$i['variant_id']]);
            if (!one('SELECT movement_id FROM Inventory_Movements WHERE event_key=?', ['return-' . $i['order_item_id']])) {
                query('UPDATE Product_Variants SET stock_quantity=stock_quantity+? WHERE variant_id=?', [$i['quantity'], $i['variant_id']]);
                query("INSERT INTO Inventory_Movements (variant_id,order_item_id,movement_type,quantity_change,event_key,note,created_by) VALUES (?,?,'RETURN',?,?,?,?)",
                    [$i['variant_id'], $i['order_item_id'], $i['quantity'], 'return-' . $i['order_item_id'], 'Hoàn hàng ' . $o['order_code'], $admin['user_id']]);
            }
            query('UPDATE Return_Items SET restock_quantity=? WHERE return_item_id=?', [$i['quantity'], $i['return_item_id']]);
        }
        // Chỉ tạo yêu cầu hoàn tiền khi khoản thanh toán đã thu thành công (SUCCESS); với COD xác nhận chưa thu thì không tạo hoàn tiền.
        $refundAmt = 0; $alreadyCommitted = 0;
        if ($p['payment_status'] === 'SUCCESS' && !one('SELECT refund_id FROM Refunds WHERE request_key=?', ['refund-return-' . $r['return_id']])) {
            $alreadyCommitted = (int)one("SELECT COALESCE(SUM(amount),0) AS s FROM Refunds WHERE payment_id=? AND status IN ('PENDING','SUCCESS')", [$p['payment_id']])['s'];
            $remain = max(0, (int)$p['amount'] - $alreadyCommitted);
            if ($remain > 0) {
                $refundAmt = $remain;
                query("INSERT INTO Refunds (payment_id,order_id,return_id,request_key,refund_method,amount,reason,status) VALUES (?,?,?,?,?,?,?,'PENDING')",
                    [$p['payment_id'], $oid, $r['return_id'], 'refund-return-' . $r['return_id'], $p['payment_method'] === 'COD' ? 'CASH' : 'ORIGINAL_PAYMENT', $refundAmt, 'Hoàn hàng cho đơn ' . $o['order_code'] . ': ' . mb_substr((string)$r['reason'], 0, 400, 'UTF-8')]);
            }
        }
        query("UPDATE Returns SET status='COMPLETED' WHERE return_id=?", [$r['return_id']]);
        query("UPDATE Orders SET order_status='RETURNED' WHERE order_id=?", [$oid]);
        if ($refundAmt > 0) {
            $trackNote = 'Duyệt hoàn hàng: đã nhập kho và tạo yêu cầu hoàn tiền ' . money_vn($refundAmt) . ' (chờ xác nhận đã chuyển tiền).';
        } elseif ($p['payment_status'] === 'SUCCESS' && $alreadyCommitted > 0) {
            $trackNote = 'Duyệt hoàn hàng: đã nhập kho; khoản thanh toán đã có yêu cầu/giao dịch hoàn đủ tiền trước đó nên không tạo thêm yêu cầu hoàn.';
        } elseif ($codStatus === 'NOT_COLLECTED') {
            $trackNote = 'Duyệt hoàn hàng: đã nhập kho; đơn COD đã xác nhận chưa thu tiền nên không phát sinh hoàn tiền.';
        } else {
            $trackNote = 'Duyệt hoàn hàng: đã nhập kho; đơn chưa thu tiền nên không phát sinh hoàn tiền.';
        }
        track($oid, 'RETURNED', $trackNote, (int)$admin['user_id']);
        audit_log($admin, 'return_approve', 'return', (string)$r['return_id'], 'Duyệt hoàn hàng đơn ' . $code, [
            'return_id' => (int)$r['return_id'],
            'order_id' => $oid,
            'order_code' => $code,
            'cod_status' => $codStatus,
            'refund_amount' => $refundAmt,
            'item_count' => count($items),
        ]);
    });
    return order_detail($code);
}
