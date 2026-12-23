<?php
require_once __DIR__ . '/../core/image-url.php';
// Danh mục sản phẩm.

function categories(): array {
    $rows=query('SELECT category_id, name, slug, parent_id FROM Categories WHERE is_active=1 ORDER BY COALESCE(parent_id,category_id),(parent_id IS NOT NULL),category_id')->fetchAll();
    return array_map(fn($c)=>[
        'id'=>(int)$c['category_id'],
        'name'=>$c['name'],
        'slug'=>$c['slug'],
        'parentId'=>$c['parent_id']!==null?(int)$c['parent_id']:null,
    ],$rows);
}

function catalog(): array {
    $rows=query("SELECT p.*, c.slug AS cat, c.name AS cat_name, b.name AS brand, (SELECT image_url FROM Product_Images i WHERE i.product_id=p.product_id ORDER BY is_primary DESC,sort_order,image_id LIMIT 1) AS image FROM Products p JOIN Categories c ON c.category_id=p.category_id LEFT JOIN Brands b ON b.brand_id=p.brand_id WHERE p.status='ACTIVE' AND c.is_active=1 ORDER BY p.product_id")->fetchAll();
    $vs=query('SELECT * FROM Product_Variants WHERE is_active=1 ORDER BY variant_id')->fetchAll(); $by=[];
    foreach($vs as $v) $by[$v['product_id']][]=['variantId'=>(int)$v['variant_id'],'size'=>$v['size'].($v['color']==='DEFAULT'?'':' / '.$v['color']),'price'=>(int)$v['price'],'originalPrice'=>(int)($v['compare_at_price']??0),'stock'=>(int)$v['stock_quantity']];
    $out=[];
    foreach ($rows as $p) {
        $variants = $by[$p['product_id']] ?? [];
        if (!$variants) continue;
        $cheapest = $variants[0];
        $inStock = null;
        $stock = 0;
        // Biến thể đã xếp theo variant_id, nên giá bằng nhau giữ ID nhỏ hơn.
        foreach ($variants as $v) {
            $stock += $v['stock'];
            if ($v['price'] < $cheapest['price']) $cheapest = $v;
            if ($v['stock'] > 0 && ($inStock === null || $v['price'] < $inStock['price'])) $inStock = $v;
        }
        // Khi hết hàng vẫn gửi giá tham khảo để danh mục, bộ lọc và wishlist giữ nguyên.
        $offer = $inStock ?? $cheapest;
        $out[] = [
            'id' => $p['slug'], 'productId' => (int)$p['product_id'], 'name' => $p['name'],
            'brand' => $p['brand'] ?? 'SportZone', 'cat' => $p['cat'], 'catName' => $p['cat_name'],
            'description' => $p['description'] ?? '', 'image' => product_image_url_or_placeholder($p['image']),
            'price' => $offer['price'], 'originalPrice' => $offer['originalPrice'],
            'offerVariantId' => $offer['variantId'],
            'sizes' => array_column($variants, 'size'), 'variants' => $variants, 'stock' => $stock,
        ];
    }
    return $out;
}

function product_images(): array {
    $raw = $_GET['ids'] ?? '';
    if (!is_string($raw) || strlen($raw) > 800) fail('Danh sách sản phẩm không hợp lệ.', 422);
    $ids = [];
    foreach (preg_split('/[,\s]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) as $value) {
        if (!preg_match('/^\d{1,10}$/', $value) || (int)$value < 1) fail('Danh sách sản phẩm không hợp lệ.', 422);
        $ids[(int)$value] = true;
        if (count($ids) > 50) fail('Chỉ được đồng bộ tối đa 50 sản phẩm mỗi lượt.', 413);
    }
    if (!$ids) return [];
    $params = array_keys($ids);
    $marks = implode(',', array_fill(0, count($params), '?'));
    $rows = query("SELECT p.product_id, (SELECT image_url FROM Product_Images i WHERE i.product_id=p.product_id ORDER BY i.is_primary DESC,i.sort_order,i.image_id LIMIT 1) AS image FROM Products p JOIN Categories c ON c.category_id=p.category_id WHERE p.product_id IN ($marks) AND p.status='ACTIVE' AND c.is_active=1", $params)->fetchAll();
    $out = [];
    foreach ($rows as $row) {
        $image = trim((string)($row['image'] ?? ''));
        $out[(string)(int)$row['product_id']] = [
            'productId' => (int)$row['product_id'],
            'image' => product_image_url_is_public($image) ? $image : 'assets/icons/product-placeholder.svg',
        ];
    }
    foreach (array_keys($ids) as $id) {
        $key = (string)$id;
        if (!isset($out[$key])) $out[$key] = ['productId' => $id, 'image' => 'assets/icons/product-placeholder.svg'];
    }
    return array_values($out);
}
