<?php
// Chức năng 19 — Số lượng hàng còn lại. Chỉ thay đổi số lượng trên sổ mới thêm Inventory_Movements
// trong cùng transaction (quy tắc backend mục A.7). Không sửa stock_quantity trực tiếp ở nơi khác.

function ledger_sql(): string {
    return '(SELECT COALESCE(SUM(m.quantity_change),0) FROM Inventory_Movements m WHERE m.variant_id=v.variant_id)';
}

function a_inventory(array $actor): array {
    require_staff_or_admin_actor($actor);
    $isAdmin = (($actor['role'] ?? '') === 'ADMIN');
    $price = $isAdmin ? 'v.price,' : '';
    $value = $isAdmin ? 'COALESCE(SUM(v.stock_quantity*v.price),0) AS value,' : '';
    [$page, $size, $offset] = page_args(25);
    $low = get_int('low', 5, 0, 10000);
    $where = ['1=1']; $args = [];
    if (($q = get_str('q')) !== '') { $where[] = '(p.name LIKE ? OR v.sku LIKE ?)'; array_push($args, like($q), like($q)); }
    if (($c = get_int('category', 0, 0, 2147483647)) > 0) { $where[] = 'p.category_id=?'; $args[] = $c; }
    if (($b = get_int('brand', 0, 0, 2147483647)) > 0) { $where[] = 'p.brand_id=?'; $args[] = $b; }
    $filter = get_enum('filter', ['out', 'low', 'ok', 'inactive', 'mismatch']);
    if ($filter === 'out') $where[] = 'v.is_active=1 AND v.stock_quantity=0';
    elseif ($filter === 'low') { $where[] = 'v.is_active=1 AND v.stock_quantity>0 AND v.stock_quantity<=?'; $args[] = $low; }
    elseif ($filter === 'ok') { $where[] = 'v.is_active=1 AND v.stock_quantity>?'; $args[] = $low; }
    elseif ($filter === 'inactive') $where[] = 'v.is_active=0';
    elseif ($filter === 'mismatch') $where[] = 'v.stock_quantity<>' . ledger_sql();
    $w = implode(' AND ', $where);
    $order = ['stock_asc' => 'v.stock_quantity ASC,p.name,v.variant_id', 'stock_desc' => 'v.stock_quantity DESC,p.name,v.variant_id', 'name' => 'p.name,v.variant_id'][get_enum('sort', ['stock_asc', 'stock_desc', 'name']) ?: 'stock_asc'];
    $total = (int)one("SELECT COUNT(*) n FROM Product_Variants v JOIN Products p ON p.product_id=v.product_id WHERE $w", $args)['n'];
    $rows = query("SELECT v.variant_id,v.sku,v.size,v.color,{$price}v.stock_quantity,v.is_active,p.product_id,p.name AS product_name,p.status AS product_status,c.name AS category_name,b.name AS brand_name,
        (SELECT i.image_url FROM Product_Images i WHERE i.product_id=p.product_id ORDER BY i.is_primary DESC,i.sort_order,i.image_id LIMIT 1) AS image,
        " . ledger_sql() . " AS ledger,
        (SELECT COALESCE(-SUM(m.quantity_change),0) FROM Inventory_Movements m WHERE m.variant_id=v.variant_id AND m.movement_type='SALE' AND m.created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY)) AS sold_30d
        FROM Product_Variants v JOIN Products p ON p.product_id=v.product_id LEFT JOIN Categories c ON c.category_id=p.category_id LEFT JOIN Brands b ON b.brand_id=p.brand_id
        WHERE $w ORDER BY $order LIMIT $size OFFSET $offset", $args)->fetchAll();
    $rows = array_map(fn($r) => cast($r, ['variant_id', 'price', 'stock_quantity', 'product_id', 'ledger', 'sold_30d'], ['is_active']), $rows);

    $s = one('SELECT COUNT(*) AS variants, COALESCE(SUM(v.stock_quantity),0) AS units, ' . $value . '
        COALESCE(SUM(v.stock_quantity=0),0) AS out_count, COALESCE(SUM(v.stock_quantity>0 AND v.stock_quantity<=?),0) AS low_count
        FROM Product_Variants v JOIN Products p ON p.product_id=v.product_id WHERE v.is_active=1 AND p.status<>\'DISCONTINUED\'', [$low]);
    $mismatch = (int)one('SELECT COUNT(*) n FROM Product_Variants v WHERE v.stock_quantity<>' . ledger_sql())['n'];
    $out = paged($rows, $total, $page, $size);
    $out['summary'] = ['variants' => (int)$s['variants'], 'units' => (int)$s['units'], 'out' => (int)$s['out_count'], 'low' => (int)$s['low_count'], 'mismatch' => $mismatch, 'lowThreshold' => $low];
    if ($isAdmin) $out['summary']['value'] = (int)$s['value'];
    return $out;
}

function a_inventory_history(array $actor): array {
    require_staff_or_admin_actor($actor);
    $isAdmin = (($actor['role'] ?? '') === 'ADMIN');
    $auditFields = $isAdmin ? ',m.note,u.full_name AS created_by_name' : '';
    $users = $isAdmin ? 'LEFT JOIN Users u ON u.user_id=m.created_by' : '';
    $id = get_int('id', 0, 0, 2147483647);
    $v = one('SELECT v.variant_id,v.sku,v.size,v.color,v.stock_quantity,p.name AS product_name,' . ledger_sql() . ' AS ledger FROM Product_Variants v JOIN Products p ON p.product_id=v.product_id WHERE v.variant_id=?', [$id]);
    if (!$v) fail('Không tìm thấy biến thể.', 404);
    $rows = query("SELECT m.movement_id,m.movement_type,m.quantity_change,m.created_at,o.order_code$auditFields
        FROM Inventory_Movements m $users LEFT JOIN Order_Items oi ON oi.order_item_id=m.order_item_id LEFT JOIN Orders o ON o.order_id=oi.order_id
        WHERE m.variant_id=? ORDER BY m.movement_id DESC LIMIT 100", [$id])->fetchAll();
    return [
        'variant' => cast($v, ['variant_id', 'stock_quantity', 'ledger']),
        'rows' => array_map(fn($r) => cast($r, ['movement_id', 'quantity_change'], [], ['created_at']), $rows),
    ];
}

// Gọi trong tx sau khi khóa biến thể. Chỉ khóa chính mới quyết định ai được ghi;
// nếu giao dịch thất bại, yêu cầu cũng bị hủy để lần gửi lại có thể thực hiện.
function stock_request_replayed(string $key, int $actor, int $id, string $mode, int $qty, ?string $note): bool {
    $legacy = one('SELECT variant_id,created_by,movement_type,quantity_change,note
        FROM Inventory_Movements WHERE event_key=?
        AND NOT EXISTS (SELECT 1 FROM Inventory_Requests WHERE request_key=?)', ['adm-' . $key, $key]);
    if ($legacy) {
        // Bút toán cũ không lưu số đếm gốc. Với phiếu nhập, ghi chú mặc định
        // cũng không phân biệt được bỏ trống hay tự nhập đúng chuỗi “Nhập kho”.
        if ($legacy['movement_type'] === 'RECEIPT' && $mode === 'receipt'
            && (int)$legacy['created_by'] === $actor && (int)$legacy['variant_id'] === $id
            && (int)$legacy['quantity_change'] === $qty && $note !== null
            && $note !== 'Nhập kho' && $legacy['note'] === $note) return true;
        fail('Mã yêu cầu đã có trong sổ kho cũ. Hãy kiểm tra lịch sử trước khi thao tác lại.', 409, 'STOCK_LEGACY_KEY');
    }

    try {
        query('INSERT INTO Inventory_Requests (request_key,actor_user_id,variant_id,mode,quantity,note) VALUES (?,?,?,?,?,?)',
            [$key, $actor, $id, $mode, $qty, $note]);
        return false;
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e;
    }

    // Đọc bản đã commit sau khi chờ khóa UNIQUE, không dùng snapshot cũ.
    $saved = one('SELECT actor_user_id,variant_id,mode,quantity,note,processed_at FROM Inventory_Requests WHERE request_key=? FOR UPDATE', [$key]);
    if (!$saved || $saved['processed_at'] === null || (int)$saved['actor_user_id'] !== $actor
        || (int)$saved['variant_id'] !== $id || $saved['mode'] !== $mode
        || (int)$saved['quantity'] !== $qty || $saved['note'] !== $note) {
        fail('Mã yêu cầu đã được sử dụng cho thao tác khác. Hãy kiểm tra lịch sử kho.', 409, 'STOCK_KEY_CONFLICT');
    }
    return true;
}

function a_stock_adjust(array $d, array $admin): array {
    if (($admin['role'] ?? '') !== 'ADMIN') fail('Chỉ quản trị viên được điều chỉnh kho.', 403);
    $id = num_in($d, 'variantId', 1, 2147483647, 'Biến thể');
    $mode = enum_in($d, 'mode', ['receipt', 'count'], 'Loại thao tác');
    $key = str_in($d, 'key', 80, 16, 'Mã yêu cầu');
    if (!preg_match('/^[A-Za-z0-9_-]+$/', $key)) fail('Mã yêu cầu không hợp lệ.');
    $note = $mode === 'count' ? str_in($d, 'note', 500, 3, 'Lý do điều chỉnh') : str_opt($d, 'note', 500, 'Ghi chú');
    $qty = $mode === 'receipt' ? num_in($d, 'quantity', 1, 1000000, 'Số lượng nhập') : num_in($d, 'quantity', 0, 1000000, 'Số lượng thực tế');
    return tx(function () use ($id, $mode, $key, $note, $qty, $admin) {
        $v = one('SELECT variant_id,stock_quantity FROM Product_Variants WHERE variant_id=? FOR UPDATE', [$id]);
        if (!$v) fail('Không tìm thấy biến thể.', 404);
        $stock = (int)$v['stock_quantity'];
        if (stock_request_replayed($key, (int)$admin['user_id'], $id, $mode, $qty, $note)) {
            // Sau lần ghi đầu có thể đã bán hoặc nhập thêm. Luôn trả về tồn hiện tại.
            return ['variantId' => $id, 'stock' => $stock, 'duplicate' => true];
        }
        // Kiểm kê: số thực tế là sự thật. Dòng điều chỉnh tính theo SỔ KHO (tổng movement) để sau khi lưu,
        // cả stock_quantity lẫn sổ kho cùng bằng số thực tế — kể cả khi trước đó hai số này đang lệch nhau.
        $ledger = (int)one('SELECT COALESCE(SUM(quantity_change),0) AS s FROM Inventory_Movements WHERE variant_id=?', [$id])['s'];
        if ($mode === 'receipt') { $delta = $qty; $new = $stock + $qty; }
        else { $delta = $qty - $ledger; $new = $qty; }
        if ($mode === 'count' && $new === $stock && $delta === 0) fail('Số lượng thực tế trùng với tồn hiện tại, không cần điều chỉnh.');
        if ($new < 0) fail('Tồn kho không được âm.');
        query('UPDATE Product_Variants SET stock_quantity=? WHERE variant_id=?', [$new, $id]);
        $synced = $mode === 'count' && $ledger !== $stock;
        $action = $mode === 'receipt' ? 'Nhập kho' : 'Kiểm kê';
        if ($delta !== 0) {
            if ($synced) $note .= ' [đồng bộ: sổ kho ' . $ledger . ', tồn trước đó ' . $stock . ']';
            query('INSERT INTO Inventory_Movements (variant_id,movement_type,quantity_change,event_key,note,created_by) VALUES (?,?,?,?,?,?)',
                [$id, $mode === 'receipt' ? 'RECEIPT' : 'ADJUSTMENT', $delta, 'adm-' . $key, mb_substr($note ?? 'Nhập kho', 0, 500, 'UTF-8'), $admin['user_id']]);
        } else {
            $action = 'Đồng bộ tồn kho';
        }
        query('UPDATE Inventory_Requests SET result_stock=?,result_delta=?,result_synced=?,processed_at=UTC_TIMESTAMP() WHERE request_key=?',
            [$new, $delta, (int)$synced, $key]);
        audit_log($admin, 'stock_adjust', 'variant', (string)$id, $action . ' biến thể #' . $id . ' (' . $stock . ' -> ' . $new . ')', [
            'variant_id' => $id,
            'mode' => $mode,
            'old_stock' => $stock,
            'new_stock' => $new,
            'delta' => $delta,
            'synced' => $synced,
            'note' => $note,
        ]);
        return ['variantId' => $id, 'stock' => $new, 'delta' => $delta, 'synced' => $synced, 'duplicate' => false];
    });
}
