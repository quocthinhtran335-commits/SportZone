<?php
// R6–R8: catalogue, coupons and matching message IDs. MariaDB fixture + fake Gemini only.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('SPORTZONE_CHAT_LIB_ONLY', true);
require_once __DIR__ . '/../../api/chat.php';

$schema = 'sportzone_chat_offers_test_' . bin2hex(random_bytes(6));
$server = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $schema;
$config['gemini_api_key'] = 'synthetic-no-network';
$config['public_coupon_codes'] = 'SPORT10,FREESHIP';
$_SESSION = ['csrf' => 'test'];
$failed = 0;
function check(bool $ok, string $label): void {
    global $failed;
    if (!$ok) ++$failed;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . PHP_EOL;
}

function prompt_for(string $message): string {
    $text = '';
    $GLOBALS['sportzone_chat_http_transport'] = static function(array $payload) use (&$text): array {
        $text = $payload['systemInstruction']['parts'][0]['text'];
        return ['candidates' => [['content' => ['parts' => [['text' => 'Fixture']]]]]];
    };
    sportzone_chat(['message' => $message], true);
    if ($text === '') throw new RuntimeException('Missing synthetic payload');
    return $text;
}

try {
    $sql = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
    db()->exec(preg_replace('/^(CREATE DATABASE|USE) [^\n]*\n/m', '', $sql));
    query("UPDATE Products SET status='HIDDEN'");
    query("INSERT INTO Categories (category_id,name,slug) VALUES (9901,'Giày thử','giay-thu')");
    query("INSERT INTO Products (product_id,category_id,name,slug) VALUES (9901,9901,'Giày Fixture','fixture-chat')");
    query("INSERT INTO Product_Variants (product_id,sku,size,color,price,stock_quantity,is_active) VALUES
        (9901,'TEST-42','42','DEFAULT',300000,0,1),
        (9901,'TEST-43','43','Đỏ',950000,5,1),
        (9901,'TEST-44','44','DEFAULT',600000,2,0)");

    $sold = prompt_for('Giày size 42 dưới 500.000đ');
    check(str_contains($sold, 'Size 42: 300.000đ, tồn 0') && str_contains($sold, 'hết hàng')
        && !str_contains($sold, '[khớp]'), 'R6: size 42 hết hàng không mượn tồn size 43');
    $gap = prompt_for('Giày từ 500.000 đến 700.000đ');
    check(str_contains($gap, 'Size 43 / Đỏ: 950.000đ, tồn 5 [ngoài khoảng giá]')
        && !str_contains($gap, '[khớp]') && !str_contains($gap, 'Size 44:'), 'R6: giá giữa hai size không phải giá bán');
    $hit = prompt_for('Giày size 43 dưới 1 triệu');
    check(str_contains($hit, 'Size 43 / Đỏ: 950.000đ, tồn 5 [khớp]'), 'R6: khớp size thật có kèm màu');
    check(!str_contains(prompt_for('Giày cỡ 43 dưới 950k'), '[khớp]')
        && str_contains(prompt_for('Giày size 43 tối đa 950k'), '[khớp]'), 'R6: phân biệt dưới và tối đa');
    $lower = chat_parse_price_range('Giày không dưới 1.500k');
    check($lower === ['min' => 1_500_000, 'max' => null, 'hasPrice' => true, 'label' => 'tối thiểu 1.500.000đ'],
        'P4: 1.500k là 1.500.000đ và không dưới là min bao gồm biên');
    $between = chat_parse_price_range('Giày 1.500–2.000k');
    check($between['min'] === 1_500_000 && $between['max'] === 2_000_000,
        'P4: cả hai đầu khoảng giá dùng đơn vị nghìn và phân cách hàng nghìn');
    $decimal = chat_parse_price_range('Dưới 1,5 triệu');
    check($decimal['max'] === 1_499_999 && $decimal['min'] === null,
        'P4: giá thập phân theo triệu và biên dưới nghiêm ngặt vẫn giữ nguyên');
    check(str_contains(prompt_for('Giày size 43 khong duoi 950k'), '[khớp]')
        && !str_contains(prompt_for('Giày size 43 trên 950k'), '[khớp]'),
        'P4: lọc giá phân biệt không dưới và trên khi biến thể đúng bằng ngưỡng');
    $upper = chat_parse_price_range('Giày không trên 950k');
    check($upper['max'] === 950_000 && $upper['min'] === null,
        'P4: không trên là max bao gồm ngưỡng');

    query("UPDATE Product_Variants SET stock_quantity=2 WHERE sku='TEST-42'");
    check(!str_contains(prompt_for('Giày size 43 dưới 500k'), '[khớp]'), 'R6: giá tốt của size khác không thỏa yêu cầu');
    check(!str_contains(prompt_for('Giày 500–700k'), '[khớp]'), 'R6: không khớp khoảng trống dù cả hai size còn hàng');

    query("UPDATE Coupons SET is_active=0");
    query("INSERT INTO Coupons(code,discount_type,discount_value,starts_at,expiry_date)
        VALUES ('PRIVATE_X','FIXED',9000,UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()+INTERVAL 1 DAY)");
    $off = prompt_for('Có mã giảm giá nào?');
    check(!str_contains($off, 'SPORT10') && !str_contains($off, 'FREESHIP')
        && !str_contains($off,'PRIVATE_X') && (state()['publicOffers'] ?? null) === [], 'R7: mã tắt hoặc riêng tư không được quảng bá');
    query("UPDATE Coupons SET is_active=1,starts_at=UTC_TIMESTAMP()-INTERVAL 1 DAY,expiry_date=UTC_TIMESTAMP()+INTERVAL 1 DAY,
        discount_value=12.5,min_order_value=500000,max_discount_amount=75000 WHERE code='SPORT10'");
    $active = state()['publicOffers'][0] ?? [];
    $activeChat = prompt_for('Có voucher không?');
    check(($active['code'] ?? '') === 'SPORT10' && $active['benefit'] === 'Giảm 12,5%'
        && str_contains($active['terms'], '75.000đ') && str_contains($active['terms'], '500.000đ')
        && str_contains($activeChat, $active['benefit']) && str_contains($activeChat, $active['terms'])
        && !str_contains($activeChat, 'PRIVATE_X'), 'R7: UI và chat dùng chung mức giảm, trần và giá trị tối thiểu');
    query("UPDATE Coupons SET expiry_date=UTC_TIMESTAMP() WHERE code='SPORT10'");
    check(state()['publicOffers'] === [] && !str_contains(prompt_for('Có mã giảm giá nào?'), 'SPORT10'), 'R7: mã hết hạn');
    query("UPDATE Coupons SET starts_at=UTC_TIMESTAMP()+INTERVAL 1 DAY, expiry_date=UTC_TIMESTAMP()+INTERVAL 2 DAY WHERE code='SPORT10'");
    check(state()['publicOffers'] === [], 'R7: mã chưa bắt đầu');
    query("UPDATE Coupons SET is_active=1,usage_limit=1,starts_at=UTC_TIMESTAMP()-INTERVAL 1 DAY,
        expiry_date=UTC_TIMESTAMP()+INTERVAL 1 DAY WHERE code='FREESHIP'");
    check((state()['publicOffers'][0]['code'] ?? '') === 'FREESHIP', 'R7: chỉ hiển thị ưu đãi còn hiệu lực');
    $cid = one("SELECT coupon_id FROM Coupons WHERE code='FREESHIP'")['coupon_id'];
    query("INSERT INTO Users (user_id,email,password_hash,full_name) VALUES (9797,'offer@example.test','test','Synthetic')");
    query("INSERT INTO Orders (order_id,order_code,checkout_key,user_id,coupon_id,total_amount,recipient_name,recipient_phone,shipping_address)
        VALUES (9797, 'TEST-OFFER','test-offer',9797,?,200000,'Synthetic','0000000000','Synthetic')",[$cid]);
    query("INSERT INTO Coupon_Usage (order_id,user_id,coupon_id,status) VALUES (9797,9797,?,'RESERVED')",[$cid]);
    check(state()['publicOffers'] === [] && !str_contains(prompt_for('Mã giảm giá'), 'FREESHIP'), 'R7: mã hết lượt không quảng bá');
    query("UPDATE Coupon_Usage SET status='RELEASED' WHERE order_id=9797");
    check((state()['publicOffers'][0]['code'] ?? '') === 'FREESHIP', 'R7: trả lượt khi RELEASED');
    $reply = chat_handle_post(['message'=>'Giày thử'], static fn() => ['reply'=>'OK']);
    $history = chat_fetch_history(chat_session(false));
    check(count($history) === 2 && isset($reply['userMessageId'], $reply['replyMessageId'])
        && $reply['userMessageId'] === $history[0]['id'] && $reply['replyMessageId'] === $history[1]['id']
        && $history[0]['id'] !== $history[1]['id'], 'R8: ID tin nhắn trong POST trùng ID lịch sử');
} finally {
    $server->exec("DROP DATABASE `$schema`");
}
if ($failed) exit(1);
