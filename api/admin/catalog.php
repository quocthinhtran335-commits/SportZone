<?php
// Chức năng 12 — Danh mục, thương hiệu, sản phẩm (dụng cụ, phụ kiện, giày, quần áo…), biến thể, ảnh.
// Quy tắc: không xóa sản phẩm/biến thể đã có dữ liệu; ngừng bán bằng trạng thái. Tồn kho chỉ đổi qua Inventory_Movements.
require_once __DIR__ . '/../core/realtime.php';

const PRODUCT_STATUS = ['ACTIVE', 'HIDDEN', 'DISCONTINUED'];
const TARGET_GROUPS = ['MEN', 'WOMEN', 'UNISEX', 'KIDS'];

function a_meta(?array $actor = null): array {
    if ($actor !== null) require_staff_or_admin_actor($actor);
    $cats = query('SELECT category_id AS id,name,slug,parent_id AS parentId,is_active AS isActive FROM Categories ORDER BY COALESCE(parent_id,category_id),(parent_id IS NOT NULL),name')->fetchAll();
    $brands = query('SELECT brand_id AS id,name,slug,is_active AS isActive FROM Brands ORDER BY name')->fetchAll();
    foreach ($cats as &$c) $c = cast($c, ['id', 'parentId'], ['isActive']);
    foreach ($brands as &$b) $b = cast($b, ['id'], ['isActive']);
    return ['categories' => $cats, 'brands' => $brands];
}

// ── Danh mục ───────────────────────────────────────────────────────────────
function a_categories(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    $rows = query('SELECT c.category_id,c.name,c.slug,c.parent_id,c.is_active,pc.name AS parent_name,
        (SELECT COUNT(*) FROM Products p WHERE p.category_id=c.category_id) AS product_count,
        (SELECT COUNT(*) FROM Categories k WHERE k.parent_id=c.category_id) AS child_count
        FROM Categories c LEFT JOIN Categories pc ON pc.category_id=c.parent_id
        ORDER BY COALESCE(c.parent_id,c.category_id),(c.parent_id IS NOT NULL),c.name')->fetchAll();
    return ['rows' => array_map(fn($r) => cast($r, ['category_id', 'parent_id', 'product_count', 'child_count'], ['is_active']), $rows)];
}

function a_category_save(array $d, array $admin): array {
    require_admin_actor($admin);
    $id = num_opt($d, 'id', 1, 2147483647);
    $name = str_in($d, 'name', 100, 1, 'Tên danh mục');
    $slug = str_opt($d, 'slug', 150, 'Slug') ?: slugify($name);
    if (!valid_slug($slug)) fail('Slug chỉ gồm chữ thường không dấu, số và dấu gạch ngang (ví dụ: dung-cu-the-thao).');
    $parent = num_opt($d, 'parentId', 1, 2147483647);
    $active = bool_in($d, 'isActive', true);
    $actor = $admin;
    $newId = tx(function () use ($id, $name, $slug, $parent, $active, $actor) {
        // Khóa cây danh mục theo thứ tự khóa chính trước khi kiểm tra cấu trúc.
        // Hai lần đổi cha đồng thời không được cùng kiểm tra trên trạng thái cũ.
        $parents = array_column(query('SELECT category_id,parent_id FROM Categories FORCE INDEX (PRIMARY)
            ORDER BY category_id FOR UPDATE')->fetchAll(), 'parent_id', 'category_id');
        if ($id && !array_key_exists($id, $parents)) fail('Không tìm thấy danh mục.', 404);
        if ($parent !== null && !array_key_exists($parent, $parents)) fail('Danh mục cha không tồn tại.');
        if ($id && $parent === $id) fail('Danh mục không thể là cha của chính nó.');
        $seen = [];
        for ($cursor = $parent; $cursor !== null; $cursor = $parents[$cursor]) {
            if ($id && (int)$cursor === $id) fail('Không thể chọn danh mục con hoặc cháu làm danh mục cha.');
            if (isset($seen[$cursor]) || !array_key_exists($cursor, $parents)) {
                fail('Cấu trúc danh mục cha không hợp lệ. Vui lòng kiểm tra lại.', 409);
            }
            $seen[$cursor] = true;
        }
        if (one('SELECT category_id FROM Categories WHERE slug=? AND category_id<>?', [$slug, $id ?? 0])) fail('Slug "' . $slug . '" đã được danh mục khác sử dụng.', 409);
        if ($id) {
            query('UPDATE Categories SET name=?,slug=?,parent_id=?,is_active=? WHERE category_id=?', [$name, $slug, $parent, (int)$active, $id]);
            $savedId = $id;
        } else {
            query('INSERT INTO Categories (name,slug,parent_id,is_active) VALUES (?,?,?,?)', [$name, $slug, $parent, (int)$active]);
            $savedId = (int)db()->lastInsertId();
        }
        audit_log($actor, 'category_save', 'category', (string)$savedId, ($id ? 'Cập nhật' : 'Tạo') . ' danh mục: ' . $name, [
            'category_id' => $savedId,
            'is_new' => !$id,
            'name' => $name,
            'slug' => $slug,
            'parent_id' => $parent,
            'is_active' => $active,
        ]);
        return $savedId;
    });
    return ['id' => $newId];
}

function a_category_delete(array $d, array $admin): array {
    require_admin_actor($admin);
    $id = num_in($d, 'id', 1, 2147483647, 'Danh mục');
    $actor = $admin;
    tx(function () use ($id, $actor) {
        $cat = one('SELECT category_id,name,slug FROM Categories WHERE category_id=? FOR UPDATE', [$id]);
        if (!$cat) fail('Không tìm thấy danh mục.', 404);
        if ((int)one('SELECT COUNT(*) n FROM Products WHERE category_id=?', [$id])['n'] > 0) fail('Danh mục còn sản phẩm. Hãy chuyển sản phẩm sang danh mục khác hoặc tắt hiển thị danh mục.', 409);
        if ((int)one('SELECT COUNT(*) n FROM Categories WHERE parent_id=?', [$id])['n'] > 0) fail('Danh mục còn danh mục con.', 409);
        query('DELETE FROM Categories WHERE category_id=?', [$id]);
        audit_log($actor, 'category_delete', 'category', (string)$id, 'Xóa danh mục: ' . $cat['name'], [
            'category_id' => $id,
            'name' => $cat['name'],
            'slug' => $cat['slug'],
        ]);
    });
    return ['deleted' => true];
}

// ── Thương hiệu ────────────────────────────────────────────────────────────
function a_brands(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    $rows = query('SELECT b.brand_id,b.name,b.slug,b.logo_url,b.is_active,(SELECT COUNT(*) FROM Products p WHERE p.brand_id=b.brand_id) AS product_count FROM Brands b ORDER BY b.name')->fetchAll();
    return ['rows' => array_map(fn($r) => cast($r, ['brand_id', 'product_count'], ['is_active']), $rows)];
}

function a_brand_save(array $d, array $admin): array {
    require_admin_actor($admin);
    $id = num_opt($d, 'id', 1, 2147483647);
    $name = str_in($d, 'name', 100, 1, 'Tên thương hiệu');
    $slug = str_opt($d, 'slug', 150, 'Slug') ?: slugify($name);
    if (!valid_slug($slug)) fail('Slug chỉ gồm chữ thường không dấu, số và dấu gạch ngang.');
    $logo = str_opt($d, 'logoUrl', 1000, 'Logo');
    if ($logo !== null && !valid_image_url($logo)) fail('Đường dẫn logo không hợp lệ.');
    $active = bool_in($d, 'isActive', true);
    $actor = $admin;
    $newId = tx(function () use ($id, $name, $slug, $logo, $active, $actor) {
        if ($id && !one('SELECT brand_id FROM Brands WHERE brand_id=? FOR UPDATE', [$id])) fail('Không tìm thấy thương hiệu.', 404);
        if (one('SELECT brand_id FROM Brands WHERE name=? AND brand_id<>?', [$name, $id ?? 0])) fail('Tên thương hiệu đã tồn tại.', 409);
        if (one('SELECT brand_id FROM Brands WHERE slug=? AND brand_id<>?', [$slug, $id ?? 0])) fail('Slug đã được thương hiệu khác sử dụng.', 409);
        if ($id) {
            query('UPDATE Brands SET name=?,slug=?,logo_url=?,is_active=? WHERE brand_id=?', [$name, $slug, $logo, (int)$active, $id]);
            $savedId = $id;
        } else {
            query('INSERT INTO Brands (name,slug,logo_url,is_active) VALUES (?,?,?,?)', [$name, $slug, $logo, (int)$active]);
            $savedId = (int)db()->lastInsertId();
        }
        audit_log($actor, 'brand_save', 'brand', (string)$savedId, ($id ? 'Cập nhật' : 'Tạo') . ' thương hiệu: ' . $name, [
            'brand_id' => $savedId,
            'is_new' => !$id,
            'name' => $name,
            'slug' => $slug,
            'is_active' => $active,
        ]);
        return $savedId;
    });
    return ['id' => $newId];
}

function a_brand_delete(array $d, array $admin): array {
    require_admin_actor($admin);
    $id = num_in($d, 'id', 1, 2147483647, 'Thương hiệu');
    $actor = $admin;
    tx(function () use ($id, $actor) {
        $brand = one('SELECT brand_id,name,slug FROM Brands WHERE brand_id=? FOR UPDATE', [$id]);
        if (!$brand) fail('Không tìm thấy thương hiệu.', 404);
        if ((int)one('SELECT COUNT(*) n FROM Products WHERE brand_id=?', [$id])['n'] > 0) fail('Thương hiệu còn sản phẩm. Hãy tắt hiển thị thay vì xóa.', 409);
        query('DELETE FROM Brands WHERE brand_id=?', [$id]);
        audit_log($actor, 'brand_delete', 'brand', (string)$id, 'Xóa thương hiệu: ' . $brand['name'], [
            'brand_id' => $id,
            'name' => $brand['name'],
            'slug' => $brand['slug'],
        ]);
    });
    return ['deleted' => true];
}

// ── Sản phẩm ───────────────────────────────────────────────────────────────
function a_products(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    [$page, $size, $offset] = page_args(20);
    $where = ['1=1']; $args = [];
    if (($q = get_str('q')) !== '') {
        $where[] = '(p.name LIKE ? OR p.slug LIKE ? OR EXISTS (SELECT 1 FROM Product_Variants sv WHERE sv.product_id=p.product_id AND sv.sku LIKE ?))';
        array_push($args, like($q), like($q), like($q));
    }
    if (($c = get_int('category', 0, 0, 2147483647)) > 0) { $where[] = 'p.category_id=?'; $args[] = $c; }
    if (($b = get_int('brand', 0, 0, 2147483647)) > 0) { $where[] = 'p.brand_id=?'; $args[] = $b; }
    if (($s = get_enum('status', PRODUCT_STATUS)) !== '') { $where[] = 'p.status=?'; $args[] = $s; }
    $w = implode(' AND ', $where);
    $total = (int)one("SELECT COUNT(*) n FROM Products p WHERE $w", $args)['n'];
    $rows = query("SELECT p.product_id,p.name,p.slug,p.status,p.target_group,p.updated_at,p.category_id,c.name AS category_name,p.brand_id,b.name AS brand_name,
        (SELECT i.image_url FROM Product_Images i WHERE i.product_id=p.product_id ORDER BY i.is_primary DESC,i.sort_order,i.image_id LIMIT 1) AS image,
        (SELECT COUNT(*) FROM Product_Variants v WHERE v.product_id=p.product_id) AS variant_count,
        (SELECT MIN(v.price) FROM Product_Variants v WHERE v.product_id=p.product_id AND v.is_active=1) AS min_price,
        (SELECT MAX(v.price) FROM Product_Variants v WHERE v.product_id=p.product_id AND v.is_active=1) AS max_price,
        (SELECT COALESCE(SUM(v.stock_quantity),0) FROM Product_Variants v WHERE v.product_id=p.product_id AND v.is_active=1) AS stock
        FROM Products p LEFT JOIN Categories c ON c.category_id=p.category_id LEFT JOIN Brands b ON b.brand_id=p.brand_id
        WHERE $w ORDER BY p.product_id DESC LIMIT $size OFFSET $offset", $args)->fetchAll();
    $rows = array_map(fn($r) => cast($r, ['product_id', 'category_id', 'brand_id', 'variant_count', 'min_price', 'max_price', 'stock'], [], ['updated_at']), $rows);
    return paged($rows, $total, $page, $size);
}

function a_product(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    return product_detail(get_int('id', 0, 0, 2147483647));
}

function product_detail(int $id): array {
    $p = $id ? one('SELECT * FROM Products WHERE product_id=?', [$id]) : null;
    if (!$p) fail('Không tìm thấy sản phẩm.', 404);
    $variants = query('SELECT v.*,EXISTS(SELECT 1 FROM Order_Items oi WHERE oi.variant_id=v.variant_id) AS has_orders FROM Product_Variants v WHERE v.product_id=? ORDER BY v.variant_id', [$id])->fetchAll();
    $images = query('SELECT image_id,image_url,alt_text,sort_order,is_primary FROM Product_Images WHERE product_id=? ORDER BY is_primary DESC,sort_order,image_id', [$id])->fetchAll();
    return [
        'product' => cast($p, ['product_id', 'category_id', 'brand_id'], [], ['created_at', 'updated_at']),
        'variants' => array_map(fn($v) => cast($v, ['variant_id', 'product_id', 'price', 'compare_at_price', 'stock_quantity', 'weight_grams'], ['is_active', 'has_orders'], ['created_at', 'updated_at']), $variants),
        'images' => array_map(fn($i) => cast($i, ['image_id', 'sort_order'], ['is_primary']), $images),
    ];
}

function a_product_status(array $d, array $admin): array {
    require_admin_actor($admin);
    $id = num_in($d, 'id', 1, 2147483647, 'Sản phẩm');
    $status = enum_in($d, 'status', PRODUCT_STATUS, 'Trạng thái');
    return tx(function () use ($id, $status, $admin) {
        if (!one('SELECT product_id FROM Products WHERE product_id=? FOR UPDATE', [$id])) fail('Không tìm thấy sản phẩm.', 404);
        query('UPDATE Products SET status=? WHERE product_id=?', [$status, $id]);
        audit_log($admin, 'product_status', 'product', (string)$id, 'Đổi trạng thái sản phẩm #' . $id . ' -> ' . $status, [
            'product_id' => $id,
            'status' => $status,
        ]);
        return ['id' => $id, 'status' => $status];
    });
}

function a_product_save(array $d, array $admin): array {
    require_admin_actor($admin);
    $id = num_opt($d, 'id', 1, 2147483647);
    $name = str_in($d, 'name', 255, 2, 'Tên sản phẩm');
    $slug = str_opt($d, 'slug', 150, 'Slug') ?: slugify($name);
    if (!valid_slug($slug)) fail('Slug chỉ gồm chữ thường không dấu, số và dấu gạch ngang.');
    $categoryId = num_in($d, 'categoryId', 1, 2147483647, 'Danh mục');
    $brandId = num_opt($d, 'brandId', 1, 2147483647, 'Thương hiệu');
    $description = str_opt($d, 'description', 5000, 'Mô tả');
    $material = str_opt($d, 'material', 150, 'Chất liệu');
    $sport = str_opt($d, 'sportType', 100, 'Môn thể thao');
    $target = enum_in($d, 'targetGroup', TARGET_GROUPS, 'Đối tượng');
    $status = enum_in($d, 'status', PRODUCT_STATUS, 'Trạng thái');

    $vIn = $d['variants'] ?? null;
    if (!is_array($vIn) || !$vIn) fail('Sản phẩm cần có ít nhất một biến thể (size/quy cách).');
    if (count($vIn) > 80) fail('Tối đa 80 biến thể cho một sản phẩm.');
    $variants = []; $seenSku = []; $seenOpt = []; $seenIds = [];
    foreach (array_values($vIn) as $n => $v) {
        if (!is_array($v)) fail('Dữ liệu biến thể không hợp lệ.');
        $row = 'Biến thể #' . ($n + 1);
        $sku = str_in($v, 'sku', 80, 1, $row . ' · SKU');
        if (!preg_match('/^[A-Za-z0-9._\-]+$/', $sku)) fail($row . ': SKU chỉ gồm chữ, số, dấu chấm, gạch ngang và gạch dưới.');
        $size = str_opt($v, 'size', 30, $row . ' · Size') ?? 'ONE_SIZE';
        $color = str_opt($v, 'color', 50, $row . ' · Màu') ?? 'DEFAULT';
        $price = num_in($v, 'price', 0, 2000000000, $row . ' · Giá bán');
        $compare = num_opt($v, 'compareAtPrice', 0, 2000000000, $row . ' · Giá gốc');
        if ($compare !== null && $compare < $price) fail($row . ': giá gốc phải lớn hơn hoặc bằng giá bán (hoặc để trống).');
        $weight = num_opt($v, 'weightGrams', 0, 1000000, $row . ' · Khối lượng') ?? 0;
        $vid = num_opt($v, 'id', 1, 2147483647);
        if ($vid !== null) {
            if (isset($seenIds[$vid])) fail('Biến thể #' . $vid . ' bị lặp trong form.');
            $seenIds[$vid] = true;
        }
        $stock = $vid ? null : (num_opt($v, 'stock', 0, 1000000, $row . ' · Tồn ban đầu') ?? 0);
        $k1 = mb_strtolower($sku, 'UTF-8'); $k2 = serialize([mb_strtolower($size, 'UTF-8'), mb_strtolower($color, 'UTF-8')]);
        if (isset($seenSku[$k1])) fail('SKU "' . $sku . '" bị lặp trong form.');
        if (isset($seenOpt[$k2])) fail('Size/màu "' . $size . ' / ' . $color . '" bị lặp trong form.');
        $seenSku[$k1] = $seenOpt[$k2] = true;
        $variants[] = ['id' => $vid, 'sku' => $sku, 'size' => $size, 'color' => $color, 'price' => $price, 'compare' => $compare, 'weight' => $weight, 'active' => bool_in($v, 'isActive', true), 'stock' => $stock];
    }

    $imIn = $d['images'] ?? [];
    if (!is_array($imIn) || count($imIn) > 12) fail('Tối đa 12 ảnh cho một sản phẩm.');
    $images = []; $primary = -1; $seenImageIds = [];
    foreach (array_values($imIn) as $n => $im) {
        if (!is_array($im)) fail('Dữ liệu ảnh không hợp lệ.');
        $url = str_in($im, 'url', 1000, 1, 'Đường dẫn ảnh');
        if (!valid_image_url($url)) fail('Đường dẫn ảnh #' . ($n + 1) . ' không hợp lệ. Dùng tệp tải lên, dạng images/ten-anh.jpg hoặc URL https.');
        $imageId = num_opt($im, 'id', 1, 2147483647);
        if ($imageId !== null) {
            if (isset($seenImageIds[$imageId])) fail('Ảnh #' . $imageId . ' bị lặp trong form.');
            $seenImageIds[$imageId] = true;
        }
        $images[] = ['id' => $imageId, 'url' => $url, 'alt' => str_opt($im, 'alt', 255, 'Mô tả ảnh')];
        if ($primary < 0 && bool_in($im, 'primary')) $primary = $n;
    }
    if ($images && $primary < 0) $primary = 0;

    [$pid, $imageChanged] = tx(function () use ($id, $name, $slug, $categoryId, $brandId, $description, $material, $sport, $target, $status, $variants, $images, $primary, $admin) {
        // Chờ khóa cha trước lần đọc snapshot đầu tiên (REPEATABLE READ).
        // Nhờ vậy so sánh với ảnh do lần cập nhật ngay trước ta đã commit.
        $beforeImage = null;
        if ($id) {
            if (!one('SELECT product_id FROM Products WHERE product_id=? FOR UPDATE', [$id])) fail('Không tìm thấy sản phẩm.', 404);
            $beforeImage = product_primary_image_url($id);
        }
        if (!one('SELECT category_id FROM Categories WHERE category_id=?', [$categoryId])) fail('Danh mục không tồn tại.');
        if ($brandId && !one('SELECT brand_id FROM Brands WHERE brand_id=?', [$brandId])) fail('Thương hiệu không tồn tại.');
        if (one('SELECT product_id FROM Products WHERE slug=? AND product_id<>?', [$slug, $id ?? 0])) fail('Slug "' . $slug . '" đã được sản phẩm khác sử dụng.', 409);
        if ($id) {
            query('UPDATE Products SET category_id=?,brand_id=?,name=?,slug=?,description=?,material=?,sport_type=?,target_group=?,status=? WHERE product_id=?',
                [$categoryId, $brandId, $name, $slug, $description, $material, $sport, $target, $status, $id]);
            $pid = $id;
        } else {
            query('INSERT INTO Products (category_id,brand_id,name,slug,description,material,sport_type,target_group,status) VALUES (?,?,?,?,?,?,?,?,?)',
                [$categoryId, $brandId, $name, $slug, $description, $material, $sport, $target, $status]);
            $pid = (int)db()->lastInsertId();
        }

        // Khóa các biến thể hiện có theo thứ tự id tăng dần để tránh deadlock.
        $ids = array_filter(array_column($variants, 'id'));
        sort($ids);
        $cur = [];
        foreach ($ids as $vid) {
            $r = one('SELECT * FROM Product_Variants WHERE variant_id=? AND product_id=? FOR UPDATE', [$vid, $pid]);
            if (!$r) fail('Biến thể #' . $vid . ' không thuộc sản phẩm này.', 404);
            $cur[$vid] = $r;
        }
        foreach ($variants as $v) {
            if ($v['id']) {
                $old = $cur[$v['id']];
                // Giỏ khách giữ variant_id ngay cả khi biến thể chưa từng có đơn.
                if ($old['sku'] !== $v['sku'] || $old['size'] !== $v['size'] || $old['color'] !== $v['color']) {
                    fail('Không đổi SKU, size hoặc màu của biến thể đã lưu (' . $old['sku']
                        . '). Hãy tắt Đang bán ở biến thể cũ và tạo biến thể mới với SKU và cặp size/màu chưa dùng.',
                        409, 'VARIANT_IDENTITY_LOCKED');
                }
                query('UPDATE Product_Variants SET price=?,compare_at_price=?,weight_grams=?,is_active=? WHERE variant_id=?',
                    [$v['price'], $v['compare'], $v['weight'], (int)$v['active'], $v['id']]);
            } else {
                if (one('SELECT variant_id FROM Product_Variants WHERE sku=?', [$v['sku']])) fail('SKU "' . $v['sku'] . '" đã tồn tại.', 409);
                if (one('SELECT variant_id FROM Product_Variants WHERE product_id=? AND size=? AND color=?', [$pid, $v['size'], $v['color']])) {
                    fail('Size/màu "' . $v['size'] . ' / ' . $v['color'] . '" đã tồn tại trong sản phẩm.', 409);
                }
                query('INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity,weight_grams,is_active) VALUES (?,?,?,?,?,?,?,?,?)',
                    [$pid, $v['sku'], $v['size'], $v['color'], $v['price'], $v['compare'], $v['stock'], $v['weight'], (int)$v['active']]);
                $vid = (int)db()->lastInsertId();
                if ($v['stock'] > 0)
                    query("INSERT INTO Inventory_Movements (variant_id,movement_type,quantity_change,event_key,note,created_by) VALUES (?,'OPENING',?,?,?,?)",
                        [$vid, $v['stock'], 'opening-' . $vid, 'Tồn ban đầu khi tạo biến thể', $admin['user_id'] ?? null]);
            }
        }

        // Ảnh: bỏ cờ ảnh chính cũ rồi đặt lại đúng một ảnh; ảnh không còn trong form bị xóa.
        $have = array_map('intval', query('SELECT image_id FROM Product_Images WHERE product_id=?', [$pid])->fetchAll(PDO::FETCH_COLUMN));
        query('UPDATE Product_Images SET is_primary=0 WHERE product_id=?', [$pid]);
        $keep = [];
        foreach ($images as $n => $im) {
            $isPrimary = (int)($n === $primary);
            if ($im['id'] && in_array($im['id'], $have, true)) {
                query('UPDATE Product_Images SET image_url=?,alt_text=?,sort_order=?,is_primary=? WHERE image_id=? AND product_id=?', [$im['url'], $im['alt'], $n, $isPrimary, $im['id'], $pid]);
                $keep[] = $im['id'];
            } else {
                query('INSERT INTO Product_Images (product_id,image_url,alt_text,sort_order,is_primary) VALUES (?,?,?,?,?)', [$pid, $im['url'], $im['alt'], $n, $isPrimary]);
                $keep[] = (int)db()->lastInsertId();
            }
        }
        foreach (array_diff($have, $keep) as $gone) query('DELETE FROM Product_Images WHERE image_id=? AND product_id=?', [$gone, $pid]);
        audit_log($admin, 'product_save', 'product', (string)$pid, ($id ? 'Cập nhật' : 'Tạo') . ' sản phẩm: ' . $name, [
            'product_id' => $pid,
            'is_new' => !$id,
            'name' => $name,
            'slug' => $slug,
            'status' => $status,
            'variant_count' => count($variants),
            'image_count' => count($images),
        ]);
        return [$pid, $id !== null && $beforeImage !== product_primary_image_url($pid)];
    });
    // Chỉ phát sau khi tx() đã commit; khách luôn tra ảnh hiện hành theo productId.
    if ($imageChanged) realtime_publish_product_image($pid);
    return product_detail($pid);
}

// ── Tải ảnh lên thư mục images/ ───────────────────────────────────────────
function a_image_upload(array $d = [], array $admin = []): array {
    require_admin_actor($admin);
    $f = $_FILES['file'] ?? null;
    if (!is_array($f) || !isset($f['error'])) fail('Không nhận được tệp ảnh. Ảnh tối đa 5 MB (kiểm tra post_max_size/upload_max_filesize trong php.ini).');
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) fail('Ảnh vượt giới hạn dung lượng của máy chủ.', 413);
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) fail('Tải ảnh lên không thành công. Vui lòng thử lại.');
    if ($f['size'] > 5 * 1024 * 1024) fail('Ảnh tối đa 5 MB.', 413);
    $info = @getimagesize($f['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($types[$info[2]])) fail('Chỉ nhận ảnh JPG, PNG hoặc WebP hợp lệ.');
    if ($info[0] > 8000 || $info[1] > 8000) fail('Kích thước ảnh tối đa 8000 × 8000 px.');
    $dir = dirname(__DIR__, 2) . '/images';
    if (!is_dir($dir) && !@mkdir($dir, 0755)) fail('Không tạo được thư mục images.', 500);
    if (!is_writable($dir)) fail('Thư mục images không có quyền ghi.', 500);
    $name = 'admin-' . gmdate('ymd') . '-' . bin2hex(random_bytes(6)) . '.' . $types[$info[2]];
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) fail('Không lưu được ảnh vào thư mục images.', 500);
    audit_log($admin, 'image_upload', 'image', 'images/' . $name, 'Tải ảnh lên: images/' . $name, [
        'url' => 'images/' . $name,
        'width' => (int)$info[0],
        'height' => (int)$info[1],
        'size' => (int)$f['size'],
    ]);
    return ['url' => 'images/' . $name, 'width' => (int)$info[0], 'height' => (int)$info[1]];
}
