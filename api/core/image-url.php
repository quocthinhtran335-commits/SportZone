<?php
// Validate stored image references before accepting them or returning them to shoppers.

function product_image_url_is_public(string $url): bool {
    if (strlen($url) > 1000) return false;
    if (preg_match("~[\\x00-\\x20\\x7f'\"();\\\\\\\\]~", $url)) return false;
    if (preg_match('#^(?:images|assets)/[A-Za-z0-9._/-]+$#D', $url)) {
        return strpos($url, '..') === false;
    }
    if (!preg_match('#^https?://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return false;
    }
    $parts = parse_url($url);
    return is_array($parts) && !isset($parts['user']) && !isset($parts['pass']);
}

function product_image_url_or_placeholder(?string $url): string {
    $value = trim((string)$url);
    return product_image_url_is_public($value) ? $value : 'assets/icons/product-placeholder.svg';
}
