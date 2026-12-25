<?php
// R02: một phiếu kiểm kê phải đối chiếu với đúng phiên bản tồn đã xem.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../api/core/bootstrap.php';
require_once __DIR__ . '/../../api/core/realtime.php';
require_once __DIR__ . '/../../api/shop/loader.php';
require_once __DIR__ . '/../../api/admin/lib.php';
require_once __DIR__ . '/../../api/admin/inventory.php';

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $message);
    echo "PASS: $message\n";
}
function snapshot(int $variant): array {
    return one("SELECT v.stock_quantity AS stock,
        COALESCE((SELECT MAX(m.movement_id) FROM Inventory_Movements m WHERE m.variant_id=v.variant_id),0) AS last_movement,
        (SELECT COALESCE(SUM(m.quantity_change),0) FROM Inventory_Movements m WHERE m.variant_id=v.variant_id) AS ledger,
        (SELECT COUNT(*) FROM Inventory_Movements WHERE variant_id=v.variant_id) AS movements,
        (SELECT COUNT(*) FROM Inventory_Requests WHERE variant_id=v.variant_id) AS requests,
        (SELECT COUNT(*) FROM Admin_Audit_Logs WHERE action='stock_adjust' AND target_id=v.variant_id) AS audits
        FROM Product_Variants v WHERE variant_id=?", [$variant]);
}
function snapshot_version(array $s): string { return $s['stock'] . ':' . $s['last_movement']; }
function reject_count(array $request, array $admin, string $code, string $message): void {
    $before = snapshot((int)$request['variantId']);
    try { a_stock_adjust($request, $admin); }
    catch (ApiError $e) {
        check($e->getCode() === 409 && $e->apiCode === $code && snapshot((int)$request['variantId']) === $before, $message);
        return;
    }
    throw new RuntimeException("FAIL: $message — số đếm cũ đã được chấp nhận");
}
function sale(int $variant, array $customer): void {
    $_SESSION = ['uid' => $customer['user_id'], 'auth_stamp' => hash('sha256', 'fixture'), 'coupon' => '', 'csrf' => 'test'];
    session_issue($customer);
    query('INSERT INTO Cart_Items (user_id,variant_id,quantity) VALUES (?,?,1)', [$customer['user_id'], $variant]);
    $s = state();
    checkout_place(['key' => bin2hex(random_bytes(16)), 'name' => 'Khách thử', 'phone' => '0000000000',
        'address' => 'Địa chỉ thử', 'note' => '', 'payment' => 'cod', 'expectedTotal' => $s['totals']['total'],
        'expectedCartFingerprint' => $s['cartFingerprint']]);
}

if (($argv[1] ?? '') === '--worker') {
    if (!preg_match('/^sportzone_inv_r02_[a-f0-9]{12}$/D', $argv[2] ?? '')) exit(2);
    $config['db_name'] = $argv[2];
    $request = json_decode($argv[3], true, 16, JSON_THROW_ON_ERROR);
    db();
    echo "READY\n";
    fflush(STDOUT);
    if (trim((string)fgets(STDIN)) !== 'GO') exit(3);
    try {
        $out = a_stock_adjust($request, ['user_id' => 9851, 'role' => 'ADMIN']);
        echo json_encode(['result' => 'ok', 'stock' => $out['stock']], JSON_THROW_ON_ERROR);
    } catch (ApiError $e) {
        echo json_encode(['result' => $e->apiCode, 'status' => $e->getCode()], JSON_THROW_ON_ERROR);
    }
    exit;
}

$name = 'sportzone_inv_r02_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $name;
$admin = ['user_id' => 9851, 'role' => 'ADMIN'];
$staff = ['user_id' => 9852, 'role' => 'STAFF'];
$customer = ['user_id' => 9853];
try {
    $schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    db()->exec(preg_replace('/^(CREATE DATABASE|USE) [^\n]*\n/m', '', $schema));
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (9851,'r02-admin@example.test','fixture','Admin','ADMIN','ACTIVE',UTC_TIMESTAMP()),
        (9852,'r02-staff@example.test','fixture','Staff','STAFF','ACTIVE',UTC_TIMESTAMP()),
        (9853,'r02-customer@example.test','fixture','Customer','CUSTOMER','ACTIVE',UTC_TIMESTAMP())");
    query("INSERT INTO Categories (category_id,name,slug) VALUES (9851,'Giày thử','r02-category')");
    query("INSERT INTO Products (product_id,category_id,name,slug,status) VALUES
        (9851,9851,'Giày R02','r02-product','ACTIVE'), (9852,9851,'Giày đã ngừng bán R02','r02-discontinued','DISCONTINUED')");
    query("INSERT INTO Product_Variants (variant_id,product_id,sku,size,price,stock_quantity) VALUES
        (9851,9851,'R02-SALE','42',500000,10), (9852,9851,'R02-ABA','43',500000,10),
        (9853,9851,'R02-OUT','44',500000,0), (9854,9851,'R02-LOW','45',500000,3),
        (9855,9852,'R02-DC-OUT','40',500000,0), (9856,9852,'R02-DC-LOW','41',500000,3),
        (9857,9852,'R02-DC-OK','42',500000,10)");
    query("INSERT INTO Inventory_Movements (variant_id,movement_type,quantity_change,event_key)
        SELECT variant_id,'OPENING',stock_quantity,CONCAT('r02-open-',variant_id) FROM Product_Variants
        WHERE variant_id BETWEEN 9851 AND 9857 AND stock_quantity>0");

    // Compute the precondition with the same original quantity and last movement.
    // This also reproduces the defect against the pre-fix API that ignored it.
    $count = ['variantId' => 9851, 'mode' => 'count', 'quantity' => 10, 'note' => 'Kiểm kê R02',
        'key' => 'r02-sale-stale-01', 'expectedStockVersion' => snapshot_version(snapshot(9851))];
    sale(9851, $customer);
    check((int)snapshot(9851)['stock'] === 9 && (int)snapshot(9851)['ledger'] === 9, 'Khách đặt hàng thật trong DB thử, tồn và sổ còn 9');
    reject_count($count, $admin, 'STOCK_CHANGED', 'Không ghi +1 từ phiếu đếm cũ, không giữ khóa thất bại');

    $aba = array_replace($count, ['variantId' => 9852, 'key' => 'r02-aba-stale-01', 'quantity' => 11,
        'expectedStockVersion' => snapshot_version(snapshot(9852))]);
    sale(9852, $customer);
    a_stock_adjust(['variantId' => 9852, 'mode' => 'receipt', 'quantity' => 1, 'key' => 'r02-aba-receipt-01'], $admin);
    check((int)snapshot(9852)['stock'] === 10, 'ABA: xuất 1 rồi nhập 1, tồn trở lại 10');
    reject_count($aba, $admin, 'STOCK_CHANGED', 'Phiên bản đổi dù tồn lại bằng 10');

    // Read the exact value from the admin inventory endpoint, not a client-calculated ID.
    $_GET = ['q' => 'R02-SALE'];
    $row = a_inventory($admin)['rows'][0];
    check($row['stock_version'] === snapshot_version(snapshot(9851)), 'API danh sách trả phiên bản cùng tồn đang hiển thị');
    check(!array_key_exists('stock_version', a_inventory($staff)['rows'][0]), 'STAFF không nhận trường riêng cho phiếu kiểm kê');

    $fresh = array_replace($count, ['key' => 'r02-fresh-count-01', 'expectedStockVersion' => $row['stock_version']]);
    $updated = a_stock_adjust($fresh, $admin);
    check($updated['delta'] === 1 && $updated['stock'] === 10 && !$updated['duplicate'], 'Kiểm kê mới có chủ ý ghi +1');
    sale(9851, $customer);
    $before = snapshot(9851);
    $retry = a_stock_adjust($fresh, $admin);
    check($retry['duplicate'] && $retry['stock'] === 9 && snapshot(9851) === $before, 'Gửi lại phiếu thành công trước biến động vẫn là replay');
    reject_count(array_replace($fresh, ['expectedStockVersion' => snapshot_version($before)]), $admin, 'STOCK_KEY_CONFLICT',
        'Không dùng cùng khóa với phiên bản khác');
    $missing = array_replace($count, ['key' => 'r02-new-no-version']);
    unset($missing['expectedStockVersion']);
    reject_count($missing, $admin, 'STOCK_VERSION_REQUIRED', 'Từ chối phiếu mới không có phiên bản');

    // Old clients can still replay a matching already-processed count from before migration.
    query("INSERT INTO Inventory_Requests (request_key,actor_user_id,variant_id,mode,quantity,note,result_stock,result_delta,result_synced,processed_at)
        VALUES ('r02-legacy-processed',9851,9851,'count',10,'Kiểm kê cũ',10,1,0,UTC_TIMESTAMP())");
    $old = array_replace($missing, ['key' => 'r02-legacy-processed', 'note' => 'Kiểm kê cũ']);
    $before = snapshot(9851);
    check(a_stock_adjust($old, $admin)['duplicate'] && snapshot(9851) === $before, 'Replay phiếu đã xử lý trước nâng cấp không ghi lại');

    $beforeRace = snapshot(9852);
    $workers = [];
    try {
        foreach ([11,12] as $qty) {
            $req = ['variantId' => 9852, 'mode' => 'count', 'quantity' => $qty, 'note' => 'Kiểm kê song song',
                'key' => 'r02-concurrent-' . $qty, 'expectedStockVersion' => snapshot_version($beforeRace)];
            $proc = proc_open([PHP_BINARY, __FILE__, '--worker', $name, json_encode($req, JSON_THROW_ON_ERROR)],
                [['pipe','r'], ['pipe','w'], STDERR], $pipes);
            if (!is_resource($proc)) throw new RuntimeException('Không khởi chạy được worker');
            $workers[] = [$proc,$pipes];
            check(trim((string)fgets($pipes[1])) === 'READY', 'Tiến trình kiểm kê sẵn sàng');
        }
        foreach ($workers as [, $pipes]) fwrite($pipes[0], "GO\n");
        $results = [];
        foreach ($workers as [, $pipes]) $results[] = json_decode(stream_get_contents($pipes[1]), true, 16, JSON_THROW_ON_ERROR);
    } finally {
        foreach ($workers as [$proc, $pipes]) {
            fclose($pipes[0]); fclose($pipes[1]); proc_close($proc);
        }
    }
    $afterRace = snapshot(9852);
    $resultsByName = array_column($results, null, 'result');
    check(isset($resultsByName['ok'], $resultsByName['STOCK_CHANGED']) && $resultsByName['STOCK_CHANGED']['status'] === 409
        && (int)$afterRace['stock'] === $resultsByName['ok']['stock'] && $afterRace['stock'] == $afterRace['ledger']
        && (int)$afterRace['movements'] === (int)$beforeRace['movements'] + 1
        && (int)$afterRace['requests'] === (int)$beforeRace['requests'] + 1
        && (int)$afterRace['audits'] === (int)$beforeRace['audits'] + 1,
        'Hai tiến trình kiểm kê cùng phiên bản chỉ lưu đúng một phiếu');

    foreach ([$admin, $staff] as $actor) {
        foreach (['out' => [9853], 'low' => [9854], 'ok' => [9851,9852], 'inactive' => [9855,9856,9857]] as $filter => $ids) {
            $_GET = ['q' => 'R02-', 'filter' => $filter];
            $actual = array_column(a_inventory($actor)['rows'], 'variant_id');
            sort($actual);
            check($actual === $ids, $actor['role'] . ': ' . $filter . ' khớp trạng thái sản phẩm');
        }
    }
} finally {
    $server->exec("DROP DATABASE `$name`");
}
