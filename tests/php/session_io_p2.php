<?php
// Session I/O regression: real PHP file sessions, disposable database, no SMTP/Gemini network.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

ob_start();
define('SPORTZONE_CHAT_LIB_ONLY', true);
require_once __DIR__ . '/../../api/chat.php';
require_once __DIR__ . '/../../api/core/auth.php';

function io_check(bool $pass, string $label): void {
    if (!$pass) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}

$tag = bin2hex(random_bytes(6));
$testDb = 'sportzone_session_io_' . $tag;
$sessionDir = sys_get_temp_dir() . '/sportzone-session-io-' . $tag;
mkdir($sessionDir, 0700);
$server = new PDO(
    "mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$server->exec("USE `$testDb`");
$config['db_name'] = $testDb;
$config['gemini_api_key'] = 'test-key-no-network';
$config['mail'] = ['driver' => 'log', 'from' => 'no-reply@sportzone.local', 'from_name' => 'SportZone Test'];
$config['app_url'] = 'http://localhost/SportZone';
$schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
db()->exec(preg_replace('/^(?:CREATE DATABASE|USE )[^\n]*\n/m', '', $schema));

$mailFiles = static fn(): array => glob(dirname(__DIR__, 2) . '/storage/mail/*-session-lock-' . $tag . '-example-com-*.eml') ?: [];
$email = "session-lock-$tag@example.com";
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
ini_set('session.save_path', $sessionDir);
ini_set('session.serialize_handler', 'php_serialize');
ini_set('session.cache_limiter', '');
$sessionObserver = new class extends SessionHandler {
    public $onWrite = null;
    public function write(string $id, string $data): bool {
        if ($this->onWrite) ($this->onWrite)();
        return parent::write($id, $data);
    }
};
session_set_save_handler($sessionObserver, true);

try {
    start_app_session();
    $csrf = $_SESSION['csrf'];
    $sessionFile = $sessionDir . '/sess_' . session_id();
    $GLOBALS['sportzone_chat_http_transport'] = static function (array $payload) use ($csrf, $sessionFile, $server): array {
        io_check(session_status() === PHP_SESSION_NONE, 'Gemini fake starts after the PHP session is closed');
        $fh = fopen($sessionFile, 'r+');
        io_check($fh !== false && flock($fh, LOCK_EX | LOCK_NB), 'Same session file can be locked while Gemini is outstanding');
        $saved = unserialize(stream_get_contents($fh), ['allowed_classes' => false]);
        io_check($saved['csrf'] === $csrf && strlen($saved['chat_guest_token']) === 64, 'CSRF and guest chat token persisted before releasing');
        $sid = (int)$saved['chat_session_id'];
        $userCount = $server->query("SELECT COUNT(*) FROM Chat_Messages WHERE sender_type='USER' AND session_id=$sid")->fetchColumn();
        io_check((int)$userCount === 1, 'Independent DB connection sees user message before Gemini');
        $saved['concurrent_tab'] = 'preserved';
        rewind($fh);
        ftruncate($fh, 0);
        fwrite($fh, serialize($saved));
        fclose($fh);
        return ['candidates' => [['content' => ['parts' => [['text' => 'Phản hồi thử từ Gemini giả.']]]]]];
    };
    $result = chat_handle_post(['message' => 'Cửa hàng có giày chạy bộ không?']);
    io_check(isset($result['userMessageId'], $result['replyMessageId']), 'Response still includes the user and reply IDs');
    start_app_session();
    io_check($_SESSION['concurrent_tab'] === 'preserved' && chat_session(false) !== null, 'Next request sees the concurrent write and existing chat');
    io_check(count(chat_fetch_history((int)$_SESSION['chat_session_id'])) === 2, 'History includes both messages in the same chat');

    $beforeWrite = [];
    $expect = 'VERIFY_EMAIL';
    $sessionObserver->onWrite = static function () use (&$beforeWrite, &$expect, $mailFiles, $server): void {
        $stmt = $server->prepare("SELECT COUNT(*) FROM Auth_Tokens WHERE purpose=? AND used_at IS NULL AND revoked_at IS NULL");
        $stmt->execute([$expect]);
        $beforeWrite[] = ['mailCount' => count($mailFiles()), 'tokens' => (int)$stmt->fetchColumn()];
    };
    $_SESSION['io_fixture'] = 'signup';
    $signup = auth_signup($email, 'FakePassword123!', 'Session Fixture');
    io_check($signup['sent'] && session_status() === PHP_SESSION_NONE, 'Signup dispatch releases the active PHP session');
    io_check($beforeWrite === [['mailCount' => 0, 'tokens' => 1]] && count($mailFiles()) === 1, 'Verify token is committed before session release and mail dispatch');

    start_app_session();
    $_SESSION['io_fixture'] = 'resend';
    io_check(auth_resend_verification($email) && session_status() === PHP_SESSION_NONE, 'Resend dispatch releases the PHP session');
    io_check($beforeWrite[1] === ['mailCount' => 1, 'tokens' => 1] && count($mailFiles()) === 2, 'Resend replaces the active token before mail');

    start_app_session();
    $expect = 'RESET_PASSWORD';
    $_SESSION['io_fixture'] = 'reset';
    io_check(auth_request_password_reset($email) && session_status() === PHP_SESSION_NONE, 'Reset dispatch releases the PHP session');
    io_check($beforeWrite[2] === ['mailCount' => 2, 'tokens' => 1] && count($mailFiles()) === 3, 'Reset token exists before releasing the session and writing email');

    start_app_session();
    $_SESSION['io_fixture'] = 'duplicate';
    $duplicate = auth_signup($email, 'AnotherFakePass!', 'Duplicate');
    io_check($duplicate['duplicate'] && $duplicate['sent'] && session_status() === PHP_SESSION_NONE, 'Duplicate notice dispatch also releases session');
    io_check($beforeWrite[3] === ['mailCount' => 3, 'tokens' => 1] && count($mailFiles()) === 4, 'Duplicate notice does not create another reset token');
} finally {
    unset($GLOBALS['sportzone_chat_http_transport']);
    $sessionObserver->onWrite = null;
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    foreach ($mailFiles() as $path) unlink($path);
    foreach (glob($sessionDir . '/sess_*') ?: [] as $path) unlink($path);
    rmdir($sessionDir);
    $server->exec("DROP DATABASE `$testDb`");
}
