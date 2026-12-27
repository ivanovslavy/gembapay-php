<?php
// Stand-in for api.gembapay.com used by RequestTest (php -S). Echoes the request back, or answers
// the way the real backend answers errors ({ error, code? }).
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$headers = function_exists('getallheaders') ? getallheaders() : [];
$echo = [
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'headers' => array_change_key_case($headers, CASE_LOWER),
    'body' => json_decode((string) file_get_contents('php://input'), true),
];
header('Content-Type: application/json');
// 1.4.10 (audit №3 N3-30, N3-76, N3-29): a plain-text 429 with Retry-After, a 503 with Retry-After, a refund the provider
// could not take (502), a timeout, a reused orderId
if ($path === '/api/merchant/stats' && ($echo['headers']['x-test'] ?? '') === 'text-429') {
    http_response_code(429);
    header('Content-Type: text/plain');
    header('Retry-After: 42');
    echo 'Too many requests from this IP, please try again later.';
    return;
}
if ($path === '/api/merchant/stats' && ($echo['headers']['x-test'] ?? '') === 'auth-503') {
    http_response_code(503);
    header('Retry-After: 5');
    echo json_encode(['error' => 'The API key could not be checked right now. Please try again in a few seconds.', 'code' => 'auth_unavailable']);
    return;
}
if ($path === '/api/v1/refunds' && $_SERVER['REQUEST_METHOD'] === 'POST' && ($echo['body']['orderId'] ?? '') === 'PROVIDER-DOWN') {
    http_response_code(502);
    echo json_encode(['error' => 'The payment provider could not be reached', 'code' => 'provider_unavailable', 'echoKey' => $echo['headers']['idempotency-key'] ?? null]);
    return;
}
if ($path === '/api/v1/refunds' && $_SERVER['REQUEST_METHOD'] === 'POST' && ($echo['body']['orderId'] ?? '') === 'SLOW') {
    sleep(3);
    echo json_encode(['success' => true, 'refund' => ['id' => 'late']]);
    return;
}
if ($path === '/api/merchant/payment-request' && ($echo['body']['orderId'] ?? '') === 'DUP-1') {
    http_response_code(409);
    echo json_encode(['error' => 'Order ID already exists', 'code' => 'order_exists', 'orderId' => 'DUP-1', 'status' => 'pending', 'paymentUrl' => 'https://payment.gembapay.com/checkout/t1']);
    return;
}
if ($path === '/api/merchant/payment-request' && $echo['body']['orderId'] === 'NO-METHOD') {
    http_response_code(400);
    echo json_encode(['error' => 'No payment method is enabled for this merchant. Connect Stripe or PayPal in the merchant dashboard first.', 'code' => 'NO_PAYMENT_METHOD']);
    return;
}
if ($path === '/api/v1/refunds' && $_SERVER['REQUEST_METHOD'] === 'POST' && ($echo['body']['orderId'] ?? '') === 'CURRENCY-MISMATCH') {
    http_response_code(400);
    echo json_encode(['error' => 'This payment was charged in EUR, so a refund amount is in EUR, not RON.', 'code' => 'currency_mismatch', 'chargeCurrency' => 'EUR']);
    return;
}
if ($path === '/api/v1/refunds' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    http_response_code(201);
    echo json_encode(['success' => true, 'refund' => ['id' => 'r1', 'echo' => $echo]]);
    return;
}
if (strpos($path, '/api/v1/payment-links') === 0 && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
    echo json_encode(['success' => true, 'paymentLink' => ['echo' => $echo], 'paymentLinks' => [['echo' => $echo]]]);
    return;
}
if ($path === '/api/v1/refunds') {
    echo json_encode(['success' => true, 'refunds' => [['echo' => $echo]]]);
    return;
}
if ($path === '/api/merchant/partner-statements') {
    parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $q);
    if (($q['format'] ?? 'json') === 'pdf') {
        header('Content-Type: application/pdf');
        echo "%PDF-1.3\n\xE2\x80\xA6\xFF\x00binary";
        return;
    }
    echo json_encode(['success' => true, 'statement' => ['month' => $q['month'] ?? null, 'partnerRef' => $q['partnerRef'] ?? null, 'partners' => [], 'echo' => $echo]]);
    return;
}
http_response_code($path === '/api/merchant/payment-request' ? 201 : 200);
echo json_encode(['success' => true, 'echo' => $echo]);
