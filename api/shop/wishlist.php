<?php
// Bật/tắt sản phẩm trong danh sách yêu thích (wishlist).

function wishlist_toggle(array $d,array $u): array {
    $slug=strval_input($d,'product',255);
    $p=one("SELECT p.product_id FROM Products p JOIN Categories c ON c.category_id=p.category_id WHERE p.slug=? AND p.status='ACTIVE' AND c.is_active=1",[$slug]);
    if(!$p) fail('Không tìm thấy sản phẩm.',404);
    
    transaction(function()use($u,$p){
        $del=query('DELETE FROM Wishlists WHERE user_id=? AND product_id=?',[$u['user_id'],$p['product_id']]);
        if($del->rowCount()===0) {
            $n=(int)one('SELECT COUNT(*) n FROM Wishlists WHERE user_id=?',[$u['user_id']])['n'];
            if($n>=200) fail('Danh sách yêu thích đã đạt tối đa 200 sản phẩm.',422);
            query('INSERT IGNORE INTO Wishlists (user_id,product_id) VALUES (?,?)',[$u['user_id'],$p['product_id']]);
        }
    });
    return state();
}
