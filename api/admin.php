<?php
// API trang quản trị SportZone. Chỉ tài khoản role ADMIN (đăng nhập qua api/index.php?action=login, giao diện admin/admin-login.html) được dùng.
// Đọc dữ liệu: GET ?action=... — Ghi dữ liệu: POST ?action=... kèm header X-CSRF-Token.
declare(strict_types=1);
ini_set('display_errors', '0');
require __DIR__ . '/core/bootstrap.php';
require __DIR__ . '/core/panel-api.php';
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
    'orders' => 'a_orders', 'order' => 'a_order', 'returns' => 'a_returns', 'shipments' => 'a_shipments', 'reconcile' => 'a_reconcile',
    'inventory' => 'a_inventory', 'inventory_history' => 'a_inventory_history',
    'users' => 'a_users', 'user' => 'a_user', 'contacts' => 'a_contacts', 'chats' => 'a_chats', 'chat' => 'a_chat',
    'audit_logs' => 'a_audit_logs',
];
const ADMIN_POST = [
    'category_save' => 'a_category_save', 'category_delete' => 'a_category_delete', 'brand_save' => 'a_brand_save', 'brand_delete' => 'a_brand_delete',
    'product_save' => 'a_product_save', 'product_status' => 'a_product_status', 'image_upload' => 'a_image_upload',
    'coupon_save' => 'a_coupon_save', 'coupon_toggle' => 'a_coupon_toggle', 'coupon_delete' => 'a_coupon_delete',
    'order_confirm' => 'a_order_confirm', 'order_cancel' => 'a_order_cancel', 'pay_confirm' => 'a_pay_confirm', 'pay_reject' => 'a_pay_reject', 'payos_reconcile' => 'a_payos_reconcile', 'payos_resolve_review' => 'a_payos_resolve_review',
    'refund_create' => 'a_refund_create', 'refund_update' => 'a_refund_update', 'return_receive' => 'a_return_receive', 'return_approve' => 'a_return_approve', 'return_reject' => 'a_return_reject', 'ship_update' => 'a_ship_update',
    'stock_adjust' => 'a_stock_adjust', 'user_update' => 'a_user_update', 'user_reset_password' => 'a_user_reset_password',
];

try {
    $action = $_GET['action'] ?? 'me';
    if (!is_string($action)) fail('Chức năng không tồn tại.', 404);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($action === 'me' && $method === 'GET') {
        panel_me_response();
    }

    $admin = admin(); // 401 nếu chưa đăng nhập, 403 nếu không phải ADMIN

    if ($method === 'GET') {
        if ($action === 'export') {
            header('Allow: POST');
            fail('Xuất CSV chỉ hỗ trợ POST.', 405);
        }
        if (!isset(ADMIN_GET[$action])) fail('Chức năng không tồn tại.', 404);
        out(call_user_func(ADMIN_GET[$action], $admin));
    }
    if ($method !== 'POST') fail('Phương thức không được hỗ trợ.', 405);
    if ($action !== 'export' && !isset(ADMIN_POST[$action])) fail('Chức năng không tồn tại.', 404);
    if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) fail('Phiên làm việc thay đổi. Vui lòng tải lại trang.', 403, 'CSRF_INVALID');
    if ($action === 'export') {
        // Áp dụng sau khi kiểm tra vai trò và CSRF; giữ truy vấn và audit trong a_export().
        throttle('admin-csv-export', (string)$admin['user_id'], 10, 15);
        a_export($admin);
    }
    $data = [];
    if ($action === 'image_upload') {
        // PHP parses multipart before this script. The web server must cap the entire upload.
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 6 * 1024 * 1024) fail('Ảnh tối đa 5 MB.', 413);
    } else {
        $data = read_json_body(256 * 1024);
    }
    out(call_user_func(ADMIN_POST[$action], $data, $admin));
} catch (Throwable $e) {
    panel_json_error($e, 'SportZone admin');
}
