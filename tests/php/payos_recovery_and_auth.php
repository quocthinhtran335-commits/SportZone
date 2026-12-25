<?php
// Isolated MySQL database; tests PayOS 231 recovery/reconciliation and auth token/session revocation.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../../api/core/bootstrap.php';
require __DIR__ . '/../../api/payments/qr-payment.php';
require __DIR__ . '/../../api/core/auth.php';
require __DIR__ . '/../../api/admin/lib.php';
require __DIR__ . '/../../api/admin/orders-read.php';
require __DIR__ . '/../../api/admin/orders-actions.php';
require __DIR__ . '/../../api/admin/stats.php';
require __DIR__ . '/../../api/admin/users.php';

$testDb = 'sportzone_payos_auth_' . bin2hex(random_bytes(6));
$server = new PDO(
    "mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'],
    $config['db_password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$config['db_name'] = $testDb;
$config['vietqr'] = [
    'enabled' => true,
    'provider' => 'payos',
    'bank_id' => 'TESTBANK',
    'bank_name' => 'SportZone Test Bank',
    'account_no' => 'TESTACCT0001',
    'account_name' => 'SPORTZONE TEST ACCOUNT',
];
$config['payos'] = [
    'client_id' => 'test-only',
    'api_key' => 'test-only',
    'checksum_key' => 'test-key',
    'return_url' => 'http://localhost/SportZone/return',
];
$config['mail'] = ['driver' => 'log', 'from' => 'no-reply@sportzone.local', 'from_name' => 'SportZone'];
$config['app_url'] = 'http://localhost/SportZone';

$schema = file_get_contents(__DIR__ . '/../../database/01_install_new.sql');
$schema = preg_replace('/^CREATE DATABASE[^\n]*\n/m', '', $schema);
$schema = preg_replace('/^USE [^\n]*\n/m', '', $schema);
db()->exec($schema);

$_SESSION = [];
$_GET = [];

$mailDir = dirname(__DIR__, 2) . '/storage/mail';
$beforeMails = is_dir($mailDir) ? (glob($mailDir . '/*.eml') ?: []) : [];

function check(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $name);
    echo 'PASS: ' . $name . PHP_EOL;
}

function rejected(callable $fn, int $status, string $apiCode, string $name): void {
    try {
        $fn();
    } catch (ApiError $e) {
        check($e->getCode() === $status && $e->apiCode === $apiCode, $name);
        return;
    }
    throw new RuntimeException('FAIL: accepted ' . $name);
}

function create_payos_order(int $orderId, string $code, int $userId, int $amount): array {
    query(
        "INSERT INTO Orders (order_id,order_code,checkout_key,user_id,total_amount,order_status,recipient_name,recipient_phone,shipping_address)
         VALUES (?,?,?,?,?,'PENDING','Khách Test','0900000001','123 Đường Test')",
        [$orderId, $code, 'chk-' . $code, $userId, $amount]
    );
    query(
        "INSERT INTO Payments (payment_id,order_id,request_key,payment_method,amount,payment_status)
         VALUES (?,?,?,'BANK_TRANSFER',?,'PENDING')",
        [$orderId, $orderId, 'payos-' . $orderId, $amount]
    );
    qr_snapshot($orderId, $code);
    return one('SELECT * FROM QR_Payments WHERE payment_id=?', [$orderId]);
}

function make_lookup(array $data): array {
    $data['transactions'] = $data['transactions'] ?? [];
    $transactions = $data['transactions'];
    foreach ($transactions as $index => $tx) {
        ksort($tx, SORT_STRING);
        $transactions[$index] = $tx;
    }
    $signed = $data;
    $signed['transactions'] = json_encode($transactions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return ['code' => '00', 'data' => $data, 'signature' => payos_signature($signed)];
}

function make_webhook(int $paymentId, int $amount, string $ref, string $dateTime = '2026-11-26 10:15:00'): array {
    $q = one('SELECT * FROM QR_Payments WHERE payment_id=?', [$paymentId]);
    $d = [
        'orderCode' => (int)$q['provider_order_code'],
        'amount' => $amount,
        'code' => '00',
        'currency' => 'VND',
        'accountNumber' => $q['account_no'],
        'paymentLinkId' => $q['payment_link_id'],
        'reference' => $ref,
        'transactionDateTime' => $dateTime,
        'description' => $q['description'],
    ];
    return ['code' => '00', 'success' => true, 'data' => $d, 'signature' => payos_signature($d)];
}

try {
    query("INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
        (101,'admin-test@example.com',?,'Admin Test','ADMIN','ACTIVE',UTC_TIMESTAMP()),
        (102,'cust-test@example.com',?,'Customer Test','CUSTOMER','ACTIVE',UTC_TIMESTAMP())",
        [password_hash('AdminPass123!', PASSWORD_DEFAULT), password_hash('CustPass123!', PASSWORD_DEFAULT)]
    );
    $admin = ['user_id' => 101, 'role' => 'ADMIN'];
    $customer = ['user_id' => 102, 'role' => 'CUSTOMER'];

    // ── Part A1: PayOS 231 + GET returns verified PENDING link ───────────────
    $qr1 = create_payos_order(1001, 'SZ-REC-PEND', 102, 125000);
    $linkId1 = 'payoslinkpending0000000000000001';
    $validQrPayload = 'TEST-ONLY-INVALID-PAYMENT-QR-PAYLOAD';

    $GLOBALS['payos_http_transport'] = function (string $method, string $path, ?array $data) use ($qr1, $linkId1, $validQrPayload): array {
        if (db()->inTransaction()) {
            throw new RuntimeException('PayOS HTTP call must run outside DB transaction');
        }
        if ($method === 'POST' && $path === '/v2/payment-requests') {
            return ['code' => '231', 'desc' => 'Payment link already exists'];
        }
        if ($method === 'GET' && $path === '/v2/payment-requests/' . (int)$qr1['provider_order_code']) {
            $respData = [
                'id' => $linkId1,
                'orderCode' => (int)$qr1['provider_order_code'],
                'amount' => 125000,
                'amountPaid' => 0,
                'amountRemaining' => 125000,
                'currency' => 'VND',
                'status' => 'PENDING',
                'bin' => 'TESTBANK',
                'accountNumber' => 'TESTACCT0001',
                'description' => $qr1['description'],
                'qrCode' => $validQrPayload,
            ];
            return make_lookup($respData);
        }
        throw new RuntimeException("Unexpected payos_http call: $method $path");
    };

    $res1 = qr_payment(['id' => 'SZ-REC-PEND'], $customer, true);
    $qr1After = one('SELECT * FROM QR_Payments WHERE payment_id=1001');
    check($qr1After['payment_link_id'] === $linkId1, '231 + verified PENDING recovers payment_link_id');
    check($qr1After['qr_payload'] === $validQrPayload, '231 + verified PENDING recovers qr_payload');
    check($qr1After['checkout_url'] === 'https://pay.payos.vn/web/' . $linkId1, '231 + verified PENDING recovers checkout_url');
    check($res1['qrPayload'] === $validQrPayload && $res1['checkoutUrl'] === 'https://pay.payos.vn/web/' . $linkId1 && $res1['status'] === 'PENDING', 'qr_payment returns recovered PENDING QR');

    $wh1 = make_webhook(1001, 125000, 'TEST-REF-1', '2026-11-26 09:30:00');
    check(payos_webhook($wh1) === 'paid', 'first webhook after PENDING recovery marks paid');
    check(payos_webhook($wh1) === 'duplicate', 'second identical webhook returns duplicate');
    $paidTrackCount1 = (int)one("SELECT COUNT(*) n FROM Order_Tracking WHERE order_id=1001 AND note LIKE 'PayOS xác nhận%'")['n'];
    check($paidTrackCount1 === 1, 'duplicate webhook creates only 1 payment tracking note');

    // ── Part A2: PayOS 231 + GET returns verified PAID with transactions[] ───
    $qr2 = create_payos_order(1002, 'SZ-REC-PAID', 102, 250000);
    $linkId2 = 'payoslinkpaid0000000000000000002';

    $GLOBALS['payos_http_transport'] = function (string $method, string $path, ?array $data) use ($qr2, $linkId2, $validQrPayload): array {
        if ($method === 'POST' && $path === '/v2/payment-requests') {
            return ['code' => '231', 'desc' => 'Payment link already exists'];
        }
        if ($method === 'GET' && $path === '/v2/payment-requests/' . (int)$qr2['provider_order_code']) {
            $respData = [
                    'id' => $linkId2,
                    'orderCode' => (int)$qr2['provider_order_code'],
                    'amount' => 250000,
                    'amountPaid' => 250000,
                    'amountRemaining' => 0,
                    'currency' => 'VND',
                    'status' => 'PAID',
                    'qrCode' => $validQrPayload,
                    'transactions' => [[
                        'accountNumber' => 'TESTACCT0001',
                        'amount' => 250000,
                        'reference' => 'TEST-REF-2',
                        'transactionDateTime' => '2026-11-26 10:15:00',
                        'description' => 'Thanh toan ' . $qr2['description'],
                    ]],
                ];
                $signed = make_lookup($respData);
                check(payos_verify_lookup($signed), 'PAID lookup verifier accepts authentic fixture');
                $unsigned = $signed;
                unset($unsigned['signature']);
                check(!payos_verify_lookup($unsigned), 'PAID lookup verifier rejects absent signature');
                $invalid = $signed;
                $invalid['signature'] = str_repeat($signed['signature'][0] === '0' ? '1' : '0', 64);
                check(!payos_verify_lookup($invalid), 'PAID lookup verifier rejects incorrect signature');
                return $signed;
        }
        throw new RuntimeException("Unexpected payos_http call: $method $path");
    };

    $res2 = qr_payment(['id' => 'SZ-REC-PAID'], $customer, true);
    $qr2After = one('SELECT * FROM QR_Payments WHERE payment_id=1002');
    $pay2After = one('SELECT * FROM Payments WHERE payment_id=1002');
    check($qr2After['payment_link_id'] === $linkId2, '231 + verified PAID recovers payment_link_id');
    check($pay2After['payment_status'] === 'SUCCESS' && $pay2After['transaction_id'] === 'payos:TEST-REF-2', '231 + verified PAID marks payment SUCCESS immediately');
    check($pay2After['paid_at'] === '2026-11-26 03:15:00', '231 + verified PAID converts paid_at to UTC');
    check($res2['status'] === 'SUCCESS' && $res2['qrPayload'] === null, 'qr_payment hides QR after immediate PAID recovery');

    $wh2 = make_webhook(1002, 250000, 'TEST-REF-2', '2026-11-26 10:15:00');
    check(payos_webhook($wh2) === 'duplicate', 'first webhook after PAID recovery returns duplicate');
    check(payos_webhook($wh2) === 'duplicate', 'second webhook after PAID recovery returns duplicate');
    check((int)one('SELECT COUNT(*) n FROM Order_Tracking WHERE order_id=1002')['n'] === 1, 'no duplicate tracking records after PAID recovery + webhooks');

    // ── Part A3: PayOS 231 + GET missing verifiable evidence -> reconciliation ─
    $qr3 = create_payos_order(1003, 'SZ-REC-FAIL', 102, 300000);
    $linkId3 = 'payoslinkbad00000000000000000003';

    $GLOBALS['payos_http_transport'] = function (string $method, string $path, ?array $data) use ($qr3, $linkId3): array {
        if ($method === 'POST' && $path === '/v2/payment-requests') {
            return ['code' => '231', 'desc' => 'Payment link already exists'];
        }
        if ($method === 'GET' && $path === '/v2/payment-requests/' . (int)$qr3['provider_order_code']) {
            // Missing qrCode/bin and wrong accountNumber
            $respData = [
                    'id' => $linkId3,
                    'orderCode' => (int)$qr3['provider_order_code'],
                    'amount' => 300000,
                    'currency' => 'VND',
                    'status' => 'PENDING',
                    'accountNumber' => 'WRONGTESTACCT',
                    'description' => $qr3['description'],
                ];
                return make_lookup($respData);
        }
        throw new RuntimeException("Unexpected payos_http call: $method $path");
    };

    rejected(
        fn() => qr_payment(['id' => 'SZ-REC-FAIL'], $customer, true),
        409,
        'PAYOS_NEEDS_RECONCILIATION',
        '231 + unverified GET throws 409 PAYOS_NEEDS_RECONCILIATION'
    );
    $qr3After = one('SELECT * FROM QR_Payments WHERE payment_id=1003');
    $pay3After = one('SELECT * FROM Payments WHERE payment_id=1003');
    check($qr3After['payment_link_id'] === null, 'unverified GET leaves payment_link_id NULL');
    check(is_string($pay3After['failure_reason']) && strpos($pay3After['failure_reason'], 'PayOS cần đối soát:') === 0, 'Payments.failure_reason is committed after 409');

    $recon = a_reconcile();
    check($recon['counts']['payos_reconcile'] === 1, 'a_reconcile counts payos_reconcile === 1');
    check(count($recon['checks']['payos_reconcile']) === 1 && $recon['checks']['payos_reconcile'][0]['order_code'] === 'SZ-REC-FAIL', 'a_reconcile lists SZ-REC-FAIL in checks[payos_reconcile]');
    check(attention_counts()['mismatch'] >= 1, 'attention_counts includes payos_reconcile in mismatch');

    // Part A4: Expired flagged PayOS order can be reconciled by admin via a_payos_reconcile()
    query("UPDATE QR_Payments SET expires_at='2020-01-01 00:00:00' WHERE payment_id=1003");
    $detailFlagged = order_detail('SZ-REC-FAIL', $admin);
    check(($detailFlagged['payments'][0]['can_payos_reconcile'] ?? false) === true && ($detailFlagged['payments'][0]['can_reject'] ?? false) === true, 'flagged PayOS payment exposes can_payos_reconcile and can_reject to ADMIN');
    $GLOBALS['payos_http_transport'] = function (string $method, string $path, ?array $data) use ($qr3, $linkId3, $validQrPayload): array {
        if (db()->inTransaction()) {
            throw new RuntimeException('Admin PayOS reconcile HTTP call must run outside DB transaction');
        }
        if ($method === 'GET' && $path === '/v2/payment-requests/' . (int)$qr3['provider_order_code']) {
            $respData = [
                    'id' => $linkId3,
                    'orderCode' => (int)$qr3['provider_order_code'],
                    'amount' => 300000,
                    'amountPaid' => 300000,
                    'amountRemaining' => 0,
                    'currency' => 'VND',
                    'status' => 'PAID',
                    'qrCode' => $validQrPayload,
                    'transactions' => [[
                        'accountNumber' => 'TESTACCT0001',
                        'amount' => 300000,
                        'reference' => 'TEST-REF-3',
                        'transactionDateTime' => '2026-11-26 11:00:00',
                        'description' => 'Thanh toan ' . $qr3['description'],
                    ]],
                ];
                return make_lookup($respData);
        }
        throw new RuntimeException("Unexpected payos_http call: $method $path");
    };
    $reconciled3 = a_payos_reconcile(['paymentId' => 1003], $admin);
    check($reconciled3['payments'][0]['payment_status'] === 'SUCCESS' && $reconciled3['payments'][0]['transaction_id'] === 'payos:TEST-REF-3', 'a_payos_reconcile resolves expired flagged PayOS payment to SUCCESS');
    check(one("SELECT audit_id FROM Admin_Audit_Logs WHERE action='payos_reconcile' AND target_id='1003'") !== null, 'a_payos_reconcile records Admin_Audit_Logs entry');
    check(a_reconcile()['counts']['payos_reconcile'] === 0, 'resolved PayOS order disappears from payos_reconcile');

    // Part A5: Cancelling a flagged PayOS order removes it from payos_reconcile and mismatch count
    $qr4 = create_payos_order(1004, 'SZ-REC-CANCEL', 102, 180000);
    $GLOBALS['payos_http_transport'] = function (string $method, string $path, ?array $data) use ($qr4): array {
        if ($method === 'POST') return ['code' => '231', 'desc' => 'Payment link already exists'];
            return make_lookup([
                'id' => 'payoslinkbad00000000000000000004',
                'orderCode' => (int)$qr4['provider_order_code'],
                'amount' => 180000,
                'currency' => 'VND',
                'status' => 'CANCELLED',
            ]);
    };
    rejected(fn() => qr_payment(['id' => 'SZ-REC-CANCEL'], $customer, true), 409, 'PAYOS_NEEDS_RECONCILIATION', 'flagged order SZ-REC-CANCEL enters reconciliation');
    check(a_reconcile()['counts']['payos_reconcile'] === 1, 'SZ-REC-CANCEL appears in payos_reconcile before cancel');
    a_order_cancel(['code' => 'SZ-REC-CANCEL', 'reason' => 'Khách đổi ý hủy đơn'], $admin);
    check(a_reconcile()['counts']['payos_reconcile'] === 0 && attention_counts()['mismatch'] === 0, 'cancelled flagged PayOS order drops from payos_reconcile and mismatch');

    $lookupAfterCancel = false;
    $GLOBALS['payos_http_transport'] = function () use (&$lookupAfterCancel): array {
        $lookupAfterCancel = true;
        throw new LogicException('Cancelled order must not contact PayOS');
    };
    rejected(fn() => a_payos_reconcile(['paymentId' => 1004], $admin), 409, '', 'manual PayOS reconciliation rejects cancelled order');
    check(!$lookupAfterCancel, 'manual reconciliation of cancelled order does not perform provider lookup');

    // Một mã hoàn tiền biểu thị một yêu cầu cố định, kể cả khi thử lại.
    $refundRequest = ['paymentId' => 1001, 'amount' => 125000, 'method' => 'BANK_TRANSFER', 'reason' => 'Khách trả lại hàng', 'key' => 'test-refund-request-1001'];
    $refund = a_refund_create($refundRequest, $admin);
    check(($refund['duplicate'] ?? null) === false && count($refund['refunds']) === 1, 'first refund creates one request and returns duplicate=false');
    $refundReplay = a_refund_create($refundRequest, $admin);
    check(($refundReplay['duplicate'] ?? null) === true && $refundReplay['refunds'] === $refund['refunds'], 'refund retry returns the same order refund with duplicate=true, even when refund balance is exhausted');
    foreach ([
        'amount' => 124999,
        'method' => 'CASH',
        'reason' => 'Khách trả hàng lần khác',
        'paymentId' => 1002,
    ] as $field => $value) {
        rejected(
            fn() => a_refund_create(array_replace($refundRequest, [$field => $value]), $admin),
            409,
            'REFUND_REQUEST_CONFLICT',
            'refund key reuse with different ' . $field . ' returns 409'
        );
    }
    check((int)one('SELECT COUNT(*) n FROM Refunds WHERE order_id IN (1001,1002)')['n'] === 1
        && (int)one("SELECT COUNT(*) n FROM Admin_Audit_Logs WHERE action='refund_create'")['n'] === 1
        && (int)one("SELECT COUNT(*) n FROM Order_Tracking WHERE order_id=1001 AND note LIKE 'Tạo yêu cầu hoàn tiền%'")['n'] === 1,
        'refund replays and conflicts have no duplicate refund, audit or tracking writes');

    // Existing flagged links can be reviewed using their original provider identity.
    $linked = create_payos_order(1005, 'SZ-REC-LINKED', 102, 160000);
    $link5 = 'payoslinkold00000000000000000005';
    query("UPDATE QR_Payments SET payment_link_id=?,expires_at='2020-01-01 00:00:00' WHERE payment_id=1005", [$link5]);
    query("UPDATE Payments SET failure_reason='PayOS cần đối soát: QR quá hạn.' WHERE payment_id=1005");
    $linkedView = order_detail('SZ-REC-LINKED', $admin)['payments'][0];
    check($linkedView['can_payos_reconcile'] && !$linkedView['can_reject'], 'flagged linked payment can be looked up but not rejected as an unlinked attempt');
    $lookupData = [
        'id' => $link5,
        'orderCode' => (int)$linked['provider_order_code'],
        'amount' => 160000,
        'amountPaid' => 160000,
        'amountRemaining' => 0,
        'status' => 'PAID',
        'transactions' => [[
            'accountNumber' => $linked['account_no'], 'amount' => 160000, 'reference' => 'TEST-REF-5',
            'transactionDateTime' => '2026-11-26 11:00:00', 'description' => 'Thanh toan ' . $linked['description'],
        ]],
    ];
    $GLOBALS['payos_http_transport'] = function (string $method, string $path) use (&$lookupData, $linked): array {
        if ($method !== 'GET' || $path !== '/v2/payment-requests/' . $linked['provider_order_code'] || db()->inTransaction()) {
            throw new LogicException('Unexpected provider lookup');
        }
        return make_lookup($lookupData);
    };
    $lookupData['id'] = 'payoslinkother00000000000000005';
    rejected(fn() => a_payos_reconcile(['paymentId' => 1005], $admin), 409, 'PAYOS_NEEDS_RECONCILIATION', 'lookup does not replace a different saved link');
    check(one('SELECT payment_link_id FROM QR_Payments WHERE payment_id=1005')['payment_link_id'] === $link5, 'the original linked identity is retained');
    $lookupData['id'] = $link5;
    check(a_payos_reconcile(['paymentId' => 1005], $admin)['payments'][0]['payment_status'] === 'SUCCESS', 'verified payment can be reconciled for an already-linked expired QR');

    // Synthetic webhook observations from our fixture account; a mismatched
    // transfer is preserved for manual review, never treated as revenue.
    create_payos_order(1006, 'SZ-REC-TRANSFER', 102, 170000);
    query("UPDATE QR_Payments SET payment_link_id='payoslinkold00000000000000000006',qr_payload=?,checkout_url=? WHERE payment_id=1006",
        ['TEST-ONLY-NOT-A-REAL-QR', 'https://example.invalid/pay-fixture']);
    $beforeTransfer = qr_payment(['id' => 'SZ-REC-TRANSFER'], $customer);
    check(($beforeTransfer['reviewRequired'] ?? false) === false && $beforeTransfer['qrPayload'] !== null && $beforeTransfer['checkoutUrl'] !== null,
        'unflagged pending payment remains payable');
    $short = make_webhook(1006, 150000, 'TEST-PARTIAL-6');
    check(payos_webhook($short) === 'reconcile' && payos_webhook($short) === 'reconcile', 'partial transfer is acknowledged idempotently for reconciliation');
    $row = one('SELECT payment_status,failure_reason FROM Payments WHERE payment_id=1006');
    check($row['payment_status'] === 'PENDING' && str_contains($row['failure_reason'], '150000 VND') && str_contains($row['failure_reason'], 'TEST-PARTIAL-6'),
        'partial transfer records actual amount and reference without marking paid');
    $previousTransport = $GLOBALS['payos_http_transport'];
    $GLOBALS['payos_http_transport'] = fn() => throw new LogicException('Transfer under review must not start another provider request');
    foreach ([false, true] as $prepareReview) {
        $view = qr_payment(['id' => 'SZ-REC-TRANSFER'], $customer, $prepareReview);
        check($view['reviewRequired'] === true && $view['status'] === 'PENDING'
            && $view['amount'] === 170000 && $view['qrPayload'] === null && $view['checkoutUrl'] === null && $view['imageUrl'] === null
            && $view['accountNo'] === null && $view['description'] === null && !array_key_exists('failure_reason', $view),
            'customer sees safe review status without transfer instructions (' . ($prepareReview ? 'prepare' : 'poll') . ')');
    }
    $GLOBALS['payos_http_transport'] = $previousTransport;
    check(payos_webhook(make_webhook(1006, 170000, 'TEST-MATCH-6')) === 'paid', 'a separately verified matching transfer can still be recorded');
    $paidAfterReview = qr_payment(['id' => 'SZ-REC-TRANSFER'], $customer);
    check($paidAfterReview['status'] === 'SUCCESS' && $paidAfterReview['reviewRequired'] === true && $paidAfterReview['qrPayload'] === null,
        'success remains visible and the prior transfer discrepancy remains flagged');
    $extra = make_webhook(1006, 170000, 'TEST-EXTRA-6');
    check(payos_webhook($extra) === 'reconcile' && payos_webhook($short) === 'reconcile' && payos_webhook($extra) === 'reconcile',
        'extra transfer and repeated observations are acknowledged for review');
    $row = one('SELECT payment_status,transaction_id,failure_reason FROM Payments WHERE payment_id=1006');
    check($row['payment_status'] === 'SUCCESS' && $row['transaction_id'] === 'payos:TEST-MATCH-6'
        && str_contains($row['failure_reason'], 'TEST-EXTRA-6'), 'extra transfer does not replace the recorded payment or its review flag');
    check((int)one("SELECT COUNT(*) n FROM Order_Tracking WHERE order_id=1006 AND note LIKE 'PayOS cần đối soát giao dịch:%'")['n'] === 2,
        'repeated discrepancy callbacks do not create duplicate tracking');
    check(in_array('SZ-REC-TRANSFER', array_column(a_reconcile()['checks']['payos_reconcile'], 'order_code'), true),
        'PayOS discrepancy remains visible in reconciliation after the order is paid');

    // Recovery itself may discover a partial transfer before any webhook.
    $partialLookupQr = create_payos_order(1007, 'SZ-REC-PARTIAL-LOOKUP', 102, 170000);
    $partialLookupId = 'payoslinkpartial0000000000000007';
    $GLOBALS['payos_http_transport'] = function (string $method, string $path) use ($partialLookupQr, $partialLookupId, $validQrPayload): array {
        if ($method === 'POST' && $path === '/v2/payment-requests') return ['code' => '231'];
        if ($method !== 'GET' || $path !== '/v2/payment-requests/' . (int)$partialLookupQr['provider_order_code'] || db()->inTransaction()) {
            throw new LogicException('Unexpected provider lookup');
        }
        return make_lookup([
            'id' => $partialLookupId, 'orderCode' => (int)$partialLookupQr['provider_order_code'],
            'amount' => 170000, 'amountPaid' => 150000, 'amountRemaining' => 20000, 'status' => 'PENDING',
            'currency' => 'VND', 'bin' => 'TESTBANK', 'accountNumber' => 'TESTACCT0001',
            'description' => $partialLookupQr['description'], 'qrCode' => $validQrPayload,
            'transactions' => [[
                'accountNumber' => 'TESTACCT0001', 'amount' => 150000, 'reference' => 'TEST-LOOKUP-PARTIAL-7',
                'transactionDateTime' => '2026-11-26 11:00:00', 'description' => 'Thanh toan ' . $partialLookupQr['description'],
            ]],
        ]);
    };
    $partialLookupView = qr_payment(['id' => 'SZ-REC-PARTIAL-LOOKUP'], $customer, true);
    check($partialLookupView['status'] === 'PENDING' && $partialLookupView['reviewRequired'] === true
        && $partialLookupView['checkoutUrl'] === null && $partialLookupView['qrPayload'] === null,
        'signed partial transfer found during 231 recovery never offers another full payment');
    $lookupIdentity = one('SELECT payment_link_id,qr_payload FROM QR_Payments WHERE payment_id=1007');
    check($lookupIdentity['payment_link_id'] === $partialLookupId && $lookupIdentity['qr_payload'] === null,
        'partial lookup stores only verified identity for subsequent authentic webhooks');
    check(payos_webhook(make_webhook(1007, 170000, 'TEST-LOOKUP-MATCH-7')) === 'paid',
        'later matching signed webhook remains usable after partial lookup review');

    // Signed 231 lookups with missing/contradictory receipt evidence must not
    // offer another full payment. A signed aggregate alone is not proof of revenue.
    $inconsistentCases = [
        'partial-no-transactions' => ['amountPaid'=>150000, 'amountRemaining'=>20000],
        'partial-no-description' => ['amountPaid'=>150000, 'amountRemaining'=>20000, 'transactionAmount'=>150000, 'omitDescription'=>true],
        'full-still-pending' => ['amountPaid'=>170000, 'amountRemaining'=>0, 'transactionAmount'=>170000],
        'remaining-conflicts' => ['amountPaid'=>0, 'amountRemaining'=>20000],
        'incomplete-transactions' => ['amountPaid'=>0, 'amountRemaining'=>170000, 'transactions'=>[['amount'=>150000]]],
        'paid-no-transactions' => ['amountPaid'=>170000, 'amountRemaining'=>0, 'status'=>'PAID'],
    ];
    $id = 1008;
    foreach ($inconsistentCases as $case => $shape) {
        $code = 'SZ-LOOKUP-' . strtoupper($case);
        $q = create_payos_order($id, $code, 102, 170000);
        $link = 'test-ambiguous-lookup-' . $id;
        $clean = [
            'id'=>$link, 'orderCode'=>(int)$q['provider_order_code'], 'amount'=>170000,
            'amountPaid'=>0, 'amountRemaining'=>170000, 'status'=>'PENDING',
            'currency'=>'VND', 'bin'=>$q['bank_id'], 'accountNumber'=>$q['account_no'],
            'description'=>$q['description'], 'qrCode'=>$validQrPayload, 'transactions'=>[],
        ];
        $observed = array_replace($clean, array_diff_key($shape, ['transactionAmount'=>true, 'omitDescription'=>true]));
        $tx = ['accountNumber'=>$q['account_no'], 'amount'=>170000, 'reference'=>'FIXTURE-LOOKUP-' . $id,
            'transactionDateTime'=>'2026-11-26 11:00:00', 'description'=>'Thanh toan ' . $q['description']];
        if (isset($shape['transactionAmount'])) {
            $observed['transactions'] = [array_replace($tx, ['amount'=>$shape['transactionAmount']])];
            if (!empty($shape['omitDescription'])) unset($observed['transactions'][0]['description']);
        }
        $lookupResponse = make_lookup($observed);
        $GLOBALS['payos_http_transport'] = function (string $method, string $path) use (&$lookupResponse, $q): array {
            if ($method === 'POST' && $path === '/v2/payment-requests') return ['code'=>'231'];
            if ($method !== 'GET' || $path !== '/v2/payment-requests/' . (int)$q['provider_order_code'] || db()->inTransaction()) {
                throw new LogicException('Unexpected provider lookup');
            }
            return $lookupResponse;
        };
        $view = qr_payment(['id'=>$code], $customer, true);
        check($view['status'] === 'PENDING' && $view['reviewRequired'] === true
            && $view['checkoutUrl'] === null && $view['qrPayload'] === null && $view['imageUrl'] === null
            && $view['bankName'] === null && $view['accountNo'] === null && $view['accountName'] === null && $view['description'] === null,
            "$case: signalled receipt ambiguity hides all payment instructions");
        $p = one('SELECT * FROM Payments WHERE payment_id=?', [$id]);
        $stored = one('SELECT * FROM QR_Payments WHERE payment_id=?', [$id]);
        check($stored['payment_link_id'] === $link && $stored['qr_payload'] === null && $stored['checkout_url'] === null
            && $p['payment_status'] === 'PENDING' && $p['paid_at'] === null && $p['transaction_id'] === null
            && payos_has_transfer_issue($p) && !one('SELECT 1 FROM Refunds WHERE order_id=?', [$id]),
            "$case: retains authenticated identity, records no revenue or refund");
        check(in_array($code, array_column(a_reconcile()['checks']['payos_reconcile'], 'order_code'), true)
            && order_detail($code, $admin)['payments'][0]['can_payos_reconcile'],
            "$case: visible for admin reconciliation");
        $priorTransport = $GLOBALS['payos_http_transport'];
        $GLOBALS['payos_http_transport'] = fn()=>throw new LogicException('Flagged checkout must not start another provider request');
        foreach ([false,true] as $prepareAgain) {
            $again = qr_payment(['id'=>$code], $customer, $prepareAgain);
            check($again['reviewRequired'] && $again['status'] === 'PENDING' && $again['qrPayload'] === null && $again['checkoutUrl'] === null,
                "$case: repeated " . ($prepareAgain ? 'prepare' : 'poll') . " stays blocked");
        }
        $GLOBALS['payos_http_transport'] = $priorTransport;
        rejected(fn()=>a_payos_reconcile(['paymentId'=>$id], $admin), 409, 'PAYOS_NEEDS_RECONCILIATION', "$case: identical signed recheck remains in review");
        check((int)one("SELECT COUNT(*) n FROM Order_Tracking WHERE order_id=? AND note LIKE 'PayOS cần đối soát giao dịch:%'", [$id])['n'] === 1,
            "$case: identical receipt observation is logged only once");
        $lookupResponse = make_lookup($clean);
        rejected(fn()=>a_payos_reconcile(['paymentId'=>$id], $admin), 409, 'PAYOS_NEEDS_RECONCILIATION', "$case: a later clean PENDING snapshot cannot erase observed receipt uncertainty");
        check(qr_payment(['id'=>$code], $customer)['reviewRequired'] === true, "$case: review remains sticky");
        if ($case === 'partial-no-transactions') {
            // Authoritative full PAID evidence may subsequently arrive by lookup.
            $lookupResponse = make_lookup(array_replace($clean, [
                'status'=>'PAID', 'amountPaid'=>170000, 'amountRemaining'=>0, 'transactions'=>[$tx],
            ]));
            check(a_payos_reconcile(['paymentId'=>$id], $admin)['payments'][0]['payment_status'] === 'SUCCESS',
                "$case: verified PAID lookup can settle the pending order");
            check(payos_webhook(make_webhook($id, 170000, $tx['reference'], $tx['transactionDateTime'])) === 'duplicate',
                "$case: late matching webhook after lookup has no duplicate revenue");
        } elseif ($case === 'full-still-pending') {
            // A local cancellation still retains the verified identity; a truly
            // paid webhook may arrive afterwards but creates just one refund.
            $GLOBALS['payos_http_transport'] = function (string $method, string $path) use ($link): array {
                if ($method === 'POST' && $path === '/v2/payment-requests/' . $link . '/cancel') return ['code'=>'00'];
                throw new LogicException('Unexpected provider request');
            };
            a_order_cancel(['code'=>$code,'reason'=>'Fixture cancellation'], $admin);
            $hook = make_webhook($id, 170000, 'LATE-MATCH-' . $id);
            check(payos_webhook($hook) === 'paid' && payos_webhook($hook) === 'duplicate'
                && (int)one("SELECT COUNT(*) n FROM Refunds WHERE order_id=? AND status='PENDING'", [$id])['n'] === 1,
                "$case: valid late webhook after cancel creates one refund only");
        } else {
            $hook = make_webhook($id, 170000, 'LATE-MATCH-' . $id);
            check(payos_webhook($hook) === 'paid' && payos_webhook($hook) === 'duplicate',
                "$case: verified full webhook settles once");
        }
        ++$id;
    }

    // Untrusted/malformed technical observations cannot lock a different order
    // permanently or attach an invalid identity. Recovery stays safely retryable.
    throttle_clear('qr-prepare-user', '102');
    throttle_clear('qr-prepare-ip', client_ip());
    foreach (['bad-signature','wrong-account','missing-aggregates','unknown-status'] as $case) {
        $code = 'SZ-LOOKUP-' . strtoupper($case);
        $q = create_payos_order($id, $code, 102, 170000);
        $clean = [
            'id'=>'test-clean-lookup-' . $id, 'orderCode'=>(int)$q['provider_order_code'], 'amount'=>170000,
            'amountPaid'=>0, 'amountRemaining'=>170000, 'status'=>'PENDING',
            'currency'=>'VND', 'bin'=>$q['bank_id'], 'accountNumber'=>$q['account_no'],
            'description'=>$q['description'], 'qrCode'=>$validQrPayload, 'transactions'=>[],
        ];
        $observed = $clean;
        if ($case === 'missing-aggregates') unset($observed['amountPaid'], $observed['amountRemaining']);
        elseif ($case === 'unknown-status') $observed['status'] = 'UNKNOWN';
        else {
            $observed['amountPaid'] = 150000;
            $observed['amountRemaining'] = 20000;
            if ($case === 'wrong-account') $observed['accountNumber'] = 'OTHER-FIXTURE';
        }
        $lookupResponse = make_lookup($observed);
        if ($case === 'bad-signature') $lookupResponse['signature'] = '';
        $GLOBALS['payos_http_transport'] = function (string $method, string $path) use (&$lookupResponse, $q): array {
            if ($method === 'POST' && $path === '/v2/payment-requests') return ['code'=>'231'];
            if ($method !== 'GET' || $path !== '/v2/payment-requests/' . (int)$q['provider_order_code']) throw new LogicException('Unexpected provider request');
            return $lookupResponse;
        };
        rejected(fn()=>qr_payment(['id'=>$code], $customer, true), 409, 'PAYOS_NEEDS_RECONCILIATION', "$case: incomplete or unauthenticated recovery is a technical review, not proof of funds");
        check(!payos_has_transfer_issue(one('SELECT * FROM Payments WHERE payment_id=?', [$id]))
            && one('SELECT payment_link_id FROM QR_Payments WHERE payment_id=?', [$id])['payment_link_id'] === null,
            "$case: no unverified receipt flag or link is stored");
        $lookupResponse = make_lookup($clean);
        $res = qr_payment(['id'=>$code], $customer, true);
        check(!$res['reviewRequired'] && $res['status'] === 'PENDING' && $res['checkoutUrl'] !== null && $res['qrPayload'] === $validQrPayload,
            "$case: a complete signed 0-paid/remaining-total snapshot can recover the unpaid link");
        ++$id;
    }

    // ── Part A4b: transfer-review flag lifecycle (non-colliding IDs) ─────────
    create_payos_order(1091, 'SZ-REVIEW-ACTIVE', 102, 150000);
    query("UPDATE Payments SET failure_reason=? WHERE payment_id=?", ['PayOS cần đối soát giao dịch: Thanh toán #1091. Giao dịch lạ.', 1091]);
    check(order_detail('SZ-REVIEW-ACTIVE', $admin)['payments'][0]['can_payos_resolve_review'] === false,
        'can_payos_resolve_review is false while order is active and payment is PENDING');
    rejected(
        fn() => a_payos_resolve_review(['paymentId' => 1091, 'note' => 'Chưa xử lý'], $admin),
        409,
        'PAYOS_REVIEW_STILL_ACTIVE',
        'cannot resolve transfer review while order is active and payment is PENDING'
    );
    check((string)one('SELECT failure_reason FROM Payments WHERE payment_id=1091')['failure_reason'] !== '',
        'active PENDING transfer-review flag is preserved after rejection');

    create_payos_order(1092, 'SZ-REVIEW-PAID', 102, 300000);
    query("UPDATE QR_Payments SET payment_link_id='payoslinkrev00000000000000001092' WHERE payment_id=1092");
    check(payos_webhook(make_webhook(1092, 300000, 'TEST-REF-1092', '2026-11-26 11:00:00')) === 'paid',
        'payment 1092 marked paid by webhook');
    check(payos_webhook(make_webhook(1092, 300000, 'TEST-EXTRA-1092', '2026-11-26 11:10:00')) === 'reconcile',
        'extra webhook raises transfer-review flag on 1092');
    $beforeCount = a_reconcile()['counts']['payos_reconcile'];
    check(order_detail('SZ-REVIEW-PAID', $admin)['payments'][0]['can_payos_resolve_review'] === true,
        'can_payos_resolve_review is true after payment reaches SUCCESS');
    $resolvePaid = a_payos_resolve_review(['paymentId' => 1092, 'note' => 'Đã kiểm tra sao kê và xử lý xong'], $admin);
    check(($resolvePaid['payments'][0]['failure_reason'] ?? null) === null
        && $resolvePaid['payments'][0]['can_payos_resolve_review'] === false,
        'resolving review clears failure_reason and can_payos_resolve_review');
    check(a_reconcile()['counts']['payos_reconcile'] === $beforeCount - 1,
        'resolving review decrements payos_reconcile count by 1');
    check(one("SELECT audit_id FROM Admin_Audit_Logs WHERE action='payos_resolve_review' AND target_id='1092'") !== null,
        'a_payos_resolve_review records Admin_Audit_Logs entry');
    check(payos_webhook(make_webhook(1092, 300000, 'TEST-REF-1092', '2026-11-26 11:00:00')) === 'duplicate'
        && one('SELECT failure_reason FROM Payments WHERE payment_id=1092')['failure_reason'] === null,
        'replaying original paid webhook stays duplicate without re-flagging');
    check(payos_webhook(make_webhook(1092, 300000, 'TEST-EXTRA-1092', '2026-11-26 11:10:00')) === 'reconcile'
        && one('SELECT failure_reason FROM Payments WHERE payment_id=1092')['failure_reason'] === null,
        'replaying previously tracked extra webhook does not re-flag failure_reason');
    check(payos_webhook(make_webhook(1092, 300000, 'TEST-EXTRA-1092-NEW', '2026-11-26 11:30:00')) === 'reconcile'
        && payos_has_transfer_issue(one('SELECT * FROM Payments WHERE payment_id=1092')),
        'new unexplained transfer reference re-raises transfer-review flag');

    create_payos_order(1093, 'SZ-REVIEW-CLOSED', 102, 160000);
    query("UPDATE Payments SET failure_reason=? WHERE payment_id=?", ['PayOS cần đối soát giao dịch: Thanh toán #1093. Giao dịch lạ.', 1093]);
    query("UPDATE Orders SET order_status='CANCELLED',cancelled_at=UTC_TIMESTAMP() WHERE order_id=?", [1093]);
    check(order_detail('SZ-REVIEW-CLOSED', $admin)['payments'][0]['can_payos_resolve_review'] === true,
        'can_payos_resolve_review is true on cancelled order with transfer issue');
    $resolveCancelled = a_payos_resolve_review(['paymentId' => 1093, 'note' => 'Đã hủy đơn và hoàn tất kiểm tra'], $admin);
    check(($resolveCancelled['payments'][0]['failure_reason'] ?? null) === null,
        'resolving review succeeds on CANCELLED order');
    rejected(
        fn() => a_payos_resolve_review(['paymentId' => 1093, 'note' => 'Đóng lại lần hai'], $admin),
        409,
        'PAYOS_REVIEW_NOT_FOUND',
        'resolving already-cleared transfer review throws 409 PAYOS_REVIEW_NOT_FOUND'
    );

    $staff = ['user_id' => 102, 'role' => 'STAFF'];
    rejected(
        fn() => a_payos_resolve_review(['paymentId' => 1092, 'note' => 'Staff không được phép'], $staff),
        403,
        '',
        'STAFF cannot resolve PayOS transfer review'
    );

    unset($GLOBALS['payos_http_transport']);

    // ── Part B: Password reset token & session revocation ─────────────────────
    // 1) Admin reset password revokes prior reset token & active session
    $_SESSION = [];
    session_issue(['user_id' => 102]);
    $resetTokBeforeAdmin = auth_issue_reset_token(102);
    check(session_check(102) === true, 'customer session active before admin reset');

    a_user_reset_password(['id' => 102], $admin);
    check(session_check(102) === false && (int)one('SELECT COUNT(*) n FROM User_Sessions WHERE user_id=102')['n'] === 0, 'a_user_reset_password revokes active session');
    rejected(
        fn() => auth_reset_password($resetTokBeforeAdmin, 'NewPassAfterAdmin1!'),
        409,
        'TOKEN_REVOKED',
        'reset link issued before a_user_reset_password is rejected with TOKEN_REVOKED (409)'
    );
    $auditRow = one("SELECT details FROM Admin_Audit_Logs WHERE action='user_reset_password' AND target_id='102' ORDER BY audit_id DESC LIMIT 1");
    $auditDetails = json_decode((string)($auditRow['details'] ?? ''), true);
    check(($auditDetails['reset_tokens_revoked'] ?? false) === true, 'a_user_reset_password logs reset_tokens_revoked => true');

    // 2) Web auth_reset_password revokes active session and other unused reset tokens
    $_SESSION = [];
    session_issue(['user_id' => 102]);
    $webResetTok = auth_issue_reset_token(102);
    $extraUnusedTok = bin2hex(random_bytes(32));
    query(
        "INSERT INTO Auth_Tokens (user_id,purpose,token_hash,expires_at) VALUES (102,'RESET_PASSWORD',?,DATE_ADD(UTC_TIMESTAMP(), INTERVAL 60 MINUTE))",
        [hash('sha256', $extraUnusedTok)]
    );
    $webResetRes = auth_reset_password($webResetTok, 'WebResetPass123!');
    check($webResetRes['email'] === 'cust-test@example.com', 'auth_reset_password updates password');
    check(session_check(102) === false && (int)one('SELECT COUNT(*) n FROM User_Sessions WHERE user_id=102')['n'] === 0, 'auth_reset_password revokes active session');
    rejected(
        fn() => auth_reset_password($extraUnusedTok, 'AnotherPass123!'),
        409,
        'TOKEN_REVOKED',
        'auth_reset_password revokes other unused reset tokens'
    );

    // 3) a_user_update banning user revokes both session and unused reset tokens
    $_SESSION = [];
    session_issue(['user_id' => 102]);
    $banTok = auth_issue_reset_token(102);
    a_user_update(['id' => 102, 'status' => 'BANNED'], $admin);
    check((int)one('SELECT COUNT(*) n FROM User_Sessions WHERE user_id=102')['n'] === 0, 'banning user revokes active session');
    $banTokRow = one('SELECT revoked_at FROM Auth_Tokens WHERE token_hash=?', [hash('sha256', $banTok)]);
    check($banTokRow !== null && $banTokRow['revoked_at'] !== null, 'banning user revokes unused reset tokens');
    a_user_update(['id' => 102, 'status' => 'ACTIVE'], $admin);

    // 4) user_revoke_auth_state (used by tools/account.php) revokes both session and unused reset tokens
    $_SESSION = [];
    session_issue(['user_id' => 102]);
    $cliTok = auth_issue_reset_token(102);
    user_revoke_auth_state(102);
    check(session_check(102) === false && (int)one('SELECT COUNT(*) n FROM User_Sessions WHERE user_id=102')['n'] === 0, 'user_revoke_auth_state revokes active session');
    rejected(
        fn() => auth_reset_password($cliTok, 'CliResetPass123!'),
        409,
        'TOKEN_REVOKED',
        'user_revoke_auth_state revokes unused reset tokens'
    );

    echo "All PayOS recovery & auth revocation tests passed.\n";
} finally {
    unset($GLOBALS['payos_http_transport']);
    foreach (array_diff(glob($mailDir . '/*.eml') ?: [], $beforeMails) as $file) @unlink($file);
    if (!preg_match('/^sportzone_payos_auth_[a-f0-9]{12}$/D', $testDb)) {
        throw new RuntimeException('Unsafe test database name');
    }
    $server->exec("DROP DATABASE `$testDb`");
}
