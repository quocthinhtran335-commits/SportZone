<?php
// R08: chỉ dùng database thử; so hợp đồng giỏ và số SELECT.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/core/bootstrap.php';
require __DIR__ . '/../../api/shop/loader.php';

function batch_check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}
function batch_read(?array $user): array {
    $count = fn(): int => (int)db()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
    $start = $count();
    $items = cart_rows($user);
    return [$count() - $start, $items];
}

$name = 'sportzone_batch_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $name;
try {
    $schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    db()->exec(preg_replace('/^(CREATE DATABASE|USE) [^\n]*\n/m', '', $schema));
    query("INSERT INTO Users (user_id,email,password_hash,full_name,status) VALUES (9870,'batch@example.test','x','Batch','ACTIVE')");
    query("INSERT INTO Categories (category_id,name,slug) VALUES (9870,'Mẫu','batch')");
    query("INSERT INTO Products (product_id,category_id,name,slug) VALUES (9870,9870,'Mẫu','batch')");
    query("INSERT INTO Product_Images (product_id,image_url,is_primary) VALUES (9870,'images/batch-synthetic.png',1)");
    $u = ['user_id'=>9870];
    $variant = db()->prepare("INSERT INTO Product_Variants (variant_id,product_id,sku,size,color,price,stock_quantity,is_active) VALUES (?,9870,?,?,?,?,?,?)");
    $cart = db()->prepare("INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (9870,?,?)");
    $guest = [];
    for ($i=1;$i<=25;++$i) {
        $id=9870+$i;
        $variant->execute([$id,'BATCH-'.$i,'S'.$i,$i===1?'Đỏ':'DEFAULT',100000+$i,$i===2?0:2,$i===3?0:1]);
        $cart->execute([$id,$i===4?3:1]);
        $guest[$id]=$i===4?3:1;
    }
    [$selects,$items] = batch_read($u);
    batch_check($selects===2 && count($items)===25, '25 dòng tài khoản chỉ 2 SELECT');
    batch_check(array_column($items,'variantId')===range(9871,9895)
        && $items[0]['sku']==='BATCH-1' && $items[0]['rawSize']==='S1'
        && $items[0]['size']==='S1 / Đỏ' && $items[0]['color']==='Đỏ'
        && $items[0]['price']===100001 && $items[0]['image']==='images/batch-synthetic.png',
        'Đúng thứ tự, biến thể, màu, ảnh và giá');
    batch_check(array_column(array_slice($items,0,4),'purchaseIssue')===[null,'OUT_OF_STOCK','UNAVAILABLE','QUANTITY'],
        'Giữ dòng hết hàng/ngừng bán/vượt tồn để khách sửa');
    // Giỏ khách giữ thứ tự thêm vào, và bỏ qua biến thể thực sự không còn.
    $_SESSION=['guest_cart'=>array_reverse($guest,true)+[999999999=>1]];
    [$guestSelects,$guestItems] = batch_read(null);
    batch_check($guestSelects===1 && $guestItems===array_reverse($items), 'Giỏ khách 25 dòng chỉ 1 SELECT; giữ thứ tự và dữ liệu');
    $_SESSION=[];
    [$emptySelects,$empty]=batch_read(null);
    batch_check($emptySelects===0 && $empty===[], 'Giỏ khách trống không chạy SELECT biến thể');
} finally {
    $server->exec("DROP DATABASE `$name`");
}
