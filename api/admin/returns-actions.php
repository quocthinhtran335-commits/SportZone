<?php
// Hoàn hàng theo yêu cầu của khách (api/shop/checkout.php: return_request).
// Nạp qua api/admin/orders-actions.php (dùng chung lock_order, lock_payments, eff_pay, require_admin_actor).
// Với đơn COD: đã thu, chưa thu, chờ đối soát, hoặc đơn 0đ không cần thu.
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
        if (cod_collection_status($p, $o) !== 'PENDING_RECONCILIATION') {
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

// Khách báo lỗi/hư hỏng: mặc định không đưa hàng trở lại tồn có thể bán.
function return_default_restock(string $reason, int $quantity): int {
    return str_starts_with($reason, '[DEFECT]') ? 0 : $quantity;
}

// Nếu chọn số nhập kho, yêu cầu khai báo đủ từng dòng của chính hồ sơ đã khóa.
// API cũ không gửi lựa chọn vẫn an toàn với hàng báo hỏng.
function return_restock_quantities(array $d, array $r, array $items): array {
    if (array_key_exists('returnId', $d) && num_in($d, 'returnId', 1, PHP_INT_MAX, 'Hồ sơ hoàn hàng') !== (int)$r['return_id']) {
        fail('Hồ sơ hoàn hàng đã thay đổi. Hãy mở lại đơn để kiểm tra.', 409, 'RETURN_CHANGED');
    }
    $limits = []; $defaults = [];
    foreach ($items as $i) {
        $id = (int)$i['return_item_id'];
        $qty = (int)$i['quantity'];
        if ($qty <= 0 || $qty > (int)$i['ordered_quantity']) fail('Số lượng trả hàng không khớp đơn đã mua. Cần kiểm tra hồ sơ.', 409, 'RETURN_CHANGED');
        $limits[$id] = $qty;
        $defaults[$id] = return_default_restock((string)$r['reason'], $qty);
    }
    if (!array_key_exists('restock', $d)) return $defaults;
    $input = $d['restock'];
    if (!is_array($input) || !array_is_list($input) || count($input) !== count($limits)) {
        fail('Hãy xác nhận số lượng nhập lại kho cho từng dòng hàng trả.');
    }
    $selected = [];
    foreach ($input as $line) {
        if (!is_array($line)) fail('Thông tin nhập lại kho không hợp lệ.');
        $id = num_in($line, 'returnItemId', 1, PHP_INT_MAX, 'Dòng hàng trả');
        if (!array_key_exists($id, $limits) || array_key_exists($id, $selected)) fail('Dòng hàng trả không hợp lệ hoặc bị trùng.');
        $selected[$id] = num_in($line, 'quantity', 0, $limits[$id], 'Số lượng đủ điều kiện nhập lại kho');
    }
    return $selected;
}

function a_return_approve(array $d, array $admin): array {
    require_admin_actor($admin);
    $code = str_in($d, 'code', 40, 1, 'Mã đơn');
    tx(function () use ($code, $admin, $d) {
        $o = lock_order($code); $oid = (int)$o['order_id'];
        $pays = lock_payments($oid);
        $r = one("SELECT * FROM Returns WHERE order_id=? AND status IN ('REQUESTED','RECEIVED') ORDER BY return_id DESC LIMIT 1 FOR UPDATE", [$oid]);
        if (!$r) fail('Không có yêu cầu hoàn hàng đang chờ cho đơn này.', 409);
        if ($o['order_status'] !== 'DELIVERED') fail('Chỉ duyệt hoàn hàng cho đơn đã giao.');
        $p = eff_pay($pays);
        if (!$p) fail('Đơn chưa có thông tin thanh toán để xác định tình trạng thu tiền.', 409);
        $codStatus = cod_collection_status($p, $o);
        if ($codStatus === 'PENDING_RECONCILIATION') {
            fail('Đơn COD đang chờ đối soát thu tiền: hãy xác nhận đã thu hoặc xác nhận chưa thu tiền COD trước khi hoàn tất trả hàng.', 409);
        }
        // Chỉ nhập các sản phẩm đã kiểm tra đủ điều kiện bán; hàng hỏng không tăng tồn bán được.
        $items = query('SELECT ri.*,oi.variant_id,oi.quantity AS ordered_quantity,oi.unit_price,oi.discount_amount FROM Return_Items ri JOIN Order_Items oi ON oi.order_item_id=ri.order_item_id WHERE ri.return_id=? ORDER BY oi.variant_id,ri.return_item_id FOR UPDATE', [$r['return_id']])->fetchAll();
        if (!$items) fail('Hồ sơ hoàn hàng không có dòng sản phẩm. Vui lòng kiểm tra dữ liệu trước khi duyệt.', 409, 'RETURN_ITEMS_MISSING');
        $selected = return_restock_quantities($d, $r, $items);
        $returnedCount = 0; $restockedCount = 0;
        foreach ($items as $i) {
            query('SELECT variant_id FROM Product_Variants WHERE variant_id=? FOR UPDATE', [$i['variant_id']]);
            $qty = $selected[(int)$i['return_item_id']];
            $existing = one('SELECT quantity_change FROM Inventory_Movements WHERE event_key=?', ['return-' . $i['order_item_id']]);
            if ($existing && (int)$existing['quantity_change'] !== $qty) {
                fail('Hồ sơ hoàn hàng đã có biến động kho khác số lượng xác nhận. Cần đối soát trước khi duyệt.', 409, 'RETURN_RESTOCK_CONFLICT');
            }
            // Sổ kho chỉ ghi biến động khác 0, đúng bằng phần thực sự nhập lại.
            if ($qty > 0 && !$existing) {
                query('UPDATE Product_Variants SET stock_quantity=stock_quantity+? WHERE variant_id=?', [$qty, $i['variant_id']]);
                query("INSERT INTO Inventory_Movements (variant_id,order_item_id,movement_type,quantity_change,event_key,note,created_by) VALUES (?,?,'RETURN',?,?,?,?)",
                    [$i['variant_id'], $i['order_item_id'], $qty, 'return-' . $i['order_item_id'], 'Hoàn hàng ' . $o['order_code'], $admin['user_id']]);
            }
            query('UPDATE Return_Items SET restock_quantity=? WHERE return_item_id=?', [$qty, $i['return_item_id']]);
            $returnedCount += (int)$i['quantity'];
            $restockedCount += $qty;
        }
        // Chỉ tạo yêu cầu hoàn tiền khi khoản thanh toán đã thu thành công (SUCCESS); với COD xác nhận chưa thu thì không tạo hoàn tiền.
        $refundAmt = 0; $alreadyCommitted = 0;
        $savedReturnRefund = one('SELECT amount,status FROM Refunds WHERE request_key=?', ['refund-return-' . $r['return_id']]);
        if ($p['payment_status'] === 'SUCCESS' && !$savedReturnRefund) {
            $alreadyCommitted = (int)one("SELECT COALESCE(SUM(amount),0) AS s FROM Refunds WHERE payment_id=? AND status IN ('PENDING','SUCCESS')", [$p['payment_id']])['s'];
            $remain = max(0, (int)$p['amount'] - $alreadyCommitted);
            if ($remain > 0) {
                $refundAmt = $remain;
                query("INSERT INTO Refunds (payment_id,order_id,return_id,request_key,refund_method,amount,reason,status) VALUES (?,?,?,?,?,?,?,'PENDING')",
                    [$p['payment_id'], $oid, $r['return_id'], 'refund-return-' . $r['return_id'], $p['payment_method'] === 'COD' ? 'CASH' : 'ORIGINAL_PAYMENT', $refundAmt, 'Hoàn hàng cho đơn ' . $o['order_code'] . ': ' . mb_substr((string)$r['reason'], 0, 400, 'UTF-8')]);
            }
        }
        // Phân bổ số hoàn thực tế (bao gồm phí vận chuyển nếu có, sau khi trừ
        // các khoản đã cam kết) vào các dòng. COD chưa thu có tổng hoàn bằng 0.
        $allocatedTotal = $savedReturnRefund && in_array($savedReturnRefund['status'], ['PENDING','SUCCESS'], true)
            ? (int)$savedReturnRefund['amount'] : $refundAmt;
        $allocations = return_refund_allocations($items, $allocatedTotal);
        foreach ($items as $i => $item) {
            query('UPDATE Return_Items SET refund_amount=? WHERE return_item_id=?', [$allocations[$i], $item['return_item_id']]);
        }
        query("UPDATE Returns SET status='COMPLETED' WHERE return_id=?", [$r['return_id']]);
        query("UPDATE Orders SET order_status='RETURNED' WHERE order_id=?", [$oid]);
        $trackNote = 'Duyệt hoàn hàng: đã nhận ' . $returnedCount . ' sản phẩm, nhập lại kho bán được ' . $restockedCount .
            ', không nhập kho ' . ($returnedCount - $restockedCount) . '.';
        if ($refundAmt > 0) {
            $trackNote .= ' Tạo yêu cầu hoàn tiền ' . money_vn($refundAmt) . ' (chờ xác nhận đã chuyển tiền).';
        } elseif ($p['payment_status'] === 'SUCCESS' && $alreadyCommitted > 0) {
            $trackNote .= ' Khoản thanh toán đã có yêu cầu/giao dịch hoàn đủ tiền trước đó nên không tạo thêm yêu cầu hoàn.';
        } elseif ($codStatus === 'NOT_REQUIRED') {
            $trackNote .= ' Đơn COD 0đ không cần thu tiền, không phát sinh hoàn tiền.';
        } elseif ($codStatus === 'NOT_COLLECTED') {
            $trackNote .= ' Đơn COD đã xác nhận chưa thu tiền nên không phát sinh hoàn tiền.';
        } else {
            $trackNote .= ' Đơn chưa thu tiền nên không phát sinh hoàn tiền.';
        }
        track($oid, 'RETURNED', $trackNote, (int)$admin['user_id']);
        audit_log($admin, 'return_approve', 'return', (string)$r['return_id'], 'Duyệt hoàn hàng đơn ' . $code, [
            'return_id' => (int)$r['return_id'],
            'order_id' => $oid,
            'order_code' => $code,
            'cod_status' => $codStatus,
            'refund_amount' => $refundAmt,
            'item_count' => count($items),
            'returned_quantity' => $returnedCount,
            'restocked_quantity' => $restockedCount,
            'restock_by_return_item' => $selected,
        ]);
    });
    return order_detail($code, $admin);
}

// Chia theo giá trị hàng sau chiết khấu, giữ đúng tổng tới từng đồng.
function return_refund_allocations(array $items, int $total): array {
    if (!$items) return [];
    $weights = array_map(static fn($i): int => max(0, (int)$i['quantity'] * (int)$i['unit_price'] - (int)$i['discount_amount']), $items);
    $weightTotal = array_sum($weights);
    if ($weightTotal === 0) {
        $weights = array_fill(0, count($items), 1);
        $weightTotal = count($items);
    }
    $allocated = [];
    $remainder = $total;
    foreach ($weights as $i => $weight) {
        $share = min($remainder, (int)floor($total * ($weight / $weightTotal)));
        $allocated[$i] = $share;
        $remainder -= $share;
    }
    // Phần nguyên lẻ do làm tròn: thứ tự khóa dòng cố định ở truy vấn trên.
    foreach ($weights as $i => $weight) {
        if ($remainder === 0) break;
        if ($weight > 0) { $allocated[$i]++; $remainder--; }
    }
    if ($remainder > 0) $allocated[array_key_first(array_filter($weights))] += $remainder;
    return $allocated;
}
