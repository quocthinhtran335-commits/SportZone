<?php
// Hoàn hàng theo yêu cầu của khách (api/shop/checkout.php: return_request).
// Nạp qua api/admin/orders-actions.php (dùng chung lock_order, lock_payments, eff_pay, require_admin_actor).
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
    return order_detail($code, $admin);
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
    return order_detail($code, $admin);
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
    return order_detail($code, $admin);
}
