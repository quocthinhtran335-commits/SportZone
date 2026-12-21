<?php
// Variant identity regression; isolated fixtures, no payments or external services.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
foreach (['core/bootstrap', 'core/realtime', 'shop', 'admin/lib', 'admin/catalog'] as $module) {
    require_once __DIR__ . '/../../api/' . $module . '.php';
}

function expect_a(bool $result, string $description): void {
    if (!$result) throw new RuntimeException($description);
}
function reject_a(callable $action, string $code = '', int $status = 409): void {
    try {
        $action();
    } catch (ApiError $e) {
        expect_a($e->getCode() === $status && ($code === '' || $e->apiCode === $code),
            'Unexpected rejection: ' . $e->getCode() . ' / ' . $e->apiCode . ' / ' . $e->getMessage());
        return;
    }
    throw new RuntimeException('Unexpected success');
}
function save_a(array $variants): array {
    return a_product_save(['id' => 9810, 'name' => 'Giày thử A', 'slug' => 'variant-identity-test',
        'categoryId' => 9810, 'targetGroup' => 'UNISEX', 'status' => 'ACTIVE',
        'variants' => $variants], ['user_id' => 9811, 'role' => 'ADMIN']);
}
function customer_a(): array {
    $_SESSION = ['uid' => 9810, 'auth_stamp' => hash('sha256', 'fixture'), 'coupon' => '', 'csrf' => 'test'];
    session_issue(['user_id' => 9810]);
    return ['user_id' => 9810];
}

$dbName = 'sportzone_variant_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $dbName;
try {
    db()->exec(preg_replace('/^(CREATE DATABASE|USE) [^\n]*\n/m', '', file_get_contents(__DIR__ . '/../../database/01_install_new.sql')));
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (9810,'variant-buyer@example.test','fixture','Khách thử','CUSTOMER','ACTIVE',UTC_TIMESTAMP()),
        (9811,'variant-admin@example.test','fixture','Admin thử','ADMIN','ACTIVE',UTC_TIMESTAMP())");
    query("INSERT INTO Categories (category_id,name,slug) VALUES (9810,'Giày thử','variant-a')");
    query("INSERT INTO Products (product_id,category_id,name,slug) VALUES
        (9810,9810,'Giày thử A','variant-identity-test'), (9811,9810,'Giày thử khác','variant-other')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,color,price,stock_quantity) VALUES
        (9810,9810,'FIXTURE-A-42','42','Đỏ',400000,8),
        (9811,9811,'FIXTURE-OTHER','44','Xanh',400000,8)");
    $old = ['id' => 9810, 'sku' => 'FIXTURE-A-42', 'size' => '42', 'color' => 'Đỏ', 'price' => 400000];
    $selected = array_values(array_filter(catalog(), static fn(array $p): bool => $p['id'] === 'variant-identity-test'))[0]['variants'][0];
    $add = ['variantId' => $selected['variantId'], 'qty' => 1, 'mode' => 'add'];
    // Both buttons send the same cart add; Buy Now redirects only after success.
    $_SESSION = ['csrf' => 'test', 'guest_cart' => []];
    cart_set($add);
    $guest = $_SESSION;
    $customer = customer_a();
    cart_set($add);
    $customerSession = $_SESSION;

    expect_a(!one('SELECT 1 FROM Order_Items WHERE variant_id=?', [9810]), 'Fixture unexpectedly ordered');
    foreach (['size' => '44', 'color' => 'Xanh', 'sku' => 'FIXTURE-A-NEW'] as $field => $value) {
        $proposed = array_replace($old, [$field => $value]);
        reject_a(static fn() => save_a([$proposed]), 'VARIANT_IDENTITY_LOCKED');
        expect_a(one('SELECT sku,size,color FROM Product_Variants WHERE variant_id=?', [9810])
            === ['sku' => $old['sku'], 'size' => $old['size'], 'color' => $old['color']], 'Saved identity changed');
        echo "PASS: rejects $field change before the variant has any order\n";
    }

    $detail = save_a([array_replace($old, ['price' => 410000, 'compareAtPrice' => 450000, 'weightGrams' => 725])]);
    $updated = $detail['variants'][0];
    expect_a($updated['price'] === 410000 && $updated['compare_at_price'] === 450000 && $updated['weight_grams'] === 725
        && $updated['stock_quantity'] === 8, 'Normal price/weight edits failed or changed stock');
    echo "PASS: preserves normal price and weight edits\n";
    $new = ['sku' => 'FIXTURE-A-44', 'size' => '44', 'color' => 'Đỏ', 'price' => 400000, 'stock' => 5];
    reject_a(static fn() => save_a([array_replace($new, ['sku' => 'FIXTURE-OTHER'])]));
    // The conflicting size/màu may be omitted from the submitted form but not from the database.
    reject_a(static fn() => save_a([array_replace($new, ['size' => '42'])]));
    reject_a(static fn() => save_a([$old, array_replace($old, ['sku' => 'FIXTURE-A-EXTRA', 'size' => '45'])]), '', 422);
    echo "PASS: rejects duplicate SKU, size/color and variant ID\n";

    $detail = save_a([array_replace($old, ['isActive' => false]), $new]);
    expect_a(count($detail['variants']) === 2, 'Replacement did not preserve old row');
    [$retired, $replacement] = $detail['variants'];
    expect_a($retired['variant_id'] === 9810 && $retired['size'] === '42' && !$retired['is_active']
        && $replacement['variant_id'] !== 9810 && $replacement['size'] === '44' && $replacement['stock_quantity'] === 5,
        'Wrong retired/replacement identity or stock');
    foreach (['guest' => [$guest, null], 'customer' => [$customerSession, $customer]] as $who => [$session, $u]) {
        $_SESSION = $session;
        reject_a(static fn() => cart_set($add), 'CART_STOCK_CHANGED');
        $rows = cart_rows($u);
        expect_a(count($rows) === 1 && $rows[0]['variantId'] === 9810 && $rows[0]['rawSize'] === '42' && $rows[0]['qty'] === 1
            && !$rows[0]['active'], 'Existing cart changed identity, lost the line or accepted unavailable add');
        cart_set(array_replace($add, ['variantId' => $replacement['variant_id']]));
        $rows = cart_rows($u);
        expect_a(count($rows) === 2 && array_column($rows, 'rawSize') === ['42', '44'], 'New selection or old cart failed');
        echo "PASS: $who old cart stays 42, stale add (also Buy Now) fails, explicitly selected 44 adds\n";
    }
} finally {
    $server->exec("DROP DATABASE `$dbName`");
}
