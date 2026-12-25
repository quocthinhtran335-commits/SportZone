<?php
// C13 kiểm tra giỏ khách và giỏ tài khoản trên database tạm, không gọi dịch vụ ngoài.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../api/core/bootstrap.php';
require_once __DIR__ . '/../../api/shop/loader.php';
require_once __DIR__ . '/../../api/core/realtime.php';

function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}
function rejected(array $input, string $code, string $label): void {
    try { cart_set($input); }
    catch (ApiError $e) { check($e->getCode() === 409 && $e->apiCode === $code, $label); return; }
    throw new RuntimeException("FAIL: $label");
}

$name = 'sportzone_cart_stock_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $name;
$_SESSION = ['csrf' => 'synthetic-fixture'];
try {
    $sql = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    db()->exec(preg_replace('/^(CREATE DATABASE|USE) [^\n]*\n/m', '', $sql));
    query("INSERT INTO Categories (category_id,name,slug) VALUES (9720,'Danh mục thử','fixture-c13')");
    query("INSERT INTO Products (product_id,category_id,name,slug) VALUES (9720,9720,'Giày thử','giay-fixture-c13')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,price,stock_quantity,is_active) VALUES
        (9720,9720,'C13-40','40',500000,0,1),(9721,9720,'C13-41','41',500000,1,1),
        (9722,9720,'C13-42','42',500000,5,1),(9723,9720,'C13-43','43',500000,10,1),
        (9724,9720,'C13-44','44',500000,20,1),(9725,9720,'C13-45','45',500000,20,0)");
    $add = fn(int $id, int $qty) => ['variantId' => $id, 'mode' => 'add', 'qty' => $qty];
    $set = fn(int $id, int $qty, int $expectedQty) => ['variantId' => $id, 'mode' => 'set', 'qty' => $qty, 'expectedQty' => $expectedQty];

    rejected($add(9720, 1), 'CART_STOCK_CHANGED', 'Tồn 0 không thể thêm');
    rejected($add(9725, 1), 'CART_STOCK_CHANGED', 'Size ngừng bán không thể thêm');
    foreach ([9721 => 1, 9722 => 5, 9723 => 10, 9724 => 10] as $id => $cap) {
        cart_set($add($id, $cap));
        check($_SESSION['guest_cart'][$id] === $cap, "Đặt được tới giới hạn $cap của size $id");
        rejected($add($id, 1), $cap === 10 ? 'CART_LIMIT' : 'CART_STOCK_CHANGED', "Không cộng vượt giới hạn $cap của size $id");
    }

    cart_set($set(9724, 8, 10));
    query('UPDATE Product_Variants SET stock_quantity=3 WHERE variant_id=9724');
    $items = array_column(cart_rows(null), null, 'variantId');
    check($items[9724]['qty'] === 8 && $items[9724]['stock'] === 3, 'Giỏ không tự xóa hoặc tự giảm số lượng 8 khi tồn chỉ còn 3');
    rejected($set(9724, 7, 8), 'CART_STOCK_CHANGED', 'Không gửi số lượng giảm nhưng vẫn vượt tồn');
    cart_set($set(9724, 3, 8));
    check($_SESSION['guest_cart'][9724] === 3, 'Có thể giảm thẳng từ 8 xuống 3');
    rejected($set(9724, 2, 8), 'CART_CHANGED', 'Thay đổi tồn không làm mất bảo vệ expectedQty');

    query('UPDATE Product_Variants SET stock_quantity=0 WHERE variant_id=9724');
    cart_set($set(9724, 0, 3));
    check(!isset($_SESSION['guest_cart'][9724]), 'Có thể xóa size đã hết hàng');
    query('UPDATE Categories SET is_active=0 WHERE category_id=9720');
    $items = array_column(cart_rows(null), null, 'variantId');
    check(!$items[9721]['active'] && $items[9721]['qty'] === 1, 'Danh mục ẩn: dòng giữ lại để xóa và báo ngừng bán');
    rejected($add(9721, 1), 'CART_STOCK_CHANGED', 'Không thêm từ danh mục ẩn');

    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (9720,'c13@example.com','synthetic-fixture','Khách thử','CUSTOMER','ACTIVE',UTC_TIMESTAMP())");
    query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9720,9722,5)');
    query('UPDATE Products SET category_id=NULL WHERE product_id=9720');
    $sid = bin2hex(random_bytes(32));
    query('INSERT INTO User_Sessions (user_id,token_hash,ip,user_agent,created_at,last_seen_at) VALUES (?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())',
        [9720, hash('sha256', $sid), '127.0.0.1', 'SportZone-C13']);
    $_SESSION = ['csrf' => 'synthetic-fixture', 'uid' => 9720, 'auth_stamp' => hash('sha256', 'synthetic-fixture'), 'sid' => $sid, 'sid_seen' => time()];
    $items = array_column(cart_rows(['user_id' => 9720]), null, 'variantId');
    check(isset($items[9722]) && !$items[9722]['active'], 'Dòng của khách đăng nhập vẫn hiện khi sản phẩm đã mất danh mục');
    rejected($set(9722, 0, 4), 'CART_CHANGED', 'Xóa vẫn yêu cầu expectedQty đúng');
    cart_set($set(9722, 0, 5));
    check(one('SELECT quantity FROM Cart_Items WHERE user_id=9720 AND variant_id=9722') === null, 'Có thể xóa dòng ngừng bán trong giỏ đã đăng nhập');
} finally {
    $server->exec("DROP DATABASE `$name`");
}
