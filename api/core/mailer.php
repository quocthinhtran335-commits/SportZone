<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

// Email drivers: smtp (PHPMailer/Gmail), log (local .eml) or mail (PHP mail()).
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

function mail_config(): array {
    global $config;
    $m = $config['mail'] ?? [];
    return $m + [
        'driver' => 'log', 'host' => '', 'port' => 587, 'username' => '', 'password' => '',
        'encryption' => 'tls', 'from' => 'no-reply@sportzone.local', 'from_name' => 'SportZone', 'timeout' => 15, 'async' => false,
    ];
}

function mail_line(string $s): string { return trim(str_replace(["\r", "\n"], ' ', $s)); }

function mail_header_text(string $s): string {
    return preg_match('/^[\x20-\x7E]*$/D', $s) === 1 ? $s : '=?UTF-8?B?' . base64_encode($s) . '?=';
}

// Keep the local log driver deterministic and compatible with existing tests/tools.
function mail_build(array $cfg, string $to, string $subject, string $html, string $text): string {
    $boundary = 'sz-' . bin2hex(random_bytes(12));
    $from = mail_line((string)$cfg['from']);
    $fromName = mail_line((string)$cfg['from_name']);
    $to = mail_line($to);
    $subject = mail_line($subject);
    $domain = substr((string)strrchr($from, '@'), 1) ?: 'sportzone.local';
    $headers = [
        'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
        'From: ' . mail_header_text($fromName) . ' <' . $from . '>',
        'To: <' . $to . '>',
        'Subject: ' . mail_header_text($subject),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
    ];
    $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($text), 76, "\r\n")
        . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html), 76, "\r\n")
        . "--$boundary--\r\n";
    return implode("\r\n", $headers) . "\r\n\r\n" . $body;
}

function mail_enqueue(string $to, string $subject, string $html, string $text): int {
    $to = strtolower(trim($to));
    if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        throw new InvalidArgumentException('Địa chỉ email không hợp lệ.');
    }
    query(
        'INSERT INTO Mail_Outbox (recipient_email, subject, html_body, text_body) VALUES (?, ?, ?, ?)',
        [$to, mb_substr(mail_line($subject), 0, 255, 'UTF-8'), $html, $text]
    );
    return (int)db()->lastInsertId();
}

function mail_deliver_now(string $to, string $subject, string $html, string $text): bool {
    if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        throw new InvalidArgumentException('Địa chỉ email không hợp lệ.');
    }
    $cfg = mail_config();
    $driver = strtolower((string)$cfg['driver']);
    try {
        if ($driver === 'log') return mail_log_write($cfg, $to, mail_build($cfg, $to, $subject, $html, $text));
        if ($driver === 'smtp') { phpmailer_send($cfg, $to, $subject, $html, $text); return true; }
        if ($driver === 'mail') {
            $headers = 'From: ' . mail_header_text((string)$cfg['from_name']) . ' <' . mail_line((string)$cfg['from']) . ">\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8";
            return mail($to, mail_header_text($subject), $html, $headers);
        }
        throw new RuntimeException('MAIL_DRIVER không hợp lệ: ' . $driver);
    } catch (Throwable $e) {
        error_log('SportZone mail: ' . $e->getMessage());
        return false;
    }
}

function mail_send(string $to, string $subject, string $html, string $text): bool {
    $cfg = mail_config();
    if (!empty($cfg['async'])) {
        try {
            mail_enqueue($to, $subject, $html, $text);
            return true;
        } catch (Throwable $e) {
            error_log('SportZone mail queue: ' . $e->getMessage());
            return false;
        }
    }
    return mail_deliver_now($to, $subject, $html, $text);
}

function phpmailer_send(array $cfg, string $to, string $subject, string $html, string $text): void {
    $host = trim((string)$cfg['host']);
    $username = trim((string)$cfg['username']);
    $password = (string)$cfg['password'];
    $from = mail_line((string)$cfg['from']);
    if ($host === '') throw new RuntimeException('Chưa cấu hình MAIL_HOST.');
    if ($from === '' || filter_var($from, FILTER_VALIDATE_EMAIL) === false) throw new RuntimeException('MAIL_FROM không hợp lệ.');
    if ($username !== '' && $password === '') throw new RuntimeException('MAIL_PASSWORD đang trống.');

    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $host;
    $mail->Port = (int)$cfg['port'];
    $mail->Timeout = max(1, (int)$cfg['timeout']);
    $mail->SMTPAuth = $username !== '';
    if ($mail->SMTPAuth) {
        $mail->Username = $username;
        $mail->Password = $password;
    }
    $encryption = strtolower(trim((string)$cfg['encryption']));
    if ($encryption === 'ssl' || $encryption === 'smtps') $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
    elseif ($encryption === 'tls' || $encryption === 'starttls') $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    elseif ($encryption !== '' && $encryption !== 'none') throw new RuntimeException('MAIL_ENCRYPTION phải là tls, ssl hoặc none.');
    $mail->CharSet = PHPMailer::CHARSET_UTF8;
    $mail->setFrom($from, mail_line((string)$cfg['from_name']));
    $mail->addAddress(mail_line($to));
    $mail->Subject = $subject;
    $mail->isHTML(true);
    $mail->Body = $html;
    $mail->AltBody = $text;
    $mail->send();
}

function mail_log_write(array $cfg, string $to, string $raw): bool {
    $dir = dirname(__DIR__, 2) . '/storage/mail';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new RuntimeException('Không tạo được storage/mail.');
    $safe = preg_replace('/[^a-z0-9]+/i', '-', strtolower($to));
    $name = gmdate('Ymd-His') . '-' . substr($safe, 0, 40) . '-' . bin2hex(random_bytes(4)) . '.eml';
    if (file_put_contents($dir . '/' . $name, $raw) === false) throw new RuntimeException('Không ghi được file email.');
    return true;
}
