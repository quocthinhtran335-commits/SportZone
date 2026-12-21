<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../../api/core/realtime.php';
require_once __DIR__ . '/../../api/admin/lib.php';
require_once __DIR__ . '/../../api/shop/catalog.php';
require_once __DIR__ . '/../../api/shop/orders.php';

function check_image_p1(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}

// Only exercise the read projections with synthetic query results. No DB or HTTP connections.
final class ImageP1FixtureResult {
    public function __construct(private array $rows) {}
    public function fetchAll(int $mode = 0): array { return $this->rows; }
}

function query(string $sql, array $args = []): ImageP1FixtureResult {
    $url = $GLOBALS['fixture_image'];
    $rows = match (true) {
        str_contains($sql, 'SELECT p.*, c.slug') => [[
            'product_id' => 9, 'slug' => 'runner', 'name' => 'Runner', 'cat' => 'shoes', 'cat_name' => 'Shoes', 'image' => $url,
        ]],
        str_contains($sql, 'SELECT * FROM Product_Variants') => [[
            'variant_id' => 1, 'product_id' => 9, 'size' => '42', 'color' => 'DEFAULT', 'price' => 400000, 'stock_quantity' => 2,
        ]],
        str_contains($sql, 'SELECT o.*, p.payment_method') => [[
            'order_id' => 12, 'user_id' => 8, 'order_code' => 'fixture', 'created_at' => '2026-12-18 12:00:00',
            'delivered_at' => null, 'shipment_delivered_at' => null, 'order_status' => 'PROCESSING', 'return_status' => null,
            'payment_method' => 'COD', 'payment_status' => 'PENDING', 'recipient_name' => 'Test',
            'recipient_phone' => '0900000000', 'shipping_address' => 'Test address', 'customer_note' => '',
            'total_amount' => 400000, 'discount_amount' => 0, 'shipping_fee' => 30000, 'final_amount' => 430000,
        ]],
        str_contains($sql, 'SELECT oi.order_id') => [12 => [[
            'order_item_id' => 1, 'slug' => 'runner', 'product_name_snapshot' => 'Runner', 'size_snapshot' => '42',
            'color_snapshot' => 'DEFAULT', 'quantity' => 1, 'unit_price' => 400000, 'image' => $url,
        ]]],
        str_contains($sql, 'FROM Orders o JOIN Refunds') => [],
        default => throw new LogicException('Unexpected fixture query'),
    };
    return new ImageP1FixtureResult($rows);
}

$placeholder = 'assets/icons/product-placeholder.svg';
foreach ([
    [null, $placeholder],
    ['images/runner-blue.jpg', 'images/runner-blue.jpg'],
    ['https://images.example.test/shoe.jpg?w=500&h=400', 'https://images.example.test/shoe.jpg?w=500&h=400'],
    ['ftp://images.example.test/shoe.jpg', $placeholder],
    ['images\\runner.jpg', $placeholder],
    ["https://images.example.test/runner's-shoe.jpg", $placeholder],
] as [$raw, $expected]) {
    $GLOBALS['fixture_image'] = $raw;
    check_image_p1(catalog()[0]['image'] === $expected && order_list(['user_id' => 8])[0]['items'][0]['image'] === $expected,
        'Catalog and order projection agree: ' . ($raw ?? '(missing)'));
    if ($raw !== null) {
        check_image_p1(valid_image_url($raw) === ($expected === $raw), 'Admin write validator agrees with projections');
    }
}

foreach ([
    'http://127.0.0.1:3001/publish' => true,
    'https://localhost/publish' => true,
    'http://[::1]:3001/publish' => true,
    'https://example.test/publish' => false,
    'ftp://localhost/pub' => false,
    '/publish' => false,
] as $url => $expected) {
    check_image_p1(realtime_publish_url_is_loopback($url) === $expected, 'Realtime endpoint policy: ' . $url);
}
