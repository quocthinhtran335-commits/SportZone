<?php
require_once __DIR__ . '/../core/image-url.php';
// Hàm dùng chung cho API quản trị (api/admin.php). Không gọi trực tiếp từ trình duyệt.
// Thời gian trong DB luôn là UTC; giao diện quản trị dùng giờ Việt Nam (UTC+7).

const VN_HOURS = 7;
const ORDER_STATUSES = ['PENDING', 'PROCESSING', 'SHIPPING', 'DELIVERED', 'CANCELLED', 'RETURNED'];
const ORDER_LABEL = ['PENDING' => 'Chờ xác nhận', 'PROCESSING' => 'Đang chuẩn bị', 'SHIPPING' => 'Đang giao hàng', 'DELIVERED' => 'Đã giao hàng', 'CANCELLED' => 'Đã hủy', 'RETURNED' => 'Đã trả hàng'];
const SHIP_LABEL = ['PENDING' => 'Chờ lấy hàng', 'PICKED_UP' => 'Đã bàn giao vận chuyển', 'IN_TRANSIT' => 'Đang vận chuyển', 'DELIVERED' => 'Giao thành công', 'FAILED' => 'Giao thất bại', 'RETURNED' => 'Hoàn về kho', 'CANCELLED' => 'Đã hủy vận đơn'];

function out($data = null): void {
    echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

if (!function_exists('require_staff_or_admin_actor')) {
    function require_staff_or_admin_actor(array $actor): void {
        if (!in_array($actor['role'] ?? '', ['STAFF', 'ADMIN'], true)) fail('Khu vực chỉ dành cho nhân viên và quản trị viên.', 403);
    }
}
if (!function_exists('require_admin_actor')) {
    function require_admin_actor(array $actor, string $msg = 'Thao tác này chỉ quản trị viên được thực hiện.'): void {
        if (($actor['role'] ?? '') !== 'ADMIN') fail($msg, 403);
    }
}

// ── Đọc và kiểm tra dữ liệu vào ────────────────────────────────────────────
function str_in(array $d, string $k, int $max, int $min = 1, string $label = ''): string {
    $label = $label ?: $k;
    $v = $d[$k] ?? null;
    if (is_int($v) || is_float($v)) $v = (string)$v;
    if (!is_string($v)) fail('Thiếu thông tin: ' . $label);
    $v = trim($v);
    $n = mb_strlen($v, 'UTF-8');
    if ($n < $min) fail('Vui lòng nhập: ' . $label);
    if ($n > $max) fail($label . ' tối đa ' . $max . ' ký tự.');
    return $v;
}
function str_opt(array $d, string $k, int $max, string $label = ''): ?string {
    $v = $d[$k] ?? null;
    if ($v === null) return null;
    if (is_int($v) || is_float($v)) $v = (string)$v;
    if (!is_string($v)) fail('Giá trị không hợp lệ: ' . ($label ?: $k));
    $v = trim($v);
    if ($v === '') return null;
    if (mb_strlen($v, 'UTF-8') > $max) fail(($label ?: $k) . ' tối đa ' . $max . ' ký tự.');
    return $v;
}
function num_in(array $d, string $k, int $min, int $max, string $label = ''): int {
    $v = $d[$k] ?? null;
    if (is_string($v)) $v = trim($v);
    if ($v === null || $v === '' || is_bool($v) || filter_var($v, FILTER_VALIDATE_INT) === false || (int)$v < $min || (int)$v > $max)
        fail(($label ?: $k) . ' phải là số nguyên từ ' . number_format($min, 0, ',', '.') . ' đến ' . number_format($max, 0, ',', '.') . '.');
    return (int)$v;
}
function num_opt(array $d, string $k, int $min, int $max, string $label = ''): ?int {
    $v = $d[$k] ?? null;
    if ($v === null || $v === '') return null;
    return num_in($d, $k, $min, $max, $label);
}
function enum_in(array $d, string $k, array $allowed, string $label = ''): string {
    $v = $d[$k] ?? null;
    if (!is_string($v) || !in_array($v, $allowed, true)) fail('Giá trị không hợp lệ: ' . ($label ?: $k));
    return $v;
}
function bool_in(array $d, string $k, bool $default = false): bool {
    if (!array_key_exists($k, $d)) return $default;
    return filter_var($d[$k], FILTER_VALIDATE_BOOLEAN);
}
function get_str(string $k, int $max = 100): string {
    $v = $_GET[$k] ?? '';
    return is_string($v) ? mb_substr(trim($v), 0, $max, 'UTF-8') : '';
}
function get_enum(string $k, array $allowed): string {
    $v = $_GET[$k] ?? '';
    return is_string($v) && in_array($v, $allowed, true) ? $v : '';
}
function get_int(string $k, int $default, int $min, int $max): int {
    $v = $_GET[$k] ?? null;
    if ($v === null || filter_var($v, FILTER_VALIDATE_INT) === false) return $default;
    return max($min, min($max, (int)$v));
}
function like(string $s): string { return '%' . addcslashes($s, '%_\\') . '%'; }

function page_args(int $defaultSize = 20): array {
    $page = get_int('page', 1, 1, 100000);
    $size = get_int('size', $defaultSize, 5, 100);
    return [$page, $size, ($page - 1) * $size];
}
function paged(array $rows, int $total, int $page, int $size): array {
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'size' => $size, 'pages' => max(1, (int)ceil($total / $size))];
}

// Ép kiểu một dòng kết quả để JSON gọn: số nguyên, boolean, thời gian UTC dạng ISO.
function cast(array $r, array $ints = [], array $bools = [], array $times = []): array {
    foreach ($ints as $k) if (array_key_exists($k, $r) && $r[$k] !== null) $r[$k] = (int)$r[$k];
    foreach ($bools as $k) if (array_key_exists($k, $r)) $r[$k] = (bool)$r[$k];
    foreach ($times as $k) if (!empty($r[$k])) $r[$k] = str_replace(' ', 'T', $r[$k]) . 'Z';
    return $r;
}

// ── Thời gian ──────────────────────────────────────────────────────────────
function vn_today(int $offsetDays = 0): string {
    return gmdate('Y-m-d', time() + VN_HOURS * 3600 + $offsetDays * 86400);
}
function date_arg(string $key): ?string {
    $v = $_GET[$key] ?? '';
    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return null;
    $d = DateTime::createFromFormat('!Y-m-d', $v, new DateTimeZone('UTC'));
    return $d && $d->format('Y-m-d') === $v ? $v : null;
}
function vn_start_utc(string $date): string { return gmdate('Y-m-d H:i:s', strtotime($date . ' 00:00:00 UTC') - VN_HOURS * 3600); }
function vn_end_utc(string $date): string { return gmdate('Y-m-d H:i:s', strtotime($date . ' 00:00:00 UTC') + 86400 - VN_HOURS * 3600); }
// 'YYYY-MM-DDTHH:MM' theo giờ Việt Nam → 'YYYY-MM-DD HH:MM:SS' UTC
function local_to_utc(?string $v, string $label): ?string {
    if ($v === null || $v === '') return null;
    $d = false;
    foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i'] as $f) {
        $d = DateTime::createFromFormat('!' . $f, $v, new DateTimeZone('+07:00'));
        if ($d && $d->format($f) === $v) break;
        $d = false;
    }
    if (!$d) fail('Thời gian không hợp lệ: ' . $label);
    $d->setTimezone(new DateTimeZone('UTC'));
    return $d->format('Y-m-d H:i:s');
}

// ── Chuỗi ──────────────────────────────────────────────────────────────────
function slugify(string $s): string {
    $s = mb_strtolower(trim($s), 'UTF-8');
    $map = ['a' => 'àáạảãâầấậẩẫăằắặẳẵ', 'e' => 'èéẹẻẽêềếệểễ', 'i' => 'ìíịỉĩ', 'o' => 'òóọỏõôồốộổỗơờớợởỡ', 'u' => 'ùúụủũưừứựửữ', 'y' => 'ỳýỵỷỹ', 'd' => 'đ'];
    foreach ($map as $base => $chars) {
        foreach (preg_split('//u', $chars, -1, PREG_SPLIT_NO_EMPTY) as $c) $s = str_replace($c, $base, $s);
    }
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim($s, '-');
}
function valid_slug(string $s): bool { return (bool)preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $s) && strlen($s) <= 150; }

// Chỉ cho phép đường dẫn ảnh tương đối trong website hoặc URL http(s) hợp lệ.
function valid_image_url(string $u): bool {
    return product_image_url_is_public($u);
}

// transaction() đã quản lý toàn bộ retry deadlock/timeout; không lặp thêm ở lớp admin.
function tx(callable $fn) {
    return transaction($fn);
}

// Câu SQL chọn thanh toán "đại diện" của đơn: ưu tiên SUCCESS, sau đó lần thử mới nhất.
function eff_payment_sql(string $orderAlias = 'o'): string {
    return "(SELECT pp.payment_id FROM Payments pp WHERE pp.order_id={$orderAlias}.order_id ORDER BY (pp.payment_status='SUCCESS') DESC, pp.payment_id DESC LIMIT 1)";
}

// Ghi lịch sử đơn hàng (Order_Tracking) — luôn gọi trong cùng transaction với thay đổi.
function track(int $orderId, string $status, string $note, int $actorId): void {
    query('INSERT INTO Order_Tracking (order_id,status_update,note,changed_by) VALUES (?,?,?,?)', [$orderId, $status, mb_substr($note, 0, 500, 'UTF-8'), $actorId]);
}

// Ghi nhật ký kiểm toán quản trị (Admin_Audit_Logs) — gọi trong cùng transaction nếu có.
function audit_log(array $actor, string $action, string $targetType, $targetId = null, ?string $summary = null, ?array $details = null): void {
    $actorUserId = isset($actor['user_id']) && (int)$actor['user_id'] > 0 ? (int)$actor['user_id'] : null;
    $actorRole = mb_substr((string)(($actor['role'] ?? '') !== '' ? $actor['role'] : 'ADMIN'), 0, 20, 'UTF-8');
    $action = mb_substr($action, 0, 80, 'UTF-8');
    $targetType = mb_substr($targetType, 0, 50, 'UTF-8');
    $targetIdStr = $targetId !== null ? mb_substr((string)$targetId, 0, 80, 'UTF-8') : '';
    $summaryStr = $summary !== null ? mb_substr($summary, 0, 500, 'UTF-8') : null;
    $detailsJson = null;
    if ($details !== null) {
        $encoded = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $detailsJson = $encoded !== false ? $encoded : null;
    }
    $ip = client_ip();
    $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);

    query(
        'INSERT INTO Admin_Audit_Logs (actor_user_id,actor_role,action,target_type,target_id,summary,details,ip,user_agent,created_at) VALUES (?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
        [$actorUserId, $actorRole, $action, $targetType, $targetIdStr, $summaryStr, $detailsJson, $ip, $ua]
    );
}

// Đọc nhật ký kiểm toán quản trị có phân trang và lọc.
function a_audit_logs(?array $admin = null): array {
    if ($admin !== null) require_admin_actor($admin);
    [$page, $size, $offset] = page_args(30);
    $where = ['1=1'];
    $args = [];
    $auditAction = get_str('audit_action', 80);
    if ($auditAction === '') {
        $auditAction = get_str('event', 80);
    }
    if ($auditAction !== '') {
        $where[] = 'l.action=?';
        $args[] = $auditAction;
    }
    $targetType = get_str('target_type', 50);
    if ($targetType === '') {
        $targetType = get_str('targetType', 50);
    }
    if ($targetType !== '') {
        $where[] = 'l.target_type=?';
        $args[] = $targetType;
    }
    if (($q = get_str('q', 100)) !== '') {
        $l = like($q);
        $where[] = '(l.summary LIKE ? OR l.target_id LIKE ? OR u.email LIKE ? OR u.full_name LIKE ?)';
        array_push($args, $l, $l, $l, $l);
    }
    $from = 'FROM Admin_Audit_Logs l LEFT JOIN Users u ON u.user_id=l.actor_user_id';
    $w = implode(' AND ', $where);
    $total = (int)one("SELECT COUNT(*) n $from WHERE $w", $args)['n'];
    $rows = query(
        "SELECT l.audit_id,l.actor_user_id,l.actor_role,l.action,l.target_type,l.target_id,l.summary,l.details,l.ip,l.user_agent,l.created_at,
        u.full_name AS actor_name,u.email AS actor_email
        $from WHERE $w ORDER BY l.audit_id DESC LIMIT $size OFFSET $offset",
        $args
    )->fetchAll();
    $rows = array_map(function ($r) {
        $r = cast($r, ['audit_id', 'actor_user_id'], [], ['created_at']);
        if (is_string($r['details']) && $r['details'] !== '') {
            $decoded = json_decode($r['details'], true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $r['details'] = $decoded;
            }
        }
        return $r;
    }, $rows);
    return paged($rows, $total, $page, $size);
}

function money_vn($n): string { return number_format((float)$n, 0, ',', '.') . 'đ'; }
