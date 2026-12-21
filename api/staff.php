<?php
// API trang nhân viên SportZone. Chỉ tài khoản role STAFF hoặc ADMIN (đăng nhập qua login.php) được dùng.
// Nhân viên chỉ được: xem đơn hàng, xác nhận đơn, cập nhật vận chuyển, tra cứu kho.
// Các thao tác về tiền (xác nhận thu tiền, hoàn tiền), hủy đơn, sửa kho, tài khoản… vẫn dành cho ADMIN ở api/admin.php.
// Đọc dữ liệu: GET ?action=... — Ghi dữ liệu: POST ?action=... kèm header X-CSRF-Token.
declare(strict_types=1);
ini_set('display_errors', '0');
require __DIR__ . '/core/bootstrap.php';
require __DIR__ . '/core/panel-api.php';
apply_security_headers(true);
header('Content-Type: application/json; charset=utf-8');
start_app_session();
foreach (['lib', 'catalog', 'orders-read', 'orders-actions', 'inventory', 'stats'] as $module) require __DIR__ . '/admin/' . $module . '.php';

const STAFF_GET = [
    'badges' => 'a_badges', 'meta' => 'a_meta',
    'orders' => 'a_orders', 'order' => 'a_order', 'shipments' => 'a_shipments',
    'inventory' => 'a_inventory', 'inventory_history' => 'a_inventory_history',
];
const STAFF_POST = [
    'order_confirm' => 'a_order_confirm', 'ship_update' => 'a_ship_update',
];

try {
    $action = $_GET['action'] ?? 'me';
    if (!is_string($action)) fail('Chức năng không tồn tại.', 404);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($action === 'me' && $method === 'GET') {
        panel_me_response();
    }

    $u = account();
    if (!in_array($u['role'], ['STAFF', 'ADMIN'], true)) fail('Khu vực chỉ dành cho nhân viên và quản trị viên.', 403);

    if ($method === 'GET') {
        if (!isset(STAFF_GET[$action])) fail('Chức năng không tồn tại.', 404);
        out(call_user_func(STAFF_GET[$action], $u));
    }
    if ($method !== 'POST') fail('Phương thức không được hỗ trợ.', 405);
    if (!isset(STAFF_POST[$action])) fail('Thao tác này chỉ quản trị viên mới được thực hiện.', 403);
    if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) fail('Phiên làm việc thay đổi. Vui lòng tải lại trang.', 403, 'CSRF_INVALID');
    $data = read_json_body(256 * 1024);
    out(call_user_func(STAFF_POST[$action], $data, $u));
} catch (Throwable $e) {
    panel_json_error($e, 'SportZone staff');
}
