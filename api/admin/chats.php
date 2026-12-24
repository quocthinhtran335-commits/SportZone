<?php
declare(strict_types=1);
// Hội thoại của trợ lý AI với khách (Chat_Sessions / Chat_Messages) — chỉ xem.
function a_chats(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    $rows = query("SELECT s.session_id, s.user_id, s.status, s.created_at, s.updated_at, u.full_name, u.email,
        (SELECT COUNT(*) FROM Chat_Messages m WHERE m.session_id = s.session_id) AS message_count,
        (SELECT m2.message FROM Chat_Messages m2 WHERE m2.session_id = s.session_id ORDER BY m2.message_id DESC LIMIT 1) AS last_message
        FROM Chat_Sessions s
        LEFT JOIN Users u ON u.user_id = s.user_id
        ORDER BY s.updated_at DESC
        LIMIT 100")->fetchAll();
    return ['rows' => array_map(static fn(array $r): array => cast($r, ['session_id', 'user_id', 'message_count'], [], ['created_at', 'updated_at']), $rows)];
}
function a_chat(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    $id = get_int('id', 0, 0, 2147483647);
    $s = one('SELECT s.session_id, s.user_id, s.status, s.created_at, s.updated_at, u.full_name, u.email FROM Chat_Sessions s LEFT JOIN Users u ON u.user_id = s.user_id WHERE s.session_id = ?', [$id]);
    if (!$s) fail('Không tìm thấy phiên chat.', 404);
    $messages = query(
        'SELECT message_id, sender_type, message, created_at
         FROM (
             SELECT message_id, sender_type, message, created_at
             FROM Chat_Messages
             WHERE session_id = ?
             ORDER BY message_id DESC
             LIMIT 500
         ) recent
         ORDER BY message_id ASC',
        [$id]
    )->fetchAll();
    return [
        'session' => cast($s, ['session_id', 'user_id'], [], ['created_at', 'updated_at']),
        'messages' => array_map(static fn(array $m): array => cast($m, ['message_id'], [], ['created_at']), $messages),
    ];
}
