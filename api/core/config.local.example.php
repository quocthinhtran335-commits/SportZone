<?php
// Sao chép file này thành api/core/config.local.php và điền cấu hình thực tế của môi trường.
// KHÔNG commit config.local.php lên Git.
return [
    'app_env' => 'local',
    'db_host' => '127.0.0.1',
    'db_port' => '3306',
    'db_name' => 'sports_shop_db',
    'db_user' => 'root',
    'db_password' => '',
    // Trong production phải là URL https:// công khai, không dùng localhost hoặc placeholder.
    'app_url' => 'http://localhost/SportZone',
    // Chỉ liệt kê IP chính xác của reverse proxy tin cậy (không dùng CIDR).
    'trusted_proxies' => [],
    'gemini_api_key' => '',
    'bank' => [
        'enabled' => false,
        'name' => '',
        'account' => '',
        'owner' => '',
    ],
    'vietqr' => [
        'enabled' => true,
        'provider' => 'vietqr',
        'bank_id' => '',
        'bank_name' => '',
        'account_no' => '',
        'account_name' => '',
    ],
    'payos' => [
        'client_id' => '',
        'api_key' => '',
        'checksum_key' => '',
        'return_url' => 'http://localhost/SportZone/user/payment.html',
    ],
    'mail' => [
        'driver' => 'log',
        'host' => '',
        'port' => 587,
        'username' => '',
        'password' => '',
        'encryption' => 'tls',
        'from' => 'no-reply@sportzone.local',
        'from_name' => 'SportZone',
        'timeout' => 15,
        // Bật cùng cron tools/send-mail-queue.php để tránh chênh lệch độ trễ SMTP ở endpoint xác thực.
        'async' => false,
    ],
    'vnpay' => [
        'enabled' => false,
        'tmn_code' => '',
        'hash_secret' => '',
        'payment_url' => 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html',
        'return_url' => 'http://localhost/SportZone/user/vnpay-return.php',
    ],
    'chat_retention' => [
        'guest_days' => 30,
        'closed_days' => 30,
        'user_days' => 90,
    ],
    'realtime' => [
        // Phải trùng với SPORTZONE_REALTIME_TOKEN của dịch vụ Node.
        'publish_url' => 'http://127.0.0.1:8081/internal/publish',
        'token' => '',
        'timeout_ms' => 350,
    ],
];
