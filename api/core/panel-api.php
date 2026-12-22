<?php
// Helper dùng chung cho api/admin.php và api/staff.php (trả thông tin phiên và chuẩn hóa lỗi JSON).
declare(strict_types=1);

function panel_me_response(): void {
    $u = account(false);
    out([
        'csrf' => $_SESSION['csrf'],
        'isAdmin' => (bool)($u && $u['role'] === 'ADMIN'),
        'user' => $u ? [
            'id' => (int)$u['user_id'],
            'email' => $u['email'],
            'name' => $u['full_name'],
            'role' => $u['role'],
        ] : null,
    ]);
}

function panel_json_error(Throwable $e, string $logPrefix): never {
    $status = 500;
    $message = 'Không xử lý được yêu cầu. Kiểm tra MySQL, api/core/config.php và nhật ký PHP.';
    $code = '';
    if ($e instanceof PDOException) {
        $no = (int)($e->errorInfo[1] ?? 0);
        if ($no === 1062) {
            $status = 409;
            $message = 'Giá trị bị trùng với một bản ghi khác (mã, slug, SKU…).';
        } elseif ($no === 1451 || $no === 1452) {
            $status = 409;
            $message = 'Thao tác bị chặn vì dữ liệu còn liên kết với bản ghi khác.';
        } elseif ($no === 4025 || $no === 3819) {
            $status = 422;
            $message = 'Giá trị vi phạm ràng buộc dữ liệu của database.';
            error_log($logPrefix . ': ' . $e->getMessage());
        } else {
            error_log($logPrefix . ': ' . $e->getMessage());
        }
    } elseif ($e instanceof RuntimeException && $e->getCode() >= 400 && $e->getCode() < 500) {
        $status = (int)$e->getCode();
        $message = $e->getMessage();
        if ($e instanceof ApiError) {
            $code = $e->apiCode;
        }
    } elseif ($e instanceof JsonException) {
        $status = 400;
        $message = 'Dữ liệu JSON không hợp lệ.';
    } else {
        error_log($logPrefix . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    }
    // Sau khi một phản hồi stream đã bắt đầu, không chèn JSON vào dữ liệu tệp.
    if (headers_sent()) {
        error_log($logPrefix . ': Could not send error response after output started (HTTP ' . $status . ').');
        exit;
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header_remove('Content-Disposition');
    echo json_encode(['ok' => false, 'error' => $message, 'code' => $code], JSON_UNESCAPED_UNICODE);
    exit;
}
