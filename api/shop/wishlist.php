<?php
// Bật/tắt sản phẩm trong danh sách yêu thích (wishlist).

function wishlist_toggle(array $d,array $u): array {
    $slug=strval_input($d,'product',255);
    $removeOnly = ($d['removeOnly'] ?? false) === true;
    transaction(function()use($u,$slug,$removeOnly){
        lock_user((int)$u['user_id']);
        $p=one("SELECT p.product_id,p.status,c.is_active AS category_active
            FROM Products p LEFT JOIN Categories c ON c.category_id=p.category_id
            WHERE p.slug=? FOR UPDATE",[$slug]);
        if(!$p) {
            if ($removeOnly) return; // Sản phẩm đã bị xóa ở phiên khác: không thêm lại.
            fail('Không tìm thấy sản phẩm.',404);
        }

        // Sản phẩm không còn bán vẫn có thể được gỡ khỏi danh sách cũ.
        $del=query('DELETE FROM Wishlists WHERE user_id=? AND product_id=?',[$u['user_id'],$p['product_id']]);
        if(!$removeOnly && $del->rowCount()===0) {
            if ($p['status'] !== 'ACTIVE' || !(int)$p['category_active']) fail('Không tìm thấy sản phẩm.',404);
            $n=(int)one('SELECT COUNT(*) n FROM Wishlists WHERE user_id=?',[$u['user_id']])['n'];
            if($n>=200) fail('Danh sách yêu thích đã đạt tối đa 200 sản phẩm.',422);
            query('INSERT INTO Wishlists (user_id,product_id) VALUES (?,?)',[$u['user_id'],$p['product_id']]);
        }
    });
    return state();
}
