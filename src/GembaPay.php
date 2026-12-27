<?php

namespace GembaPay;

/**
 * GembaPay PHP SDK.
 *
 * Mirrors the GembaPay merchant API (https://api.gembapay.com):
 *   - POST /api/merchant/payment-request          createPayment()
 *   - GET  /api/merchant/payment/:orderId          getPayment()
 *   - GET  /api/merchant/payment-status/:orderId   getPaymentStatus()
 *   - GET  /api/merchant/stats                     getStats()
 *   - /api/v1/refunds                              createRefund(), listRefunds(), getRefund()
 *   - /api/v1/payment-links                        createPaymentLink(), listPaymentLinks(), ...
 * and verifies webhooks exactly as the backend signs them (X-GembaPay-Signature-V2).
 *
 * Test or live is decided by the API key prefix: gembapay_test_… = test mode, gembapay_live_… = live.
 */
class GembaPay
{
    public const VERSION = '1.4.10';

    /** Allowed clock difference for a Signature-V2 timestamp (seconds). */
    public const SIGNATURE_TOLERANCE_SEC = 300;

    private const BASE_URL = 'https://api.gembapay.com';

    /** @var string */
    private $apiKey;

    /** @var string[] Webhook secrets to try (current first; add the previous one while rotating). */
    private $webhookSecrets = [];

    /** @var string */
    private $baseUrl;

    /** @var int */
    private $timeout;

    /** @var bool */
    private $isTestMode;

    /**
     * @param string               $apiKey        API key (gembapay_test_… or gembapay_live_…)
     * @param string|string[]|null $webhookSecret Webhook signing secret (whsec_…). Pass an array to accept
     *                                            more than one secret (e.g. [new, old] while you rotate).
     * @param string|null          $baseUrl       Custom base URL (default https://api.gembapay.com)
     * @param int                  $timeout       Request timeout in seconds (default 30)
     *
     * The key and the secret are marked #[\SensitiveParameter] (since 1.4.7): on PHP 8.2+ they never appear in a stack
     * trace or a log of one. On PHP 7.4 – 8.1 the attribute lines are comments (no effect, no error).
     */
    public function __construct(
        #[\SensitiveParameter]
        string $apiKey,
        #[\SensitiveParameter]
        $webhookSecret = null,
        ?string $baseUrl = null,
        int $timeout = 30
    ) {
        if ($apiKey === '') {
            throw new GembaPayException('API key is required. Create one in the merchant dashboard (API Keys).', null, 'missing_api_key');
        }
        if (strpos($apiKey, 'gembapay_') !== 0) {
            // Same rule as the backend: anything else is refused with 401 "Invalid API key format".
            throw new GembaPayException('Invalid API key format: the key must start with gembapay_', null, 'invalid_api_key');
        }

        $this->apiKey = $apiKey;
        $this->webhookSecrets = self::normalizeSecrets($webhookSecret);
        $this->baseUrl = self::checkBaseUrl($baseUrl ?? self::BASE_URL);
        $this->timeout = $timeout;
        $this->isTestMode = strpos($apiKey, 'gembapay_test_') === 0;
    }

    /**
     * var_dump() / print_r() of the client never show the API key or the webhook secrets (since 1.4.6).
     */
    public function __debugInfo(): array
    {
        return [
            'apiKey' => substr($this->apiKey, 0, 14) . '…(hidden)',
            'webhookSecrets' => count($this->webhookSecrets) . ' (hidden)',
            'baseUrl' => $this->baseUrl,
            'timeout' => $this->timeout,
            'isTestMode' => $this->isTestMode,
        ];
    }

    /** True for a gembapay_test_… key (Stripe/PayPal sandbox, nothing is charged). */
    public function isTestMode(): bool
    {
        return $this->isTestMode;
    }

    /** "test" or "live" — legacy keys without _test_/_live_ are live, as on the backend. */
    public function getMode(): string
    {
        return $this->isTestMode ? 'test' : 'live';
    }

    // ── Payments ─────────────────────────────────────────

    /**
     * Create a payment request: POST /api/merchant/payment-request → HTTP 201
     * { success, orderId, paymentUrl, amountUsd, amountOriginal, currencyOriginal, exchangeRate,
     *   allowedMethods, expiresAt }.
     *
     * Redirect the customer to paymentUrl. The request expires at expiresAt (24 hours by default). GembaPay does not send
     * the customer back to your site: after paying they see GembaPay's confirmation page, and your
     * system learns the result from the payment.completed webhook (or getPaymentStatus()).
     *
     * @param string       $orderId     Your order id — unique per merchant account (409 order_exists if it was used
     *                                  before, in test or live). After a timeout call again with the same orderId,
     *                                  amount and currency: when it is the same order that can still be paid, the
     *                                  exception's getResponse()['paymentUrl'] is its checkout link (also
     *                                  getPayment($orderId)['order']['paymentUrl']); otherwise use a new orderId.
     * @param float|string $amount      Amount in $currency: at least 1 EUR or its equivalent (400 amount_below_minimum,
     *                                  getResponse()['minimum']) and at most 1,000,000 EUR or its equivalent
     *                                  (400 AMOUNT_TOO_LARGE); no exchange rate ≤ 24 h → 503 RATE_UNAVAILABLE
     * @param string       $currency    ISO code (default EUR since 1.2.3; was USD)
     * @param string|null  $description Shown on the checkout page (default "Payment for <orderId>")
     * @param int|null     $expiresInMinutes How long it can be paid: 5 … 1440 minutes (default 24 hours)
     * @param array|null   $metadata    Your own key/value data (since 1.3.0), e.g. ['partnerRef' => 'P-7K2M9Q',
     *                                  'partnerFeeAmount' => '2.50']: ≤ 20 keys (A-Z a-z 0-9 _, 1-40 chars), values
     *                                  string ≤ 500 chars / int / float / bool (stored as strings). Sent to Stripe and
     *                                  PayPal, returned by getPayment() and in webhooks as payment.metadata.
     * @param array|null   $splits      Not offered to merchants; kept for compatibility. Card and PayPal payments
     *                                  ignore it.
     */
    public function createPayment(string $orderId, $amount, string $currency = 'EUR', ?string $description = null, ?int $expiresInMinutes = null, ?array $metadata = null, ?array $splits = null): array
    {
        if ($orderId === '') {
            throw new GembaPayException('orderId is required', null, 'missing_param');
        }
        self::checkAmountFormat($amount);
        $body = [
            'orderId' => $orderId,
            'amount' => is_string($amount) ? $amount : (float) $amount,
            'currency' => strtoupper($currency),
        ];
        if ($description !== null && $description !== '') {
            $body['description'] = $description;
        }
        if ($expiresInMinutes !== null) {
            if ($expiresInMinutes < 5 || $expiresInMinutes > 1440) {
                throw new GembaPayException('expiresInMinutes must be between 5 and 1440', null, 'invalid_param');
            }
            $body['expiresInMinutes'] = $expiresInMinutes;
        }
        if ($metadata !== null && $metadata !== []) {
            $problem = self::metadataProblem($metadata);
            if ($problem !== null) {
                throw new GembaPayException($problem, null, 'invalid_metadata');
            }
            $body['metadata'] = (object) $metadata;
        }
        if ($splits !== null && $splits !== []) {
            $problem = self::splitsProblem($splits);
            if ($problem !== null) {
                throw new GembaPayException($problem, null, 'invalid_splits');
            }
            $body['splits'] = array_values($splits);
        }

        return $this->request('POST', '/api/merchant/payment-request', $body);
    }

    /** Validation for the $splits argument (not offered to merchants; kept for compatibility). */
    private static function splitsProblem(array $list): ?string
    {
        if (array_values($list) !== $list) {
            return 'splits must be a list of [address, bps]';
        }
        if (count($list) > 20) {
            return 'at most 20 split recipients';
        }
        $seen = [];
        $sum = 0;
        foreach ($list as $i => $x) {
            if (!is_array($x) || !isset($x['address'], $x['bps'])) {
                return "splits[$i]: ['address' => …, 'bps' => …] expected";
            }
            if (!is_string($x['address']) || !preg_match('/^0x[0-9a-fA-F]{40}$/', $x['address']) || preg_match('/^0x0{40}$/i', $x['address'])) {
                return "splits[$i].address is not a valid address";
            }
            $k = strtolower($x['address']);
            if (isset($seen[$k])) {
                return "splits[$i].address appears twice";
            }
            $seen[$k] = true;
            if (!is_int($x['bps']) || $x['bps'] < 1 || $x['bps'] > 10000) {
                return "splits[$i].bps must be a whole number from 1 to 10000";
            }
            $sum += $x['bps'];
        }

        return $sum > 10000 ? 'splits exceed 100 % of the amount' : null;
    }

    // ── Recipient addresses (since 1.4.0) — not offered to merchants; kept for compatibility ──

    /**
     * A single-use link (7 days) for one recipient (not offered to merchants; kept for compatibility).
     *
     * @deprecated — not offered to merchants
     */
    public function createPayoutChallenge(?string $label = null, ?string $expectedAddress = null, ?string $idempotencyKey = null): array
    {
        $body = [];
        if ($label !== null && $label !== '') {
            $body['label'] = $label;
        }
        if ($expectedAddress !== null && $expectedAddress !== '') {
            $body['expectedAddress'] = $expectedAddress;
        }

        return $this->request('POST', '/api/v1/payout-addresses/challenges', $body === [] ? null : $body, ['Idempotency-Key' => $idempotencyKey ?? self::newIdempotencyKey()]);
    }

    /**
     * Template for registerPayoutAddress() (not offered to merchants; kept for compatibility).
     *
     * @deprecated — not offered to merchants
     */
    public function getPayoutTemplate(): array
    {
        return $this->request('GET', '/api/v1/payout-addresses/portable-template');
    }

    /**
     * Register a recipient address (not offered to merchants; kept for compatibility).
     *
     * @deprecated — not offered to merchants
     */
    public function registerPayoutAddress(string $address, int $chainId, int $issuedAt, string $signature, ?string $label = null, ?string $idempotencyKey = null): array
    {
        if ($address === '' || $signature === '') {
            throw new GembaPayException('address and signature are required', null, 'missing_param');
        }
        $body = ['address' => $address, 'chainId' => $chainId, 'issuedAt' => $issuedAt, 'signature' => $signature];
        if ($label !== null && $label !== '') {
            $body['label'] = $label;
        }

        return $this->request('POST', '/api/v1/payout-addresses', $body, ['Idempotency-Key' => $idempotencyKey ?? self::newIdempotencyKey()]);
    }

    /**
     * Proven recipient addresses (active; $includeRevoked for all).
     *
     * @deprecated — not offered to merchants
     */
    public function listPayoutAddresses(bool $includeRevoked = false): array
    {
        $res = $this->request('GET', '/api/v1/payout-addresses' . ($includeRevoked ? '?includeRevoked=true' : ''));

        return $res['data'] ?? $res;
    }

    /**
     * Revoke a recipient address (not offered to merchants; kept for compatibility).
     *
     * @deprecated — not offered to merchants
     */
    public function revokePayoutAddress(string $id): array
    {
        if ($id === '') {
            throw new GembaPayException('id is required', null, 'missing_param');
        }

        return $this->request('DELETE', '/api/v1/payout-addresses/' . rawurlencode($id));
    }

    // ── Partner statements (since 1.3.0) ─────────────────

    /**
     * Partner statement of one calendar month (UTC): your payments grouped by metadata.partnerRef with the partner
     * commission (metadata.partnerFeeAmount of card and PayPal payments; refunds reverse it). The
     * API key decides test / live. Returns { month, mode, partnerRef, generatedAt, partners: [{ partnerRef, lines,
     * totals }], totals }.
     *
     * @param string      $month      'YYYY-MM'
     * @param string|null $partnerRef Only this partner
     */
    public function getPartnerStatement(string $month, ?string $partnerRef = null): array
    {
        $res = $this->request('GET', '/api/merchant/partner-statements?' . self::statementQuery($month, $partnerRef, null, null));
        return $res['statement'] ?? $res;
    }

    /**
     * The same statement as a file (raw bytes of the CSV or PDF).
     *
     * @param string $format 'csv' or 'pdf'
     * @param string $lang   Labels in the file: 'en', 'bg' or 'es'
     */
    public function downloadPartnerStatement(string $month, ?string $partnerRef = null, string $format = 'pdf', string $lang = 'en'): string
    {
        if (!in_array($format, ['csv', 'pdf'], true)) {
            throw new GembaPayException("format must be 'csv' or 'pdf'", null, 'invalid_param');
        }
        if (!in_array($lang, ['en', 'bg', 'es'], true)) {
            throw new GembaPayException("lang must be 'en', 'bg' or 'es'", null, 'invalid_param');
        }
        return $this->request('GET', '/api/merchant/partner-statements?' . self::statementQuery($month, $partnerRef, $format, $lang), null, [], true);
    }

    /** The API's metadata rules, checked before the request (docs/api-reference.md#metadata). */
    private static function metadataProblem(array $m): ?string
    {
        $keys = array_keys($m);
        if ($keys === range(0, count($m) - 1)) {
            return 'metadata must be an associative array (key => value), not a list';
        }
        if (count($m) > 20) {
            return 'metadata may have at most 20 keys (got ' . count($m) . ')';
        }
        $reserved = ['orderId', 'merchantId', 'merchantEmail', 'feeRate', 'fixedFeeEur', 'feeInEur', 'feeInPaymentCurrency',
            'paymentCurrency', 'paymentAmount', 'gembapayRefundId', 'channel', 'paymentRequestId', 'paymentIntentId',
            'gembapayDuplicate', 'gembapayUnrecorded', '__proto__', 'constructor', 'prototype']; // 1.4.10: the API's full list
        $out = [];
        foreach ($m as $k => $v) {
            $k = (string) $k;
            if (!preg_match('/^[A-Za-z0-9_]{1,40}$/', $k)) {
                return 'metadata key "' . substr($k, 0, 60) . '" is invalid: use 1-40 characters A-Z, a-z, 0-9 or _';
            }
            if (in_array($k, $reserved, true)) {
                return 'metadata key "' . $k . '" is reserved by GembaPay';
            }
            if (is_bool($v)) {
                $s = $v ? 'true' : 'false';
            } elseif (is_int($v) || is_string($v)) {
                $s = (string) $v;
            } elseif (is_float($v)) {
                if (!is_finite($v)) {
                    return 'metadata value of "' . $k . '" must be a finite number';
                }
                $s = (string) $v;
            } else {
                return 'metadata value of "' . $k . '" must be a string, a number or a boolean';
            }
            $len = preg_match_all('/./su', $s);
            if ($len === false) {
                return 'metadata value of "' . $k . '" is not valid UTF-8';
            }
            if ($len > 500) {
                return 'metadata value of "' . $k . '" is longer than 500 characters';
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $s)) {
                return 'metadata value of "' . $k . '" contains control characters';
            }
            $out[$k] = $s;
        }
        if (strlen((string) json_encode((object) $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > 4096) {
            return 'metadata is larger than 4096 bytes';
        }
        return null;
    }

    private static function statementQuery(string $month, ?string $partnerRef, ?string $format, ?string $lang): string
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new GembaPayException("month must be 'YYYY-MM'", null, 'invalid_param');
        }
        $q = ['month' => $month];
        if ($partnerRef !== null && $partnerRef !== '') {
            $q['partnerRef'] = $partnerRef;
        }
        if ($format !== null) {
            $q['format'] = $format;
        }
        if ($lang !== null) {
            $q['lang'] = $lang;
        }
        return http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * One of YOUR orders (scoped to your account):
     * { success, order: { orderId, status, amountUsd, amountOriginal, currency, currencyOriginal, description,
     *   customerEmail, metadata, network, paymentMode, merchantAddress, isTestMode, createdAt, completedAt,
     *   expiresAt, paymentUrl, payment: { txHash, blockNumber, status, paymentMethod, network, provider, confirmedAt } | null } }
     * paymentUrl (API since 2026-12-27): the buyer's checkout link while the order is pending and not expired, else null.
     * payment.provider ('stripe' | 'paypal') and payment.network ('stripe' | 'paypal') describe the payment itself (since
     * API 2026-12-17) — decide card vs. PayPal from payment.provider, never from the order-level `network` (a legacy field
     * that holds a fixed placeholder for card and PayPal orders).
     */
    public function getPayment(string $orderId): array
    {
        return $this->request('GET', '/api/merchant/payment/' . rawurlencode($orderId));
    }

    /**
     * Status of one of YOUR orders:
     * { success, orderId, status, amountUsd, network, completedAt, isTestMode }
     * status: pending | completed | expired | refunded …
     */
    public function getPaymentStatus(string $orderId): array
    {
        return $this->request('GET', '/api/merchant/payment-status/' . rawurlencode($orderId));
    }

    // ── Merchant ─────────────────────────────────────────

    /**
     * { success, stats: { totalRevenue, totalTransactions, successRate, recentTransactions, rateKnown } } — everything in
     * THIS KEY'S MODE (a test key counts test payments, a live key live payments):
     * totalRevenue = USD, completed payments of the last 30 days, net of succeeded refunds and lost disputes;
     * totalTransactions = every payment of this mode, all time; successRate = % of the last 30 days' payments that are
     * still completed (refunds lower it; failed checkout attempts are not payments); recentTransactions = completed
     * payments of the last 30 days; rateKnown = false when a payment had no exchange rate and is left out of the total.
     */
    public function getStats(): array
    {
        return $this->request('GET', '/api/merchant/stats');
    }

    /**
     * @deprecated 1.1.0 GET /api/merchant/transactions accepts only a dashboard login (JWT), never an API
     *             key — it always answered 401. Use getPayment()/getPaymentStatus() per order instead.
     */
    public function listTransactions(array $params = []): array
    {
        throw new GembaPayException(
            'listTransactions() is not available with an API key: /api/merchant/transactions requires a dashboard login. Use getPayment() or getPaymentStatus().',
            null,
            'not_available_with_api_key'
        );
    }

    // ── Refunds (API v1) ─────────────────────────────────

    /**
     * Refund a completed card (Stripe) or PayPal payment, fully or partly: POST /api/v1/refunds.
     * The API key needs the "refunds:write" permission (dashboard → API Keys → Permissions).
     *
     * @param string            $orderId        Your order id
     * @param float|string|null $amount         In the currency the payment was CHARGED in, at most the currency's
     *                                          decimals (2 for most); null = everything left. Since 1.4.10 a float is
     *                                          never rounded: 10.005 is sent as "10.005" and the API answers
     *                                          400 too_many_decimals (it was sent as "10.01").
     * @param string|null       $reason
     * @param string|null       $idempotencyKey Pass the SAME key when you retry after a timeout so the refund
     *                                          cannot happen twice (8–255 chars: A-Z a-z 0-9 _ - : .).
     *                                          Default: a new random key — since 1.4.10 it is on the exception
     *                                          (getIdempotencyKey()): retry with it, never with a new key.
     * @param string|null       $currency       (since 1.4.7) ISO code of the charge currency the amount is in. The API
     *                                          refuses any other currency (400 currency_mismatch, response
     *                                          chargeCurrency) — e.g. PayPal charges a RON order in EUR. null = the
     *                                          charge currency (as before).
     * @return array The refund { id, orderId, amount, currency, status, reason, source, provider,
     *               providerRefundId, failureCode, failureReason, providerFailureCode, testMode, createdAt }
     */
    public function createRefund(string $orderId, $amount = null, ?string $reason = null, ?string $idempotencyKey = null, ?string $currency = null): array
    {
        if ($orderId === '') {
            throw new GembaPayException('orderId is required', null, 'missing_param');
        }
        if ($currency !== null && !preg_match('/^[A-Za-z]{3}$/', $currency)) {
            throw new GembaPayException('currency must be a 3-letter ISO 4217 code', null, 'invalid_param');
        }
        $body = ['orderId' => $orderId];
        if ($amount !== null && $amount !== '') {
            self::checkAmountFormat($amount); // 1.4.8: no longer trimmed — " 12" is refused like "12,50"
            // audit №3 N3-85 (1.4.10): never round money. A float with at most 2 decimals is sent as before ("10.50");
            // one with more is sent exactly ("10.005") and the API refuses it (too_many_decimals) — it was "10.01".
            $body['amount'] = is_string($amount) ? $amount : self::refundAmountString($amount);
        }
        if ($currency !== null) {
            $body['currency'] = strtoupper($currency);
        }
        if ($reason !== null && $reason !== '') {
            $body['reason'] = $reason;
        }
        $res = $this->request('POST', '/api/v1/refunds', $body, ['Idempotency-Key' => $idempotencyKey ?? self::newIdempotencyKey()]);

        return $res['refund'] ?? [];
    }

    /**
     * Refunds of this key's mode, newest first.
     *
     * @return array[] refunds
     */
    public function listRefunds(?string $orderId = null, ?int $limit = null): array
    {
        $q = [];
        if ($orderId !== null && $orderId !== '') {
            $q['orderId'] = $orderId;
        }
        if ($limit !== null) {
            $q['limit'] = $limit;
        }
        $res = $this->request('GET', '/api/v1/refunds' . ($q ? '?' . http_build_query($q) : ''));

        return $res['refunds'] ?? [];
    }

    public function getRefund(string $refundId): array
    {
        if ($refundId === '') {
            throw new GembaPayException('refundId is required', null, 'missing_param');
        }
        $res = $this->request('GET', '/api/v1/refunds/' . rawurlencode($refundId));

        return $res['refund'] ?? [];
    }

    // ── Payment links (API v1) ───────────────────────────

    /**
     * Create a payment link. Needs the "payment_links:write" permission. A test key creates a test link,
     * a live key a live link (any "mode"/"isTestMode" you pass is ignored by the backend).
     *
     * @param array       $params { amount?, currency?, description?, methods?, multiUse?, maxUses?,
     *                            maxTotalAmount?, expiresAt?, customerFields?, merchantNotify? }
     *                            Leave amount out to let the payer choose the amount.
     * @param string|null $idempotencyKey See createRefund().
     * @return array The payment link
     */
    public function createPaymentLink(array $params = [], ?string $idempotencyKey = null): array
    {
        // amount: left out / null / "" = the payer chooses; otherwise the API's amount format (1.4.8), as for maxTotalAmount
        foreach (['amount', 'maxTotalAmount'] as $field) {
            if (isset($params[$field]) && $params[$field] !== '') {
                self::checkAmountFormat($params[$field], $field);
            }
        }
        $res = $this->request('POST', '/api/v1/payment-links', $params, ['Idempotency-Key' => $idempotencyKey ?? self::newIdempotencyKey()]);

        return $res['paymentLink'] ?? [];
    }

    /** @return array[] Payment links of this key's mode */
    public function listPaymentLinks(): array
    {
        $res = $this->request('GET', '/api/v1/payment-links');

        return $res['paymentLinks'] ?? [];
    }

    /** The link with its completed payments ("uses"). */
    public function getPaymentLink(string $id): array
    {
        if ($id === '') {
            throw new GembaPayException('id is required', null, 'missing_param');
        }
        $res = $this->request('GET', '/api/v1/payment-links/' . rawurlencode($id));

        return $res['paymentLink'] ?? [];
    }

    /** @param string $status "active" or "disabled" */
    public function setPaymentLinkStatus(string $id, string $status): array
    {
        if ($id === '') {
            throw new GembaPayException('id is required', null, 'missing_param');
        }
        if (!in_array($status, ['active', 'disabled'], true)) {
            throw new GembaPayException('status must be "active" or "disabled"', null, 'invalid_param');
        }
        $res = $this->request('PATCH', '/api/v1/payment-links/' . rawurlencode($id), ['status' => $status]);

        return $res['paymentLink'] ?? [];
    }

    /** Delete a link (its payment history is kept). Returns { success, ok }. */
    public function deletePaymentLink(string $id): array
    {
        if ($id === '') {
            throw new GembaPayException('id is required', null, 'missing_param');
        }

        return $this->request('DELETE', '/api/v1/payment-links/' . rawurlencode($id));
    }

    // ── Webhooks ─────────────────────────────────────────

    /**
     * Verify the X-GembaPay-Signature-V2 header (recommended — GembaPay sends it on every webhook).
     *
     * Header: "t=<unix seconds>,v1=<hex>[,v1=<hex>]", v1 = HMAC-SHA256(secret, "<t>.<raw body>").
     * The timestamp is signed and must be within $toleranceSec of now (replay protection). Any v1 may
     * match: for 24 hours after you rotate the secret in the dashboard GembaPay signs with the new AND
     * the previous secret, so either one keeps working while you update your configuration.
     *
     * @param string   $rawBody      Raw request body exactly as received (file_get_contents('php://input'))
     * @param string   $header       Value of the X-GembaPay-Signature-V2 header
     * @param int      $toleranceSec Allowed clock difference (default 300)
     * @param int|null $now          Current unix time (for tests); default time()
     */
    public function verifyWebhookV2(string $rawBody, string $header, int $toleranceSec = self::SIGNATURE_TOLERANCE_SEC, ?int $now = null): bool
    {
        $this->requireSecret();
        if ($header === '') {
            return false;
        }
        $t = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            if (strpos($part, 't=') === 0) {
                $t = substr($part, 2);
            } elseif (strpos($part, 'v1=') === 0) {
                $signatures[] = substr($part, 3);
            }
        }
        if ($t === null || !ctype_digit($t) || (int) $t <= 0 || !$signatures) {
            return false;
        }
        $now = $now ?? time();
        if (abs($now - (int) $t) > $toleranceSec) {
            return false;
        }
        foreach ($this->webhookSecrets as $secret) {
            $expected = hash_hmac('sha256', $t . '.' . $rawBody, $secret);
            foreach ($signatures as $signature) {
                if (hash_equals($expected, $signature)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Since 1.4.9 the same check as verifyWebhookV2(): pass the X-GembaPay-Signature-V2 header value.
     * GembaPay no longer sends the legacy X-GembaPay-Signature (a bare HMAC of the body with no timestamp, replayable
     * for ever — audit №3 N3-116), so a legacy value returns false. Kept so existing code keeps loading.
     *
     * @deprecated 1.1.0 Use verifyWebhookV2() or parseWebhook().
     */
    public function verifyWebhook(string $payload, string $signature): bool
    {
        return $this->verifyWebhookV2($payload, $signature);
    }

    /**
     * Verify and decode a webhook.
     *
     * @param string $rawBody   Raw request body
     * @param array  $headers   Request headers (any case), e.g. getallheaders(); or ['X-GembaPay-Signature-V2' => …]
     * @param bool   $requireV2 Ignored since 1.4.9 — only Signature-V2 is accepted (GembaPay no longer sends the
     *                          legacy X-GembaPay-Signature). Kept for compatibility.
     * @return array The event: { event, eventId, testMode, timestamp, payment?, refund?, dispute?, … }
     * @throws GembaPayException 401 invalid_signature, 400 invalid_payload
     */
    public function parseWebhook(string $rawBody, array $headers, bool $requireV2 = true): array
    {
        $h = array_change_key_case($headers, CASE_LOWER);
        $v2 = self::headerValue($h, 'x-gembapay-signature-v2');

        if (!$this->verifyWebhookV2($rawBody, $v2)) {
            throw new GembaPayException('Invalid webhook signature', 401, 'invalid_signature');
        }

        $data = json_decode($rawBody, true);
        if (!is_array($data)) {
            throw new GembaPayException('Invalid webhook payload', 400, 'invalid_payload');
        }

        return $data;
    }

    /**
     * Verify, de-duplicate and handle a webhook; returns the HTTP status to answer GembaPay with (since 1.4.6).
     *
     *   200 — handled, or $seen($eventId, $event) returned true (already processed: $handler is not called)
     *   401 — bad or missing signature;  400 — not JSON;  500 — $handler threw or no webhook secret (GembaPay retries)
     *
     * A webhook copied within the 5-minute signature window, or delivered twice, is handled once when $seen answers
     * true for an eventId you have processed. Store the eventId in $handler once the event is processed.
     *
     * @param callable      $handler function (array $event): void
     * @param callable|null $seen    function (string $eventId, array $event): bool
     */
    public function processWebhook(string $rawBody, array $headers, callable $handler, ?callable $seen = null, bool $requireV2 = true): int
    {
        try {
            $event = $this->parseWebhook($rawBody, $headers, $requireV2);
        } catch (GembaPayException $e) {
            $code = $e->getErrorCode();

            return $code === 'invalid_payload' ? 400 : ($code === 'invalid_signature' ? 401 : 500);
        }
        try {
            $eventId = isset($event['eventId']) && is_string($event['eventId']) ? $event['eventId'] : '';
            if ($seen !== null && $eventId !== '' && $seen($eventId, $event)) {
                return 200;
            }
            $handler($event);
        } catch (\Throwable $e) {
            return 500;
        }

        return 200;
    }

    /**
     * processWebhook() for the current PHP request: reads php://input and the headers, sets the HTTP status and
     * answers {"received":true} (since 1.4.6). Returns the status.
     *
     * @param callable      $handler function (array $event): void
     * @param callable|null $seen    function (string $eventId, array $event): bool
     */
    public function handleWebhook(callable $handler, ?callable $seen = null, bool $requireV2 = true): int
    {
        $raw = (string) file_get_contents('php://input');
        $headers = [
            'x-gembapay-signature-v2' => $_SERVER['HTTP_X_GEMBAPAY_SIGNATURE_V2'] ?? '',
        ];
        $status = $this->processWebhook($raw, $headers, $handler, $seen, $requireV2);
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json');
        }
        echo json_encode($status === 200 ? ['received' => true] : ['error' => $status === 500 ? 'Webhook processing failed' : 'Invalid webhook']);

        return $status;
    }

    /**
     * parseWebhook() for the current PHP request (php://input + $_SERVER headers).
     */
    public function parseWebhookFromGlobals(bool $requireV2 = true): array
    {
        $raw = (string) file_get_contents('php://input');
        $headers = [
            'x-gembapay-signature-v2' => $_SERVER['HTTP_X_GEMBAPAY_SIGNATURE_V2'] ?? '',
        ];

        return $this->parseWebhook($raw, $headers, $requireV2);
    }

    // ── Internal ─────────────────────────────────────────

    /**
     * @param string|string[]|null $secret
     * @return string[]
     */
    private static function normalizeSecrets($secret): array
    {
        if ($secret === null) {
            return [];
        }
        $list = is_array($secret) ? $secret : [$secret];

        return array_values(array_filter(array_map('strval', $list), static function ($s) {
            return $s !== '';
        }));
    }

    /**
     * The API key is sent as a Bearer token: only https:// (http:// for localhost, e.g. tests) is accepted (since 1.4.6).
     */
    private static function checkBaseUrl(string $baseUrl): string
    {
        $scheme = strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME));
        $host = strtolower(trim((string) parse_url($baseUrl, PHP_URL_HOST), '[]'));
        if ($host === '' || !($scheme === 'https' || ($scheme === 'http' && self::isLocalHost($host)))) {
            throw new GembaPayException('baseUrl must start with https:// (http:// only for localhost)', null, 'invalid_base_url');
        }

        return rtrim($baseUrl, '/');
    }

    private static function isLocalHost(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }

    private function requireSecret(): void
    {
        if (!$this->webhookSecrets) {
            throw new GembaPayException('webhookSecret is required for signature verification', null, 'missing_webhook_secret');
        }
    }

    private static function headerValue(array $lowerHeaders, string $name): string
    {
        if (!isset($lowerHeaders[$name])) {
            return '';
        }
        $v = $lowerHeaders[$name];

        return is_array($v) ? (string) reset($v) : (string) $v;
    }

    /**
     * 1.4.8: the amount format of the API (docs/api-reference.md#amount-format) — an int, a finite float, or a plain decimal
     * string ("12.50"). "1,234.50", "12,50", " 12", "1e3", "-5" and other types throw invalid_param before any request.
     * Since 27.12.2026 the API refuses such strings too (400 invalid_amount); before, it read "1,234.50" as 1.
     *
     * @param mixed $amount
     */
    private static function checkAmountFormat($amount, string $name = 'amount'): void
    {
        $ok = is_int($amount)
            || (is_float($amount) && is_finite($amount))
            || (is_string($amount) && preg_match('/^\d+(\.\d+)?$/', $amount) === 1);
        if (!$ok) {
            throw new GembaPayException($name . ' must be a number like 1234.50 — no thousands separators or commas', null, 'invalid_param');
        }
    }

    /**
     * A refund amount (int / float) as a decimal string without rounding (N3-85).
     *
     * @param int|float $amount
     */
    private static function refundAmountString($amount): string
    {
        if (is_int($amount)) {
            return number_format($amount, 2, '.', '');
        }
        $exact = sprintf('%.15g', $amount); // the float's decimal value (15 significant digits: no binary noise)
        if (!preg_match('/^\d+(\.\d+)?$/', $exact)) {
            throw new GembaPayException('amount must be a number like 1234.50 — no thousands separators or commas', null, 'invalid_param');
        }
        $decimals = strpos($exact, '.') === false ? 0 : strlen($exact) - strpos($exact, '.') - 1;

        return $decimals <= 2 ? number_format($amount, 2, '.', '') : $exact;
    }

    private static function newIdempotencyKey(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /**
     * @throws GembaPayException on network errors and HTTP ≥ 400 (message = backend "error",
     *                           code = backend "code" when present, getResponse() = decoded body)
     */
    /**
     * @return array|string The decoded JSON answer, or the raw bytes when $raw (CSV / PDF downloads)
     */
    private function request(string $method, string $path, ?array $body = null, array $extraHeaders = [], bool $raw = false)
    {
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Accept: application/json',
            'User-Agent: gembapay-php/' . self::VERSION,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        foreach ($extraHeaders as $name => $value) {
            // No header injection through a value the caller passes in (e.g. an Idempotency-Key) — since 1.4.6.
            $name = (string) $name;
            $value = (string) $value;
            if (!preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $name) || preg_match('/[\r\n\0]/', $value)) {
                throw new GembaPayException('Invalid header ' . preg_replace('/[^A-Za-z0-9-]/', '?', $name) . ': line breaks are not allowed', null, 'invalid_param');
            }
            $headers[] = $name . ': ' . $value;
        }

        // A body that cannot be JSON (e.g. invalid UTF-8 in a description) used to go out EMPTY and come back as an unclear
        // 400; it is refused here (since 1.4.7). JSON_THROW_ON_ERROR exists since PHP 7.3.
        $payload = null;
        if ($body !== null) {
            try {
                $payload = json_encode($body, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new GembaPayException('The request could not be encoded as JSON (' . $e->getMessage() . ') — check the text fields for invalid UTF-8', null, 'invalid_param', null, $e);
            }
        }

        // The Retry-After header (429 / 503) and the Idempotency-Key go on the exception (since 1.4.10).
        $idempotencyKey = isset($extraHeaders['Idempotency-Key']) ? (string) $extraHeaders['Idempotency-Key'] : null;
        $retryAfter = null;
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $line) use (&$retryAfter): int {
            if (stripos($line, 'retry-after:') === 0) {
                $v = trim(substr($line, 12));
                if (preg_match('/^\d+$/', $v)) {
                    $retryAfter = (int) $v;
                } elseif (($t = strtotime($v)) !== false) {
                    $retryAfter = max(0, $t - time());
                }
            }

            return strlen($line);
        });
        curl_setopt_array($ch, [
            CURLOPT_URL => $this->baseUrl . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            // https only (http for localhost); redirects are not followed.
            CURLOPT_PROTOCOLS => self::isLocalHost(strtolower(trim((string) parse_url($this->baseUrl, PHP_URL_HOST), '[]')))
                ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS,
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        $response = curl_exec($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch); // no effect since PHP 8.0, deprecated in 8.5
        }

        if ($response === false || $error !== '') {
            throw new GembaPayException('Network error: ' . $error, null, 'network_error', null, null, null, $idempotencyKey);
        }
        if ($raw && $statusCode >= 200 && $statusCode < 400) {
            return (string) $response;
        }

        $data = json_decode((string) $response, true);
        if (!is_array($data)) {
            if ($statusCode >= 400) {
                // audit №3 N3-30 (1.4.10): an error that is not JSON (older per-IP rate limiter: plain-text 429, a proxy page)
                // keeps its status: 429 → rate_limited (retry after getRetryAfter()), anything else → http_error.
                $text = substr(trim(strip_tags((string) $response)), 0, 300);
                throw new GembaPayException($text !== '' ? $text : "HTTP {$statusCode}", $statusCode, $statusCode === 429 ? 'rate_limited' : 'http_error', null, null, $retryAfter, $idempotencyKey);
            }
            throw new GembaPayException("Invalid response from API (HTTP {$statusCode})", $statusCode ?: null, 'invalid_response');
        }

        if ($statusCode >= 400) {
            // The backend answers errors as { error, code?, message?, details? }.
            $message = $data['error'] ?? $data['message'] ?? "HTTP {$statusCode}";
            if (isset($data['message']) && isset($data['error']) && $data['message'] !== $data['error']) {
                $message .= ': ' . $data['message'];
            }
            throw new GembaPayException((string) $message, $statusCode, isset($data['code']) ? (string) $data['code'] : null, $data, null, $retryAfter, $idempotencyKey);
        }

        return $data;
    }
}
