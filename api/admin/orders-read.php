<?php
require_once __DIR__ . '/../core/cod-status.php';
// Đọc / truy vấn đơn hàng, vận chuyển, đối soát, hoàn hàng và xuất CSV (có ghi nhật ký xuất).
// Quy ước trạng thái: CANCELLED và RETURNED là các trạng thái đã đóng (không còn xử lý).

const PAY_LABEL = ['COD' => 'COD', 'BANK_TRANSFER' => 'Chuyển khoản', 'VN_PAY' => 'VNPAY-QR', 'MOMO' => 'MoMo'];
const SHIP_FLOW = [
    'PENDING' => ['PICKED_UP', 'CANCELLED'],
    'PICKED_UP' => ['IN_TRANSIT', 'DELIVERED', 'FAILED'],
    'IN_TRANSIT' => ['DELIVERED', 'FAILED'],
    'FAILED' => ['IN_TRANSIT', 'RETURNED'],
];

// Các trạng thái vận đơn có thể chuyển tới, tùy trạng thái đơn và vận đơn hiện tại.
function ship_next(string $orderStatus, ?string $shipStatus, bool $allowReturn = true): array {
    $next = [];
    if ($orderStatus === 'PROCESSING') {
        if ($shipStatus === null || $shipStatus === 'CANCELLED') $next = ['PENDING', 'PICKED_UP'];
        elseif ($shipStatus === 'PENDING') $next = ['PICKED_UP', 'CANCELLED'];
    } elseif ($orderStatus === 'SHIPPING') {
        $next = SHIP_FLOW[$shipStatus ?? 'PICKED_UP'] ?? [];
    }
    return $allowReturn ? $next : array_values(array_filter($next, fn($s) => $s !== 'RETURNED'));
}

function order_is_active(string $status): bool { return !in_array($status, ['CANCELLED', 'RETURNED'], true); }

// COD thất bại trước khi giao xong là dữ liệu cần đối soát. Không coi khoản này
// như đã thu, nhưng cũng không được làm mất số tiền cần thu ở luồng giao hàng.
function cod_payment_requires_reconciliation(array $order, ?array $payment): bool {
    return $payment !== null
        && ($payment['payment_method'] ?? '') === 'COD'
        && ($payment['payment_status'] ?? '') === 'FAILED'
        && order_is_active((string)($order['order_status'] ?? ''))
        && ($order['order_status'] ?? '') !== 'DELIVERED';
}

// Điều kiện này được dùng đồng thời khi dựng cờ can_reject và khi API thực thi.
function payment_rejection_allowed(array $order, array $payment, ?array $qr = null): bool {
    if (cod_no_collection_needed($order, $payment)
        || ($payment['payment_status'] ?? '') !== 'PENDING'
        || !order_is_active((string)($order['order_status'] ?? ''))
        || ($payment['payment_method'] ?? '') === 'VN_PAY') {
        return false;
    }
    if (($payment['payment_method'] ?? '') === 'COD'
        && ($order['order_status'] ?? '') !== 'DELIVERED') {
        return false;
    }
    $isPayos = str_starts_with((string)($payment['request_key'] ?? ''), 'payos-')
        || (($qr['provider'] ?? '') === 'PAYOS');
    if (!$isPayos) return true;
    return ($qr['provider'] ?? '') === 'PAYOS'
        && empty($qr['payment_link_id'])
        && str_starts_with((string)($payment['failure_reason'] ?? ''), 'PayOS cần đối soát:');
}

// Giữ lịch sử Payment SUCCESS, nhưng không giao thêm hàng khi toàn bộ
// khoản tiền dương đã được hoàn hoặc đang có yêu cầu hoàn. Chỉ tính
// PENDING/SUCCESS; yêu cầu FAILED/CANCELLED không còn cam kết tiền.
function refund_fulfillment_blocked_reason(?array $payment, int $committed): ?string {
    return ($payment['payment_status'] ?? '') === 'SUCCESS'
        && (int)($payment['amount'] ?? 0) > 0 && $committed >= (int)$payment['amount']
        ? 'Đơn đã/đang hoàn đủ tiền đã thu. Cần quản trị viên đối soát trước khi xác nhận hoặc bàn giao.'
        : null;
}
function shipment_refund_blocked_reason(array $order, ?array $payment, ?string $shipStatus, int $committed): ?string {
    // Không bắt đầu bàn giao hoặc giao lại; vẫn ghi nhận sự kiện thực tế
    // của hàng đã ở đơn vị vận chuyển và cho phép hoàn về kho.
    if ($order['order_status'] !== 'PROCESSING'
        && !($order['order_status'] === 'SHIPPING' && $shipStatus === 'FAILED')) return null;
    return refund_fulfillment_blocked_reason($payment, $committed);
}

function shipment_next_for_order(array $order, ?array $payment, ?string $shipStatus, bool $allowReturn = true, int $committed = 0): array {
    $next = ship_next((string)$order['order_status'], $shipStatus, $allowReturn);
    // Các bản ghi COD FAILED cũ phải được đối soát trước khi bàn giao cho đơn
    // vị vận chuyển. Luồng FAILED -> IN_TRANSIT -> RETURNED vẫn do vận chuyển
    // xử lý nếu đơn đã từng được bàn giao.
    if (cod_payment_requires_reconciliation($order, $payment) && $order['order_status'] === 'PROCESSING') {
        $next = array_values(array_filter($next, static fn($status) => $status !== 'PICKED_UP'));
    }
    if (shipment_refund_blocked_reason($order, $payment, $shipStatus, $committed) !== null) {
        $next = array_values(array_filter($next, static fn($status) => !in_array($status, ['PICKED_UP', 'IN_TRANSIT'], true)));
    }
    return $next;
}

// Chi tiết ADMIN/STAFF phải phản ánh cùng điều kiện nhận đơn như a_order_confirm().
// Chỉ COD đang chờ hoặc phương thức khác đã thu tiền mới được xác nhận.
function order_confirm_blocked_reason(?array $payment, int $committed = 0): ?string {
    $method = $payment['payment_method'] ?? '';
    $status = $payment['payment_status'] ?? '';
    if ($method === '') return 'Đơn chưa có thông tin thanh toán.';
    if ($method === 'COD') {
        return $status === 'PENDING' ? null
            : 'Đơn COD không còn ở trạng thái chờ xác nhận. Cần đối soát trước khi xử lý.';
    }
    return $status === 'SUCCESS' ? refund_fulfillment_blocked_reason($payment, $committed)
        : 'Đơn chuyển khoản: cần xác nhận đã nhận tiền trước khi xử lý.';
}

// ── Danh sách đơn ──────────────────────────────────────────────────────────
// Chỉ chia sẻ thông tin người nhận trong lúc còn cần xử lý giao hàng.
const STAFF_FULFILLMENT_SQL = "o.order_status IN ('PENDING','PROCESSING','SHIPPING')";
const STAFF_COD_DUE_SQL = "CASE WHEN " . STAFF_FULFILLMENT_SQL . " AND p.payment_method='COD' AND p.payment_status IN ('PENDING','FAILED') AND NOT " . COD_NO_COLLECTION_SQL . " THEN p.amount ELSE NULL END AS cod_due";

function orders_filter(bool $isAdmin): array {
    $where = ['1=1']; $args = [];
    if (($q = get_str('q')) !== '') {
        $where[] = $isAdmin
            ? '(o.order_code LIKE ? OR o.recipient_name LIKE ? OR o.recipient_phone LIKE ? OR u.email LIKE ?)'
            : '(o.order_code LIKE ? OR (' . STAFF_FULFILLMENT_SQL . ' AND (o.recipient_name LIKE ? OR o.recipient_phone LIKE ?)))';
        array_push($args, like($q), like($q), like($q));
        if ($isAdmin) $args[] = like($q);
    }
    if (($s = get_enum('status', ORDER_STATUSES)) !== '') { $where[] = 'o.order_status=?'; $args[] = $s; }
    if (($s = get_enum('pay', ['PENDING', 'SUCCESS', 'FAILED', 'CANCELLED', 'NOT_REQUIRED'])) !== '') {
        if ($s === 'NOT_REQUIRED') $where[] = COD_NO_COLLECTION_SQL;
        else { $where[] = 'p.payment_status=? AND NOT ' . COD_NO_COLLECTION_SQL; $args[] = $s; }
    }
    if (($s = get_enum('method', array_keys(PAY_LABEL))) !== '') { $where[] = 'p.payment_method=?'; $args[] = $s; }
    if (($s = get_enum('ship', array_keys(SHIP_LABEL))) !== '') { $where[] = 's.shipping_status=?'; $args[] = $s; }
    if (($f = date_arg('from')) !== null) { $where[] = 'o.created_at>=?'; $args[] = vn_start_utc($f); }
    if (($t = date_arg('to')) !== null) { $where[] = 'o.created_at<?'; $args[] = vn_end_utc($t); }
    return [implode(' AND ', $where), $args];
}
const ORDERS_FROM = 'FROM Orders o JOIN Users u ON u.user_id=o.user_id LEFT JOIN Payments p ON p.payment_id=%PAY% LEFT JOIN Shipments s ON s.order_id=o.order_id';
function orders_from(): string { return str_replace('%PAY%', eff_payment_sql('o'), ORDERS_FROM); }

function a_orders(array $actor): array {
    require_staff_or_admin_actor($actor);
    $isAdmin = (($actor['role'] ?? '') === 'ADMIN');
    [$page, $size, $offset] = page_args(20);
    [$w, $args] = orders_filter($isAdmin);
    $from = orders_from();
    $total = (int)one("SELECT COUNT(*) n $from WHERE $w", $args)['n'];
    $active = STAFF_FULFILLMENT_SQL;
    $privateCols = $isAdmin
        ? 'o.total_amount,o.discount_amount,o.shipping_fee,o.final_amount,o.coupon_code_snapshot,o.recipient_name,o.recipient_phone,u.user_id,u.email,u.full_name AS user_name,p.payment_id,p.transaction_id'
        : "CASE WHEN $active THEN o.recipient_name END AS recipient_name, CASE WHEN $active THEN o.recipient_phone END AS recipient_phone";
    $rows = query("SELECT o.order_id,o.order_code,o.order_status,o.created_at,$privateCols,
        p.payment_method,p.payment_status," . COD_COLLECTION_STATUS_SQL . ",s.shipping_status,s.carrier_name,s.tracking_number,
        (SELECT COALESCE(SUM(oi.quantity),0) FROM Order_Items oi WHERE oi.order_id=o.order_id) AS item_qty
        $from WHERE $w ORDER BY o.order_id DESC LIMIT $size OFFSET $offset", $args)->fetchAll();
    $rows = array_map(fn($r) => cast($r, ['order_id', 'total_amount', 'discount_amount', 'shipping_fee', 'final_amount', 'user_id', 'payment_id', 'item_qty'], [], ['created_at']), $rows);
    $counts = [];
    foreach (query('SELECT order_status,COUNT(*) n FROM Orders GROUP BY order_status')->fetchAll() as $c) $counts[$c['order_status']] = (int)$c['n'];
    $out = paged($rows, $total, $page, $size);
    $out['counts'] = $counts;
    return $out;
}

// Số còn có thể thử lại theo từng yêu cầu đã thất bại/hủy. Mỗi lần thử
// kế thừa đúng nguồn cùng đơn/thanh toán/hồ sơ trả hàng. Khoản đang chờ
// và đã hoàn ở bất kỳ nhánh con nào đều tiêu hạn mức của các nguồn tổ tiên.
// Không gộp khoản hoàn thủ công không có liên kết vào một hồ sơ trả hàng.
function refund_retry_budgets(array $refunds): array {
    $rows = []; $paths = []; $budgets = [];
    foreach ($refunds as $r) $rows[(int)$r['refund_id']] = $r;
    foreach ($rows as $id => $r) {
        $path = [$id];
        $source = $r;
        while (($parent = $source['retry_of_refund_id'] ?? null) !== null) {
            $parent = (int)$parent;
            if (!isset($rows[$parent]) || in_array($parent, $path, true)) return []; // Dữ liệu cũ lỗi: cần đối soát.
            $source = $rows[$parent];
            if (!in_array($source['status'], ['FAILED','CANCELLED'], true)
                || (int)$source['order_id'] !== (int)$r['order_id']
                || (int)$source['payment_id'] !== (int)$r['payment_id']
                || ($source['return_id'] === null ? null : (int)$source['return_id']) !== ($r['return_id'] === null ? null : (int)$r['return_id'])) return [];
            $path[] = $parent;
        }
        $paths[$id] = $path;
        if (in_array($r['status'], ['FAILED','CANCELLED'], true)) $budgets[$id] = (int)$r['amount'];
    }
    foreach ($rows as $id => $r) {
        if (!in_array($r['status'], ['PENDING','SUCCESS'], true)) continue;
        foreach (array_slice($paths[$id], 1) as $parent) $budgets[$parent] -= (int)$r['amount'];
    }
    $remaining = [];
    foreach ($budgets as $id => $budget) {
        foreach ($paths[$id] as $ancestor) $budget = min($budget, $budgets[$ancestor]);
        $remaining[$id] = max(0, $budget);
    }
    return $remaining;
}

// ── Chi tiết đơn ───────────────────────────────────────────────────────────
function a_order(array $actor): array { return order_detail(get_str('code', 40), $actor); }

function order_detail_staff(string $code): array {
    $active = STAFF_FULFILLMENT_SQL;
    $due = STAFF_COD_DUE_SQL;
    $o = one("SELECT o.order_id,o.order_code,o.order_status,o.created_at,o.delivered_at,o.cancelled_at,
        CASE WHEN $active THEN o.recipient_name END AS recipient_name,
        CASE WHEN $active THEN o.recipient_phone END AS recipient_phone,
        CASE WHEN $active THEN o.shipping_address END AS shipping_address,
        CASE WHEN $active THEN o.customer_note END AS customer_note,
        p.payment_method,p.payment_status,p.amount AS payment_amount,
        (SELECT COALESCE(SUM(r.amount),0) FROM Refunds r WHERE r.payment_id=p.payment_id AND r.status IN ('PENDING','SUCCESS')) AS refund_committed,$due," . COD_COLLECTION_STATUS_SQL . "
        FROM Orders o LEFT JOIN Payments p ON p.payment_id=" . eff_payment_sql('o') . ' WHERE o.order_code=?', [$code]);
    if (!$o) fail('Không tìm thấy đơn hàng.', 404);
    $orderId = (int)$o['order_id'];
    $method = $o['payment_method'];
    $status = $o['payment_status'];
    $fulfillment = ['payment_method' => $method, 'payment_status' => $status, 'cod_due' => $o['cod_due'] === null ? null : (int)$o['cod_due'], 'cod_status' => $o['cod_status']];
    // Số tiền dùng nội bộ cho quyết định giao hàng, không đưa vào dữ liệu STAFF.
    $payment = ['payment_method' => $method, 'payment_status' => $status, 'amount' => $o['payment_amount']];
    $refundCommitted = (int)$o['refund_committed'];
    unset($o['payment_method'], $o['payment_status'], $o['cod_due'], $o['cod_status'], $o['payment_amount'], $o['refund_committed']);
    $items = query('SELECT oi.product_name_snapshot,oi.sku_snapshot,oi.size_snapshot,oi.color_snapshot,oi.quantity,
        (SELECT i.image_url FROM Product_Images i WHERE i.product_id=v.product_id ORDER BY i.is_primary DESC,i.sort_order,i.image_id LIMIT 1) AS image
        FROM Order_Items oi JOIN Product_Variants v ON v.variant_id=oi.variant_id WHERE oi.order_id=? ORDER BY oi.order_item_id', [$orderId])->fetchAll();
    $ship = one('SELECT shipping_status,carrier_name,tracking_number,shipped_at,estimated_delivery_at,delivered_at FROM Shipments WHERE order_id=?', [$orderId]);
    $track = query('SELECT status_update,created_at FROM Order_Tracking WHERE order_id=? ORDER BY tracking_id DESC', [$orderId])->fetchAll();
    $pending = $o['order_status'] === 'PENDING';
    $confirmBlocked = $pending ? order_confirm_blocked_reason($payment, $refundCommitted) : null;
    return [
        'order' => cast($o, ['order_id'], [], ['created_at', 'delivered_at', 'cancelled_at']),
        'items' => array_map(fn($i) => cast($i, ['quantity']), $items),
        'fulfillment' => $fulfillment,
        'shipment' => $ship ? cast($ship, [], [], ['shipped_at', 'estimated_delivery_at', 'delivered_at']) : null,
        'tracking' => array_map(fn($t) => cast($t, [], [], ['created_at']), $track),
        'allowed' => [
            'confirm' => $pending && $confirmBlocked === null,
            'confirm_blocked' => $confirmBlocked,
            'cancel' => false,
            'ship' => shipment_next_for_order($o, $payment, $ship['shipping_status'] ?? null, false, $refundCommitted),
            'ship_blocked' => shipment_refund_blocked_reason($o, $payment, $ship['shipping_status'] ?? null, $refundCommitted),
        ],
    ];
}

function order_detail(string $code, array $actor): array {
    require_staff_or_admin_actor($actor);
    if (($actor['role'] ?? '') !== 'ADMIN') return order_detail_staff($code);
    $o = one('SELECT o.*,u.email,u.full_name AS user_name,u.phone AS user_phone,u.status AS user_status FROM Orders o JOIN Users u ON u.user_id=o.user_id WHERE o.order_code=?', [$code]);
    if (!$o) fail('Không tìm thấy đơn hàng.', 404);
    $oid = (int)$o['order_id'];
    $items = query('SELECT oi.*,p.slug,p.product_id,(SELECT i.image_url FROM Product_Images i WHERE i.product_id=p.product_id ORDER BY i.is_primary DESC,i.sort_order,i.image_id LIMIT 1) AS image
        FROM Order_Items oi JOIN Product_Variants v ON v.variant_id=oi.variant_id JOIN Products p ON p.product_id=v.product_id WHERE oi.order_id=? ORDER BY oi.order_item_id', [$oid])->fetchAll();
    $pays = query('SELECT * FROM Payments WHERE order_id=? ORDER BY payment_id', [$oid])->fetchAll();
    $refunds = query('SELECT * FROM Refunds WHERE order_id=? ORDER BY refund_id', [$oid])->fetchAll();
    $ship = one('SELECT * FROM Shipments WHERE order_id=?', [$oid]);
    $track = query('SELECT t.tracking_id,t.status_update,t.note,t.created_at,u.full_name AS by_name FROM Order_Tracking t LEFT JOIN Users u ON u.user_id=t.changed_by WHERE t.order_id=? ORDER BY t.tracking_id DESC', [$oid])->fetchAll();

    $st = $o['order_status'];
    $active = order_is_active($st);
    $isAdmin = true;
    $qrByPayId = [];
    if ($pays) {
        $payIds = array_map(fn($x) => (int)$x['payment_id'], $pays);
        $ph = implode(',', array_fill(0, count($payIds), '?'));
        foreach (query("SELECT payment_id,provider,payment_link_id FROM QR_Payments WHERE payment_id IN ($ph)", $payIds)->fetchAll() as $qrRow) {
            $qrByPayId[(int)$qrRow['payment_id']] = $qrRow;
        }
    }
    $hasSuccess = false; foreach ($pays as $p) if ($p['payment_status'] === 'SUCCESS') $hasSuccess = true;
    $payOut = [];
    foreach ($pays as $p) {
        $committed = 0; $done = 0;
        foreach ($refunds as $r) if ((int)$r['payment_id'] === (int)$p['payment_id']) { if (in_array($r['status'], ['PENDING', 'SUCCESS'], true)) $committed += (int)$r['amount']; if ($r['status'] === 'SUCCESS') $done += (int)$r['amount']; }
        $isCod = $p['payment_method'] === 'COD'; $ps = $p['payment_status'];
        $qr = $qrByPayId[(int)$p['payment_id']] ?? null;
        $isPayos = strpos((string)$p['request_key'], 'payos-') === 0 || (($qr['provider'] ?? '') === 'PAYOS');
        $isPayosUnlinked = $isPayos && empty($qr['payment_link_id']);
        $reason = (string)($p['failure_reason'] ?? '');
        $isPayosFlagged = str_starts_with($reason, 'PayOS cần đối soát:');
        $hasPayosTransferIssue = str_starts_with($reason, 'PayOS cần đối soát giao dịch:');
        $noCollection = cod_no_collection_needed($o, $p);
        $canConfirm = $isAdmin && !$noCollection && $p['payment_method'] !== 'VN_PAY' && !$isPayos && !$hasSuccess && (
            ($active && in_array($ps, ['PENDING', 'FAILED'], true) && (!$isCod || $st === 'DELIVERED')) ||
            (!$active && !$isCod && in_array($ps, ['PENDING', 'FAILED', 'CANCELLED'], true)));
        $payOut[] = array_merge(cast($p, ['payment_id', 'order_id', 'amount'], [], ['paid_at', 'created_at', 'updated_at']), [
            'refunded' => $committed, 'refunded_done' => $done,
            'refundable' => $ps === 'SUCCESS' ? max(0, (int)$p['amount'] - $committed) : 0,
            'can_confirm' => $canConfirm,
            'cod_status' => cod_collection_status($p, $o),
            'can_reject' => $isAdmin && payment_rejection_allowed($o, $p, $qr),
            'can_payos_reconcile' => $isAdmin && ($qr['provider'] ?? '') === 'PAYOS' && ($isPayosUnlinked || $isPayosFlagged || $hasPayosTransferIssue) && $ps === 'PENDING' && $active,
            'can_payos_resolve_review' => $isAdmin && ($qr['provider'] ?? '') === 'PAYOS' && $hasPayosTransferIssue && (!$active || $ps !== 'PENDING'),
            'confirm_hint' => $noCollection ? 'Đơn 0đ không cần thu tiền.' : ($isCod ? 'COD: chỉ xác nhận sau khi đơn đã giao và đã thu tiền mặt.' : 'Chuyển khoản: nhập mã giao dịch ngân hàng và đúng số tiền cần thu.'),
        ]);
    }
    $effPay = null;
    foreach ($payOut as $p) if ($p['payment_status'] === 'SUCCESS') $effPay = $p;
    if (!$effPay && $payOut) $effPay = end($payOut);
    $codStatus = cod_collection_status($effPay, $o);
    $shipStatus = $ship['shipping_status'] ?? null;
    $refundCommitted = (int)($effPay['refunded'] ?? 0);
    $confirmBlocked = $st === 'PENDING' ? order_confirm_blocked_reason($effPay, $refundCommitted) : null;
    $retRows = query('SELECT * FROM Returns WHERE order_id=? ORDER BY return_id DESC', [$oid])->fetchAll();
    $returnItems = $retRows ? query('SELECT ri.return_id,ri.return_item_id,ri.order_item_id,ri.quantity,ri.restock_quantity,
        oi.product_name_snapshot,oi.sku_snapshot,oi.size_snapshot,oi.color_snapshot
        FROM Return_Items ri JOIN Order_Items oi ON oi.order_item_id=ri.order_item_id
        WHERE ri.order_id=? ORDER BY ri.return_id,ri.return_item_id', [$oid])->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_ASSOC) : [];
    $returnsOut = [];
    foreach ($retRows as $r) {
        $rf = one("SELECT COALESCE(SUM(CASE WHEN status='SUCCESS' THEN amount ELSE 0 END),0) AS done, COALESCE(SUM(CASE WHEN status='PENDING' THEN amount ELSE 0 END),0) AS pending FROM Refunds WHERE return_id=?", [$r['return_id']]);
        $inProgress = in_array($r['status'], ['REQUESTED', 'RECEIVED'], true);
        $returnsOut[] = array_merge(cast($r, ['return_id', 'order_id'], [], ['created_at', 'updated_at']), [
            'refund' => (int)$rf['done'],
            'refund_pending' => (int)$rf['pending'],
            'cod_status' => $codStatus,
            'items' => array_map(fn($i) => array_merge(cast($i, ['return_item_id', 'order_item_id', 'quantity', 'restock_quantity']), [
                'default_restock_quantity' => return_default_restock((string)$r['reason'], (int)$i['quantity']),
            ]), $returnItems[$r['return_id']] ?? []),
            'can_complete' => $isAdmin && $inProgress && $st === 'DELIVERED' && $codStatus !== 'PENDING_RECONCILIATION' && $effPay !== null,
            'can_receive_cod_wait' => $isAdmin && $r['status'] === 'REQUESTED' && $st === 'DELIVERED' && $codStatus === 'PENDING_RECONCILIATION',
            'can_reject' => $isAdmin && $inProgress,
        ]);
    }
    $retryBudgets = refund_retry_budgets($refunds);
    $refundableByPayment = array_column($payOut, 'refundable', 'payment_id');
    $refundsOut = array_map(fn($r) => array_merge(
        cast($r, ['refund_id','payment_id','order_id','return_id','retry_of_refund_id','amount'], [], ['refunded_at','created_at','updated_at']),
        ['retryable' => min((int)($refundableByPayment[$r['payment_id']] ?? 0), (int)($retryBudgets[$r['refund_id']] ?? 0))]
    ), $refunds);
    $allowed = [
        'confirm' => $st === 'PENDING' && $confirmBlocked === null,
        'confirm_blocked' => $confirmBlocked,
        'cancel' => $isAdmin && in_array($st, ['PENDING', 'PROCESSING'], true) && in_array($shipStatus, [null, 'PENDING', 'CANCELLED'], true),
        'cancel_needs_refund' => count(array_filter($payOut, fn($p) => $p['refundable'] > 0)) > 0,
        'ship' => shipment_next_for_order($o, $effPay, $shipStatus, $isAdmin, $refundCommitted),
        'ship_blocked' => shipment_refund_blocked_reason($o, $effPay, $shipStatus, $refundCommitted),
    ];
    return [
        'order' => cast($o, ['order_id', 'user_id', 'coupon_id', 'total_amount', 'discount_amount', 'shipping_fee', 'final_amount'], [], ['payment_due_at', 'delivered_at', 'cancelled_at', 'created_at', 'updated_at']),
        'items' => array_map(fn($i) => cast($i, ['order_item_id', 'order_id', 'variant_id', 'quantity', 'unit_price', 'discount_amount', 'line_total', 'product_id']), $items),
        'payments' => $payOut,
        'refunds' => $refundsOut,
        'shipment' => $ship ? cast($ship, ['shipment_id', 'order_id'], [], ['shipped_at', 'estimated_delivery_at', 'delivered_at', 'created_at', 'updated_at']) : null,
        'tracking' => array_map(fn($t) => cast($t, ['tracking_id'], [], ['created_at']), $track),
        'returns' => $returnsOut,
        'cod_status' => $codStatus,
        'allowed' => $allowed,
    ];
}

// ── Danh sách vận chuyển theo công đoạn ───────────────────────────────────
function a_shipments(array $actor): array {
    require_staff_or_admin_actor($actor);
    $isAdmin = (($actor['role'] ?? '') === 'ADMIN');
    $stage = get_enum('stage', ['prepare', 'shipping', 'failed', 'done', 'returned']) ?: 'prepare';
    $cond = [
        'prepare' => "o.order_status='PROCESSING'",
        'shipping' => "o.order_status='SHIPPING' AND (s.shipping_status IS NULL OR s.shipping_status IN ('PICKED_UP','IN_TRANSIT'))",
        'failed' => "o.order_status='SHIPPING' AND s.shipping_status='FAILED'",
        'done' => "o.order_status='DELIVERED'",
        'returned' => "s.shipping_status='RETURNED'",
    ];
    $from = orders_from();
    $active = STAFF_FULFILLMENT_SQL;
    $privateCols = $isAdmin
        ? 'o.recipient_name,o.recipient_phone,o.shipping_address,o.final_amount'
        : "CASE WHEN $active THEN o.recipient_name END AS recipient_name, CASE WHEN $active THEN o.recipient_phone END AS recipient_phone, CASE WHEN $active THEN o.shipping_address END AS shipping_address," . STAFF_COD_DUE_SQL;
    $rows = query("SELECT o.order_id,o.order_code,o.order_status,$privateCols,o.created_at,o.delivered_at AS order_delivered_at,
        p.payment_method,p.payment_status,p.amount AS payment_amount,
        (SELECT COALESCE(SUM(r.amount),0) FROM Refunds r WHERE r.payment_id=p.payment_id AND r.status IN ('PENDING','SUCCESS')) AS refund_committed,
        " . COD_COLLECTION_STATUS_SQL . ",s.shipping_status,s.carrier_name,s.tracking_number,s.shipped_at,s.estimated_delivery_at,s.delivered_at
        $from WHERE {$cond[$stage]} ORDER BY " . ($stage === 'done' || $stage === 'returned' ? 'o.order_id DESC LIMIT 60' : 'o.order_id ASC LIMIT 200'))->fetchAll();
    $rows = array_map(function ($r) use ($isAdmin) {
        $r = cast($r, ['order_id', 'final_amount', 'cod_due'], [], ['created_at', 'order_delivered_at', 'shipped_at', 'estimated_delivery_at', 'delivered_at']);
        $payment = $r['payment_method'] === null ? null : [
            'payment_method' => $r['payment_method'], 'payment_status' => $r['payment_status'], 'amount' => $r['payment_amount'],
        ];
        $committed = (int)$r['refund_committed'];
        $r['next'] = shipment_next_for_order($r, $payment, $r['shipping_status'], $isAdmin, $committed);
        $r['ship_blocked'] = shipment_refund_blocked_reason($r, $payment, $r['shipping_status'], $committed);
        unset($r['payment_amount'], $r['refund_committed']);
        return $r;
    }, $rows);
    $counts = [];
    foreach ($cond as $k => $c) $counts[$k] = (int)one("SELECT COUNT(*) n $from WHERE $c")['n'];
    return ['rows' => $rows, 'stage' => $stage, 'counts' => $counts, 'pendingConfirm' => (int)one("SELECT COUNT(*) n FROM Orders WHERE order_status='PENDING'")['n']];
}

// ── Chức năng 16: đối soát ────────────────────────────────────────────────
function recon_base(bool $allPayments = false): string {
    return "SELECT o.order_id,o.order_code,o.order_status,o.final_amount,o.recipient_name,o.created_at,o.delivered_at,
        p.payment_id,p.payment_method,p.payment_status,p.amount AS pay_amount,p.paid_at,p.transaction_id,p.failure_reason,
        (SELECT COALESCE(SUM(r.amount),0) FROM Refunds r WHERE r.payment_id=p.payment_id AND r.status IN ('PENDING','SUCCESS')) AS refund_committed,
        TIMESTAMPDIFF(HOUR,o.created_at,UTC_TIMESTAMP()) AS age_hours
        FROM Orders o JOIN Payments p ON " . ($allPayments ? 'p.order_id=o.order_id' : 'p.payment_id=' . eff_payment_sql('o'));
}
function recon_conditions(): array {
    $refundCommitted = "(SELECT COALESCE(SUM(r.amount),0) FROM Refunds r WHERE r.payment_id=p.payment_id AND r.status IN ('PENDING','SUCCESS'))";
    return [
        'payos_reconcile' => ["EXISTS (SELECT 1 FROM QR_Payments q WHERE q.payment_id=p.payment_id AND q.provider='PAYOS') AND
            ((p.payment_status='PENDING' AND o.order_status NOT IN ('CANCELLED','RETURNED') AND p.failure_reason LIKE 'PayOS cần đối soát:%')
             OR (p.failure_reason LIKE 'PayOS cần đối soát giao dịch:%' AND p.failure_reason IS NOT NULL))", 'o.created_at ASC,p.payment_id ASC'],
        'cod_uncollected' => ["o.order_status='DELIVERED' AND p.payment_method='COD' AND p.payment_status<>'SUCCESS' AND NOT " . COD_NO_COLLECTION_SQL, 'o.delivered_at ASC'],
        'cod_failed_active' => ["o.order_status IN ('PENDING','PROCESSING','SHIPPING') AND p.payment_method='COD' AND p.payment_status='FAILED'", 'o.created_at ASC'],
        'bank_waiting' => ["p.payment_method<>'COD' AND p.payment_status IN ('PENDING','FAILED') AND o.order_status NOT IN ('CANCELLED','RETURNED')", 'o.created_at ASC'],
        'amount_mismatch' => ["(p.payment_status IN ('SUCCESS','PENDING') OR (p.payment_method='COD' AND o.order_status NOT IN ('CANCELLED','RETURNED'))) AND p.amount<>o.final_amount", 'o.order_id DESC'],
        'need_refund' => ["o.order_status IN ('CANCELLED','RETURNED') AND p.payment_status='SUCCESS' AND p.amount>$refundCommitted", 'o.order_id DESC'],
        'cancelled_pending' => ["o.order_status IN ('CANCELLED','RETURNED') AND p.payment_status='PENDING' AND NOT " . COD_NO_COLLECTION_SQL, 'o.order_id DESC'],
    ];
}
function recon_counts(): array {
    $out = [];
    foreach (recon_conditions() as $k => [$cond]) {
        $join = $k === 'payos_reconcile' ? 'p.order_id=o.order_id' : 'p.payment_id=' . eff_payment_sql('o');
        $out[$k] = (int)one("SELECT COUNT(*) AS n FROM Orders o JOIN Payments p ON $join WHERE $cond")['n'];
    }
    $out['no_payment'] = (int)one("SELECT COUNT(*) AS n FROM Orders o WHERE o.order_status NOT IN ('CANCELLED','RETURNED') AND NOT EXISTS (SELECT 1 FROM Payments p WHERE p.order_id=o.order_id)")['n'];
    $out['refund_pending'] = (int)one("SELECT COUNT(*) AS n FROM Refunds WHERE status='PENDING'")['n'];
    return $out;
}

// Nửa khoảng theo ngày Việt Nam, dùng cùng một ranh giới cho dashboard và CSV.
function report_date_range(): array {
    $from = date_arg('from') ?? vn_today(-29); $to = date_arg('to') ?? vn_today();
    if ($from > $to) fail('Ngày bắt đầu phải trước ngày kết thúc.');
    return [$from, $to, vn_start_utc($from), vn_end_utc($to)];
}

function a_reconcile(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    [$from, $to, $s, $e] = report_date_range();
    $coll = query("SELECT payment_method,COUNT(*) AS n,COALESCE(SUM(amount),0) AS amt FROM Payments WHERE payment_status='SUCCESS' AND paid_at>=? AND paid_at<? GROUP BY payment_method", [$s, $e])->fetchAll();
    $ref = one("SELECT COUNT(*) AS n,COALESCE(SUM(amount),0) AS amt FROM Refunds WHERE status='SUCCESS' AND refunded_at>=? AND refunded_at<?", [$s, $e]);
    $due = one("SELECT COUNT(*) AS n,COALESCE(SUM(o.final_amount),0) AS amt FROM Orders o WHERE o.order_status NOT IN ('CANCELLED','RETURNED') AND NOT EXISTS (SELECT 1 FROM Payments p WHERE p.order_id=o.order_id AND (p.payment_status='SUCCESS' OR (p.payment_id=" . eff_payment_sql('o') . " AND " . COD_NO_COLLECTION_SQL . ")))");
    $collected = 0; $methods = [];
    foreach ($coll as $c) { $collected += (int)$c['amt']; $methods[] = ['method' => $c['payment_method'], 'count' => (int)$c['n'], 'amount' => (int)$c['amt']]; }
    $checks = [];
    foreach (recon_conditions() as $k => [$cond, $order]) {
        $rows = query(recon_base($k === 'payos_reconcile') . " WHERE $cond ORDER BY $order LIMIT 100")->fetchAll();
        $checks[$k] = array_map(fn($r) => cast($r, ['order_id', 'final_amount', 'payment_id', 'pay_amount', 'refund_committed', 'age_hours'], [], ['created_at', 'delivered_at', 'paid_at']), $rows);
    }
    $noPay = query("SELECT o.order_id,o.order_code,o.order_status,o.final_amount,o.recipient_name,o.created_at FROM Orders o WHERE o.order_status NOT IN ('CANCELLED','RETURNED') AND NOT EXISTS (SELECT 1 FROM Payments p WHERE p.order_id=o.order_id) ORDER BY o.order_id DESC LIMIT 100")->fetchAll();
    $checks['no_payment'] = array_map(fn($r) => cast($r, ['order_id', 'final_amount'], [], ['created_at']), $noPay);
    $pr = query("SELECT r.refund_id,r.payment_id,r.order_id,r.amount,r.refund_method,r.reason,r.status,r.created_at,o.order_code FROM Refunds r JOIN Orders o ON o.order_id=r.order_id WHERE r.status='PENDING' ORDER BY r.refund_id ASC LIMIT 100")->fetchAll();
    $checks['refund_pending'] = array_map(fn($r) => cast($r, ['refund_id', 'payment_id', 'order_id', 'amount'], [], ['created_at']), $pr);
    return [
        'range' => ['from' => $from, 'to' => $to],
        'summary' => ['collected' => $collected, 'collectedCount' => array_sum(array_column($methods, 'count')), 'methods' => $methods, 'refunded' => (int)$ref['amt'], 'refundedCount' => (int)$ref['n'], 'net' => $collected - (int)$ref['amt'], 'dueCount' => (int)$due['n'], 'dueAmount' => (int)$due['amt']],
        'counts' => recon_counts(),
        'checks' => $checks,
    ];
}

// ── Xuất CSV (mở được bằng Excel: có BOM UTF-8; bảo vệ ô văn bản) ─────────
function csv_cell($v): string {
    $v = (string)$v;
    return preg_match('~\A(?:[\t\r\n]|[\s\p{Z}\x{FEFF}]*[=+@-])~u', $v) === 1 ? "'" . $v : $v;
}

function csv_date_range(): array {
    foreach (['from', 'to'] as $key) {
        if (isset($_GET[$key]) && $_GET[$key] !== '' && date_arg($key) === null) {
            fail('Ngày xuất CSV không hợp lệ.', 422, 'CSV_INVALID_RANGE');
        }
    }
    [$from, $to, $s, $e] = report_date_range();
    $utc = new DateTimeZone('UTC');
    // Tính cả hai ngày đầu/cuối, nên khoảng cách tối đa là 365 ngày.
    if ((new DateTimeImmutable($from, $utc))->diff(new DateTimeImmutable($to, $utc))->days >= 366) {
        fail('Mỗi lần xuất CSV tối đa 366 ngày, tính cả hai đầu.', 422, 'CSV_RANGE_TOO_LARGE');
    }
    return [$from, $to, $s, $e];
}

function a_export(array $admin): void {
    require_admin_actor($admin);
    $type = get_enum('type', ['orders', 'payments', 'cashflow']) ?: 'orders';
    [$from, $to, $s, $e] = csv_date_range();
    $vn = fn($c, $seconds = '') => "DATE_FORMAT(DATE_ADD($c,INTERVAL " . VN_HOURS . " HOUR),'%d/%m/%Y %H:%i$seconds')";
    if ($type === 'orders') {
        $head = ['Mã đơn', 'Thời gian (giờ VN)', 'Khách hàng', 'Email', 'SĐT nhận', 'Trạng thái đơn', 'Phương thức', 'Trạng thái thanh toán', 'Tiền hàng', 'Giảm giá', 'Phí ship', 'Tổng thanh toán', 'Mã giảm giá', 'Đơn vị vận chuyển', 'Mã vận đơn'];
        $sql = 'SELECT o.order_code,' . $vn('o.created_at') . ' AS t,u.full_name,u.email,o.recipient_phone,o.order_status,p.payment_method,p.payment_status,o.total_amount,o.discount_amount,o.shipping_fee,o.final_amount,o.coupon_code_snapshot,s.carrier_name,s.tracking_number '
            . orders_from() . ' WHERE o.created_at>=? AND o.created_at<? ORDER BY o.order_id';
        $args = [$s, $e];
        $map = fn($r) => [$r['order_code'], $r['t'], $r['full_name'], $r['email'], $r['recipient_phone'], ORDER_LABEL[$r['order_status']], PAY_LABEL[$r['payment_method']] ?? $r['payment_method'], $r['payment_status'], (int)$r['total_amount'], (int)$r['discount_amount'], (int)$r['shipping_fee'], (int)$r['final_amount'], $r['coupon_code_snapshot'], $r['carrier_name'], $r['tracking_number']];
    } elseif ($type === 'cashflow') {
        $head = ['Mã đơn', 'Mã thanh toán', 'Mã hoàn', 'Thời điểm (giờ VN)', 'Loại', 'Số tiền'];
        // Không nối nhiều lần hoàn vào một dòng thu; mỗi khoản vào đúng ngày hạch toán của nó.
        $sql = "SELECT order_code,payment_id,refund_id," . $vn('movement_at', ':%s') . " AS t,kind,amount FROM (
            SELECT o.order_code,p.payment_id,NULL AS refund_id,p.paid_at AS movement_at,'Thu' AS kind,p.amount
            FROM Payments p JOIN Orders o ON o.order_id=p.order_id
            WHERE p.payment_status='SUCCESS' AND p.paid_at>=? AND p.paid_at<?
            UNION ALL
            SELECT o.order_code,r.payment_id,r.refund_id,r.refunded_at,'Hoàn',-r.amount
            FROM Refunds r JOIN Orders o ON o.order_id=r.order_id
            WHERE r.status='SUCCESS' AND r.refunded_at>=? AND r.refunded_at<?
        ) movements ORDER BY movement_at,payment_id,refund_id";
        $args = [$s, $e, $s, $e];
        $map = fn($r) => [$r['order_code'], (int)$r['payment_id'], $r['refund_id'] === null ? '' : (int)$r['refund_id'], $r['t'], $r['kind'], (int)$r['amount']];
    } else {
        $head = ['Mã đơn', 'Mã thanh toán', 'Phương thức', 'Trạng thái', 'Số tiền', 'Mã giao dịch', 'Thời điểm thu (giờ VN)', 'Đã hoàn (thành công)', 'Giá trị đơn'];
        $sql = 'SELECT o.order_code,p.payment_id,p.payment_method,p.payment_status,p.amount,p.transaction_id,' . $vn('p.paid_at') . " AS t,(SELECT COALESCE(SUM(r.amount),0) FROM Refunds r WHERE r.payment_id=p.payment_id AND r.status='SUCCESS') AS refunded,o.final_amount FROM Payments p JOIN Orders o ON o.order_id=p.order_id WHERE p.payment_status='SUCCESS' AND p.paid_at>=? AND p.paid_at<? ORDER BY p.payment_id";
        $args = [$s, $e];
        $map = fn($r) => [$r['order_code'], $r['payment_id'], PAY_LABEL[$r['payment_method']] ?? $r['payment_method'], $r['payment_status'], (int)$r['amount'], $r['transaction_id'], $r['t'], (int)$r['refunded'], (int)$r['final_amount']];
    }

    // Nhật ký phải ghi thành công trước khi mở luồng tải dữ liệu.
    audit_log($admin, 'csv_export', 'report', $type, 'Yêu cầu xuất CSV', ['from' => $from, 'to' => $to]);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

    $pdo = db();
    $buffered = $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $rows = $f = null;
    try {
        $rows = query($sql, $args);
        $f = fopen('php://output', 'wb');
        if ($f === false) throw new RuntimeException('Không mở được luồng CSV.');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="sportzone-' . $type . '-' . $from . '_' . $to . '.csv"');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, $head, ',', '"', '');
        while (($row = $rows->fetch()) !== false) {
            // Chỉ các cột số đã ép kiểu mới bỏ qua bảo vệ, ví dụ số tiền hoàn âm.
            $cells = array_map(fn($cell) => is_int($cell) ? $cell : csv_cell($cell), $map($row));
            fputcsv($f, $cells, ',', '"', '');
        }
    } finally {
        if (is_resource($f)) fclose($f);
        if ($rows !== null) $rows->closeCursor();
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
    }
    exit;
}

// ── Danh sách yêu cầu hoàn hàng đang chờ duyệt ────────────────────────────
function a_returns(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    $rows = query("SELECT r.return_id,r.reason,r.status,r.created_at,o.order_id,o.order_code,o.final_amount,o.recipient_name,o.recipient_phone,u.full_name AS user_name,u.email,p.payment_method,p.payment_status," . COD_COLLECTION_STATUS_SQL . "
        FROM Returns r
        JOIN Orders o ON o.order_id=r.order_id
        JOIN Users u ON u.user_id=o.user_id
        LEFT JOIN Payments p ON p.payment_id=" . eff_payment_sql('o') . "
        WHERE r.status IN ('REQUESTED','RECEIVED')
        ORDER BY r.return_id")->fetchAll();
    return ['rows' => array_map(function ($r) {
        return cast($r, ['return_id', 'order_id', 'final_amount'], [], ['created_at']);
    }, $rows)];
}
