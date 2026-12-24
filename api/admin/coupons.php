<?php
// Chức năng 13 — Mã giảm giá. Quy tắc backend mục B: khóa dòng Coupons khi sửa; không xóa mã đã có đơn.

const COUPON_TYPES = ['PERCENT', 'FIXED', 'FREE_SHIPPING'];

function coupon_state(array $c, int $used): string {
    $now = time();
    if (!$c['is_active']) return 'DISABLED';
    if (strtotime($c['expiry_date'] . ' UTC') <= $now) return 'EXPIRED';
    if (strtotime($c['starts_at'] . ' UTC') > $now) return 'SCHEDULED';
    if ($c['usage_limit'] !== null && $used >= (int)$c['usage_limit']) return 'EXHAUSTED';
    return 'ACTIVE';
}

function a_coupons(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    $rows = query("SELECT c.*,
        (SELECT COUNT(*) FROM Coupon_Usage u WHERE u.coupon_id=c.coupon_id AND u.status IN ('RESERVED','USED')) AS used_count,
        (SELECT COUNT(*) FROM Coupon_Usage u WHERE u.coupon_id=c.coupon_id AND u.status='RESERVED') AS reserved_count,
        (SELECT COUNT(*) FROM Orders o WHERE o.coupon_id=c.coupon_id) AS order_count,
        (SELECT COALESCE(SUM(o.discount_amount),0) FROM Orders o WHERE o.coupon_id=c.coupon_id AND o.order_status NOT IN ('CANCELLED','RETURNED')) AS discount_total
        FROM Coupons c ORDER BY c.coupon_id DESC")->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $state = coupon_state($r, (int)$r['used_count']);
        $r = cast($r, ['coupon_id', 'min_order_value', 'max_discount_amount', 'usage_limit', 'per_user_limit', 'used_count', 'reserved_count', 'order_count', 'discount_total'], ['is_active'], ['starts_at', 'expiry_date', 'created_at']);
        $r['discount_value'] = (float)$r['discount_value'];
        $r['state'] = $state;
        $out[] = $r;
    }
    return ['rows' => $out];
}

function a_coupon_usage(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    $id = get_int('id', 0, 0, 2147483647);
    if (!one('SELECT coupon_id FROM Coupons WHERE coupon_id=?', [$id])) fail('Không tìm thấy mã giảm giá.', 404);
    $rows = query('SELECT u.usage_id,u.status,u.created_at,o.order_code,o.order_status,o.discount_amount,us.email,us.full_name
        FROM Coupon_Usage u JOIN Orders o ON o.order_id=u.order_id JOIN Users us ON us.user_id=u.user_id
        WHERE u.coupon_id=? ORDER BY u.usage_id DESC LIMIT 50', [$id])->fetchAll();
    return ['rows' => array_map(fn($r) => cast($r, ['usage_id', 'discount_amount'], [], ['created_at']), $rows)];
}

function a_coupon_save(array $d, array $admin): array {
    require_admin_actor($admin);
    $id = num_opt($d, 'id', 1, 2147483647);
    $code = strtoupper(str_in($d, 'code', 50, 3, 'Mã giảm giá'));
    if (!preg_match('/^[A-Z0-9_-]{3,50}$/', $code)) fail('Mã chỉ gồm chữ không dấu, số, dấu gạch ngang hoặc gạch dưới (3–50 ký tự).');
    $type = enum_in($d, 'discountType', COUPON_TYPES, 'Loại giảm giá');
    if ($type === 'FREE_SHIPPING') { $value = 0.0; }
    else {
        $raw = $d['discountValue'] ?? null;
        if (!is_numeric($raw) || !is_finite((float)$raw)) fail('Nhập giá trị giảm.');
        $n = (float)$raw;
        $value = $type === 'FIXED' ? $n : round($n, 2);
        if ($value <= 0) fail('Giá trị giảm phải lớn hơn 0.');
        if ($type === 'PERCENT' && $value > 100) fail('Giảm theo phần trăm tối đa 100%.');
        if ($type === 'FIXED' && ($n > PAYMENT_MAX_VND || floor($n) !== $n)) {
            fail('Giảm số tiền cố định phải là số nguyên VND, tối đa ' . money_vn(PAYMENT_MAX_VND) . '.');
        }
    }
    $min = num_opt($d, 'minOrderValue', 0, PAYMENT_MAX_VND, 'Đơn tối thiểu') ?? 0;
    $max = $type === 'FREE_SHIPPING' ? null : num_opt($d, 'maxDiscountAmount', 1, PAYMENT_MAX_VND, 'Giảm tối đa');
    $limit = num_opt($d, 'usageLimit', 1, 100000000, 'Tổng lượt dùng');
    $per = num_in($d, 'perUserLimit', 1, 100000, 'Lượt dùng mỗi tài khoản');
    $start = local_to_utc(str_opt($d, 'startsAt', 20, 'Bắt đầu'), 'Bắt đầu');
    $end = local_to_utc(str_opt($d, 'expiryDate', 20, 'Kết thúc'), 'Kết thúc');
    if (!$start || !$end) fail('Chọn thời gian bắt đầu và kết thúc.');
    if ($end <= $start) fail('Thời gian kết thúc phải sau thời gian bắt đầu.');
    $active = bool_in($d, 'isActive', true);
    $actor = $admin;

    $newId = tx(function () use ($id, $code, $type, $value, $min, $max, $limit, $per, $start, $end, $active, $actor) {
        if ($id) {
            $cur = one('SELECT * FROM Coupons WHERE coupon_id=? FOR UPDATE', [$id]);
            if (!$cur) fail('Không tìm thấy mã giảm giá.', 404);
            if ($cur['code'] !== $code && one('SELECT 1 AS x FROM Orders WHERE coupon_id=? LIMIT 1', [$id]))
                fail('Mã này đã được dùng trong đơn hàng nên không đổi tên mã được. Hãy tắt mã và tạo mã mới.');
        }
        if (one('SELECT coupon_id FROM Coupons WHERE code=? AND coupon_id<>?', [$code, $id ?? 0])) fail('Mã "' . $code . '" đã tồn tại.', 409);
        $args = [$code, $type, $value, $min, $max, $limit, $per, $start, $end, (int)$active];
        if ($id) {
            query('UPDATE Coupons SET code=?,discount_type=?,discount_value=?,min_order_value=?,max_discount_amount=?,usage_limit=?,per_user_limit=?,starts_at=?,expiry_date=?,is_active=? WHERE coupon_id=?', [...$args, $id]);
            $savedId = $id;
        } else {
            query('INSERT INTO Coupons (code,discount_type,discount_value,min_order_value,max_discount_amount,usage_limit,per_user_limit,starts_at,expiry_date,is_active) VALUES (?,?,?,?,?,?,?,?,?,?)', $args);
            $savedId = (int)db()->lastInsertId();
        }
        audit_log($actor, 'coupon_save', 'coupon', (string)$savedId, ($id ? 'Cập nhật' : 'Tạo') . ' mã giảm giá: ' . $code, [
            'coupon_id' => $savedId,
            'is_new' => !$id,
            'code' => $code,
            'discount_type' => $type,
            'discount_value' => $value,
            'is_active' => $active,
        ]);
        return $savedId;
    });
    return ['id' => $newId];
}

function a_coupon_toggle(array $d, array $admin): array {
    require_admin_actor($admin);
    $id = num_in($d, 'id', 1, 2147483647, 'Mã giảm giá');
    $active = bool_in($d, 'isActive');
    $actor = $admin;
    tx(function () use ($id, $active, $actor) {
        $cur = one('SELECT coupon_id,code FROM Coupons WHERE coupon_id=? FOR UPDATE', [$id]);
        if (!$cur) fail('Không tìm thấy mã giảm giá.', 404);
        query('UPDATE Coupons SET is_active=? WHERE coupon_id=?', [(int)$active, $id]);
        audit_log($actor, 'coupon_toggle', 'coupon', (string)$id, ($active ? 'Bật' : 'Tắt') . ' mã giảm giá: ' . $cur['code'], [
            'coupon_id' => $id,
            'code' => $cur['code'],
            'is_active' => $active,
        ]);
    });
    return ['id' => $id, 'isActive' => $active];
}

function a_coupon_delete(array $d, array $admin): array {
    require_admin_actor($admin);
    $id = num_in($d, 'id', 1, 2147483647, 'Mã giảm giá');
    $actor = $admin;
    tx(function () use ($id, $actor) {
        $cur = one('SELECT coupon_id,code FROM Coupons WHERE coupon_id=? FOR UPDATE', [$id]);
        if (!$cur) fail('Không tìm thấy mã giảm giá.', 404);
        if (one('SELECT 1 AS x FROM Orders WHERE coupon_id=? LIMIT 1', [$id]) || one('SELECT 1 AS x FROM Coupon_Usage WHERE coupon_id=? LIMIT 1', [$id]))
            fail('Mã đã có đơn hàng sử dụng nên không thể xóa. Hãy tắt mã thay vì xóa.', 409);
        query('DELETE FROM Coupons WHERE coupon_id=?', [$id]);
        audit_log($actor, 'coupon_delete', 'coupon', (string)$id, 'Xóa mã giảm giá: ' . $cur['code'], [
            'coupon_id' => $id,
            'code' => $cur['code'],
        ]);
    });
    return ['deleted' => true];
}
