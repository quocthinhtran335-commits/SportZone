<?php
$config = [
    'app_env' => strtolower(trim((string)(getenv('APP_ENV') ?: 'local'))),
    'db_host' => getenv('DB_HOST') ?: '127.0.0.1',
    'db_port' => getenv('DB_PORT') ?: '3306',
    'db_name' => getenv('DB_NAME') ?: 'sports_shop_db',
    'db_user' => getenv('DB_USER') ?: 'root',
    'db_password' => getenv('DB_PASSWORD') ?: '',
    // Dùng để tạo liên kết tuyệt đối trong email; không dựng từ Host header để tránh link poisoning.
    'app_url' => rtrim(getenv('APP_URL') ?: 'http://localhost/SportZone', '/'),
    // Chỉ quảng bá các mã công khai này. Đặt chuỗi rỗng trong config.local.php để tắt.
    'public_coupon_codes' => 'SPORT10,FREESHIP',
    // Chỉ liệt kê IP chính xác của reverse proxy tin cậy (không dùng CIDR).
    'trusted_proxies' => [],
    'gemini_api_key' => getenv('GEMINI_API_KEY') ?: '',
    // Chỉ bật sau khi đã nhập tài khoản ngân hàng của cửa hàng.
    'bank' => ['enabled' => false, 'name' => '', 'account' => '', 'owner' => ''],
    'vietqr' => [
        'enabled' => true, 'provider' => 'vietqr',
        'bank_id' => getenv('VIETQR_BANK_ID') ?: '',
        'bank_name' => getenv('VIETQR_BANK_NAME') ?: '',
        'account_no' => getenv('VIETQR_ACCOUNT_NO') ?: '',
        'account_name' => getenv('VIETQR_ACCOUNT_NAME') ?: '',
    ],
    'payos' => [
        'client_id' => getenv('PAYOS_CLIENT_ID') ?: '',
        'api_key' => getenv('PAYOS_API_KEY') ?: '',
        'checksum_key' => getenv('PAYOS_CHECKSUM_KEY') ?: '',
        'return_url' => getenv('PAYOS_RETURN_URL') ?: 'http://localhost/SportZone/user/payment.html',
    ],

    'mail' => [
        'driver' => getenv('MAIL_DRIVER') ?: 'log',
        'host' => getenv('MAIL_HOST') ?: '',
        'port' => (int)(getenv('MAIL_PORT') ?: 587),
        'username' => getenv('MAIL_USERNAME') ?: '',
        'password' => getenv('MAIL_PASSWORD') ?: '',
        'encryption' => getenv('MAIL_ENCRYPTION') ?: 'tls',
        'from' => getenv('MAIL_FROM') ?: 'no-reply@sportzone.local',
        'from_name' => getenv('MAIL_FROM_NAME') ?: 'SportZone',
        'timeout' => 15,
        // Bật cùng cron tools/send-mail-queue.php để tránh chênh lệch độ trễ SMTP ở endpoint xác thực.
        'async' => filter_var(getenv('MAIL_ASYNC') ?: 'false', FILTER_VALIDATE_BOOLEAN),
    ],
    'vnpay' => [
        'enabled' => filter_var(getenv('VNPAY_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN),
        'tmn_code' => getenv('VNPAY_TMN_CODE') ?: '',
        'hash_secret' => getenv('VNPAY_HASH_SECRET') ?: '',
        'payment_url' => getenv('VNPAY_PAYMENT_URL') ?: 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html',
        'return_url' => getenv('VNPAY_RETURN_URL') ?: 'http://localhost/SportZone/user/vnpay-return.php',
    ],
    'chat_retention' => [
        'guest_days' => (int)(getenv('CHAT_RETENTION_GUEST_DAYS') ?: 30),
        'closed_days' => (int)(getenv('CHAT_RETENTION_CLOSED_DAYS') ?: 30),
        'user_days' => (int)(getenv('CHAT_RETENTION_USER_DAYS') ?: 90),
    ],
    // Kênh nội bộ PHP -> dịch vụ WebSocket. Chỉ bind/đăng thông báo trên loopback.
    'realtime' => [
        'publish_url' => getenv('SPORTZONE_REALTIME_PUBLISH_URL') ?: 'http://127.0.0.1:8081/internal/publish',
        'token' => getenv('SPORTZONE_REALTIME_TOKEN') ?: '',
        'timeout_ms' => (int)(getenv('SPORTZONE_REALTIME_TIMEOUT_MS') ?: 350),
    ],
];

if (!function_exists('config_ip_address')) {
    // A canonical key also maps IPv4-mapped IPv6 to the same IPv4 bucket.
    function config_ip_address($value): ?string {
        if (!is_string($value) || filter_var($value, FILTER_VALIDATE_IP) === false) return null;
        $packed = inet_pton($value);
        if ($packed === false) return null;
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat(chr(0), 10) . chr(255) . chr(255)) {
            $packed = substr($packed, 12);
        }
        return inet_ntop($packed) ?: null;
    }
}

if (!function_exists('config_trusted_proxy_ips')) {
    function config_trusted_proxy_ips(array $cfg): array {
        $proxies = $cfg['trusted_proxies'] ?? [];
        if (!is_array($proxies)) return [];
        $ips = [];
        foreach ($proxies as $proxy) {
            $ip = config_ip_address($proxy);
            if ($ip !== null) $ips[$ip] = true;
        }
        return $ips;
    }
}

if (!function_exists('config_is_https_request')) {
    function config_is_https_request(array $cfg = []): bool {
        $https = $_SERVER['HTTPS'] ?? '';
        if (!empty($https) && strtolower((string)$https) !== 'off') {
            return true;
        }
        if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }
        $remote = config_ip_address($_SERVER['REMOTE_ADDR'] ?? null);
        if ($remote === null || !isset(config_trusted_proxy_ips($cfg)[$remote])) return false;
        // The immediate proxy must overwrite this header with one value.
        return strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))) === 'https';
    }
}

if (!function_exists('config_is_localhost_url')) {
    function config_is_localhost_url(string $url): bool {
        $host = parse_url(trim($url), PHP_URL_HOST);
        if (!is_string($host)) {
            return true;
        }
        $host = rtrim(strtolower(trim($host, '[]')), '.');
        if ($host === '') {
            return true;
        }
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }
        if (str_ends_with($host, '.local') || str_ends_with($host, '.localhost')) {
            return true;
        }
        return str_contains($host, 'ten-mien-cua-ban');
    }
}

if (!function_exists('config_validate')) {
    function config_validate(array $cfg, bool $checkRequest = false): array {
        $env = strtolower(trim((string)($cfg['app_env'] ?? 'local')));
        if ($env !== 'production') {
            return [];
        }

        $errors = [];
        $appUrl = trim((string)($cfg['app_url'] ?? ''));
        if (!str_starts_with($appUrl, 'https://') || filter_var($appUrl, FILTER_VALIDATE_URL) === false || config_is_localhost_url($appUrl)) {
            $errors[] = 'app_url must be a public https:// URL in production';
        }

        if ($checkRequest && !config_is_https_request($cfg)) {
            $errors[] = 'HTTPS request is required in production';
        }

        if (trim((string)($cfg['db_password'] ?? '')) === '') {
            $errors[] = 'db_password must not be empty in production';
        }

        $mail = is_array($cfg['mail'] ?? null) ? $cfg['mail'] : [];
        $mailDriver = strtolower(trim((string)($mail['driver'] ?? 'log')));
        $mailFrom = trim((string)($mail['from'] ?? ''));
        $validMailFrom = $mailFrom !== '' && filter_var($mailFrom, FILTER_VALIDATE_EMAIL) !== false && !str_ends_with(strtolower($mailFrom), '.local');
        if ($mailDriver === 'log') {
            $errors[] = 'mail.driver cannot be log in production';
        } elseif ($mailDriver === 'smtp') {
            if (trim((string)($mail['host'] ?? '')) === '') {
                $errors[] = 'mail.host is required for smtp in production';
            }
            if (trim((string)($mail['username'] ?? '')) === '') {
                $errors[] = 'mail.username is required for smtp in production';
            }
            if (trim((string)($mail['password'] ?? '')) === '') {
                $errors[] = 'mail.password is required for smtp in production';
            }
            if (!$validMailFrom) {
                $errors[] = 'mail.from must be a valid non-.local email address in production';
            }
        } elseif ($mailDriver === 'mail') {
            if (!$validMailFrom) {
                $errors[] = 'mail.from must be a valid non-.local email address in production';
            }
        } else {
            $errors[] = 'mail.driver is invalid in production';
        }

        $vietqr = is_array($cfg['vietqr'] ?? null) ? $cfg['vietqr'] : [];
        if (!empty($vietqr['enabled'])) {
            foreach (['bank_id', 'bank_name', 'account_no', 'account_name'] as $field) {
                if (trim((string)($vietqr[$field] ?? '')) === '') {
                    $errors[] = "vietqr.$field is required when vietqr is enabled in production";
                }
            }
            $qrProvider = strtolower(trim((string)($vietqr['provider'] ?? 'vietqr')));
            if ($qrProvider === 'payos') {
                $payos = is_array($cfg['payos'] ?? null) ? $cfg['payos'] : [];
                foreach (['client_id', 'api_key', 'checksum_key'] as $field) {
                    if (trim((string)($payos[$field] ?? '')) === '') {
                        $errors[] = "payos.$field is required when vietqr.provider=payos in production";
                    }
                }
                $payosReturnUrl = trim((string)($payos['return_url'] ?? ''));
                if (!str_starts_with($payosReturnUrl, 'https://') || filter_var($payosReturnUrl, FILTER_VALIDATE_URL) === false || config_is_localhost_url($payosReturnUrl)) {
                    $errors[] = 'payos.return_url must be a public https:// URL in production';
                }
            } elseif ($qrProvider !== 'vietqr') {
                $errors[] = 'vietqr.provider is invalid in production';
            }
        }

        $vnpay = is_array($cfg['vnpay'] ?? null) ? $cfg['vnpay'] : [];
        if (!empty($vnpay['enabled'])) {
            foreach (['tmn_code', 'hash_secret'] as $field) {
                if (trim((string)($vnpay[$field] ?? '')) === '') {
                    $errors[] = "vnpay.$field is required when vnpay is enabled in production";
                }
            }
            $vnpayReturnUrl = trim((string)($vnpay['return_url'] ?? ''));
            if (!str_starts_with($vnpayReturnUrl, 'https://') || filter_var($vnpayReturnUrl, FILTER_VALIDATE_URL) === false || config_is_localhost_url($vnpayReturnUrl)) {
                $errors[] = 'vnpay.return_url must be a public https:// URL in production';
            }
            $vnpayPaymentUrl = trim((string)($vnpay['payment_url'] ?? ''));
            if (!str_starts_with($vnpayPaymentUrl, 'https://') || filter_var($vnpayPaymentUrl, FILTER_VALIDATE_URL) === false || str_contains(strtolower($vnpayPaymentUrl), 'sandbox.vnpayment.vn')) {
                $errors[] = 'vnpay.payment_url must use the production VNPAY gateway (not sandbox.vnpayment.vn)';
            }
        }

        return $errors;
    }
}

if (!function_exists('config_assert_valid')) {
    function config_assert_valid(array $cfg, bool $checkRequest = false): void {
        $errors = config_validate($cfg, $checkRequest);
        if ($errors !== []) {
            throw new RuntimeException(implode('; ', $errors));
        }
    }
}

// Cấu hình riêng trên máy; file này bị chặn HTTP và bỏ qua bởi Git.
$localPath = __DIR__ . '/config.local.php';
if (is_file($localPath)) {
    $local = require $localPath;
    if (!is_array($local)) throw new RuntimeException('config.local.php must return an array');
    $config = array_replace_recursive($config, $local);
}
$config['app_env'] = strtolower(trim((string)($config['app_env'] ?? 'local')));
if ($config['app_env'] === '') {
    $config['app_env'] = 'local';
}
return $config;
