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
