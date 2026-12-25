<?php
// Chức năng 18 — Thống kê doanh thu.
// "Doanh thu thực thu" = tiền đã thu thành công − tiền đã hoàn thành công, tính theo NGÀY GIỜ VIỆT NAM.
// COD chỉ được tính khi quản trị đã xác nhận thu tiền. Đây không phải báo cáo kế toán/lợi nhuận.
// "Giá trị đơn" là số liệu theo ngày đặt hàng, tách riêng để không nhầm với tiền đã thu.

function period_keys(string $from, string $to, string $group): array {
    $keys = [];
    $t = strtotime($from . ' 00:00:00 UTC'); $end = strtotime($to . ' 00:00:00 UTC');
    if ($group === 'month') {
        $y = (int)gmdate('Y', $t); $m = (int)gmdate('n', $t);
        $ey = (int)gmdate('Y', $end); $em = (int)gmdate('n', $end);
        while ($y < $ey || ($y === $ey && $m <= $em)) {
            $keys[] = sprintf('%04d-%02d', $y, $m);
            if (++$m > 12) { $m = 1; $y++; }
        }
        return $keys;
    }
    for (; $t <= $end; $t += 86400) $keys[] = gmdate('Y-m-d', $t);
    return $keys;
}

function a_stats(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    $from = date_arg('from') ?? vn_today(-29);
    $to = date_arg('to') ?? vn_today();
    if ($from > $to) fail('Ngày bắt đầu phải trước ngày kết thúc.');
    $days = (int)((strtotime($to . ' UTC') - strtotime($from . ' UTC')) / 86400) + 1;
    if ($days > 800) fail('Chọn khoảng thời gian tối đa khoảng 2 năm.');
    $group = get_enum('group', ['day', 'month']) ?: ($days > 62 ? 'month' : 'day');
    if ($group === 'day' && $days > 120) $group = 'month';
    $fmt = $group === 'month' ? '%Y-%m' : '%Y-%m-%d';
    $s = vn_start_utc($from); $e = vn_end_utc($to);
    $key = fn($col) => "DATE_FORMAT(DATE_ADD($col,INTERVAL 7 HOUR),'$fmt')";

    $series = [];
    foreach (period_keys($from, $to, $group) as $k) $series[$k] = ['key' => $k, 'collected' => 0, 'refunded' => 0, 'net' => 0, 'orders' => 0, 'orderValue' => 0, 'payments' => 0];
    foreach (query("SELECT {$key('paid_at')} AS k,SUM(amount) AS a,COUNT(*) AS n FROM Payments WHERE payment_status='SUCCESS' AND paid_at>=? AND paid_at<? GROUP BY {$key('paid_at')}", [$s, $e])->fetchAll() as $r)
        if (isset($series[$r['k']])) { $series[$r['k']]['collected'] = (int)$r['a']; $series[$r['k']]['payments'] = (int)$r['n']; }
    foreach (query("SELECT {$key('refunded_at')} AS k,SUM(amount) AS a FROM Refunds WHERE status='SUCCESS' AND refunded_at>=? AND refunded_at<? GROUP BY {$key('refunded_at')}", [$s, $e])->fetchAll() as $r)
        if (isset($series[$r['k']])) $series[$r['k']]['refunded'] = (int)$r['a'];
    foreach (query("SELECT {$key('created_at')} AS k,COUNT(*) AS n,COALESCE(SUM(CASE WHEN order_status NOT IN ('CANCELLED','RETURNED') THEN final_amount ELSE 0 END),0) AS v FROM Orders WHERE created_at>=? AND created_at<? GROUP BY {$key('created_at')}", [$s, $e])->fetchAll() as $r)
        if (isset($series[$r['k']])) { $series[$r['k']]['orders'] = (int)$r['n']; $series[$r['k']]['orderValue'] = (int)$r['v']; }
    $collected = $refunded = $orders = $orderValue = $payments = 0;
    foreach ($series as &$p) {
        $p['net'] = $p['collected'] - $p['refunded'];
        $collected += $p['collected']; $refunded += $p['refunded']; $orders += $p['orders']; $orderValue += $p['orderValue']; $payments += $p['payments'];
    }
    unset($p);

    $status = [];
    foreach (query('SELECT order_status,COUNT(*) AS n,COALESCE(SUM(final_amount),0) AS amt FROM Orders WHERE created_at>=? AND created_at<? GROUP BY order_status', [$s, $e])->fetchAll() as $r)
        $status[$r['order_status']] = ['count' => (int)$r['n'], 'amount' => (int)$r['amt']];
    $valid = $orders - ($status['CANCELLED']['count'] ?? 0) - ($status['RETURNED']['count'] ?? 0);

    $methods = array_map(fn($r) => ['method' => $r['payment_method'], 'count' => (int)$r['n'], 'amount' => (int)$r['amt']],
        query("SELECT payment_method,COUNT(*) AS n,SUM(amount) AS amt FROM Payments WHERE payment_status='SUCCESS' AND paid_at>=? AND paid_at<? GROUP BY payment_method ORDER BY amt DESC", [$s, $e])->fetchAll());

    $valid_orders = "o.created_at>=? AND o.created_at<? AND o.order_status NOT IN ('CANCELLED','RETURNED')";
    $top = array_map(fn($r) => ['id' => (int)$r['product_id'], 'name' => $r['name'], 'qty' => (int)$r['qty'], 'revenue' => (int)$r['revenue']],
        query("SELECT p.product_id,p.name,SUM(oi.quantity) AS qty,SUM(oi.line_total) AS revenue FROM Order_Items oi JOIN Orders o ON o.order_id=oi.order_id JOIN Product_Variants v ON v.variant_id=oi.variant_id JOIN Products p ON p.product_id=v.product_id WHERE $valid_orders GROUP BY p.product_id,p.name ORDER BY revenue DESC,qty DESC LIMIT 8", [$s, $e])->fetchAll());
    $byCat = array_map(fn($r) => ['name' => $r['name'], 'qty' => (int)$r['qty'], 'revenue' => (int)$r['revenue']],
        query("SELECT COALESCE(c.name,'Chưa phân loại') AS name,SUM(oi.quantity) AS qty,SUM(oi.line_total) AS revenue FROM Order_Items oi JOIN Orders o ON o.order_id=oi.order_id JOIN Product_Variants v ON v.variant_id=oi.variant_id JOIN Products p ON p.product_id=v.product_id LEFT JOIN Categories c ON c.category_id=p.category_id WHERE $valid_orders GROUP BY c.category_id,c.name ORDER BY revenue DESC LIMIT 10", [$s, $e])->fetchAll());

    $attention = attention_counts();

    return [
        'range' => ['from' => $from, 'to' => $to, 'group' => $group, 'days' => $days],
        'kpi' => [
            'collected' => $collected, 'refunded' => $refunded, 'net' => $collected - $refunded, 'paymentCount' => $payments,
            'orders' => $orders, 'validOrders' => $valid, 'orderValue' => $orderValue,
            'avgOrder' => $valid > 0 ? (int)round($orderValue / $valid) : 0,
            'delivered' => $status['DELIVERED']['count'] ?? 0, 'cancelled' => ($status['CANCELLED']['count'] ?? 0) + ($status['RETURNED']['count'] ?? 0),
        ],
        'series' => array_values($series),
        'status' => $status,
        'methods' => $methods,
        'topProducts' => $top,
        'byCategory' => $byCat,
        'attention' => $attention,
    ];
}

// Số việc cần xử lý (dùng cho trang tổng quan và huy hiệu trên menu).
function attention_counts(bool $includeAdmin = true): array {
    // Cùng phạm vi với tổng hợp kho: biến thể đang bán của sản phẩm chưa ngừng kinh doanh.
    $att = one("SELECT
        (SELECT COUNT(*) FROM Orders WHERE order_status='PENDING') AS pending_orders,
        (SELECT COUNT(*) FROM Orders WHERE order_status='PROCESSING') AS to_ship,
        (SELECT COUNT(*) FROM Orders WHERE order_status='SHIPPING') AS shipping,
        (SELECT COUNT(*) FROM Orders o JOIN Shipments s ON s.order_id=o.order_id WHERE o.order_status='SHIPPING' AND s.shipping_status='FAILED') AS ship_failed,
        (SELECT COUNT(*) FROM Product_Variants v JOIN Products p ON p.product_id=v.product_id WHERE v.is_active=1 AND p.status<>'DISCONTINUED' AND v.stock_quantity=0) AS out_stock,
        (SELECT COUNT(*) FROM Product_Variants v JOIN Products p ON p.product_id=v.product_id WHERE v.is_active=1 AND p.status<>'DISCONTINUED' AND v.stock_quantity>0 AND v.stock_quantity<=5) AS low_stock");
    $operational = [
        'pendingOrders' => (int)$att['pending_orders'], 'toShip' => (int)$att['to_ship'], 'shipping' => (int)$att['shipping'], 'shipFailed' => (int)$att['ship_failed'],
        'outStock' => (int)$att['out_stock'], 'lowStock' => (int)$att['low_stock'],
    ];
    // Nhân viên chỉ nhận số việc vận hành; không chạy báo cáo đối soát hay đếm liên hệ.
    if (!$includeAdmin) return $operational;
    $adminCounts = one("SELECT
        (SELECT COUNT(*) FROM Contact_Messages WHERE created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 7 DAY)) AS new_contacts,
        (SELECT COUNT(*) FROM Returns WHERE status IN ('REQUESTED','RECEIVED')) AS return_pending");
    $rc = recon_counts();
    [$needsRefund] = recon_conditions()['need_refund'];
    // Mỗi khoản thanh toán chỉ tạo một huy hiệu, kể cả vừa chờ xác nhận hoàn một phần
    // vừa còn số tiền có thể hoàn, hoặc có nhiều yêu cầu hoàn đang chờ.
    $refundAttention = one("SELECT COUNT(*) AS n FROM (
        SELECT r.payment_id FROM Refunds r WHERE r.status='PENDING'
        UNION
        SELECT p.payment_id FROM Orders o JOIN Payments p ON p.payment_id=" . eff_payment_sql('o') . "
        WHERE $needsRefund
    ) pending_refunds");
    return $operational + [
        'newContacts' => (int)$adminCounts['new_contacts'], 'returnPending' => (int)$adminCounts['return_pending'],
        'codUncollected' => $rc['cod_uncollected'], 'bankWaiting' => $rc['bank_waiting'], 'refundPending' => (int)$refundAttention['n'],
        'mismatch' => $rc['amount_mismatch'] + $rc['no_payment'] + $rc['cancelled_pending'] + $rc['payos_reconcile'] + $rc['cod_failed_active'],
    ];
}
function a_badges(array $actor): array {
    require_staff_or_admin_actor($actor);
    return attention_counts($actor['role'] === 'ADMIN');
}
