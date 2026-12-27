# Releasing gembapay-php

The PHP SDK is published on **Packagist** (`gembapay/gembapay-php`) and auto-updates from
this repository's **git tags**. To ship a new version:

1. Make the code change in `src/` (e.g. `src/GembaPay.php`).
2. Bump the version constant — `src/GembaPay.php`:
   ```php
   public const VERSION = 'X.Y.Z';
   ```
   (`composer.json` intentionally has **no** `version` field — Packagist derives the version
   from the git tag, so the tag is the single source of truth.)
3. Sanity-check:
   ```bash
   php -l src/GembaPay.php
   composer validate --strict
   composer install && composer test
   ```
   Add the release to `CHANGELOG.md`.
4. Commit, tag `vX.Y.Z`, and push:
   ```bash
   git add -A
   git commit -m "…"
   git tag vX.Y.Z
   git push origin main --tags
   ```
5. Packagist auto-updates within a minute or two (GitHub webhook). If it lags, log in at
   packagist.org → the package page → **Update**.

## Webhook signing contract (must not regress)

Source of truth: `/gembapay.com/backend/src/services/webhook.service.js` (`signatureV2`, `generateSignature`).

**Signature-V2 (primary).** Header `X-GembaPay-Signature-V2: t=<unix seconds>,v1=<hex>[,v1=<hex>]`,
`v1 = HMAC-SHA256(secret, "<t>.<raw body>")`, bare lowercase hex. A second `v1=` (the previous secret) is sent
for 24 h after a rotation. `verifyWebhookV2()` must:

```php
$expected = hash_hmac('sha256', $t . '.' . $rawBody, $secret);   // try every v1, every configured secret
hash_equals($expected, $v1);                                       // and |now - t| <= 300
```

**Legacy (no longer sent since 27.12.2026).** `X-GembaPay-Signature` was bare hex HMAC-SHA256 over the raw body,
with no timestamp. GembaPay stopped sending it (audit №3 N3-116) and since 1.4.9 the SDK refuses it everywhere;
`signature_legacy` in the fixtures is kept only to prove that.

Always verify against the **raw body** (`file_get_contents('php://input')`), never a re-encoded copy.
`tests/fixtures/webhook-v2.json` was signed by the backend's own code — if the backend's signer changes,
regenerate it from that code and keep `composer test` green.

## Where this lives

- Server working copy (push from here): `/gembapay.com/gembapay-php`
- Sibling packages on the same server:
  - npm SDK — `/gembapay.com/gitrepo/packages/npm` (github.com/ivanovslavy/gembapay + `npm publish`)
  - WooCommerce plugin — `/gembapay.com/gitrepo/packages/woocommerce` (+ wordpress.org SVN working copy at `~/wp-svn-gembapay`)
