# GembaPay PHP SDK

**Unified payment gateway for cards and PayPal.**

Accept credit cards (via Stripe, incl. Apple Pay and Google Pay), Revolut Pay, Bancontact, EPS, BLIK and PayPal through a single API. Funds settle directly into the merchant's own connected account — GembaPay never holds your money.

[![Packagist](https://img.shields.io/packagist/v/gembapay/gembapay-php)](https://packagist.org/packages/gembapay/gembapay-php)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](https://opensource.org/licenses/MIT)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D7.4-777BB4)](https://php.net)

---

## Features

- **One API, two payment methods** — Stripe (cards, Apple Pay, Google Pay, Link, Revolut Pay, Bancontact and EPS in EUR, BLIK in PLN) and PayPal
- **Direct settlement** — payments go straight into your own Stripe or PayPal account
- **70 currencies** — price in any supported currency
- **Signed webhooks** — timestamped `X-GembaPay-Signature-V2` with replay protection and secret rotation
- **Refunds and payment links** — the merchant API v1, with idempotency keys
- **Metadata and partner statements** — your own data on a payment (e.g. a partner code and commission) and the
  monthly partner statement as an array, CSV or PDF
- **Test mode** — `gembapay_test_…` keys use the Stripe and PayPal sandboxes
- **Zero dependencies** — only the built-in curl and json extensions

## Install

```bash
composer require gembapay/gembapay-php
```

## Quick Start

```php
use GembaPay\GembaPay;

$gembapay = new GembaPay(
    'gembapay_test_your_key',   // test key for development, gembapay_live_… in production
    'whsec_your_webhook_secret' // Dashboard → Webhooks → Endpoint and secret (shown once)
);

$payment = $gembapay->createPayment('ORDER-123', 100.00, 'EUR', 'Order #123');

echo $payment['paymentUrl'];
// → https://payment.gembapay.com/checkout/<access token>

echo implode(', ', $payment['allowedMethods']);
// → stripe, paypal
```

All examples use positional arguments, so they run on PHP 7.4. On PHP 8 you can also use named arguments
(`createPayment(orderId: 'ORDER-123', amount: 100.00, currency: 'EUR')`).

## Usage

### Create a payment

```php
$payment = $gembapay->createPayment('ORDER-456', 49.99, 'USD', 'Premium Plan');

// Redirect the customer to the hosted checkout. Use paymentUrl as-is — it carries an unguessable token.
// The page follows the customer's browser language (en/bg/es) and device theme;
// to fix them: $payment['paymentUrl'] . '?lang=bg&theme=light'
header('Location: ' . $payment['paymentUrl']);
exit;
```

`POST /api/merchant/payment-request` takes six fields: `orderId` (a text of 1–255 characters, unique per merchant
account, in test and live together — a reused id returns `409 order_exists`), `amount` (at least 1 EUR or its
equivalent — below it `400 amount_below_minimum` with `getResponse()['minimum']`, since 2026-12-27; at most 1,000,000 EUR
or its equivalent — above it `400 AMOUNT_TOO_LARGE`; at most the decimals of its currency — 2 for most, none for whole-unit currencies such
as JPY and for HUF/TWD when PayPal may charge it; more → `400 too_many_decimals`, since 2026-12-26; a number or a plain
decimal string such as `'12.50'` — since 1.4.8 `'1,234.50'`, `'12,50'`, `' 12'`, `'1e3'` throw `invalid_param` before
any request, and the API answers them `400 invalid_amount` since 2026-12-27), `currency`
(default `EUR` since 1.2.3 and on the API since 2026-12-07 — before that `USD`; pass `'USD'` explicitly if you relied on
it; an unknown code → `400 unsupported_currency`; no exchange rate ≤ 24 h for it → `503 RATE_UNAVAILABLE`, retry later or
use EUR), `description` (text, ≤ 1000 characters), `expiresInMinutes` (default 24 hours) and `metadata` (optional, see
below). A field of the wrong type is `400` with a code (`invalid_order_id`, `invalid_currency`, `invalid_description`).

**After a timeout** do not guess: call `createPayment()` again with the same `orderId`, amount and currency. The API
answers `409 order_exists`; when it is the same order that can still be paid, `$e->getResponse()['paymentUrl']` is its
checkout link (also `getPayment($orderId)['order']['paymentUrl']`). A paid, expired or different order has no link —
then create the payment under a new `orderId` (e.g. your order id plus an attempt number, see the Laravel example).

The response (`201`):

```json
{
  "success": true,
  "orderId": "ORDER-456",
  "shortRef": "GP-7K2M9QXA",
  "paymentUrl": "https://payment.gembapay.com/checkout/…",
  "amountUsd": "49.99",
  "amountOriginal": 49.99,
  "currencyOriginal": "USD",
  "exchangeRate": 1,
  "allowedMethods": ["stripe", "paypal"],
  "expiresAt": "2026-12-01T08:00:00.000Z",
  "metadata": null
}
```

`exchangeRate` is units of your currency per 1 USD (`amountUsd = amount / exchangeRate`).
The payment request can be paid for 24 hours, until `expiresAt`.
`shortRef` (since 2026-12-27) is the short payment reference the customer sees on the hosted checkout receipt and can quote
to you (`GP-` + 8 characters, no look-alike characters); it is in your dashboard transactions (searchable), in
`getPayment()` (`order.shortRef`) and in the payment webhooks (`payment.shortRef`, `null` when the payment has no
payment request). Keep `orderId` as the id of the order.

#### Payment with a shorter expiry

Pass the fifth argument (whole minutes, 5 … 1440) for tickets, seats or stock that you hold for the customer:

```php
$payment = $gembapay->createPayment('TICKET-1001', 25.00, 'EUR', '2 tickets', 30);

echo $payment['expiresAt']; // 30 minutes from now — after that it cannot be paid
```

#### Payment with metadata (e.g. a partner / affiliate)

The sixth argument (since 1.3.0) attaches your own data: up to 20 keys (`A–Z a–z 0–9 _`, 1–40 characters), values
string (≤ 500 characters), int, float or bool — stored as strings. It goes to Stripe (PaymentIntent metadata) and
PayPal (`custom_id`), comes back from `getPayment()` and in every payment webhook as `payment.metadata`, and is
never shown to the customer. An invalid array throws `GembaPayException` with code `invalid_metadata` before any
request.

```php
$payment = $gembapay->createPayment('TICKET-1002', 50.00, 'EUR', '2 tickets', 30, [
    'partnerRef' => 'P-7K2M9Q', 'partnerFeePercent' => '5.00', 'partnerFeeAmount' => '2.50', 'ticketCount' => 2,
]);
```

`partnerRef` and `partnerFeeAmount` (the partner's commission for the order) feed the partner statements.

**After payment the customer is not sent back to your site.** GembaPay shows its own confirmation page.
Fulfil the order from the `payment.completed` webhook (or by polling `getPaymentStatus()`), not from a
browser redirect.

### Check status

```php
$status = $gembapay->getPaymentStatus('ORDER-456');
// { success, orderId, status, amountUsd, network, completedAt, isTestMode }
echo $status['status'];   // pending | completed | expired | refunded

$order = $gembapay->getPayment('ORDER-456');
// { success, order: { orderId, shortRef, status, amountOriginal, currencyOriginal, customerEmail, …,
//   payment: { txHash, status, paymentMethod, network, provider, confirmedAt } } }
echo $order['order']['payment']['paymentMethod'] ?? ''; // card | apple_pay | google_pay | link | revolut_pay | bancontact | eps | blik | card_present (Tap to Pay) | null (PayPal)
echo $order['order']['payment']['provider'] ?? '';      // stripe | paypal — card vs. PayPal from here, not from order.network (a legacy field)
```

Both read only orders of the key's own mode: a test key never sees a live order (`404`), and the other way round.

### Webhooks

Every webhook carries `X-GembaPay-Signature-V2: t=<unix>,v1=<hex>[,v1=<hex>]` where
`v1 = HMAC-SHA256(secret, "<t>.<raw body>")`. `parseWebhookFromGlobals()` checks it against the
**raw** body, rejects timestamps older than 5 minutes and returns the decoded event.

```php
// webhook.php
use GembaPay\GembaPay;
use GembaPay\GembaPayException;

$gembapay = new GembaPay(getenv('GEMBAPAY_API_KEY'), getenv('GEMBAPAY_WEBHOOK_SECRET'));

try {
    $event = $gembapay->parseWebhookFromGlobals();
} catch (GembaPayException $e) {
    http_response_code(401);
    exit;
}

// At-least-once delivery: GembaPay retries (after 2 s and 4 s, then hourly for 72 h) until you answer 2xx.
// Use eventId to skip duplicates (unique per event, for every event type).
if (alreadyProcessed($event['eventId'])) {
    http_response_code(200);
    exit;
}

switch ($event['event']) {
    case 'payment.completed':
        $p = $event['payment'];
        // $p['id'] (GembaPay's payment id), $p['orderId'], $p['shortRef'] (GP-…, or null), $p['amountOriginal'], $p['currencyOriginal'], $p['paymentProvider'] (stripe|paypal),
        // $p['paymentMethod'], $p['txHash'], $event['testMode']
        // Ship only what was paid: compare with YOUR stored order first — amount, currency and mode
        // ($event['testMode'] true = a test payment, never for a live order).
        $order = findOrder($p['orderId']);
        if ($order
            && ($event['testMode'] ?? null) === $order['is_test']
            && round((float) $p['amountOriginal'], 2) === round((float) $order['amount'], 2)
            && $p['currencyOriginal'] === $order['currency']) {
            fulfillOrder($p['orderId']);
        }
        break;
    case 'payment.refunded':   // $event['refund'] + $event['payment']['fullyRefunded']
    case 'payment.refund_failed': // a refund you were told about FAILED later — the money did not reach the customer
    case 'payment.failed':     // a declined attempt; the customer can still pay until expiry
    case 'payment.expired':
    case 'dispute.created':
    case 'dispute.closed':
        // …
        break;
}

http_response_code(200);
echo json_encode(['received' => true]);
```

Or let the SDK do the answering (since 1.4.6): `handleWebhook()` verifies the signature, skips an event your `$seen`
callback reports as already processed, calls your handler and sends 200 / 400 / 401 / 500:

Make `$seen` **atomic** — a plain "does it exist?" lets two deliveries that arrive at the same moment both through. Claim
the `eventId` with one insert, and give it back if your handler fails, so GembaPay's retry is processed:

```php
// CREATE TABLE gembapay_events (event_id VARCHAR(100) PRIMARY KEY, received_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP);
$gembapay->handleWebhook(
    function (array $event) use ($pdo) {
        try {
            handleEvent($event);                                   // … as above …
        } catch (\Throwable $e) {
            $pdo->prepare('DELETE FROM gembapay_events WHERE event_id = ?')->execute([$event['eventId']]);
            throw $e;                                              // → 500, GembaPay retries
        }
    },
    function (string $eventId) use ($pdo) {
        // PostgreSQL: ON CONFLICT DO NOTHING · MySQL/MariaDB: INSERT IGNORE
        $st = $pdo->prepare('INSERT INTO gembapay_events (event_id) VALUES (?) ON CONFLICT DO NOTHING');
        $st->execute([$eventId]);
        return $st->rowCount() === 0;                              // 0 rows = another delivery already has it
    }
);
```

`payment.completed` is always on. The other 13 events (`payment.refunded`, `payment.refund_failed`, `payment.failed`,
`payment.expired`, `dispute.created`, `dispute.closed` and seven `subscription.*` events incl.
`subscription.cancel_scheduled`) are switched on per event in the dashboard (Webhooks — the same page holds the
endpoint, the secret, test sends and the delivery log). Test samples from the
dashboard's "Send test" button carry `"test": true`.

**Secret rotation.** After you rotate the secret in the dashboard, GembaPay signs every webhook with the
new **and** the previous secret for 24 hours (two `v1=` values). Either secret verifies, so you can update
your configuration within that window. You may also pass both while you switch:

```php
$gembapay = new GembaPay($apiKey, [$newSecret, $oldSecret]);
```

Verifying by hand:

```php
$raw    = file_get_contents('php://input');                 // the raw bytes, never a re-encoded copy
$header = $_SERVER['HTTP_X_GEMBAPAY_SIGNATURE_V2'] ?? '';
if ($gembapay->verifyWebhookV2($raw, $header)) {
    $event = json_decode($raw, true);
}
```

GembaPay sends only `X-GembaPay-Signature-V2`: the legacy `X-GembaPay-Signature` header (bare HMAC over the
body, no timestamp) is no longer sent since 27.12.2026. Since 1.4.9 the SDK accepts V2 only: `$requireV2 = false`
is ignored, and the deprecated `verifyWebhook()` is the same check as `verifyWebhookV2()` (pass the V2 header value).

### Refunds (API v1)

The API key needs the `refunds:write` permission (Dashboard → API Keys → Permissions). Card (Stripe) and PayPal
payments can be refunded, fully or partly, in the currency the customer was **charged** in — which can differ from
your order currency: PayPal charges a currency it does not take (e.g. RON) in EUR. Pass that currency (since 1.4.7) and
the API refuses a refund in any other currency (`400 currency_mismatch`, `getResponse()['chargeCurrency']`) instead of
reading your amount in the wrong currency. The charge currency is `payment.completed` → `payment.currency`.

```php
// Keep the idempotency key with your own refund record and send the SAME key when you retry.
$refund = $gembapay->createRefund('ORDER-456', '10.00', 'Damaged item', 'refund-ORDER-456-1', 'EUR');
// Without your own key the SDK makes a random one; since 1.4.10 it is on the exception — retry a failed or timed-out
// refund with $e->getIdempotencyKey(), never with a new key (or a partial refund can be made twice).
// { id, orderId, amount, currency, status: pending|succeeded, reason, source, provider, failureCode,
//   failureReason, providerFailureCode, … } — pending: the provider has not confirmed yet; if it fails later,
//   payment.refund_failed arrives. A refund that fails at once is a GembaPayException.

$refunds = $gembapay->listRefunds('ORDER-456');
$refund  = $gembapay->getRefund($refund['id']);
```

Leave the amount out (`null`) to refund everything that is left. A float amount is never rounded (since 1.4.10):
`10.005` is sent as `"10.005"` and refused with `400 too_many_decimals` — pass the exact amount, ideally as a string.

### Payment links (API v1)

The API key needs `payment_links:write` to create, change or delete links. A test key creates test links.

```php
$link = $gembapay->createPaymentLink([
    'amount' => 25,          // leave out to let the payer choose
    'currency' => 'EUR',
    'description' => 'Workshop ticket',
    'multiUse' => true,
    'maxUses' => 50,
]);

$links = $gembapay->listPaymentLinks();
$gembapay->setPaymentLinkStatus($link['id'], 'disabled');
$gembapay->deletePaymentLink($link['id']);
```

### Statistics

```php
$stats = $gembapay->getStats();
// { success, stats: { totalRevenue, totalTransactions, successRate, recentTransactions, rateKnown } }
```

Everything is counted in **the key's mode** (a test key counts test payments, a live key live payments): `totalRevenue`
— USD, completed payments of the last 30 days, net of succeeded refunds and lost disputes; `totalTransactions` — every
payment of that mode, all time; `successRate` — % of the last 30 days' payments that are still completed (refunds lower
it; failed checkout attempts are not payments and are not counted); `recentTransactions` — completed payments of the last
30 days; `rateKnown: false` — a payment had no exchange rate and is not in the total.

### Partner statements

Your payments of one calendar month (UTC) grouped by `metadata.partnerRef`, with the commission
(`partnerFeeAmount` of card and PayPal payments; refunds reverse it — fully or in proportion). The
API key decides test / live.

```php
$st = $gembapay->getPartnerStatement('2026-12', 'P-7K2M9Q');   // ['partners' => [['partnerRef', 'lines', 'totals']], 'totals' => …]
file_put_contents('partners-2026-12.pdf', $gembapay->downloadPartnerStatement('2026-12', null, 'pdf', 'en'));
```

Rules: [docs/partner-statements.md](https://github.com/ivanovslavy/gembapay/blob/main/docs/partner-statements.md).

### Errors

Every API error throws `GembaPay\GembaPayException`:

```php
try {
    $gembapay->createPayment('ORDER-789', 10, 'EUR');
} catch (GembaPayException $e) {
    $e->getStatusCode(); // 400, 401, 403, 409, …
    $e->getErrorCode();  // e.g. NO_PAYMENT_METHOD, missing_scope, idempotency_key_reused
    $e->getMessage();    // the backend's "error" text
    $e->getResponse();   // the decoded error body
    $e->isRetryable();   // since 1.4.10: true for no answer, 429, 502, 503, 504 — the same call may be repeated later
    $e->getRetryAfter(); // since 1.4.10: seconds from the Retry-After header (429, 503), else null
    $e->getIdempotencyKey(); // since 1.4.10: the key a refund / payment link was sent with — reuse it when you retry
}
```

Since the API of 2026-12-27 every error has a code — a specific one, else the generic code of the status
(`invalid_request`, `not_found`, `conflict`, `internal_error` …). A `429` from the per-IP limiter is `rate_limited` also
when it is not JSON (since 1.4.10; it used to be `invalid_response`).

Common cases: `401` invalid, disabled or expired key (`invalid_api_key`, `api_key_disabled`, `api_key_expired`,
`missing_api_key`) · `503 auth_unavailable` (the key could not be checked right now — retry after `getRetryAfter()`; it
is not a revoked key) · `403 kyc_required` (live key before KYC is approved) ·
`403 monthly_limit_reached` / `403 daily_limit_reached` (Limited mode — no legal representative has verified
their identity yet: live payments up to €3,000 per calendar month and €100 per calendar day; a payment that
would exceed a limit is refused, `getResponse()['limits']` shows the limits and what is used; refunds and reading
orders keep working at the limit) ·
`403 merchant_suspended` (the account is suspended — every key, test and live, is refused) ·
`400 NO_PAYMENT_METHOD` (connect Stripe or PayPal first — in test mode too) · `409 order_exists` (with `paymentUrl` for
the same open order) · `400 amount_below_minimum` (less than 1 EUR or its equivalent) · `503 RATE_UNAVAILABLE` (no
exchange rate ≤ 24 h) ·
`403 missing_scope` (v1 write without the permission) · `400 AMOUNT_TOO_LARGE` (more than 1,000,000 EUR or its
equivalent) · `400 too_many_decimals` (more decimals than the currency allows) · `400 currency_retired` (a currency the
euro has replaced) · `503 read_only_failover` (GembaPay is briefly on its standby server — retry after `Retry-After` seconds).

A payment provider's own status and text never reach you: a provider problem is `502 provider_auth_error`,
`provider_not_configured`, `provider_unavailable` or `provider_error`, or `400 provider_declined` (with
`getResponse()['providerCode']` when Stripe/PayPal gave a plain reason code). Refund currency: `400 currency_mismatch`,
`currency_required`, `invalid_currency`. A request body that cannot be JSON (invalid UTF-8) throws `invalid_param`
before anything is sent.

## Laravel Integration

```php
// config/services.php
'gembapay' => [
    'api_key' => env('GEMBAPAY_API_KEY'),
    'webhook_secret' => env('GEMBAPAY_WEBHOOK_SECRET'),
],

// app/Providers/AppServiceProvider.php
$this->app->singleton(GembaPay::class, function () {
    return new GembaPay(config('services.gembapay.api_key'), config('services.gembapay.webhook_secret'));
});

// In your controller — the price comes from YOUR database, never from the request:
// the browser sends only what it wants to buy; amount and currency are looked up on the server.
public function checkout(Request $request, GembaPay $gembapay)
{
    $product = Product::findOrFail($request->input('product_id'));
    $order = Order::create([
        'product_id' => $product->id,
        'amount'     => $product->price,
        'currency'   => $product->currency,
        'is_test'    => $gembapay->isTestMode(),
    ]);

    // One GembaPay orderId per payment ATTEMPT (an orderId can be used only once, in test and live together):
    // a second attempt for the same order — after an expired checkout — gets a new one. Store it on the order
    // and look the order up by it in the webhook.
    $order->increment('payment_attempt');
    $gembapayOrderId = $order->id . '-' . $order->payment_attempt;
    $order->update(['gembapay_order_id' => $gembapayOrderId]);

    $payment = $gembapay->createPayment($gembapayOrderId, $order->amount, $order->currency);

    return redirect($payment['paymentUrl']);
}

// Webhook route (exclude it from CSRF): verify against the raw body
public function webhook(Request $request, GembaPay $gembapay)
{
    $event = $gembapay->parseWebhook($request->getContent(), $request->headers->all());
    // …
    return response()->json(['received' => true]);
}
```

## Test Mode

Use test API keys (`gembapay_test_…`) for development. Live keys (`gembapay_live_…`) need approved KYC.
The mode comes from the key; test and live objects never mix in API v1.

| Method | Test environment |
|--------|-----------------|
| Stripe | Test cards (`4242 4242 4242 4242` succeeds, `4000 0000 0000 0002` is declined) |
| PayPal | Sandbox accounts |

```php
$gembapay = new GembaPay('gembapay_test_your_key');
var_dump($gembapay->isTestMode()); // true
```

Test mode also needs Stripe or PayPal connected in the dashboard, otherwise `createPayment()` returns
`400 NO_PAYMENT_METHOD`.

## API Reference

| Method | Endpoint | Returns |
|--------|----------|---------|
| `createPayment($orderId, $amount, $currency = 'EUR', $description = null, $expiresInMinutes = null, $metadata = null)` | `POST /api/merchant/payment-request` | response incl. `paymentUrl` |
| `getPartnerStatement($month, $partnerRef = null)` | `GET /api/merchant/partner-statements` | statement |
| `downloadPartnerStatement($month, $partnerRef = null, $format = 'pdf', $lang = 'en')` | `GET /api/merchant/partner-statements?format=…` | file bytes (string) |
| `getPayment($orderId)` | `GET /api/merchant/payment/:orderId` | `{ success, order }` |
| `getPaymentStatus($orderId)` | `GET /api/merchant/payment-status/:orderId` | `{ success, orderId, status, … }` |
| `getStats()` | `GET /api/merchant/stats` | `{ success, stats }` |
| `createRefund($orderId, $amount = null, $reason = null, $idempotencyKey = null, $currency = null)` | `POST /api/v1/refunds` | refund |
| `listRefunds($orderId = null, $limit = null)` | `GET /api/v1/refunds` | refunds |
| `getRefund($id)` | `GET /api/v1/refunds/:id` | refund |
| `createPaymentLink($params, $idempotencyKey = null)` | `POST /api/v1/payment-links` | payment link |
| `listPaymentLinks()` | `GET /api/v1/payment-links` | payment links |
| `getPaymentLink($id)` | `GET /api/v1/payment-links/:id` | payment link + uses |
| `setPaymentLinkStatus($id, 'active'\|'disabled')` | `PATCH /api/v1/payment-links/:id` | payment link |
| `deletePaymentLink($id)` | `DELETE /api/v1/payment-links/:id` | `{ success, ok }` |
| `verifyWebhookV2($rawBody, $header, $toleranceSec = 300)` | — | bool |
| `parseWebhook($rawBody, $headers)` | — | event (Signature-V2 only; the old `$requireV2` argument is ignored since 1.4.9) |
| `parseWebhookFromGlobals()` | — | event |
| `processWebhook($rawBody, $headers, $handler, $seen = null)` | — | HTTP status to answer (200 / 400 / 401 / 500) |
| `handleWebhook($handler, $seen = null)` | — | the same for the current request; sends the answer |
| `verifyWebhook($rawBody, $header)` | — | bool — deprecated; since 1.4.9 the same as `verifyWebhookV2()` |
| `isTestMode()`, `getMode()` | — | bool, `test`/`live` |

`listTransactions()` is deprecated: that endpoint accepts only a dashboard login, never an API key.

Subscriptions (plans, subscribe, re-price, cancel, change plan) are not wrapped by this SDK: call the REST endpoints
with your API key — see [Subscriptions](https://github.com/ivanovslavy/gembapay/blob/main/docs/api-reference.md#subscriptions).

## Fee Structure

| Method | Fee |
|--------|-----|
| Stripe (Cards, Apple Pay, Google Pay, Revolut Pay, Bancontact, EPS, BLIK) | 1% + €0.20 + Stripe fees |
| PayPal (Balance, Bank, Pay Later) | 1% + €0.20 + PayPal fees |
| Subscriptions (Stripe or PayPal) | 1% per billing cycle, no fixed part + Stripe / PayPal fees |

One-off payments: 1% + €0.20. Subscriptions: 1% of each billing cycle, with no fixed part.

## Requirements

- PHP >= 7.4 (tested on 7.4 and 8.3; the `#[\SensitiveParameter]` redaction works from PHP 8.2)
- ext-curl
- ext-json

## Development

```bash
composer install
composer test
```

`tests/fixtures/webhook-v2.json` holds signatures produced by the GembaPay backend's own signing code.

## Links

- [Documentation](https://gembapay.com/docs)
- [Merchant Dashboard](https://merchant-dashboard.gembapay.com)
- [Integration Guide](https://gembapay.com/integration)
- [API reference](https://github.com/ivanovslavy/gembapay/blob/main/docs/api-reference.md) · [Webhooks](https://github.com/ivanovslavy/gembapay/blob/main/docs/webhooks.md) (public docs: [github.com/ivanovslavy/gembapay](https://github.com/ivanovslavy/gembapay))
- [Changelog](CHANGELOG.md)
- [npm Package](https://www.npmjs.com/package/gembapay)

## Support

- Email: contacts@gembapay.com
- GitHub Issues: [github.com/ivanovslavy/gembapay-php/issues](https://github.com/ivanovslavy/gembapay-php/issues)

## License

[MIT](LICENSE) © GEMBA LTD
