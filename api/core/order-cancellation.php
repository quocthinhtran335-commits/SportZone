<?php
declare(strict_types=1);

// Dùng chung sau khi bên gọi đã kiểm tra quyền, khoá Orders → Payments → Shipments
// và kiểm tra điều kiện hủy trong cùng transaction. Không gọi dịch vụ bên ngoài ở đây.
function lock_cancel_resources_in_tx(array $order): array {
    $oid = $order['order_id'];
    $items = query('SELECT order_item_id,variant_id,quantity FROM Order_Items WHERE order_id=? ORDER BY variant_id FOR UPDATE', [$oid])->fetchAll();
    foreach ($items as $item) {
        one('SELECT variant_id FROM Product_Variants WHERE variant_id=? FOR UPDATE', [$item['variant_id']]);
    }
    $usage = null;
    if ($order['coupon_id'] !== null) {
        one('SELECT coupon_id FROM Coupons WHERE coupon_id=? FOR UPDATE', [$order['coupon_id']]);
        $usage = one('SELECT status FROM Coupon_Usage WHERE order_id=? FOR UPDATE', [$oid]);
    }
    return ['items' => $items, 'coupon_status' => $usage['status'] ?? null];
}

function restore_cancel_resources_in_tx(array $order, array $resources, ?int $actorId): void {
    foreach ($resources['items'] as $item) {
        $key = 'cancel-' . $item['order_item_id'];
        if (one('SELECT movement_id FROM Inventory_Movements WHERE event_key=? FOR UPDATE', [$key])) continue;
        // event_key UNIQUE là chốt cuối; lỗi bút toán hoặc cập nhật kho sẽ rollback cả đơn.
        query("INSERT INTO Inventory_Movements (variant_id,order_item_id,movement_type,quantity_change,event_key,note,created_by)
               VALUES (?,?,'CANCEL',?,?,?,?)", [
            $item['variant_id'], $item['order_item_id'], $item['quantity'], $key,
            'Hủy đơn ' . $order['order_code'], $actorId,
        ]);
        query('UPDATE Product_Variants SET stock_quantity=stock_quantity+? WHERE variant_id=?', [$item['quantity'], $item['variant_id']]);
    }
    // Đơn PROCESSING do người dùng hủy có thể đã dùng mã. CLI chỉ hủy khi mã còn RESERVED.
    if (in_array($resources['coupon_status'], ['RESERVED', 'USED'], true)) {
        query("UPDATE Coupon_Usage SET status='RELEASED' WHERE order_id=? AND status=?", [$order['order_id'], $resources['coupon_status']]);
    }
}
