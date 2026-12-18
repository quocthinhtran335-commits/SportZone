<?php
require_once __DIR__ . '/image-url.php';
// Các tiện ích dùng chung cho thông báo thay đổi ảnh sản phẩm.

function product_primary_image_url(int $productId): ?string {
    if ($productId < 1) return null;
    $row = one(
        'SELECT image_url FROM Product_Images WHERE product_id=? ORDER BY is_primary DESC,sort_order,image_id LIMIT 1',
        [$productId]
    );
    $url = is_array($row) ? trim((string)($row['image_url'] ?? '')) : '';
    if ($url === '' || !product_image_url_is_public($url)) return null;
    return $url;
}

function realtime_publish_url_is_loopback(string $url): bool {
    if (!preg_match('#^https?://#i', $url) || preg_match('~[\x00-\x20\x7f\\\\]~', $url)) {
        return false;
    }
    $parts = parse_url($url);
    if ($parts === false || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
        return false;
    }
    $host = strtolower((string)($parts['host'] ?? ''));
    return in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true);
}

function realtime_publish_product_image(int $productId): void {
    global $config;
    $rt = is_array($config['realtime'] ?? null) ? $config['realtime'] : [];
    if (isset($rt['publish_handler']) && is_callable($rt['publish_handler'])) {
        ($rt['publish_handler'])($productId);
        return;
    }
    $url = trim((string)($rt['publish_url'] ?? ''));
    $token = (string)($rt['token'] ?? '');
    if ($productId < 1 || $url === '' || $token === '') {
        if ($productId > 0 && $token === '') error_log('SportZone realtime: publish skipped because realtime.token is empty');
        return;
    }
    if (!realtime_publish_url_is_loopback($url)) {
        error_log('SportZone realtime: publish_url must use HTTP(S) and point to loopback');
        return;
    }
    $body = json_encode(['type' => 'product.image.changed', 'productId' => $productId], JSON_UNESCAPED_SLASHES);
    if ($body === false) {
        error_log('SportZone realtime: could not encode publish message');
        return;
    }
    $timeoutMs = max(50, min(2000, (int)($rt['timeout_ms'] ?? 350)));
    $ok = false;
    $error = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-SportZone-Token: ' . $token],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
        ]);
        $response = curl_exec($ch);
        $error = (string)curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $ok = $response !== false && $status >= 200 && $status < 300;
    } else {
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nX-SportZone-Token: {$token}\r\n",
            'content' => $body,
            'timeout' => $timeoutMs / 1000,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
        ]]);
        $response = @file_get_contents($url, false, $context);
        $status = (int)preg_replace('/^HTTP\\/\\S+\\s+(\\d+).*$/m', '$1', (string)($http_response_header[0] ?? '0'));
        $ok = $response !== false && $status >= 200 && $status < 300;
        if (!$ok) $error = error_get_last()['message'] ?? 'HTTP request failed';
    }
    if (!$ok) error_log('SportZone realtime: publish failed' . ($error !== '' ? ' - ' . $error : ''));
}
