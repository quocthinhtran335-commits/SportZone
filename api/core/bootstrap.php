<?php
declare(strict_types=1);
// Giới hạn tiền mỗi giao dịch của cửa hàng: đặt đơn, xác nhận thu và hoàn tiền.
const PAYMENT_MAX_VND = 2_000_000_000;
// Cửa sổ lớn nhất đang dùng là 60 phút; cả request và CLI phải giữ bucket
// lâu hơn mức này. Khi thêm cửa sổ dài hơn, tăng cả hai giới hạn cùng lúc.
const RATE_LIMIT_MAX_WINDOW_MINUTES = 60;
const RATE_LIMIT_RETENTION_MINUTES = 120;
// Privileged sessions have both an idle limit and an independent absolute lifetime.
const SESSION_PRIVILEGED_IDLE_MINUTES = 30;
const SESSION_PRIVILEGED_ABSOLUTE_MINUTES = 720;
const SESSION_CUSTOMER_IDLE_MINUTES = 10080;
const SESSION_CUSTOMER_ABSOLUTE_MINUTES = 43200;

$config = require __DIR__ . '/config.php';
if (PHP_SAPI !== 'cli') {
    $cfgErrors = config_validate($config, true);
    if ($cfgErrors !== []) {
        error_log('SportZone production config error: ' . implode(' | ', $cfgErrors));
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'ok' => false,
            'error' => 'Cấu hình production không hợp lệ hoặc yêu cầu HTTPS.',
            'code' => 'CONFIG_INVALID',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
function apply_security_headers(bool $isApi = true): void {
    global $config;
    if (headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    if ($isApi) {
        header('Cache-Control: no-store');
    }
    if (($config['app_env'] ?? 'local') === 'production' && config_is_https_request($config)) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}
function start_app_session(): void {
    global $config;
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(32));
        return;
    }
    $scriptName = (string)($_SERVER['SCRIPT_NAME'] ?? '/api/index.php');
    $path = rtrim(str_replace('\\', '/', dirname(dirname($scriptName))), '/') . '/';
    session_name('SPORTZONESESSID');
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => (($config['app_env'] ?? 'local') === 'production' || config_is_https_request($config)),
        'samesite' => 'Lax',
        'path' => $path,
    ]);
    session_start();
    $_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(32));
}
function db(): PDO {
    global $config;
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};dbname={$config['db_name']};charset=utf8mb4", $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false]);
        $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}
function query(string $sql, array $params=[]): PDOStatement { $s=db()->prepare($sql); $s->execute($params); return $s; }
function one(string $sql, array $params=[]): ?array { $v=query($sql,$params)->fetch(); return $v===false?null:$v; }
class ApiError extends RuntimeException {
    public string $apiCode;
    public function __construct(string $message,int $status=422,string $code='') { parent::__construct($message,$status); $this->apiCode=$code; }
}
function fail(string $message, int $status=422, string $code=''): void { throw new ApiError($message,$status,$code); }
// Content-Length is only an early check. Bound the actual read before decoding JSON.
function read_json_body(int $limit, string $input = 'php://input'): array {
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit) fail('Yêu cầu quá lớn.', 413);
    $raw = file_get_contents($input, false, null, 0, $limit + 1);
    if ($raw === false) fail('Không đọc được dữ liệu yêu cầu.', 400);
    if (strlen($raw) > $limit) fail('Yêu cầu quá lớn.', 413);
    $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($data)) fail('Dữ liệu không hợp lệ.');
    return $data;
}
function transaction(callable $fn) {
    if (db()->inTransaction()) {
        return $fn();
    }
    for ($try = 1; ; $try++) {
        db()->beginTransaction();
        try {
            $v = $fn();
            db()->commit();
            return $v;
        } catch (PDOException $e) {
            if (db()->inTransaction()) db()->rollBack();
            $no = (int)($e->errorInfo[1] ?? 0);
            if (($no === 1213 || $no === 1205) && $try < 3) {
                usleep(120000 * $try);
                continue;
            }
            throw $e;
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            throw $e;
        }
    }
}
function strval_input(array $data,string $key,int $max=255,int $min=1): string {
    if (!isset($data[$key]) || !is_string($data[$key])) fail('Thiếu thông tin: '.$key);
    $s=trim($data[$key]); $len=mb_strlen($s,'UTF-8');
    if($len<$min||$len>$max) fail('Độ dài không hợp lệ: '.$key);
    return $s;
}
function int_input(array $data,string $key,int $min,int $max): int {
    $v=$data[$key]??null;
    if(filter_var($v,FILTER_VALIDATE_INT)===false || (int)$v<$min || (int)$v>$max) fail('Giá trị không hợp lệ: '.$key);
    return (int)$v;
}
function account(bool $required=true): ?array {
    $had=isset($_SESSION['uid']);
    $u=$had?one('SELECT user_id,email,full_name,phone,role,status,password_hash,email_verified_at FROM Users WHERE user_id=?',[$_SESSION['uid']]):null;
    $ok=$u && $u['status']==='ACTIVE' && hash_equals($_SESSION['auth_stamp']??'', hash('sha256',$u['password_hash'])) && session_check((int)$u['user_id']);
    if(!$ok) { unset($_SESSION['uid'],$_SESSION['auth_stamp'],$_SESSION['sid'],$_SESSION['sid_seen']); $u=null; }
    if(!$u && $required) {
        if($had) fail('Tài khoản đã đăng nhập ở thiết bị khác hoặc phiên đã hết hạn. Vui lòng đăng nhập lại.',401,'SESSION_REPLACED');
        fail('Vui lòng đăng nhập.',401);
    }
    return $u;
}
function client_ip(): string {
    global $config;
    $remote = config_ip_address($_SERVER['REMOTE_ADDR'] ?? null);
    if ($remote === null) return 'local';
    $trusted = config_trusted_proxy_ips($config);
    if (!isset($trusted[$remote])) return $remote;
    $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    if (!is_string($forwarded) || $forwarded === '' || strlen($forwarded) > 4096) return $remote;
    $hops = explode(',', $forwarded, 33);
    if (count($hops) > 32) return $remote;
    // Peel only known proxy hops. Anything to the left of the client-facing hop
    // may come from the client and must not determine its identity.
    for ($i = count($hops) - 1; $i >= 0; $i--) {
        $ip = config_ip_address(trim($hops[$i], " \t"));
        if ($ip === null) return $remote;
        if (!isset($trusted[$ip])) return $ip;
    }
    return $remote;
}
// Một tài khoản chỉ có đúng một phiên: khoá chính user_id bảo đảm điều này ở tầng dữ liệu.
function session_issue(array $u): void {
    $token=bin2hex(random_bytes(32));
    query('INSERT INTO User_Sessions (user_id,token_hash,ip,user_agent,created_at,last_seen_at) VALUES (?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())
           ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),ip=VALUES(ip),user_agent=VALUES(user_agent),created_at=UTC_TIMESTAMP(),last_seen_at=UTC_TIMESTAMP()',
        [(int)$u['user_id'],hash('sha256',$token),client_ip(),substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,255)]);
    $_SESSION['sid']=$token; $_SESSION['sid_seen']=time();
}
// Pass only static SQL expressions from the caller, never request values.
function session_expiry_sql(string $roleExpr, string $createdExpr, string $seenExpr): string {
    $privIdle = SESSION_PRIVILEGED_IDLE_MINUTES;
    $privAbsolute = SESSION_PRIVILEGED_ABSOLUTE_MINUTES;
    $custIdle = SESSION_CUSTOMER_IDLE_MINUTES;
    $custAbsolute = SESSION_CUSTOMER_ABSOLUTE_MINUTES;
    return "(CASE WHEN $roleExpr IN ('ADMIN','STAFF') THEN
        ($seenExpr <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL $privIdle MINUTE)
        OR $createdExpr <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL $privAbsolute MINUTE))
        ELSE ($seenExpr <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL $custIdle MINUTE)
        OR $createdExpr <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL $custAbsolute MINUTE)) END)";
}

function session_check(int $userId): bool {
    $token = $_SESSION['sid'] ?? null;
    if (!is_string($token) || strlen($token) !== 64) return false;
    $hash = hash('sha256', $token);
    $expiry = session_expiry_sql('u.role', 's.created_at', 's.last_seen_at');
    $row = one("SELECT s.token_hash,u.role FROM User_Sessions s JOIN Users u ON u.user_id=s.user_id
        WHERE s.user_id=? AND u.status='ACTIVE' AND NOT $expiry", [$userId]);
    if (!$row || !hash_equals($row['token_hash'], $hash)) return false;
    if (time() - (int)($_SESSION['sid_seen'] ?? 0) >= 60) {
        // Never refresh a replacement token (or resurrect an expired row).
        // The exact hash is revoked on account changes. Updating only the
        // session row avoids taking Users locks in reverse order.
        $roleSql = in_array($row['role'], ['ADMIN','STAFF'], true) ? "'ADMIN'" : "'CUSTOMER'";
        $touchExpiry = session_expiry_sql($roleSql, 'created_at', 'last_seen_at');
        $seen = query("UPDATE User_Sessions SET last_seen_at=UTC_TIMESTAMP()
            WHERE user_id=? AND token_hash=? AND NOT $touchExpiry", [$userId, $hash]);
        if ($seen->rowCount() === 0) {
            // A timestamp written in this same second can legitimately be a no-op.
            $current = one("SELECT 1 FROM User_Sessions s JOIN Users u ON u.user_id=s.user_id
                WHERE s.user_id=? AND s.token_hash=? AND u.status='ACTIVE' AND NOT $expiry", [$userId, $hash]);
            if (!$current) return false;
        }
        $_SESSION['sid_seen'] = time();
    }
    return true;
}
function session_revoke(int $userId, ?string $token = null): void {
    if ($token !== null) {
        if (strlen($token) === 64) {
            query('DELETE FROM User_Sessions WHERE user_id=? AND token_hash=?', [$userId, hash('sha256', $token)]);
        }
        return;
    }
    query('DELETE FROM User_Sessions WHERE user_id=?', [$userId]);
}
function revoke_password_reset_tokens(int $userId, ?int $excludeTokenId = null): void {
    if ($excludeTokenId !== null) {
        query("UPDATE Auth_Tokens SET revoked_at=UTC_TIMESTAMP() WHERE user_id=? AND purpose='RESET_PASSWORD' AND used_at IS NULL AND revoked_at IS NULL AND token_id<>?", [$userId, $excludeTokenId]);
        return;
    }
    query("UPDATE Auth_Tokens SET revoked_at=UTC_TIMESTAMP() WHERE user_id=? AND purpose='RESET_PASSWORD' AND used_at IS NULL AND revoked_at IS NULL", [$userId]);
}
function revoke_email_verification_tokens(int $userId): void {
    query("UPDATE Auth_Tokens SET revoked_at=UTC_TIMESTAMP()
        WHERE user_id=? AND purpose='VERIFY_EMAIL' AND used_at IS NULL AND revoked_at IS NULL", [$userId]);
}
function user_revoke_auth_state(int $userId, ?int $excludeResetTokenId = null): void {
    session_revoke($userId);
    revoke_password_reset_tokens($userId, $excludeResetTokenId);
}
function admin(): array { $u=account(); if($u['role']!=='ADMIN') fail('Chỉ quản trị viên được thực hiện thao tác này.',403); return $u; }
function lock_user(int $id): void { query('SELECT user_id FROM Users WHERE user_id=? FOR UPDATE',[$id]); }
function throttle(string $purpose,string $identity,int $limit,int $windowMinutes=15): void {
    if ($windowMinutes < 1 || $windowMinutes > RATE_LIMIT_MAX_WINDOW_MINUTES
        || RATE_LIMIT_MAX_WINDOW_MINUTES >= RATE_LIMIT_RETENTION_MINUTES) {
        throw new LogicException('Invalid rate-limit window or bucket retention.');
    }
    $mins = $windowMinutes;
    if (random_int(1, 100) === 1) {
        $retain = RATE_LIMIT_RETENTION_MINUTES;
        query("DELETE FROM Api_Rate_Limits WHERE window_start < DATE_SUB(UTC_TIMESTAMP(), INTERVAL $retain MINUTE) LIMIT 500");
    }
    $key=hash('sha256',$purpose.'|'.$identity);
    query("INSERT INTO Api_Rate_Limits (bucket_key,attempts,window_start) VALUES (?,1,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE attempts=IF(window_start < DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$mins} MINUTE),1,attempts+1), window_start=IF(window_start < DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$mins} MINUTE),UTC_TIMESTAMP(),window_start)",[$key]);
    if((int)(one('SELECT attempts FROM Api_Rate_Limits WHERE bucket_key=?',[$key])['attempts']??0)>$limit) {
        $wait = ($mins >= 60 && $mins % 60 === 0) ? (($mins / 60) . ' giờ') : ($mins . ' phút');
        fail('Bạn thao tác quá nhiều lần. Vui lòng thử lại sau ' . $wait . '.', 429);
    }
}
function throttle_clear(string $purpose, string $identity): void {
    query('DELETE FROM Api_Rate_Limits WHERE bucket_key=?', [hash('sha256', $purpose . '|' . $identity)]);
}
