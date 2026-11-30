<?php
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
    foreach($rows as $p) { $v=$by[$p['product_id']]??[]; if(!$v) continue; $out[]=['id'=>$p['slug'],'name'=>$p['name'],'brand'=>$p['brand']??'SportZone','cat'=>$p['cat'],'catName'=>$p['cat_name'],'description'=>$p['description']??'','image'=>$p['image']?:'assets/icons/product-placeholder.svg','price'=>min(array_column($v,'price')),'originalPrice'=>$v[0]['originalPrice'],'sizes'=>array_column($v,'size'),'variants'=>$v,'stock'=>array_sum(array_column($v,'stock'))]; }
    return $out;
}
