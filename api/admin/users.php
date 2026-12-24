<?php
// Chức năng 15 — Tài khoản người dùng. Không bao giờ trả password_hash ra ngoài.
// Khóa tài khoản có hiệu lực ngay: account() trong bootstrap.php hủy phiên của tài khoản không ACTIVE.

function a_users(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    [$page, $size, $offset] = page_args(20);
    $where = ['1=1']; $args = [];
    if (($q = get_str('q')) !== '') { $where[] = '(u.email LIKE ? OR u.full_name LIKE ? OR u.phone LIKE ?)'; array_push($args, like($q), like($q), like($q)); }
    if (($r = get_enum('role', ['CUSTOMER', 'STAFF', 'ADMIN'])) !== '') { $where[] = 'u.role=?'; $args[] = $r; }
    if (($s = get_enum('status', ['ACTIVE', 'BANNED'])) !== '') { $where[] = 'u.status=?'; $args[] = $s; }
    $w = implode(' AND ', $where);
    $total = (int)one("SELECT COUNT(*) n FROM Users u WHERE $w", $args)['n'];
    $rows = query("SELECT u.user_id,u.email,u.full_name,u.phone,u.role,u.status,u.email_verified_at,u.created_at,
        (SELECT COUNT(*) FROM Orders o WHERE o.user_id=u.user_id) AS order_count,
        (SELECT COALESCE(SUM(o.final_amount),0) FROM Orders o WHERE o.user_id=u.user_id AND o.order_status='DELIVERED') AS delivered_total,
        (SELECT MAX(o.created_at) FROM Orders o WHERE o.user_id=u.user_id) AS last_order_at
        FROM Users u WHERE $w ORDER BY u.user_id DESC LIMIT $size OFFSET $offset", $args)->fetchAll();
    $rows = array_map(fn($r) => cast($r, ['user_id', 'order_count', 'delivered_total'], [], ['email_verified_at', 'created_at', 'last_order_at']), $rows);
    $s = one("SELECT COUNT(*) AS total, COALESCE(SUM(status='ACTIVE'),0) AS active, COALESCE(SUM(status='BANNED'),0) AS banned, COALESCE(SUM(role='ADMIN'),0) AS admins FROM Users");
    $out = paged($rows, $total, $page, $size);
    $out['summary'] = array_map('intval', $s);
    return $out;
}

function a_user(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    $id = get_int('id', 0, 0, 2147483647);
    $u = one('SELECT user_id,email,full_name,phone,role,status,email_verified_at,created_at,updated_at FROM Users WHERE user_id=?', [$id]);
    if (!$u) fail('Không tìm thấy tài khoản.', 404);
    $addr = query('SELECT address_id,recipient_name,recipient_phone,province_city,ward_commune,address_line,is_default FROM User_Addresses WHERE user_id=? ORDER BY is_default DESC,address_id', [$id])->fetchAll();
    $orders = query('SELECT order_code,order_status,final_amount,created_at FROM Orders WHERE user_id=? ORDER BY order_id DESC LIMIT 10', [$id])->fetchAll();
    $stats = one("SELECT COUNT(*) AS orders, COALESCE(SUM(order_status='DELIVERED'),0) AS delivered, COALESCE(SUM(order_status='CANCELLED'),0) AS cancelled, COALESCE(SUM(CASE WHEN order_status='DELIVERED' THEN final_amount ELSE 0 END),0) AS delivered_total FROM Orders WHERE user_id=?", [$id]);
    return [
        'user' => cast($u, ['user_id'], [], ['email_verified_at', 'created_at', 'updated_at']),
        'addresses' => array_map(fn($a) => cast($a, ['address_id'], ['is_default']), $addr),
        'orders' => array_map(fn($o) => cast($o, ['final_amount'], [], ['created_at']), $orders),
        'stats' => array_map('intval', $stats),
    ];
}

// Role/status mutations and password resets must serialize on the same active
// admin set. Check the actor again after waiting for any concurrent change.
function lock_active_admin_ids(array $admin): array {
    $ids = array_map('intval', query("SELECT user_id FROM Users
        WHERE role='ADMIN' AND status='ACTIVE' ORDER BY user_id FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN));
    if (!in_array((int)$admin['user_id'], $ids, true)) {
        fail('Quyền quản trị đã thay đổi. Vui lòng đăng nhập lại.', 403, 'ADMIN_ACCESS_CHANGED');
    }
    return $ids;
}

function a_user_update(array $d, array $admin): array {
    require_admin_actor($admin);
    $id = num_in($d, 'id', 1, 2147483647, 'Tài khoản');
    $role = isset($d['role']) ? enum_in($d, 'role', ['CUSTOMER', 'STAFF', 'ADMIN'], 'Vai trò') : null;
    $status = isset($d['status']) ? enum_in($d, 'status', ['ACTIVE', 'BANNED'], 'Trạng thái') : null;
    if ($role === null && $status === null) fail('Không có thay đổi nào.');
    if ($id === (int)$admin['user_id']) fail('Bạn không thể đổi vai trò hoặc khóa chính tài khoản đang đăng nhập.', 403);
    tx(function () use ($id, $role, $status, $admin) {
        // Khóa toàn bộ quản trị viên đang hoạt động để kiểm tra "còn ít nhất một admin" an toàn khi chạy song song.
        $activeAdminIds = lock_active_admin_ids($admin);
        $u = one('SELECT user_id,role,status,email_verified_at FROM Users WHERE user_id=? FOR UPDATE', [$id]);
        if (!$u) fail('Không tìm thấy tài khoản.', 404);
        $newRole = $role ?? $u['role']; $newStatus = $status ?? $u['status'];
        $roleChanged = $newRole !== $u['role'];
        if ($roleChanged && in_array($newRole, ['STAFF', 'ADMIN'], true) && $u['email_verified_at'] === null) {
            fail('Cần xác thực email trước khi cấp quyền nội bộ.', 409, 'EMAIL_UNVERIFIED');
        }
        if (in_array($id, $activeAdminIds, true) && ($newRole !== 'ADMIN' || $newStatus !== 'ACTIVE')) {
            if (count($activeAdminIds) <= 1) fail('Phải còn ít nhất một quản trị viên đang hoạt động.', 409);
        }
        query('UPDATE Users SET role=?,status=? WHERE user_id=?', [$newRole, $newStatus, $id]);
        if ($roleChanged || $newStatus === 'BANNED') {
            user_revoke_auth_state($id);
            revoke_email_verification_tokens($id);
        }
        audit_log($admin, 'user_update', 'user', (string)$id, 'Cập nhật tài khoản #' . $id . ' (' . $u['role'] . '/' . $u['status'] . ' -> ' . $newRole . '/' . $newStatus . ')', [
            'user_id' => $id,
            'old_role' => $u['role'],
            'new_role' => $newRole,
            'old_status' => $u['status'],
            'new_status' => $newStatus,
        ]);
    });
    return a_user_for($id, $admin);
}
function a_user_for(int $id, ?array $admin = null): array { $_GET['id'] = (string)$id; return a_user($admin); }

function a_user_reset_password(array $d, array $admin): array {
    require_admin_actor($admin);
    $id = num_in($d, 'id', 1, 2147483647, 'Tài khoản');
    if ($id === (int)$admin['user_id']) fail('Hãy đặt lại mật khẩu của chính bạn bằng tools/account.php (CLI) để tránh bị khóa ngoài hệ thống.', 403);
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $pw = '';
    for ($i = 0; $i < 12; $i++) $pw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    tx(function () use ($id, $pw, $admin) {
        lock_active_admin_ids($admin);
        $u = one('SELECT user_id FROM Users WHERE user_id=? FOR UPDATE', [$id]);
        if (!$u) fail('Không tìm thấy tài khoản.', 404);
        query('UPDATE Users SET password_hash=? WHERE user_id=?', [password_hash($pw, PASSWORD_DEFAULT), $id]);
        user_revoke_auth_state($id);
        audit_log($admin, 'user_reset_password', 'user', (string)$id, 'Đặt lại mật khẩu cho tài khoản #' . $id, [
            'user_id' => $id,
            'session_revoked' => true,
            'reset_tokens_revoked' => true,
        ]);
    });
    // Ngoài auth_stamp (gắn với hash mật khẩu), xoá luôn phiên đang hoạt động của tài khoản.
    return ['password' => $pw];
}

function a_contacts(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    $rows = query('SELECT contact_id,full_name,email,message,created_at FROM Contact_Messages ORDER BY contact_id DESC LIMIT 200')->fetchAll();
    return ['rows' => array_map(fn($r) => cast($r, ['contact_id'], [], ['created_at']), $rows)];
}
