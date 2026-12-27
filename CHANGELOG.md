# Changelog

All notable changes to `gembapay/gembapay-php`. Versions follow [semver](https://semver.org); Packagist takes
the version from the git tag.

## 1.4.10 — 2026-12-27

### Added (GembaPay audit №3, wave 2)
- `GembaPayException::getRetryAfter()` (seconds from `Retry-After` — `429`, `503 read_only_failover` /
  `auth_unavailable`), `getIdempotencyKey()` (the key a refund / payment link / payout call was sent with — also the random
  default one; retry with it and the call cannot happen twice — N3-76) and `isRetryable()` (no answer, `429`, `502`,
  `503`, `504`). The constructor takes them as two new optional arguments at the end; existing code is unaffected.

### Fixed
- A non-JSON error keeps its status (N3-30): a plain-text `429` from the per-IP limiter is `rate_limited` (it was
  `invalid_response`), any other non-JSON error `http_error`.
- `createRefund()` never rounds a float (N3-85): `10.005` is sent as `"10.005"` and the API refuses it with
  `400 too_many_decimals` (it was sent as `"10.01"` — a different amount). A float with at most 2 decimals, an int and a
  string are sent exactly as before.
- Metadata: the keys the API reserves `channel`, `paymentRequestId`, `paymentIntentId`, `gembapayDuplicate`,
  `gembapayUnrecorded` are refused before the request (the API refused them already).

### Docs
- Docblocks and README match the API of 27.12.2026: minimum 1 EUR or its equivalent (`400 amount_below_minimum`,
  `minimum`), the ceiling is 1,000,000 EUR *or its equivalent*, `503 RATE_UNAVAILABLE`, `409 order_exists` with
  `paymentUrl` for the same open order and `order.paymentUrl` (recovering after a timeout), the Laravel example uses one
  `orderId` per payment attempt, `503 auth_unavailable` (was a `401`), every error has a `code`, `getStats()` counts the
  key's mode and `totalRevenue` is net of refunds and lost disputes, refunds and reads keep working at a Limited cap.

## 1.4.9 — 2026-12-27

### Changed (audit №3 N3-116 — GembaPay no longer sends the legacy signature)
- GembaPay stopped sending `X-GembaPay-Signature` (a bare HMAC of the body with no timestamp — a captured delivery could be
  replayed for ever against a receiver that checked only it). Every delivery carries only `X-GembaPay-Signature-V2`,
  exactly as before.
- `parseWebhook()`, `processWebhook()`, `handleWebhook()`, `parseWebhookFromGlobals()`: the legacy fallback is removed; the
  `$requireV2` argument is still accepted but ignored, so a request with only the legacy header is refused (`401`).
  Nothing changes for code that already verifies V2 (the default since 1.1.0).
- `verifyWebhook()` (deprecated since 1.1.0) is now the same check as `verifyWebhookV2()`: pass the V2 header value; a legacy
  bare-hex value returns `false`. The method stays, so existing code keeps loading.

## 1.4.8 — 2026-12-27

### Changed (API 27.12.2026, audit F1)
- `createPayment()`, `createRefund()` and `createPaymentLink()` (`amount`, `maxTotalAmount`) check the amount format before
  any request: an int, a finite float or a plain decimal string (`'12.50'`). A string with thousands separators, a decimal
  comma, spaces, letters, a sign or an exponent (`'1,234.50'`, `'12,50'`, `' 12'`, `'1e3'`) throws `invalid_param`
  (`getStatusCode()` is `null`). Since 27.12.2026 the API refuses such strings too (`400 invalid_amount`); before, it read
  `'1,234.50'` as 1 and created a 1.00 payment.
- `createRefund()` no longer trims a string amount (`' 12'` is refused like the API does). Numbers and plain decimal strings
  are sent exactly as before; an open-amount link (`amount` left out, `null` or `''`) and a full refund (`null` / `''`) are
  unchanged.

## 1.4.7 — 2026-12-26

### Added (from the 26.12.2026 audit; existing calls keep working unchanged)
- `createRefund(…, $currency = null)` — a fifth, optional argument: the currency the amount is in. Refunds are made in
  the currency the customer was **charged** in (PayPal charges a currency it does not take, e.g. RON, in EUR); the API
  refuses another currency with `400 currency_mismatch` (`getResponse()['chargeCurrency']`). Without it the behaviour is
  unchanged (the charge currency). A malformed code throws `invalid_param` before any request.
- Docs: the 14 webhook events incl. `payment.refund_failed` (new) and `subscription.cancel_scheduled`; refund objects
  carry `failureCode` / `providerFailureCode`; the provider (`provider_*`) and refund-currency error codes.

### Security / robustness
- The API key and the webhook secret are marked `#[\SensitiveParameter]`: on PHP 8.2+ they never appear in a stack
  trace. On PHP 7.4 – 8.1 the attribute lines are comments (PHP 7.4 support is kept and tested).
- The request body is encoded with `JSON_THROW_ON_ERROR`: invalid UTF-8 in a text field throws `GembaPayException`
  (`invalid_param`, the `JsonException` as previous) instead of sending an empty body that came back as an unclear 400.
- `composer.json` `support.source` / `support.issues` point to this repository (`ivanovslavy/gembapay-php`).
- README: the `$seen` example is atomic (`INSERT … ON CONFLICT DO NOTHING` / `INSERT IGNORE`).

## 1.4.6 — 2026-12-25

### Security (from the 25.12.2026 audit; existing methods keep their signatures)
- The Composer package no longer ships `tests/` (incl. the test HTTP server `tests/server/router.php`),
  `phpunit.xml.dist` or `RELEASING.md` — `.gitattributes` `export-ignore`.
- `baseUrl` must be `https://` (`http://` only for `localhost` / `127.0.0.1` / `::1`); anything else throws
  `GembaPayException` with code `invalid_base_url`. cURL is limited to HTTPS (`CURLOPT_PROTOCOLS`), because the API key
  is sent as a Bearer token.
- Extra request headers (e.g. the `Idempotency-Key` you pass to `createRefund()` / `createPaymentLink()`) with a line
  break are refused (`invalid_param`) — no header injection.
- `var_dump()` / `print_r()` of the client no longer show the API key or the webhook secrets (`__debugInfo()`).

### Added
- `processWebhook($rawBody, $headers, $handler, $seen = null)` and `handleWebhook($handler, $seen = null)` (current
  request): verify the signature, skip an event for which `$seen($eventId, $event)` returns `true` (already processed —
  a webhook replayed within the 5-minute window or delivered twice is handled once), call `$handler`, and return the HTTP
  status to answer (200 / 400 / 401 / 500). `handleWebhook()` also sends it.

## 1.4.5 — 2026-12-23

### Changed (metadata and PHPDoc; no change in the client code)
- Composer keywords: `fiat-payments` removed (the package already lists `card-payments` and `paypal`).
- The payout-address methods carry `@deprecated — not offered to merchants` in their PHPDoc. Signatures and behaviour
  are unchanged.

## 1.4.4 — 2026-12-23

### Changed (docs only; no change in the client code)
- Fees: one-off payments 1% + €0.20; **subscriptions (Stripe or PayPal) 1% per billing cycle, no fixed part**.
- Documentation for features that are not offered to merchants has been removed from the README, this changelog and
  the PHPDoc comments. The client's methods and behaviour are unchanged.

## 1.4.3 — 2026-12-22

### Changed (metadata; no change in the client code)
- Author / copyright: **GEMBA LTD** — the company's name in Latin script as entered in the Bulgarian Trade Register
  (03.12.2026). Same company, same EIK 208656371.

## 1.4.2 — 2026-12-22

### Changed (docs; no change in the client code)
- `payment.paymentMethod` can be `bancontact`, `eps` or `blik` — offered on the Stripe checkout for one-off payments since
  22.12.2026 (Bancontact and EPS in EUR, BLIK in PLN).

## 1.4.1 — 2026-12-21

### Changed (docs; no change in the client code)
- `getPayment()`: documents `payment.provider` (`stripe` | `paypal`) and `payment.network` (`stripe` | `paypal`),
  returned by the API since 2026-12-17. They describe the payment itself; the order-level `network` is a legacy field,
  so decide card vs. PayPal from `payment.provider`.

## 1.4.0 — 2026-12-15

### Added
- Methods for a feature that is not offered to merchants (their documentation was removed in 1.4.4).

## 1.3.0 — 2026-12-07

### Added
- `createPayment(…, $metadata)`: a sixth, optional argument — your own key/value data on the payment request (≤ 20
  keys, string / int / float / bool values, stored as strings), sent to Stripe and PayPal and returned by
  `getPayment()` and in webhooks as `payment.metadata`. Checked before the request (`invalid_metadata`). Without it
  the request is exactly as before.
- `getPartnerStatement($month, $partnerRef = null)` and `downloadPartnerStatement($month, $partnerRef, $format, $lang)`
  — the monthly partner statement (`GET /api/merchant/partner-statements`) as an array or as CSV / PDF bytes.

### Fixed
- No `curl_close()` call on PHP 8+ (it has had no effect since 8.0 and is deprecated in 8.5).

## 1.2.3 — 2026-12-07

### Changed
- `createPayment()`: the default currency is now **EUR** when omitted (was USD) — the same default as the API since
  2026-12-07. Pass `'USD'` explicitly to keep USD.

## 1.2.2 — 2026-12-07

Documentation only — no behaviour change (the version constant in the `User-Agent` follows the release).

### Changed
- README: the Laravel example looks the price up on the server by `product_id` — amount and currency are never taken
  from the request.
- README: the `payment.completed` handler checks the amount, the currency and `testMode` against the stored order
  before `fulfillOrder()` (a test payment never pays a live order).
- README: `403 merchant_suspended` (a suspended account — every key is refused) among the common errors.

## 1.2.1 — 2026-12-06

Documentation only — no behaviour change (`getErrorCode()` / `getResponse()` already carry the API's code and body).

### Changed
- README: the Limited-mode `403` codes `monthly_limit_reached` and `daily_limit_reached` (live payments capped at
  €3,000 per calendar month and €100 per calendar day until a legal representative verifies their identity), with
  `limits` in the error body; `kyc_required` named by its code.

## 1.2.0 — 2026-12-04

### Added
- `createPayment(..., ?int $expiresInMinutes = null)` — how long the payment request can be paid (5 … 1440 minutes;
  default 24 hours, as before).

## 1.1.0 — 2026-11-30

Aligned with the GembaPay backend (source of truth: the merchant API and the webhook signer).

### Added
- `verifyWebhookV2()` — verifies `X-GembaPay-Signature-V2` (`t=<unix>,v1=<hex>[,v1=<hex>]`,
  `v1 = HMAC-SHA256(secret, "<t>.<raw body>")`) with a 5-minute replay window, exactly as the backend signs.
- Secret rotation: any `v1=` may match (the backend signs with the new and the previous secret for 24 h);
  the constructor also accepts a list of secrets.
- `parseWebhook($rawBody, $headers, $requireV2 = true)`; `parseWebhookFromGlobals()` now verifies V2.
- Refunds (API v1): `createRefund()`, `listRefunds()`, `getRefund()` with an `Idempotency-Key`.
- Payment links (API v1): `createPaymentLink()`, `listPaymentLinks()`, `getPaymentLink()`,
  `setPaymentLinkStatus()`, `deletePaymentLink()`.
- `getMode()`; `GembaPayException::getErrorCode()` (the backend's `code`, e.g. `NO_PAYMENT_METHOD`) and
  `getResponse()`.
- PHPUnit tests, incl. a fixture signed by the backend's own signing code.

### Changed
- `parseWebhookFromGlobals()` requires Signature-V2 by default (the backend sends it on every webhook);
  pass `false` to also accept the legacy header.
- Error messages use the backend's `error` field first (it has no `message` on most errors).
- The constructor rejects keys that do not start with `gembapay_` (the backend refuses them with 401).

### Deprecated
- `verifyWebhook()` (legacy signature, no replay protection) — still works, use `verifyWebhookV2()`.
- `listTransactions()` — `/api/merchant/transactions` accepts only a dashboard login, so it always failed
  with 401; it now throws a clear `not_available_with_api_key` error without calling the API.

### Fixed
- Runs on PHP 7.4 as declared (no `str_starts_with`).
- README examples match the real request and response fields; it no longer promises a return to your site
  after payment (GembaPay shows its own confirmation page).

## 1.0.3
- `getPayment()` / `getPaymentStatus()` use the merchant API.

## 1.0.2
- Docs: card + PayPal gateway.

## 1.0.1
- Webhook signature is verified as bare hex (no `sha256=` prefix).

## 1.0.0
- Initial release.
