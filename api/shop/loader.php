<?php
// Điểm nạp các module cửa hàng: thanh toán, sản phẩm, giỏ hàng, mã giảm giá, đơn hàng, đặt hàng và chat.
require_once __DIR__ . '/../payments/vnpay.php';
require_once __DIR__ . '/../payments/qr-payment.php';
foreach (['state','catalog','wishlist','cart','coupon','orders','checkout','chatbot','account'] as $m) {
    require_once __DIR__ . '/' . $m . '.php';
}
