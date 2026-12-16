<?php
// Giỏ hàng: đọc giỏ và gộp giỏ khách vào tài khoản.

function cart_rows(?array $u): array {
    if($u) $rows=query('SELECT variant_id,quantity FROM Cart_Items WHERE user_id=? ORDER BY variant_id',[$u['user_id']])->fetchAll();
    else { $rows=[]; foreach(($_SESSION['guest_cart']??[]) as $id=>$qty) $rows[]=['variant_id'=>$id,'quantity'=>$qty]; }
    $out=[];
    foreach($rows as $r) {
        $v=one("SELECT v.*,p.slug,p.name,p.status,(SELECT image_url FROM Product_Images i WHERE i.product_id=p.product_id ORDER BY i.is_primary DESC,i.sort_order,i.image_id LIMIT 1) AS image FROM Product_Variants v JOIN Products p ON p.product_id=v.product_id WHERE v.variant_id=?",[$r['variant_id']]);
        if(!$v) continue;
        $image=trim((string)($v['image']??''));
        $out[]=['variantId'=>(int)$v['variant_id'],'productId'=>(int)$v['product_id'],'id'=>$v['slug'],'name'=>$v['name'],'image'=>product_image_url_is_public($image)?$image:'assets/icons/product-placeholder.svg','size'=>$v['size'].($v['color']==='DEFAULT'?'':' / '.$v['color']),'qty'=>(int)$r['quantity'],'price'=>(int)$v['price'],'stock'=>(int)$v['stock_quantity'],'active'=>(bool)$v['is_active']&&$v['status']==='ACTIVE'];
    }
    return $out;
}

function cart_fingerprint(array $items,string $couponCode,array $totals): string {
    $lines=[];
    foreach($items as $item) {
        $lines[]=[
            'variantId'=>(int)($item['variantId']??$item['variant_id']??0),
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
    transaction(function()use($u){
        lock_user((int)$u['user_id']);
        foreach(($_SESSION['guest_cart']??[]) as $id=>$qty) {
            $v=one("SELECT v.* FROM Product_Variants v JOIN Products p ON p.product_id=v.product_id WHERE v.variant_id=? AND v.is_active=1 AND p.status='ACTIVE'",[$id]);
            if(!$v || $v['stock_quantity']<1) continue;
            $old=one('SELECT quantity FROM Cart_Items WHERE user_id=? AND variant_id=?',[$u['user_id'],$id]);
            $n=min(10,(int)$v['stock_quantity'],(int)($old['quantity']??0)+(int)$qty);
            query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (?,?,?) ON DUPLICATE KEY UPDATE quantity=VALUES(quantity)',[$u['user_id'],$id,$n]);
        }
    });
    unset($_SESSION['guest_cart']);
}

function cart_set(array $d): void {
    $u=account(false); $id=int_input($d,'variantId',1,2147483647); $qty=int_input($d,'qty',0,10); $add=($d['mode']??'set')==='add';
    transaction(function()use($u,$id,$qty,$add){
        if($u) lock_user((int)$u['user_id']);
        $v=one("SELECT v.*,p.status,c.is_active AS category_active FROM Product_Variants v JOIN Products p ON p.product_id=v.product_id JOIN Categories c ON c.category_id=p.category_id WHERE v.variant_id=?",[$id]);
        if(!$v) fail('Không tìm thấy sản phẩm.',404);
        $old=$u?one('SELECT quantity FROM Cart_Items WHERE user_id=? AND variant_id=?',[$u['user_id'],$id]):['quantity'=>$_SESSION['guest_cart'][$id]??0];
        $n=$add?(int)($old['quantity']??0)+$qty:$qty;
        if($n>10) fail('Tối đa 10 sản phẩm cho mỗi size.');
        if($n>0&&(!$v['is_active']||!$v['category_active']||$v['status']!=='ACTIVE'||$n>(int)$v['stock_quantity'])) fail('Sản phẩm không còn bán hoặc không đủ tồn kho.');
        if($u) { if($n===0) query('DELETE FROM Cart_Items WHERE user_id=? AND variant_id=?',[$u['user_id'],$id]); else query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (?,?,?) ON DUPLICATE KEY UPDATE quantity=VALUES(quantity)',[$u['user_id'],$id,$n]); }
        else { if($n===0) unset($_SESSION['guest_cart'][$id]); else $_SESSION['guest_cart'][$id]=$n; }
    });
}
