<?php
// API trang quản trị SportZone. Chỉ tài khoản role ADMIN (đăng nhập qua api/index.php?action=login, giao diện admin/admin-login.html) được dùng.
// Đọc dữ liệu: GET ?action=... — Ghi dữ liệu: POST ?action=... kèm header X-CSRF-Token.
declare(strict_types=1);
ini_set('display_errors', '0');
require __DIR__ . '/core/bootstrap.php';
apply_security_headers(true);
header('Content-Type: application/json; charset=utf-8');
start_app_session();
require_once __DIR__ . '/payments/qr-payment.php';
require_once __DIR__ . '/core/realtime.php';
foreach (['lib', 'catalog', 'coupons', 'orders-read', 'orders-actions', 'inventory', 'users', 'stats', 'chats'] as $module) require __DIR__ . '/admin/' . $module . '.php';

const ADMIN_GET = [
    'stats' => 'a_stats', 'badges' => 'a_badges', 'meta' => 'a_meta',
    'categories' => 'a_categories', 'brands' => 'a_brands', 'products' => 'a_products', 'product' => 'a_product',
    'coupons' => 'a_coupons', 'coupon_usage' => 'a_coupon_usage',
    'orders' => 'a_orders', 'order' => 'a_order', 'returns' => 'a_returns', 'shipments' => 'a_shipments', 'reconcile' => 'a_reconcile', 'export' => 'a_export',
    'inventory' => 'a_inventory', 'inventory_history' => 'a_inventory_history',
    'users' => 'a_users', 'user' => 'a_user', 'contacts' => 'a_contacts', 'chats' => 'a_chats', 'chat' => 'a_chat',
    'audit_logs' => 'a_audit_logs',
];
const ADMIN_POST = [
    'category_save' => 'a_category_save', 'category_delete' => 'a_category_delete', 'brand_save' => 'a_brand_save', 'brand_delete' => 'a_brand_delete',
    'product_save' => 'a_product_save', 'product_status' => 'a_product_status', 'image_upload' => 'a_image_upload',
    'coupon_save' => 'a_coupon_save', 'coupon_toggle' => 'a_coupon_toggle', 'coupon_delete' => 'a_coupon_delete',
    'order_confirm' => 'a_order_confirm', 'order_cancel' => 'a_order_cancel', 'pay_confirm' => 'a_pay_confirm', 'pay_reject' => 'a_pay_reject', 'payos_reconcile' => 'a_payos_reconcile',
    'refund_create' => 'a_refund_create', 'refund_update' => 'a_refund_update', 'return_receive' => 'a_return_receive', 'return_approve' => 'a_return_approve', 'return_reject' => 'a_return_reject', 'ship_update' => 'a_ship_update',
    'stock_adjust' => 'a_stock_adjust', 'user_update' => 'a_user_update', 'user_reset_password' => 'a_user_reset_password',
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

    $admin = admin(); // 401 nếu chưa đăng nhập, 403 nếu không phải ADMIN

    if ($method === 'GET') {
        if (!isset(ADMIN_GET[$action])) fail('Chức năng không tồn tại.', 404);
        out(call_user_func(ADMIN_GET[$action]));
    }
    if ($method !== 'POST') fail('Phương thức không được hỗ trợ.', 405);
    if (!isset(ADMIN_POST[$action])) fail('Chức năng không tồn tại.', 404);
    if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) fail('Phiên làm việc thay đổi. Vui lòng tải lại trang.', 403);
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    $data = [];
    if ($action === 'image_upload') {
        if ($length > 6 * 1024 * 1024) fail('Ảnh tối đa 5 MB.', 413);
    } else {
        if ($length > 262144) fail('Yêu cầu quá lớn.', 413);
        $data = json_decode(file_get_contents('php://input'), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data)) fail('Dữ liệu không hợp lệ.');
    }
    out(call_user_func(ADMIN_POST[$action], $data, $admin));
} catch (Throwable $e) {
    $status = 500; $message = 'Không xử lý được yêu cầu. Kiểm tra MySQL, api/core/config.php và nhật ký PHP.'; $code = '';
    if ($e instanceof PDOException) {
        $no = (int)($e->errorInfo[1] ?? 0);
        if ($no === 1062) { $status = 409; $message = 'Giá trị bị trùng với một bản ghi khác (mã, slug, SKU…).'; }
        elseif ($no === 1451 || $no === 1452) { $status = 409; $message = 'Thao tác bị chặn vì dữ liệu còn liên kết với bản ghi khác.'; }
        elseif ($no === 4025 || $no === 3819) { $status = 422; $message = 'Giá trị vi phạm ràng buộc dữ liệu của database.'; error_log('SportZone admin: ' . $e->getMessage()); }
        else error_log('SportZone admin: ' . $e->getMessage());
    } elseif ($e instanceof RuntimeException && $e->getCode() >= 400 && $e->getCode() < 500) {
        $status = (int)$e->getCode(); $message = $e->getMessage(); if ($e instanceof ApiError) $code = $e->apiCode;
    } elseif ($e instanceof JsonException) {
        $status = 400; $message = 'Dữ liệu JSON không hợp lệ.';
    } else {
        error_log('SportZone admin: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header_remove('Content-Disposition');
    echo json_encode(['ok' => false, 'error' => $message, 'code' => $code], JSON_UNESCAPED_UNICODE);
}
