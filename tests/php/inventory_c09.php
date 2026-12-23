<?php
// C09: gọi hàm xử lý stock_adjust trên DB tạm (kể cả hai tiến trình cùng gửi).
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../api/core/bootstrap.php';
require_once __DIR__ . '/../../api/admin/lib.php';
require_once __DIR__ . '/../../api/admin/inventory.php';

function check(bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException("FAIL: $name");
    echo "PASS: $name\n";
}
function conflict(array $request, array $actor, string $name): void {
    try { a_stock_adjust($request, $actor); }
    catch (ApiError $e) { check($e->getCode() === 409, "$name (409)"); return; }
    throw new RuntimeException("FAIL: $name");
}
function inventory_state(int $id): array {
    $row = one('SELECT v.stock_quantity,' . ledger_sql() . ' AS ledger,
        (SELECT COUNT(*) FROM Inventory_Movements WHERE variant_id=v.variant_id) AS movements,
        (SELECT COUNT(*) FROM Inventory_Requests WHERE variant_id=v.variant_id) AS requests,
        (SELECT COUNT(*) FROM Admin_Audit_Logs WHERE action=\'stock_adjust\' AND target_id=v.variant_id) AS audits
        FROM Product_Variants v WHERE v.variant_id=?', [$id]);
    return array_map('intval', array_values($row));
}

function stock_version(int $id): string {
    $_GET = ['q' => (string)one('SELECT sku FROM Product_Variants WHERE variant_id=?', [$id])['sku']];
    return a_inventory(['role' => 'ADMIN'])['rows'][0]['stock_version'];
}

$admin = ['user_id' => 9801, 'role' => 'ADMIN'];
$other = ['user_id' => 9802, 'role' => 'ADMIN'];
$race = ['variantId' => 9803, 'key' => 'c09-race-receipt-01', 'mode' => 'receipt', 'quantity' => 2];
if (($argv[1] ?? '') === '--worker') {
    if (!preg_match('/^sportzone_c09_[a-f0-9]{12}$/D', $argv[2] ?? '')) exit(2);
    $config['db_name'] = $argv[2];
    db();
    echo "READY\n";
    fflush(STDOUT);
    if (trim((string)fgets(STDIN)) !== 'GO') exit(3);
    echo json_encode(a_stock_adjust($race, $admin), JSON_THROW_ON_ERROR);
    exit;
}

$name = 'sportzone_c09_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $name;
try {
    $schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    db()->exec(preg_replace('/^(CREATE DATABASE|USE) [^\n]*\n/m', '', $schema));
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (9801,'c09-a@example.com','x','A','ADMIN','ACTIVE',UTC_TIMESTAMP()),
        (9802,'c09-b@example.com','x','B','ADMIN','ACTIVE',UTC_TIMESTAMP()),
        (9803,'c09-c@example.com','x','C','CUSTOMER','ACTIVE',UTC_TIMESTAMP())");
    query("INSERT INTO Products (product_id,name,slug) VALUES (9801,'Giày C09','giay-c09')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,price,stock_quantity) VALUES
        (9801,9801,'C09-40','40',500000,9),(9802,9801,'C09-41','41',500000,9),(9803,9801,'C09-42','42',500000,10)");
    query("INSERT INTO Inventory_Movements (variant_id,movement_type,quantity_change,event_key) VALUES
        (9801,'OPENING',10,'c09-a'),(9802,'OPENING',10,'c09-b'),(9803,'OPENING',10,'c09-c')");

    $count = ['variantId' => 9801, 'mode' => 'count', 'key' => 'c09-stock-count-01', 'quantity' => 10, 'note' => '  Kiểm kê  ', 'expectedStockVersion' => stock_version(9801)];
    $receipt = ['variantId' => 9801, 'mode' => 'receipt', 'key' => 'c09-stock-receipt-01', 'quantity' => 3];
    $first = a_stock_adjust($count, $admin);
    check($first['synced'] && !$first['duplicate'] && $first['delta'] === 0
        && inventory_state(9801) === [10,10,1,1,1], 'Đồng bộ tồn 9 → 10, không ghi biến động 0');
    a_stock_adjust($receipt, $admin);
    $replay = a_stock_adjust(array_replace($count, ['note' => 'Kiểm kê']), $admin);
    check($replay['duplicate'] && $replay['stock'] === 13 && inventory_state(9801) === [13,13,2,2,2],
        'Kiểm kê, nhập thêm 3, gửi lại kiểm kê: tồn và sổ vẫn là 13');
    $saved = one('SELECT * FROM Inventory_Requests WHERE request_key=?', [$count['key']]);
    check((int)$saved['result_stock'] === 10 && (int)$saved['result_delta'] === 0 && (int)$saved['result_synced'] === 1
        && $saved['processed_at'] !== null && $saved['note'] === 'Kiểm kê', 'Giữ kết quả gốc và ghi chú đã chuẩn hóa');
    check(a_stock_adjust($receipt + ['note' => '   '], $admin)['duplicate'], 'Phiếu nhập: ghi chú trống tương đương null');
    foreach (['quantity' => 11, 'variantId' => 9802, 'mode' => 'receipt', 'note' => 'Kiểm kê lần 2'] as $field => $value) {
        conflict(array_replace($count, [$field => $value]), $admin, "Dùng lại khóa nhưng đổi $field");
    }
    conflict($count, $other, 'Đổi quản trị viên');
    check(inventory_state(9801) === [13,13,2,2,2] && inventory_state(9802) === [9,10,1,0,0], 'Xung đột không làm thay đổi kho');

    $second = array_replace($count, ['variantId' => 9802, 'key' => 'c09-stock-count-02', 'expectedStockVersion' => stock_version(9802)]);
    a_stock_adjust($second, $admin);
    // Lập dữ liệu bán 1 đôi, gồm đơn và dòng hàng thật để giữ ràng buộc khóa ngoại.
    transaction(function () {
        query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,total_amount,recipient_name,recipient_phone,shipping_address)
            VALUES (9801,'C09-ORDER','c09-order',9803,500000,'C','0900000001','C09')");
        query("INSERT INTO Order_Items (order_item_id,order_id,variant_id,product_name_snapshot,sku_snapshot,size_snapshot,color_snapshot,quantity,unit_price)
            VALUES (9801,9801,9802,'Giày C09','C09-41','41','DEFAULT',1,500000)");
        query('UPDATE Product_Variants SET stock_quantity=stock_quantity-1 WHERE variant_id=9802');
        query("INSERT INTO Inventory_Movements (variant_id,order_item_id,movement_type,quantity_change,event_key) VALUES (9802,9801,'SALE',-1,'sale-c09-01')");
    });
    $replay = a_stock_adjust($second, $admin);
    check($replay['duplicate'] && $replay['stock'] === 9 && inventory_state(9802) === [9,9,2,1,1],
        'Kiểm kê, bán 1, gửi lại kiểm kê: tồn và sổ vẫn là 9');

    $retry = array_replace($count, ['key' => 'c09-rollback-count-01', 'quantity' => 8, 'expectedStockVersion' => stock_version(9801)]);
    db()->beginTransaction();
    try { a_stock_adjust($retry, $admin); }
    finally { db()->rollBack(); }
    check(inventory_state(9801) === [13,13,2,2,2], 'Rollback cả khóa, tồn, biến động và nhật ký');
    check(a_stock_adjust($retry, $admin)['delta'] === -5 && a_stock_adjust($retry, $admin)['duplicate']
        && inventory_state(9801) === [8,8,3,3,3], 'Sau rollback, gửi lại thành công đúng một lần');

    $workers = [];
    try {
        for ($i = 0; $i < 2; $i++) {
            $proc = proc_open([PHP_BINARY, __FILE__, '--worker', $name], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
            if (!is_resource($proc)) throw new RuntimeException('Không khởi chạy được worker');
            $workers[] = [$proc, $pipes];
            if (trim((string)fgets($pipes[1])) !== 'READY') throw new RuntimeException('Worker chưa sẵn sàng');
        }
        foreach ($workers as [, $pipes]) fwrite($pipes[0], "GO\n");
        $duplicates = [];
        foreach ($workers as [, $pipes]) {
            $result = json_decode(stream_get_contents($pipes[1]), true, 512, JSON_THROW_ON_ERROR);
            $duplicates[] = $result['duplicate'];
        }
    } finally {
        foreach ($workers as [$proc, $pipes]) {
            fclose($pipes[0]); fclose($pipes[1]); proc_close($proc);
        }
    }
    sort($duplicates);
    check($duplicates === [false,true] && inventory_state(9803) === [12,12,2,1,1], 'Hai tiến trình nhập cùng khóa chỉ cộng 2 một lần');

    query("INSERT INTO Inventory_Movements (variant_id,movement_type,quantity_change,event_key,note,created_by) VALUES
        (9803,'ADJUSTMENT',-1,'adm-c09-legacy-count-01','Kiểm kê',9801),
        (9803,'RECEIPT',1,'adm-c09-legacy-receipt-01','Phiếu cũ',9801)");
    conflict(array_replace($count, ['variantId' => 9803, 'key' => 'c09-legacy-count-01']), $admin, 'Khóa cũ thiếu số kiểm kê gốc');
    $legacy = array_replace($race, ['key' => 'c09-legacy-receipt-01', 'quantity' => 1, 'note' => 'Phiếu cũ']);
    conflict($legacy, $other, 'Khóa phiếu nhập cũ khác người');
    check(a_stock_adjust($legacy, $admin)['duplicate'] && inventory_state(9803) === [12,12,4,1,1],
        'Khóa nhập cũ có đủ dữ liệu đối chiếu, không ghi lại');
} finally {
    $server->exec("DROP DATABASE `$name`");
}
