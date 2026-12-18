<?php
declare(strict_types=1);
require_once __DIR__.'/core/bootstrap.php';
require_once __DIR__.'/shop.php';

// ── Lưu lịch sử chat vào Chat_Sessions / Chat_Messages ──────────────────────
// Khách đã đăng nhập: phiên gắn user_id. Khách vãng lai: gắn mã băm của token
// khách giữ trong PHP session (mỗi trình duyệt một phiên chat riêng).
function chat_owner(): array {
    $u = account(false);
    if ($u) return [(int)$u['user_id'], null];
    $_SESSION['chat_guest_token'] = $_SESSION['chat_guest_token'] ?? bin2hex(random_bytes(32));
    return [null, hash('sha256', $_SESSION['chat_guest_token'])];
}
function chat_session(bool $create): ?int {
    [$userId, $guestHash] = chat_owner();
    $sid = (int)($_SESSION['chat_session_id'] ?? 0);
    if ($sid > 0) {
        $row = one('SELECT user_id, guest_token_hash FROM Chat_Sessions WHERE session_id=? AND status=\'OPEN\'', [$sid]);
        $owned = $row && (($userId !== null && $row['user_id'] !== null && (int)$row['user_id'] === $userId)
            || ($userId === null && $row['guest_token_hash'] !== null && hash_equals((string)$row['guest_token_hash'], (string)$guestHash)));
        if ($owned) return $sid;
        unset($_SESSION['chat_session_id']);
    }
    $row = $userId !== null
        ? one('SELECT session_id FROM Chat_Sessions WHERE user_id=? AND status=\'OPEN\' ORDER BY session_id DESC LIMIT 1', [$userId])
        : one('SELECT session_id FROM Chat_Sessions WHERE guest_token_hash=? AND status=\'OPEN\' ORDER BY session_id DESC LIMIT 1', [$guestHash]);
    if ($row) { $_SESSION['chat_session_id'] = (int)$row['session_id']; return (int)$row['session_id']; }
    if (!$create) return null;
    if ($userId === null) {
        $existing = one('SELECT session_id, status FROM Chat_Sessions WHERE guest_token_hash=? ORDER BY session_id DESC LIMIT 1', [$guestHash]);
        if ($existing) {
            if ($existing['status'] === 'OPEN') {
                $_SESSION['chat_session_id'] = (int)$existing['session_id'];
                return (int)$existing['session_id'];
            }
            $_SESSION['chat_guest_token'] = bin2hex(random_bytes(32));
            $guestHash = hash('sha256', $_SESSION['chat_guest_token']);
        }
    }
    try {
        query('INSERT INTO Chat_Sessions (user_id, guest_token_hash) VALUES (?,?)', [$userId, $guestHash]);
        $sid = (int)db()->lastInsertId();
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) !== 1062 || $userId !== null) {
            throw $e;
        }
        $existing = one('SELECT session_id, status FROM Chat_Sessions WHERE guest_token_hash=? ORDER BY session_id DESC LIMIT 1', [$guestHash]);
        if ($existing && $existing['status'] === 'OPEN') {
            $sid = (int)$existing['session_id'];
        } else {
            $_SESSION['chat_guest_token'] = bin2hex(random_bytes(32));
            $guestHash = hash('sha256', $_SESSION['chat_guest_token']);
            query('INSERT INTO Chat_Sessions (user_id, guest_token_hash) VALUES (?,?)', [null, $guestHash]);
            $sid = (int)db()->lastInsertId();
        }
    }
    $_SESSION['chat_session_id'] = $sid;
    return $sid;
}
function chat_store(int $sid, string $sender, string $message): string {
    query('INSERT INTO Chat_Messages (session_id, sender_type, message) VALUES (?,?,?)', [$sid, $sender, $message]);
    $id = (string)db()->lastInsertId();
    query('UPDATE Chat_Sessions SET updated_at=UTC_TIMESTAMP() WHERE session_id=?', [$sid]);
    return $id;
}
function chat_fetch_history(int $sid, int $limit = 200): array {
    $limit = max(1, min(500, $limit));
    $rows = query(
        "SELECT message_id, sender_type, message, created_at
         FROM (
             SELECT message_id, sender_type, message, created_at
             FROM Chat_Messages
             WHERE session_id=?
             ORDER BY message_id DESC
             LIMIT $limit
         ) recent
         ORDER BY message_id ASC",
        [$sid]
    )->fetchAll();
    return array_map(static fn(array $m): array => [
        'id' => (string)$m['message_id'],
        'sender' => $m['sender_type'],
        'message' => $m['message'],
        'created_at' => str_replace(' ', 'T', (string)$m['created_at']) . 'Z',
    ], $rows);
}
function chat_handle_post(array $data, ?callable $responder = null): array {
    $text = strval_input($data, 'message', 1200, 1);
    $ip = client_ip();
    $actor = chat_actor_key();
    throttle('chat-ip', $ip, 20, 15);
    throttle('chat-user', $actor, 20, 15);
    throttle('chat-ip-hour', $ip, 60, 60);
    throttle('chat-user-hour', $actor, 50, 60);
    $sid = chat_session(true);
    $userMessageId = $sid !== null ? chat_store($sid, 'USER', $text) : null;
    if ($responder) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $result = $responder($data);
    } else {
        $result = sportzone_chat($data, true);
    }
    if ($sid !== null && isset($result['reply']) && is_string($result['reply'])) {
        $result['userMessageId'] = $userMessageId;
        $result['replyMessageId'] = chat_store($sid, 'AI', $result['reply']);
    }
    return $result;
}

if (!defined('SPORTZONE_CHAT_LIB_ONLY')) {
    ini_set('display_errors', '0');
    apply_security_headers(true);
    header('Content-Type: application/json; charset=utf-8');
    start_app_session();

    try {
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['history'] ?? '') === '1') {
            $sid = chat_session(false);
            $messages = $sid === null ? [] : chat_fetch_history($sid, 200);
            echo json_encode(['ok'=>true,'data'=>['messages'=>$messages]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Phương thức không được hỗ trợ.', 405);
        if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) fail('Phiên làm việc thay đổi. Vui lòng tải lại trang.', 403);
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 4096) fail('Tin nhắn quá dài.', 413);
        $raw = file_get_contents('php://input');
        if ($raw === false || strlen($raw) > 4096) fail('Tin nhắn quá dài.', 413);
        $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data)) fail('Dữ liệu không hợp lệ.');
        $result = chat_handle_post($data);
        echo json_encode(['ok'=>true,'data'=>$result], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        $status = 500;
        $message = 'Chưa thể xử lý yêu cầu. Vui lòng thử lại sau.';
        if ($e instanceof RuntimeException && !($e instanceof PDOException) && $e->getCode() >= 400 && $e->getCode() < 600) {
            $status = $e->getCode();
            $message = $e->getMessage();
        } elseif ($e instanceof JsonException) {
            $status = 400;
            $message = 'Dữ liệu JSON không hợp lệ.';
        } else {
            error_log('SportZone chat: '.$e->getMessage());
        }
        http_response_code($status);
        echo json_encode(['ok'=>false,'error'=>$message], JSON_UNESCAPED_UNICODE);
    }
}
