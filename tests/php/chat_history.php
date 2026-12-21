<?php
// Kiểm thử validate độ dài/rate-limit chat trước khi tạo session/tin nhắn và truy vấn lịch sử chat mới nhất.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('SPORTZONE_CHAT_LIB_ONLY', true);
require_once __DIR__ . '/../../api/core/bootstrap.php';

$testDb = 'sportzone_chat_test_' . bin2hex(random_bytes(6));
$server = new PDO(
    "mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'],
    $config['db_password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;

$schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
$schema = preg_replace('/^CREATE DATABASE[^\n]*\n/m', '', $schema);
$schema = preg_replace('/^USE [^\n]*\n/m', '', $schema);
db()->exec($schema);

require_once __DIR__ . '/../../api/chat.php';
require_once __DIR__ . '/../../api/admin/lib.php';
require_once __DIR__ . '/../../api/admin/chats.php';

$_SESSION = [];
$_GET = [];
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

function check(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $name);
    echo 'PASS: ' . $name . PHP_EOL;
}

function rejected(callable $fn, int $status, string $name): void {
    try {
        $fn();
    } catch (ApiError $e) {
        check($e->getCode() === $status, $name);
        return;
    }
    throw new RuntimeException('FAIL: accepted ' . $name);
}

try {
    // 1. Tin nhắn rỗng hoặc vượt quá 1200 ký tự bị từ chối 422 trước khi ghi DB
    rejected(fn() => chat_handle_post(['message' => '']), 422, 'Tin nhắn rỗng bị từ chối (422)');
    rejected(fn() => chat_handle_post(['message' => '   ']), 422, 'Tin nhắn toàn khoảng trắng bị từ chối (422)');
    rejected(fn() => chat_handle_post(['message' => str_repeat('a', 1201)]), 422, 'Tin nhắn 1201 ký tự bị từ chối (422)');

    check((int)one('SELECT COUNT(*) n FROM Chat_Sessions')['n'] === 0, 'Không tạo Chat_Sessions khi tin nhắn không hợp lệ');
    check((int)one('SELECT COUNT(*) n FROM Chat_Messages')['n'] === 0, 'Không tạo Chat_Messages khi tin nhắn không hợp lệ');
    check((int)one('SELECT COUNT(*) n FROM Api_Rate_Limits')['n'] === 0, 'Không tăng Api_Rate_Limits khi độ dài không hợp lệ');

    // 2. Vượt rate limit (đã chạm 20 lần cho chat-ip|127.0.0.1) bị chặn 429 trước khi tạo session/tin nhắn
    $bucketKey = hash('sha256', 'chat-ip|127.0.0.1');
    query('INSERT INTO Api_Rate_Limits (bucket_key, attempts, window_start) VALUES (?, 20, UTC_TIMESTAMP())', [$bucketKey]);

    rejected(
        fn() => chat_handle_post(['message' => 'Xin chào SportZone'], static fn(array $d): array => ['reply' => 'OK']),
        429,
        'Vượt rate limit 20/15 phút theo IP bị chặn (429)'
    );
    check((int)one('SELECT COUNT(*) n FROM Chat_Sessions')['n'] === 0, 'Không tạo Chat_Sessions khi bị chặn 429');
    check((int)one('SELECT COUNT(*) n FROM Chat_Messages')['n'] === 0, 'Không tạo Chat_Messages khi bị chặn 429');

    // 3. Tin nhắn hợp lệ dưới ngưỡng rate limit: tạo 1 session + 2 messages (USER, AI) và chỉ tăng attempts thêm 1
    query('UPDATE Api_Rate_Limits SET attempts = 5, window_start = UTC_TIMESTAMP() WHERE bucket_key = ?', [$bucketKey]);
    $res1 = chat_handle_post(
        ['message' => 'Cửa hàng có giày chạy bộ không?'],
        static fn(array $d): array => ['reply' => 'SportZone có nhiều mẫu giày chạy bộ.']
    );
    check(($res1['reply'] ?? '') === 'SportZone có nhiều mẫu giày chạy bộ.', 'chat_handle_post trả về reply từ responder');
    check((int)one('SELECT COUNT(*) n FROM Chat_Sessions')['n'] === 1, 'Tạo đúng 1 Chat_Sessions cho tin nhắn hợp lệ');
    check((int)one('SELECT COUNT(*) n FROM Chat_Messages')['n'] === 2, 'Tạo đúng 2 Chat_Messages (USER và AI)');
    check((int)one('SELECT attempts FROM Api_Rate_Limits WHERE bucket_key = ?', [$bucketKey])['attempts'] === 6, 'Api_Rate_Limits.attempts tăng đúng 1 (5 -> 6)');

    $msgs1 = query('SELECT sender_type, message FROM Chat_Messages ORDER BY message_id ASC')->fetchAll();
    check(
        count($msgs1) === 2
        && $msgs1[0]['sender_type'] === 'USER' && $msgs1[0]['message'] === 'Cửa hàng có giày chạy bộ không?'
        && $msgs1[1]['sender_type'] === 'AI' && $msgs1[1]['message'] === 'SportZone có nhiều mẫu giày chạy bộ.',
        'Lưu đúng thứ tự USER rồi AI vào Chat_Messages'
    );

    // Chạy cả đường xử lý mặc định, nhưng không bao giờ gọi Gemini thật.
    $prompts = [];
    $GLOBALS['sportzone_chat_http_transport'] = static function(array $payload) use (&$prompts): array {
        $prompts[] = $payload;
        return ['candidates' => [['content' => ['parts' => [
            ['thought' => true, 'text' => 'Không hiển thị'],
            ['text' => '**Phản hồi tư vấn giả**'],
        ]]]]];
    };

    $outside = ['Thời tiết hôm nay thế nào?', 'Hôm nay có mưa không?', 'Thoi tiet hom nay the nao?', 'Xin chào!', 'Chào SportZone!'];
    $config['gemini_api_key'] = '';
    foreach ($outside as $message) {
        $reply = chat_handle_post(['message' => $message])['reply'];
        check(str_starts_with($reply, 'Mình chỉ hỗ trợ'), 'Từ chối tại chỗ, không cần khóa Gemini: ' . $message);
    }

    $config['gemini_api_key'] = 'test-key-no-network';
    $reply = chat_handle_post(['message' => $outside[0]])['reply'];
    check(str_starts_with($reply, 'Mình chỉ hỗ trợ') && $prompts === [], 'Câu hỏi ngoài phạm vi không gọi Gemini dù đã có khóa');
    $inScope = ['Áo chạy bộ còn không?', 'ao chay bo', 'Giày Nike dưới 2 triệu', 'Đổi/trả thế nào?'];
    foreach ($inScope as $message) {
        $reply = chat_handle_post(['message' => $message])['reply'];
        check($reply === 'Phản hồi tư vấn giả', 'Câu hỏi trong phạm vi nhận phản hồi từ transport giả: ' . $message);
    }
    check(array_map(static fn(array $payload): string => $payload['contents'][0]['parts'][0]['text'], $prompts) === $inScope
        && str_contains($prompts[2]['systemInstruction']['parts'][0]['text'], '2.000.000đ'),
        'Chỉ gửi đúng câu hỏi trong phạm vi và giữ thông tin ngân sách');
    check((int)one('SELECT attempts FROM Api_Rate_Limits WHERE bucket_key = ?', [$bucketKey])['attempts'] === 16,
        'Mỗi tin nhắn mặc định chỉ tăng rate-limit một lần (6 -> 16)');

    // 3b. Giới hạn theo phiên người dùng/khách (chat-user) ngay cả khi đổi IP, và giới hạn theo giờ (chat-ip-hour)
    $actorBucket = hash('sha256', 'chat-user|' . chat_actor_key());
    query('INSERT INTO Api_Rate_Limits (bucket_key, attempts, window_start) VALUES (?, 20, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE attempts=20, window_start=UTC_TIMESTAMP()', [$actorBucket]);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.77';
    rejected(
        fn() => chat_handle_post(['message' => 'Kiểm tra giới hạn người dùng'], static fn(array $d): array => ['reply' => 'OK']),
        429,
        'Vượt rate limit chat-user 20/15 phút bị chặn (429) dù đổi IP'
    );

    $_SESSION = [];
    $_SERVER['REMOTE_ADDR'] = '203.0.113.88';
    $hourBucket = hash('sha256', 'chat-ip-hour|203.0.113.88');
    query('INSERT INTO Api_Rate_Limits (bucket_key, attempts, window_start) VALUES (?, 60, UTC_TIMESTAMP())', [$hourBucket]);
    $hourErr = '';
    try {
        chat_handle_post(['message' => 'Kiểm tra giới hạn theo giờ'], static fn(array $d): array => ['reply' => 'OK']);
    } catch (ApiError $e) {
        if ($e->getCode() === 429) $hourErr = $e->getMessage();
    }
    check(str_contains($hourErr, '1 giờ'), 'Vượt rate limit chat-ip-hour 60/giờ báo đợi 1 giờ');
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

    // 4. Hội thoại có 205 tin nhắn -> chat_fetch_history($sid, 200) trả về 200 tin mới nhất theo thứ tự tăng dần
    query("INSERT INTO Chat_Sessions (user_id, guest_token_hash, status) VALUES (NULL, ?, 'OPEN')", [hash('sha256', 'hist-205')]);
    $sid205 = (int)db()->lastInsertId();
    for ($i = 1; $i <= 205; $i++) {
        $sender = ($i % 2 === 1) ? 'USER' : 'AI';
        chat_store($sid205, $sender, 'Tin #' . $i);
    }

    $hist200 = chat_fetch_history($sid205, 200);
    check(count($hist200) === 200, 'chat_fetch_history($sid, 200) trả về đúng 200 tin nhắn');
    check($hist200[0]['message'] === 'Tin #6', 'Tin nhắn đầu tiên trong 200 tin mới nhất là Tin #6');
    check($hist200[199]['message'] === 'Tin #205', 'Tin nhắn cuối cùng trong 200 tin mới nhất là Tin #205');
    $asc200 = true;
    for ($i = 0; $i < 200; $i++) {
        if ($hist200[$i]['message'] !== 'Tin #' . ($i + 6)) {
            $asc200 = false;
            break;
        }
    }
    check($asc200, 'chat_fetch_history trả về đúng thứ tự thời gian tăng dần Tin #6 .. Tin #205');

    // 5. a_chat() trên phiên có 505 tin nhắn -> trả về 500 tin mới nhất (Tin #6 .. Tin #505) theo thứ tự tăng dần
    query("INSERT INTO Chat_Sessions (user_id, guest_token_hash, status) VALUES (NULL, ?, 'OPEN')", [hash('sha256', 'hist-505')]);
    $sid505 = (int)db()->lastInsertId();
    for ($i = 1; $i <= 505; $i++) {
        $sender = ($i % 2 === 1) ? 'USER' : 'AI';
        chat_store($sid505, $sender, 'Tin #' . $i);
    }

    $_GET = ['id' => (string)$sid505];
    $adminChat = a_chat();
    $adminMsgs = $adminChat['messages'];
    check(count($adminMsgs) === 500, 'a_chat() trả về đúng 500 tin nhắn');
    check($adminMsgs[0]['message'] === 'Tin #6', 'a_chat() bắt đầu từ Tin #6');
    check($adminMsgs[499]['message'] === 'Tin #505', 'a_chat() kết thúc ở Tin #505');
    $asc500 = true;
    for ($i = 0; $i < 500; $i++) {
        if ($adminMsgs[$i]['message'] !== 'Tin #' . ($i + 6) || ($i > 0 && $adminMsgs[$i]['message_id'] <= $adminMsgs[$i - 1]['message_id'])) {
            $asc500 = false;
            break;
        }
    }
    check($asc500, 'a_chat() trả về đúng thứ tự thời gian tăng dần Tin #6 .. Tin #505');

    // 6. Khách vãng lai sau khi phiên cũ bị CLOSED vẫn mở được phiên mới (không lỗi 1062)
    $_SESSION = [];
    $_SERVER['REMOTE_ADDR'] = '198.51.100.99';
    $closedRes1 = chat_handle_post(['message' => 'Xin chào lần 1'], static fn(array $d): array => ['reply' => 'Chào bạn 1']);
    $oldToken = $_SESSION['chat_guest_token'] ?? '';
    $oldSid = (int)($_SESSION['chat_session_id'] ?? 0);
    check($oldToken !== '' && $oldSid > 0 && $closedRes1['reply'] === 'Chào bạn 1', 'Khách tạo phiên chat ban đầu');
    query("UPDATE Chat_Sessions SET status='CLOSED' WHERE session_id=?", [$oldSid]);
    $closedRes2 = chat_handle_post(['message' => 'Xin chào lần 2'], static fn(array $d): array => ['reply' => 'Chào bạn 2']);
    $newToken = $_SESSION['chat_guest_token'] ?? '';
    $newSid = (int)($_SESSION['chat_session_id'] ?? 0);
    check($newSid > $oldSid && $newToken !== '' && $newToken !== $oldToken && $closedRes2['reply'] === 'Chào bạn 2', 'Khách gửi tiếp sau khi phiên CLOSED tự xoay token và mở phiên OPEN mới');

    echo 'Tất cả kiểm thử chat history đã đạt.' . PHP_EOL;
} finally {
    if (preg_match('/^sportzone_chat_test_[a-f0-9]{12}$/D', $testDb)) {
        $server->exec("DROP DATABASE `$testDb`");
    }
}
