<?php
// Kiểm thử giá danh mục trên database tạm. Không gọi cổng thanh toán hay sửa DB vận hành.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../../api/core/bootstrap.php';
require_once __DIR__ . '/../../api/shop/loader.php';

function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}
function fixture_product(): array {
    foreach (state()['products'] as $p) {
        if ($p['id'] === 'giay-fixture-gia') return $p;
    }
    throw new RuntimeException('Sản phẩm thử không có trong danh mục.');
}
function price_pair(array $p): array {
    return [$p['price'], $p['originalPrice']];
}

$name = 'sportzone_catalog_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $name;
$_SESSION = ['csrf' => 'synthetic-fixture'];
try {
    $sql = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    db()->exec(preg_replace('/^(CREATE DATABASE|USE) [^\n]*\n/m', '', $sql));
    query("INSERT INTO Categories (category_id,name,slug) VALUES (9910,'Danh mục thử','fixture-gia')");
    query("INSERT INTO Products (product_id,category_id,name,slug) VALUES (9910,9910,'Giày thử giá','giay-fixture-gia')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,price,compare_at_price,stock_quantity,is_active) VALUES
        (9911,9910,'PRICE-41','41',700000,900000,3,1),
        (9912,9910,'PRICE-42','42',500000,600000,2,1),
        (9913,9910,'PRICE-43','43',500000,650000,1,1),
        (9914,9910,'PRICE-44','44',350000,400000,0,1),
        (9915,9910,'PRICE-45','45',100000,200000,5,0)");

    $p = fixture_product();
    check(price_pair($p) === [500000,600000] && $p['offerVariantId'] === 9912, 'Lấy cả cặp từ size 42, không ghép 500.000 với 900.000 của size 41');
    check($p['sizes'] === ['41','42','43','44'] && $p['stock'] === 6, 'Giữ size đang mở bán kể cả hết hàng; không tính size ẩn');
    check(price_pair($p['variants'][0]) === [700000,900000] && price_pair($p['variants'][2]) === [500000,650000],
        'Không đổi giá hoặc thứ tự chọn size ở trang chi tiết');

    query('UPDATE Product_Variants SET stock_quantity=0 WHERE variant_id=9912');
    $p = fixture_product();
    check(price_pair($p) === [500000,650000] && $p['offerVariantId'] === 9913, 'Nếu size có ID nhỏ nhất hết hàng, chọn size đồng giá kế tiếp');

    query('UPDATE Product_Variants SET stock_quantity=0 WHERE variant_id=9913');
    $p = fixture_product();
    check(price_pair($p) === [700000,900000] && $p['offerVariantId'] === 9911, 'Nếu mọi size giá 500.000 hết hàng, chọn size còn bán 700.000');

    query('UPDATE Product_Variants SET compare_at_price=NULL WHERE variant_id=9911');
    check(price_pair(fixture_product()) === [700000,0], 'Không mượn giá cũ của size khác nếu size đang bán không giảm');

    query('UPDATE Product_Variants SET stock_quantity=0 WHERE variant_id=9911');
    $soldOut = fixture_product();
    check($soldOut['stock'] === 0 && price_pair($soldOut) === [350000,400000] && $soldOut['offerVariantId'] === 9914,
        'Hết tất cả size vẫn có giá tham khảo từ một size đang mở bán, không tính size ẩn');
} finally {
    $server->exec("DROP DATABASE `$name`");
}
