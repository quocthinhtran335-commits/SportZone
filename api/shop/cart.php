<?php
// Giỏ hàng: đọc giỏ và gộp giỏ khách vào tài khoản.

const CART_MAX_LINES = 25;
const CART_MAX_UNITS = 50;

function cart_limit_message(): string {
    return 'Giỏ hàng tối đa ' . CART_MAX_LINES . ' loại biến thể và ' . CART_MAX_UNITS . ' sản phẩm. Hãy giảm số lượng hoặc tách đơn.';
}

function cart_size(array $rows): array {
    return [
        'lines' => count($rows),
        'units' => array_sum(array_map(static fn($r): int => (int)$r['quantity'], $rows)),
    ];
}

// Cho phép giảm/xóa dữ liệu cũ quá giới hạn, nhưng không tăng thêm.
function cart_increase_fits(array $size, int $old, int $next): bool {
    return $next <= $old || ($size['lines'] + ($old === 0 ? 1 : 0) <= CART_MAX_LINES
        && $size['units'] + $next - $old <= CART_MAX_UNITS);
}

function cart_variant_active(array $v): bool {
    return $v['is_active'] && $v['category_active'] && $v['status'] === 'ACTIVE';
}

// Dùng cùng điều kiện cho dòng giỏ và biến thể đang khóa lúc checkout.
function cart_purchase_issue(array $v, int $qty): ?string {
    if (!($v['active'] ?? cart_variant_active($v))) return 'UNAVAILABLE';
    $stock = (int)($v['stock'] ?? $v['stock_quantity']);
    if ($stock <= 0) return 'OUT_OF_STOCK';
    if ($qty < 1 || $qty > min(10, $stock)) return 'QUANTITY';
    return null;
}

function cart_can_buy(array $v, int $qty): bool {
    return cart_purchase_issue($v, $qty) === null;
}

function cart_rows(?array $u): array {
    if($u) $rows=query('SELECT variant_id,quantity FROM Cart_Items WHERE user_id=? ORDER BY variant_id',[$u['user_id']])->fetchAll();
    else { $rows=[]; foreach(($_SESSION['guest_cart']??[]) as $id=>$qty) $rows[]=['variant_id'=>$id,'quantity'=>$qty]; }
    // Một lần đọc theo lô thay cho mỗi dòng một SELECT. Giữ thứ tự và số
    // lượng từ giỏ gốc; không thay đổi các luồng khóa biến thể lúc ghi.
    $byId = [];
    $ids = array_values(array_unique(array_column($rows, 'variant_id')));
    foreach (array_chunk($ids, 500) as $batch) {
        $marks = implode(',', array_fill(0, count($batch), '?'));
        $variants = query("SELECT v.*,p.slug,p.name,p.status,c.is_active AS category_active,(SELECT image_url FROM Product_Images i WHERE i.product_id=p.product_id ORDER BY is_primary DESC,i.sort_order,i.image_id LIMIT 1) AS image FROM Product_Variants v JOIN Products p ON p.product_id=v.product_id LEFT JOIN Categories c ON c.category_id=p.category_id WHERE v.variant_id IN ($marks)", $batch)->fetchAll();
        foreach ($variants as $v) $byId[$v['variant_id']] = $v;
    }
    $out=[];
    foreach($rows as $r) {
        $v=$byId[$r['variant_id']] ?? null;
        if(!$v) continue;
        $image=trim((string)($v['image']??''));
        $issue = cart_purchase_issue($v, (int)$r['quantity']);
        $out[]=['canBuy'=>$issue===null,'purchaseIssue'=>$issue,'variantId'=>(int)$v['variant_id'],'productId'=>(int)$v['product_id'],'id'=>$v['slug'],'name'=>$v['name'],'image'=>product_image_url_is_public($image)?$image:'assets/icons/product-placeholder.svg','sku'=>$v['sku'],'rawSize'=>$v['size'],'color'=>$v['color'],
            'size'=>$v['size'].($v['color']==='DEFAULT'?'':' / '.$v['color']),'qty'=>(int)$r['quantity'],'price'=>(int)$v['price'],'stock'=>(int)$v['stock_quantity'],'active'=>cart_variant_active($v)];
    }
    return $out;
}

function cart_fingerprint(array $items,string $couponCode,array $totals): string {
    $lines=[];
    foreach($items as $item) {
        $lines[]=[
            'variantId'=>(int)($item['variantId']??$item['variant_id']??0),
            // Không dùng nhãn hiển thị ghép size/màu để đối chiếu với dữ liệu gốc.
            'sku'=>(string)($item['sku']??''),
            'size'=>(string)($item['rawSize']??$item['size']??''),
            'color'=>(string)($item['color']??''),
            'quantity'=>(int)($item['qty']??$item['quantity']??0),
            'unitPrice'=>(int)($item['price']??$item['unit_price']??0),
        ];
    }
    usort($lines,fn($a,$b)=>$a['variantId']<=>$b['variantId']);
    $payload=[
        'items'=>$lines,
        'coupon'=>strtoupper(trim($couponCode)),
        'discount'=>(int)($totals['discount']??0),
        'shipping'=>(int)($totals['shipping']??0),
        'total'=>(int)($totals['total']??0),
    ];
    return hash('sha256',json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
}

function merge_guest(array $u): void {
    $guestCart = $_SESSION['guest_cart'] ?? [];
    // Khóa biến thể theo thứ tự thống nhất, tránh hai giỏ khóa chéo.
    ksort($guestCart, SORT_NUMERIC);
    $notices = transaction(function()use($u,$guestCart){
        lock_user((int)$u['user_id']);
        $notices = [];
        $size = cart_size(query('SELECT quantity FROM Cart_Items WHERE user_id=? FOR UPDATE', [$u['user_id']])->fetchAll());
        foreach($guestCart as $id=>$qty) {
            $v=one("SELECT v.*,p.name,p.status,c.is_active AS category_active
                FROM Product_Variants v JOIN Products p ON p.product_id=v.product_id
                LEFT JOIN Categories c ON c.category_id=p.category_id WHERE v.variant_id=? FOR UPDATE", [$id]);
            $label = $v ? $v['name'] . ' (size ' . $v['size'] . ', ' . $v['sku'] . ')' : 'Biến thể #' . (int)$id;
            if (!$v || !cart_can_buy($v, 1) || (int)$qty < 1) {
                $notices[] = "Đã bỏ qua $label vì không còn bán hoặc hết hàng.";
                continue;
            }
            $old=one('SELECT quantity FROM Cart_Items WHERE user_id=? AND variant_id=? FOR UPDATE',[$u['user_id'],$id]);
            $requested=(int)($old['quantity']??0)+(int)$qty;
            $n=min(10,(int)$v['stock_quantity'],$requested);
            $oldQty=(int)($old['quantity']??0);
            if ($oldQty === 0 && $size['lines'] >= CART_MAX_LINES) {
                $notices[] = "Đã bỏ qua $label vì giỏ đã đạt giới hạn số dòng.";
                continue;
            }
            // Giỏ cũ quá số dòng vẫn giữ hàng hiện có nhưng không gộp thêm.
            if ($size['lines'] > CART_MAX_LINES) $n = min($n, $oldQty);
            $n = min($n, $oldQty + max(0, CART_MAX_UNITS - $size['units']));
            if ($n === 0) {
                $notices[] = "Đã bỏ qua $label vì giỏ đã đạt giới hạn số lượng.";
                continue;
            }
            if ($oldQty === 0) $size['lines']++;
            $size['units'] += $n - $oldQty;
            if ($n < $requested) $notices[] = "Chỉ có thể giữ $n sản phẩm $label trong giỏ.";
            query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (?,?,?) ON DUPLICATE KEY UPDATE quantity=VALUES(quantity)',[$u['user_id'],$id,$n]);
        }
        return $notices;
    });
    $_SESSION['cart_merge_warning'] = implode(' ', $notices);
    unset($_SESSION['guest_cart']);
}

function cart_set(array $d): void {
    $u = account(false);
    $id = int_input($d, 'variantId', 1, 2147483647);
    $mode = $d['mode'] ?? 'set';
    if (!is_string($mode) || !in_array($mode, ['add', 'set'], true)) {
        fail('Chế độ cập nhật giỏ hàng không hợp lệ.');
    }
    $add = $mode === 'add';
    $qty = int_input($d, 'qty', $add ? 1 : 0, 10);
    $expectedQty = null;
    if (!$add) {
        if (!array_key_exists('expectedQty', $d) || $d['expectedQty'] === null || $d['expectedQty'] === '') {
            fail('Thiếu số lượng đối chiếu của sản phẩm trong giỏ. Vui lòng tải lại giỏ hàng.', 409, 'CART_CHANGED');
        }
        $expectedQty = int_input($d, 'expectedQty', 1, 10);
    }

    transaction(function () use ($u, $id, $qty, $add, $expectedQty) {
        if ($u) lock_user((int)$u['user_id']);
        if ($u) {
            $old = one('SELECT quantity FROM Cart_Items WHERE user_id=? AND variant_id=? FOR UPDATE', [$u['user_id'], $id]);
        } else {
            $guestCart = $_SESSION['guest_cart'] ?? [];
            $old = isset($guestCart[$id]) && is_numeric($guestCart[$id]) && (int)$guestCart[$id] > 0
                ? ['quantity' => (int)$guestCart[$id]]
                : null;
        }

        if (!$add) {
            if (!$old) {
                fail('Sản phẩm này không còn trong giỏ hàng. Giỏ hàng đã thay đổi.', 409, 'CART_CHANGED');
            }
            if ((int)$old['quantity'] !== $expectedQty) {
                fail('Số lượng sản phẩm trong giỏ đã thay đổi, không thể cập nhật theo số lượng cũ.', 409, 'CART_CHANGED');
            }
        }

        $n = $add ? (int)($old['quantity'] ?? 0) + $qty : $qty;
        if ($n > 10) fail('Mỗi size chỉ được mua tối đa 10 sản phẩm.', 409, 'CART_LIMIT');

        $oldQty = (int)($old['quantity'] ?? 0);
        if ($n > $oldQty) {
            $rows = $u
                ? query('SELECT quantity FROM Cart_Items WHERE user_id=? FOR UPDATE', [$u['user_id']])->fetchAll()
                : array_map(static fn($n): array => ['quantity' => $n], array_filter($guestCart, static fn($n): bool => (int)$n > 0));
            if (!cart_increase_fits(cart_size($rows), $oldQty, $n)) fail(cart_limit_message(), 409, 'CART_LIMIT');
        }

        // Chỉ kiểm tra khả năng mua khi số lượng mới > 0. Giữ quyền xóa
        // kể cả khi size đã hết hàng/ngừng bán hoặc không còn nhóm hàng.
        if ($n > 0) {
            $v = one(
                "SELECT v.is_active,v.stock_quantity,p.status,c.is_active AS category_active
                 FROM Product_Variants v
                 JOIN Products p ON p.product_id=v.product_id
                 LEFT JOIN Categories c ON c.category_id=p.category_id
                 WHERE v.variant_id=? FOR UPDATE",
                [$id]
            );
            if (!$v || !cart_variant_active($v)) {
                fail('Sản phẩm không còn bán. Hãy kiểm tra lại giỏ hàng.', 409, 'CART_STOCK_CHANGED');
            }
            $stock = (int)$v['stock_quantity'];
            if ($n > $stock) {
                $message = $stock === 0
                    ? 'Size này đã hết hàng. Hãy xóa khỏi giỏ hàng.'
                    : 'Tồn kho đã thay đổi: size này chỉ còn ' . $stock . ' sản phẩm.';
                fail($message, 409, 'CART_STOCK_CHANGED');
            }
        }

        if ($u) {
            if ($add) {
                query(
                    'INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (?,?,?) ON DUPLICATE KEY UPDATE quantity=VALUES(quantity)',
                    [$u['user_id'], $id, $n]
                );
            } elseif ($n === 0) {
                $deleted = query('DELETE FROM Cart_Items WHERE user_id=? AND variant_id=? AND quantity=?', [$u['user_id'], $id, $expectedQty]);
                if ($deleted->rowCount() !== 1) {
                    fail('Sản phẩm này không còn trong giỏ hàng hoặc đã thay đổi.', 409, 'CART_CHANGED');
                }
            } elseif ($n !== $expectedQty) {
                $updated = query('UPDATE Cart_Items SET quantity=? WHERE user_id=? AND variant_id=? AND quantity=?', [$n, $u['user_id'], $id, $expectedQty]);
                if ($updated->rowCount() !== 1) {
                    fail('Số lượng sản phẩm trong giỏ đã thay đổi.', 409, 'CART_CHANGED');
                }
            }
        } else {
            if (!isset($_SESSION['guest_cart']) || !is_array($_SESSION['guest_cart'])) {
                $_SESSION['guest_cart'] = [];
            }
            if ($n === 0) unset($_SESSION['guest_cart'][$id]);
            else $_SESSION['guest_cart'][$id] = $n;
        }
    });
}
