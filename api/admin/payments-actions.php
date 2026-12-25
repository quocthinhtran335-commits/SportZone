<?php
// Xác thực thanh toán, đối soát PayOS và hoàn tiền cho quản trị viên.
// Nạp qua api/admin/orders-actions.php (dùng chung lock_payments, require_admin_actor).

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
        if (cod_no_collection_needed($o, $p)) fail('Đơn COD 0đ không cần ghi nhận thu tiền.', 409, 'COD_COLLECTION_NOT_REQUIRED');
        $qr = one('SELECT provider FROM QR_Payments WHERE payment_id=? FOR UPDATE', [$pid]);
        if (strpos((string)$p['request_key'], 'payos-') === 0 || ($qr['provider'] ?? '') === 'PAYOS') {
            fail('PayOS được xác nhận tự động qua webhook.', 409);
        }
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
    return order_detail($code, $admin);
}

function a_pay_reject(array $d, array $admin): array {
    require_admin_actor($admin);
    $pid = num_in($d, 'paymentId', 1, PHP_INT_MAX, 'Thanh toán');
    $reason = str_in($d, 'reason', 400, 3, 'Lý do');
    $first = one('SELECT order_id FROM Payments WHERE payment_id=?', [$pid]);
    if (!$first) fail('Không tìm thấy thanh toán.', 404);
    $code = tx(function () use ($pid, $first, $reason, $admin) {
        $o = one('SELECT * FROM Orders WHERE order_id=? FOR UPDATE', [$first['order_id']]);
        if (!$o || !order_is_active($o['order_status'])) {
            fail('Không thể từ chối thanh toán của đơn đã hủy hoặc đã trả hàng.', 409, 'ORDER_CLOSED');
        }
        $pays = lock_payments((int)$o['order_id']);
        $p = null; foreach ($pays as $x) if ((int)$x['payment_id'] === $pid) $p = $x;
        if (cod_no_collection_needed($o, $p)) fail('Đơn COD 0đ không cần xác nhận chưa thu.', 409, 'COD_COLLECTION_NOT_REQUIRED');
        if (!$p || $p['payment_status'] !== 'PENDING') fail('Chỉ từ chối được thanh toán đang chờ xác nhận.');
        $qr = one('SELECT provider,payment_link_id FROM QR_Payments WHERE payment_id=? FOR UPDATE', [$pid]);
        if (!payment_rejection_allowed($o, $p, $qr)) {
            if ($p['payment_method'] === 'COD') {
                fail('Chỉ xác nhận chưa thu COD sau khi đơn đã giao thành công.', 409, 'COD_REJECT_BEFORE_DELIVERY');
            }
            if ($p['payment_method'] === 'VN_PAY') fail('Giao dịch VNPAY được cập nhật tự động qua IPN.', 409);
            if (strpos((string)$p['request_key'], 'payos-') === 0 || ($qr['provider'] ?? '') === 'PAYOS') {
                fail('PayOS được xác nhận tự động qua webhook.', 409);
            }
            fail('Không thể từ chối khoản thanh toán này.', 409);
        }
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
    return order_detail($code, $admin);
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
    if (!empty($q['payment_link_id']) && !payos_needs_reconciliation($p)) fail('Liên kết PayOS đã tồn tại và sẵn sàng nhận webhook.', 409);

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
        if (!empty($q['payment_link_id']) && !payos_needs_reconciliation($p)) fail('Liên kết PayOS đã tồn tại và sẵn sàng nhận webhook.', 409);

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
    return order_detail($res['code'], $admin);
}

function a_payos_resolve_review(array $d, array $admin): array {
    require_admin_actor($admin);
    if (!function_exists('payos_has_transfer_issue')) {
        require_once __DIR__ . '/../payments/qr-payment.php';
    }
    $pid = num_in($d, 'paymentId', 1, PHP_INT_MAX, 'Thanh toán');
    $note = str_in($d, 'note', 400, 3, 'Ghi chú đối soát');
    $first = one('SELECT order_id FROM Payments WHERE payment_id=?', [$pid]);
    if (!$first) fail('Không tìm thấy thanh toán.', 404);
    $code = tx(function () use ($pid, $first, $note, $admin) {
        $o = one('SELECT * FROM Orders WHERE order_id=? FOR UPDATE', [$first['order_id']]);
        if (!$o) fail('Không tìm thấy đơn hàng.', 404);
        $pays = lock_payments((int)$o['order_id']);
        $p = null;
        foreach ($pays as $x) if ((int)$x['payment_id'] === $pid) $p = $x;
        if (!$p) fail('Không tìm thấy thanh toán.', 404);
        $qr = one('SELECT * FROM QR_Payments WHERE payment_id=? FOR UPDATE', [$pid]);
        if (!$qr || $qr['provider'] !== 'PAYOS') fail('Thanh toán này không sử dụng PayOS.', 409);
        if (!payos_has_transfer_issue($p)) fail('Thanh toán không có cờ PayOS cần đối soát giao dịch.', 409, 'PAYOS_REVIEW_NOT_FOUND');
        $active = order_is_active($o['order_status']);
        if ($active && $p['payment_status'] === 'PENDING') {
            fail('Hãy hủy đơn hoặc đối soát sang SUCCESS trước khi đóng cờ PayOS.', 409, 'PAYOS_REVIEW_STILL_ACTIVE');
        }
        $previousReason = $p['failure_reason'];
        query('UPDATE Payments SET failure_reason=NULL,updated_at=UTC_TIMESTAMP() WHERE payment_id=?', [$pid]);
        track((int)$o['order_id'], $o['order_status'], 'Quản trị viên xác nhận đã đối soát giao dịch PayOS #' . $pid . ': ' . $note, (int)$admin['user_id']);
        audit_log($admin, 'payos_resolve_review', 'payment', (string)$pid,
            'Xác nhận đã đối soát giao dịch PayOS #' . $pid . ' đơn ' . $o['order_code'], [
                'order_id' => (int)$o['order_id'],
                'order_code' => $o['order_code'],
                'payment_id' => $pid,
                'previous_reason' => $previousReason,
                'note' => $note,
            ]);
        return $o['order_code'];
    });
    return order_detail($code, $admin);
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
    $retrySource = num_opt($d, 'retryRefundId', 1, PHP_INT_MAX, 'Yêu cầu hoàn tiền cần thử lại');
    $findReplay = static function () use ($requestKey, $pid, $amount, $method, $reason, $retrySource): ?array {
        $saved = one(
            'SELECT payment_id,amount,refund_method,reason,retry_of_refund_id FROM Refunds WHERE request_key=? FOR UPDATE',
            [$requestKey]
        );
        if (!$saved) return null;
        // Refunds.amount là DECIMAL(15,2); số tiền VND đầu vào là số nguyên.
        if ((int)$saved['payment_id'] !== $pid || (string)$saved['amount'] !== $amount . '.00'
            || $saved['refund_method'] !== $method || $saved['reason'] !== $reason
            || ($saved['retry_of_refund_id'] === null ? null : (int)$saved['retry_of_refund_id']) !== $retrySource) {
            fail('Mã yêu cầu hoàn tiền đã được dùng với dữ liệu khác.', 409, 'REFUND_REQUEST_CONFLICT');
        }
        return $saved;
    };
    $first = one('SELECT order_id FROM Payments WHERE payment_id=?', [$pid]);
    $result = tx(function () use ($pid, $first, $amount, $method, $reason, $requestKey, $findReplay, $retrySource, $admin) {
        if (!$first) {
            $findReplay();
            fail('Không tìm thấy thanh toán.', 404);
        }
        $o = one('SELECT * FROM Orders WHERE order_id=? FOR UPDATE', [$first['order_id']]);
        $pays = lock_payments((int)$o['order_id']);
        if ($findReplay()) return ['code' => $o['order_code'], 'duplicate' => true];
        $p = null; foreach ($pays as $x) if ((int)$x['payment_id'] === $pid) $p = $x;
        if (!$p || $p['payment_status'] !== 'SUCCESS') fail('Chỉ hoàn tiền cho khoản thanh toán đã thu thành công.');
        // Khóa đơn/thanh toán đã giữ ở trên. Đọc ledger hiện tại trong giao
        // dịch, kể cả các khoản thử lại của nguồn đã thất bại trước đó.
        $ledger = query('SELECT refund_id,payment_id,order_id,return_id,retry_of_refund_id,amount,status
            FROM Refunds WHERE payment_id=? ORDER BY refund_id FOR UPDATE', [$pid])->fetchAll();
        $returnId = null;
        if ($retrySource !== null) {
            $byId = array_column($ledger, null, 'refund_id');
            $source = $byId[$retrySource] ?? null;
            if (!$source || (int)$source['order_id'] !== (int)$o['order_id']
                || !in_array($source['status'], ['FAILED','CANCELLED'], true)) {
                fail('Chỉ thử lại khoản hoàn thất bại hoặc đã hủy của đúng đơn và thanh toán.', 409, 'REFUND_RETRY_INVALID');
            }
            $returnId = $source['return_id'] === null ? null : (int)$source['return_id'];
            if ($returnId !== null && !one('SELECT return_id FROM Returns WHERE return_id=? AND order_id=? FOR UPDATE', [$returnId, $o['order_id']])) {
                fail('Hồ sơ trả hàng của khoản hoàn không khớp. Cần đối soát.', 409, 'REFUND_RETRY_INVALID');
            }
            $budget = (int)(refund_retry_budgets($ledger)[$retrySource] ?? 0);
            if ($amount > $budget) fail('Số tiền vượt phần có thể thử lại của khoản hoàn này (' . money_vn($budget) . ').', 409, 'REFUND_RETRY_LIMIT');
        }
        $committed = 0;
        foreach ($ledger as $r) if (in_array($r['status'], ['PENDING','SUCCESS'], true)) $committed += (int)$r['amount'];
        $remain = (int)$p['amount'] - $committed;
        if ($amount > $remain) fail('Số tiền hoàn vượt phần còn có thể hoàn (' . money_vn(max(0, $remain)) . ').', 409);
        try {
            query("INSERT INTO Refunds (payment_id,order_id,return_id,retry_of_refund_id,request_key,refund_method,amount,reason,status) VALUES (?,?,?,?,?,?,?,?,'PENDING')",
                [$pid, $o['order_id'], $returnId, $retrySource, $requestKey, $method, $amount, $reason]);
        } catch (PDOException $e) {
            // Ở READ COMMITTED, thao tác trên đơn khác có thể ghi cùng khóa sau SELECT.
            if ((int)($e->errorInfo[1] ?? 0) !== 1062 || !$findReplay()) throw $e;
            return ['code' => $o['order_code'], 'duplicate' => true];
        }
        $refundId = (int)db()->lastInsertId();
        $provenance = $retrySource === null ? '' : ' (thử lại khoản #' . $retrySource . ($returnId === null ? '' : ', hồ sơ trả hàng #' . $returnId) . ')';
        track((int)$o['order_id'], $o['order_status'], 'Tạo yêu cầu hoàn tiền ' . money_vn($amount) . $provenance . ': ' . $reason, (int)$admin['user_id']);
        audit_log($admin, 'refund_create', 'refund', (string)$refundId, 'Tạo hoàn tiền ' . money_vn($amount) . ' cho đơn ' . $o['order_code'], [
            'refund_id' => $refundId,
            'payment_id' => $pid,
            'order_id' => (int)$o['order_id'],
            'order_code' => $o['order_code'],
            'return_id' => $returnId,
            'retry_of_refund_id' => $retrySource,
            'amount' => $amount,
            'method' => $method,
            'reason' => $reason,
        ]);
        return ['code' => $o['order_code'], 'duplicate' => false];
    });
    return order_detail($result['code'], $admin) + ['duplicate' => $result['duplicate']];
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
    return order_detail($code, $admin);
}
