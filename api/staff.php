<?php
// API trang nhân viên SportZone. Chỉ tài khoản role STAFF hoặc ADMIN (đăng nhập qua login.php) được dùng.
// Nhân viên chỉ được: xem đơn hàng, xác nhận đơn, cập nhật vận chuyển, tra cứu kho.
// Các thao tác về tiền (xác nhận thu tiền, hoàn tiền), hủy đơn, sửa kho, tài khoản… vẫn dành cho ADMIN ở api/admin.php.
// Đọc dữ liệu: GET ?action=... — Ghi dữ liệu: POST ?action=... kèm header X-CSRF-Token.
declare(strict_types=1);
ini_set('display_errors', '0');
require __DIR__ . '/core/bootstrap.php';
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
        $u = account(false);
        out(['csrf' => $_SESSION['csrf'], 'isAdmin' => (bool)($u && $u['role'] === 'ADMIN'),
            'user' => $u ? ['id' => (int)$u['user_id'], 'email' => $u['email'], 'name' => $u['full_name'], 'role' => $u['role']] : null]);
    }

    $u = account(false);
    if (!$u) fail('Chưa đăng nhập.', 401);
    if (!in_array($u['role'], ['STAFF', 'ADMIN'], true)) fail('Khu vực chỉ dành cho nhân viên và quản trị viên.', 403);

    if ($method === 'GET') {
        if (!isset(STAFF_GET[$action])) fail('Chức năng không tồn tại.', 404);
        out(call_user_func(STAFF_GET[$action], $u));
    }
    if ($method !== 'POST') fail('Phương thức không được hỗ trợ.', 405);
    if (!isset(STAFF_POST[$action])) fail('Thao tác này chỉ quản trị viên mới được thực hiện.', 403);
    if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) fail('Phiên làm việc thay đổi. Vui lòng tải lại trang.', 403);
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > 262144) fail('Yêu cầu quá lớn.', 413);
    $data = json_decode(file_get_contents('php://input'), true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($data)) fail('Dữ liệu không hợp lệ.');
    out(call_user_func(STAFF_POST[$action], $data, $u));
} catch (Throwable $e) {
    $status = 500; $message = 'Không xử lý được yêu cầu. Kiểm tra MySQL, api/core/config.php và nhật ký PHP.'; $code = '';
    if ($e instanceof PDOException) {
        $no = (int)($e->errorInfo[1] ?? 0);
        if ($no === 1062) { $status = 409; $message = 'Giá trị bị trùng với một bản ghi khác (mã, slug, SKU…).'; }
        elseif ($no === 1451 || $no === 1452) { $status = 409; $message = 'Thao tác bị chặn vì dữ liệu còn liên kết với bản ghi khác.'; }
        elseif ($no === 4025 || $no === 3819) { $status = 422; $message = 'Giá trị vi phạm ràng buộc dữ liệu của database.'; error_log('SportZone staff: ' . $e->getMessage()); }
        else error_log('SportZone staff: ' . $e->getMessage());
    } elseif ($e instanceof RuntimeException && $e->getCode() >= 400 && $e->getCode() < 500) {
        $status = (int)$e->getCode(); $message = $e->getMessage(); if ($e instanceof ApiError) $code = $e->apiCode;
    } elseif ($e instanceof JsonException) {
        $status = 400; $message = 'Dữ liệu JSON không hợp lệ.';
    } else {
        error_log('SportZone staff: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header_remove('Content-Disposition');
    echo json_encode(['ok' => false, 'error' => $message, 'code' => $code], JSON_UNESCAPED_UNICODE);
}
