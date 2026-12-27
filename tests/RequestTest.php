<?php

namespace GembaPay\Tests;

use GembaPay\GembaPay;
use GembaPay\GembaPayException;
use PHPUnit\Framework\TestCase;

/**
 * Exercises the HTTP layer against tests/server/router.php (php -S), never the real API.
 */
final class RequestTest extends TestCase
{
    /** @var resource|null */
    private static $proc;

    /** @var string */
    private static $base;

    public static function setUpBeforeClass(): void
    {
        $port = 18000 + random_int(0, 999);
        self::$base = 'http://127.0.0.1:' . $port;
        $cmd = escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' ' . escapeshellarg(__DIR__ . '/server/router.php');
        self::$proc = proc_open($cmd, [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', $port)) {
                return;
            }
            usleep(100000);
        }
        self::fail('php -S did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$proc) {
            proc_terminate(self::$proc);
        }
    }

    private function gp(string $key = 'gembapay_test_0123456789abcdef0123456789abcdef0123456789abcdef'): GembaPay
    {
        return new GembaPay($key, null, self::$base, 5);
    }

    public function testModeFromKeyPrefix(): void
    {
        $this->assertTrue($this->gp()->isTestMode());
        $this->assertSame('test', $this->gp()->getMode());
        $this->assertSame('live', $this->gp('gembapay_live_x')->getMode());
        $this->assertSame('live', $this->gp('gembapay_legacykey')->getMode());
    }

    public function testRejectsKeyWithoutPrefix(): void
    {
        $this->expectException(GembaPayException::class);
        new GembaPay('sk_live_x');
    }

    public function testCreatePayment(): void
    {
        $r = $this->gp()->createPayment('ORDER-1', 12.5, 'eur', 'Test order');
        $e = $r['echo'];
        $this->assertSame('POST', $e['method']);
        $this->assertSame('/api/merchant/payment-request', $e['uri']);
        $this->assertSame(['orderId' => 'ORDER-1', 'amount' => 12.5, 'currency' => 'EUR', 'description' => 'Test order'], $e['body']);
        $this->assertSame('Bearer gembapay_test_0123456789abcdef0123456789abcdef0123456789abcdef', $e['headers']['authorization']);
        $this->assertSame('gembapay-php/' . GembaPay::VERSION, $e['headers']['user-agent']);
    }

    public function testCreatePaymentDefaultsToEur(): void
    {
        $this->assertSame('EUR', $this->gp()->createPayment('ORDER-4', 7)['echo']['body']['currency']);
        $this->assertSame('USD', $this->gp()->createPayment('ORDER-5', 7, 'usd')['echo']['body']['currency']);
    }

    public function testCreatePaymentWithExpiry(): void
    {
        $e = $this->gp()->createPayment('ORDER-2', 10, 'EUR', null, 30)['echo'];
        $this->assertSame(30, $e['body']['expiresInMinutes']);
        foreach ([4, 1441] as $bad) {
            try {
                $this->gp()->createPayment('ORDER-3', 10, 'EUR', null, $bad);
                $this->fail('no exception');
            } catch (GembaPayException $ex) {
                $this->assertStringContainsString('expiresInMinutes', $ex->getMessage());
            }
        }
    }

    public function testCreatePaymentWithMetadata(): void
    {
        $meta = ['source' => 'gembaticket', 'partnerRef' => 'P-7K2M9Q', 'partnerFeePercent' => '5.00', 'partnerFeeAmount' => '2.50', 'eventId' => 'evt-1', 'ticketCount' => 2, 'vip' => true];
        $e = $this->gp()->createPayment('ORDER-M', 50, 'EUR', 'tickets', null, $meta)['echo'];
        $this->assertSame($meta, $e['body']['metadata']);
        // none / empty → no metadata field, as before
        $this->assertArrayNotHasKey('metadata', $this->gp()->createPayment('ORDER-N', 5)['echo']['body']);
        $this->assertArrayNotHasKey('metadata', $this->gp()->createPayment('ORDER-N', 5, 'EUR', null, null, [])['echo']['body']);
    }

    public function testInvalidMetadataIsRefusedBeforeTheRequest(): void
    {
        $many = [];
        for ($i = 0; $i < 21; $i++) {
            $many['k' . $i] = 'v';
        }
        $big = [];
        for ($i = 0; $i < 10; $i++) {
            $big['k' . $i] = str_repeat('v', 450);
        }
        foreach ([['a', 'b'], ['a' => ['b' => 1]], ['a-b' => '1'], ['orderId' => 'X'], ['a' => NAN], ['a' => str_repeat('x', 501)], ['a' => "line\nbreak"], ['a' => null], $many, $big] as $bad) {
            try {
                $this->gp()->createPayment('ORDER-B', 5, 'EUR', null, null, $bad);
                $this->fail('no exception for ' . json_encode(array_keys($bad)));
            } catch (GembaPayException $ex) {
                $this->assertSame('invalid_metadata', $ex->getErrorCode());
            }
        }
        // exactly 500 multi-byte characters is fine
        $e = $this->gp()->createPayment('ORDER-U', 5, 'EUR', null, null, ['note' => str_repeat('я', 500)])['echo'];
        $this->assertSame(str_repeat('я', 500), $e['body']['metadata']['note']);
    }

    public function testPartnerStatement(): void
    {
        $st = $this->gp()->getPartnerStatement('2026-12', 'P 7K');
        $this->assertSame('2026-12', $st['month']);
        $this->assertSame('P 7K', $st['partnerRef']);
        $this->assertSame('/api/merchant/partner-statements?month=2026-12&partnerRef=P%207K', $st['echo']['uri']);
        $pdf = $this->gp()->downloadPartnerStatement('2026-12', null, 'pdf', 'bg');
        $this->assertSame("%PDF-1.3\n\xE2\x80\xA6\xFF\x00binary", $pdf);
        foreach ([['2026-13', 'pdf', 'en'], ['2026-12', 'xlsx', 'en'], ['2026-12', 'csv', 'de']] as [$m, $f, $l]) {
            try {
                $this->gp()->downloadPartnerStatement($m, null, $f, $l);
                $this->fail('no exception');
            } catch (GembaPayException $ex) {
                $this->assertSame('invalid_param', $ex->getErrorCode());
            }
        }
    }

    public function testErrorCarriesBackendCode(): void
    {
        try {
            $this->gp()->createPayment('NO-METHOD', 10);
            $this->fail('no exception');
        } catch (GembaPayException $ex) {
            $this->assertSame(400, $ex->getStatusCode());
            $this->assertSame('NO_PAYMENT_METHOD', $ex->getErrorCode());
            $this->assertStringContainsString('Connect Stripe or PayPal', $ex->getMessage());
        }
    }

    public function testStatusPathsAreEncoded(): void
    {
        $this->assertSame('/api/merchant/payment-status/A%2FB%20C', $this->gp()->getPaymentStatus('A/B C')['echo']['uri']);
        $this->assertSame('/api/merchant/payment/X-1', $this->gp()->getPayment('X-1')['echo']['uri']);
        $this->assertSame('/api/merchant/stats', $this->gp()->getStats()['echo']['uri']);
    }

    public function testCreatePaymentWithSplits(): void
    {
        $a = '0x' . str_repeat('1', 40);
        $b = '0x' . str_repeat('2', 40);
        $split = [['address' => $a, 'bps' => 500], ['address' => $b, 'bps' => 250]];
        $e = $this->gp()->createPayment('ORDER-S', 5, 'EUR', null, null, null, $split)['echo'];
        $this->assertSame($split, $e['body']['splits']);
        $this->assertArrayNotHasKey('splits', $this->gp()->createPayment('ORDER-S', 5, 'EUR', null, null, null, [])['echo']['body']);
        foreach ([[['address' => $a, 'bps' => 6000], ['address' => $b, 'bps' => 4001]], [['address' => $a, 'bps' => 1], ['address' => strtoupper('0x') === '0X' ? '0x' . strtoupper(str_repeat('1', 40)) : $a, 'bps' => 1]], [['address' => '0x12', 'bps' => 1]], [['address' => $a, 'bps' => 0]], ['x' => ['address' => $a, 'bps' => 1]]] as $bad) {
            try {
                $this->gp()->createPayment('ORDER-S', 5, 'EUR', null, null, null, $bad);
                $this->fail('no exception for ' . json_encode($bad));
            } catch (GembaPayException $ex) {
                $this->assertSame('invalid_splits', $ex->getErrorCode());
            }
        }
    }

    public function testPayoutAddresses(): void
    {
        $c = $this->gp()->createPayoutChallenge('Partner A')['echo'];
        $this->assertSame('/api/v1/payout-addresses/challenges', $c['uri']);
        $this->assertSame(['label' => 'Partner A'], $c['body']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_\-:.]{8,255}$/', $c['headers']['idempotency-key']);
        $this->assertSame('/api/v1/payout-addresses/portable-template', $this->gp()->getPayoutTemplate()['echo']['uri']);
        $r = $this->gp()->registerPayoutAddress('0x' . str_repeat('1', 40), 11155111, 1797000000, '0xab', null, 'k-12345678')['echo'];
        $this->assertSame(['address' => '0x' . str_repeat('1', 40), 'chainId' => 11155111, 'issuedAt' => 1797000000, 'signature' => '0xab'], $r['body']);
        $this->assertSame('k-12345678', $r['headers']['idempotency-key']);
        $this->assertSame('/api/v1/payout-addresses?includeRevoked=true', $this->gp()->listPayoutAddresses(true)['echo']['uri']);
        $d = $this->gp()->revokePayoutAddress('a/b')['echo'];
        $this->assertSame(['DELETE', '/api/v1/payout-addresses/a%2Fb'], [$d['method'], $d['uri']]);
    }

    public function testCreateRefundSendsIdempotencyKeyAndDecimalString(): void
    {
        $r = $this->gp()->createRefund('ORDER-1', 10.5, 'Damaged', 'wc-1-1-10.50');
        $e = $r['echo'];
        $this->assertSame('r1', $r['id']);
        $this->assertSame('/api/v1/refunds', $e['uri']);
        $this->assertSame(['orderId' => 'ORDER-1', 'amount' => '10.50', 'reason' => 'Damaged'], $e['body']);
        $this->assertSame('wc-1-1-10.50', $e['headers']['idempotency-key']);

        $auto = $this->gp()->createRefund('ORDER-1')['echo'];
        $this->assertSame(['orderId' => 'ORDER-1'], $auto['body']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_\-:.]{8,255}$/', $auto['headers']['idempotency-key']);
    }

    public function testRefundListAndLinks(): void
    {
        $this->assertSame('/api/v1/refunds?orderId=O+1&limit=5', $this->gp()->listRefunds('O 1', 5)[0]['echo']['uri']);
        $link = $this->gp()->createPaymentLink(['amount' => 20, 'currency' => 'EUR'], 'link-key-123');
        $this->assertSame('POST', $link['echo']['method']);
        $this->assertSame('link-key-123', $link['echo']['headers']['idempotency-key']);
        $patch = $this->gp()->setPaymentLinkStatus('abc', 'disabled');
        $this->assertSame('PATCH', $patch['echo']['method']);
        $this->assertSame(['status' => 'disabled'], $patch['echo']['body']);
        $this->assertSame('DELETE', $this->gp()->deletePaymentLink('abc')['echo']['method']);
    }

    public function testListTransactionsExplainsItNeedsDashboardLogin(): void
    {
        try {
            $this->gp()->listTransactions();
            $this->fail('no exception');
        } catch (GembaPayException $e) {
            $this->assertSame('not_available_with_api_key', $e->getErrorCode());
        }
    }

    // 1.4.7 (audit 26.12.2026 A26-11): refunds are made in the CHARGE currency; the currency is sent and checked by the API.
    public function testCreateRefundSendsTheCurrency(): void
    {
        $e = $this->gp()->createRefund('ORDER-1', '5.00', null, 'refund-key-1', 'eur')['echo'];
        $this->assertSame(['orderId' => 'ORDER-1', 'amount' => '5.00', 'currency' => 'EUR'], $e['body']);
        $none = $this->gp()->createRefund('ORDER-1', 2)['echo'];
        $this->assertSame(['orderId' => 'ORDER-1', 'amount' => '2.00'], $none['body'], 'no currency → no field (the charge currency, as before)');
    }

    public function testMalformedRefundCurrencyNeverLeavesTheClient(): void
    {
        try {
            $this->gp()->createRefund('ORDER-1', 1, null, null, 'EURO');
            $this->fail('EURO accepted');
        } catch (GembaPayException $e) {
            $this->assertSame('invalid_param', $e->getErrorCode());
            $this->assertNull($e->getStatusCode(), 'refused before any request');
        }
    }

    public function testCurrencyMismatchCarriesTheChargeCurrency(): void
    {
        try {
            $this->gp()->createRefund('CURRENCY-MISMATCH', '50', null, null, 'RON');
            $this->fail('no exception');
        } catch (GembaPayException $e) {
            $this->assertSame(400, $e->getStatusCode());
            $this->assertSame('currency_mismatch', $e->getErrorCode());
            $this->assertSame('EUR', $e->getResponse()['chargeCurrency']);
        }
    }

    // 1.4.7 (audit 26.12.2026 A26-133): a body that cannot be JSON (invalid UTF-8) is a clear error, not an empty request.
    public function testInvalidUtf8IsRefusedBeforeTheRequest(): void
    {
        try {
            $this->gp()->createRefund('ORDER-1', '1.00', "bad \xB1\x31 text", 'refund-key-utf8');
            $this->fail('invalid UTF-8 accepted');
        } catch (GembaPayException $e) {
            $this->assertSame('invalid_param', $e->getErrorCode());
            $this->assertNull($e->getStatusCode());
            $this->assertInstanceOf(\JsonException::class, $e->getPrevious());
        }
    }

    // 1.4.8 (API 27.12.2026, audit F1): an amount is a number or a plain decimal string. "1,234.50" was read by the API as 1
    // (a 1.00 payment), "12,50" as 12; the SDK now refuses such strings before any request.
    private const BAD_AMOUNTS = ['1,234.50', '12,50', '19,99', '12abc', ' 12', '12 ', '1e3', '+5', '.5', '-5'];

    private function assertRefusedAmount(callable $call, string $what): void
    {
        try {
            $call();
            $this->fail($what . ' accepted');
        } catch (GembaPayException $e) {
            $this->assertSame('invalid_param', $e->getErrorCode(), $what);
            $this->assertNull($e->getStatusCode(), $what . ': refused before any request');
            $this->assertStringContainsString('must be a number like 1234.50 — no thousands separators or commas', $e->getMessage(), $what);
        }
    }

    public function testMalformedAmountStringsNeverLeaveTheClient(): void
    {
        foreach (array_merge(self::BAD_AMOUNTS, [true, [], [12], NAN, INF]) as $bad) {
            $w = var_export($bad, true);
            $this->assertRefusedAmount(fn () => $this->gp()->createPayment('ORDER-F', $bad), 'createPayment ' . $w);
            $this->assertRefusedAmount(fn () => $this->gp()->createRefund('ORDER-F', $bad, null, 'refund-key-fmt'), 'createRefund ' . $w);
            $this->assertRefusedAmount(fn () => $this->gp()->createPaymentLink(['amount' => $bad, 'currency' => 'EUR'], 'link-key-fmt'), 'createPaymentLink ' . $w);
            $this->assertRefusedAmount(fn () => $this->gp()->createPaymentLink(['multiUse' => true, 'maxTotalAmount' => $bad], 'link-key-fmt2'), 'maxTotalAmount ' . $w);
        }
    }

    public function testValidAmountsAreSentAsBefore(): void
    {
        $this->assertSame('12.50', $this->gp()->createPayment('ORDER-V', '12.50')['echo']['body']['amount']);
        $this->assertSame('1234.50', $this->gp()->createPayment('ORDER-V', '1234.50')['echo']['body']['amount']);
        $this->assertSame(12.5, $this->gp()->createPayment('ORDER-V', 12.5)['echo']['body']['amount']);
        $this->assertEquals(1000, $this->gp()->createPayment('ORDER-V', 1000, 'JPY')['echo']['body']['amount']);
        $this->assertSame('5.00', $this->gp()->createRefund('ORDER-V', '5.00', null, 'refund-key-v1')['echo']['body']['amount']);
        $this->assertSame('5.00', $this->gp()->createRefund('ORDER-V', 5, null, 'refund-key-v2')['echo']['body']['amount']);
        $this->assertArrayNotHasKey('amount', $this->gp()->createRefund('ORDER-V', '', null, 'refund-key-v3')['echo']['body'], '"" = everything left, as before');
        $open = $this->gp()->createPaymentLink(['amount' => null, 'currency' => 'EUR'], 'link-key-v1')['echo']['body'];
        $this->assertNull($open['amount'], 'an open-amount link as before');
        $this->assertSame('500.00', $this->gp()->createPaymentLink(['amount' => 49.9, 'multiUse' => true, 'maxTotalAmount' => '500.00'], 'link-key-v2')['echo']['body']['maxTotalAmount']);
    }

    public function testHeaderInjectionRefused(): void
    {
        try {
            $this->gp()->createRefund('ORDER-1', null, '', "key-12345678\r\nX-Evil: 1");
            $this->fail('CR/LF in Idempotency-Key accepted');
        } catch (GembaPayException $e) {
            $this->assertSame('invalid_param', $e->getErrorCode());
        }
    }

    // ── 1.4.10 (GembaPay audit №3, wave 2) ──

    private function call(GembaPay $gp, string $method, string $path, array $headers)
    {
        $m = new \ReflectionMethod(GembaPay::class, 'request');
        $m->setAccessible(true);

        return $m->invoke($gp, $method, $path, null, $headers);
    }

    public function testPlainText429IsRateLimitedWithRetryAfter(): void
    {
        try {
            $this->call($this->gp(), 'GET', '/api/merchant/stats', ['X-Test' => 'text-429']);
            $this->fail('no exception');
        } catch (GembaPayException $e) {
            $this->assertSame(429, $e->getStatusCode());
            $this->assertSame('rate_limited', $e->getErrorCode(), 'was invalid_response');
            $this->assertSame(42, $e->getRetryAfter());
            $this->assertTrue($e->isRetryable());
            $this->assertStringContainsString('Too many requests', $e->getMessage());
        }
    }

    public function testRetryAfterOnA503AuthUnavailable(): void
    {
        try {
            $this->call($this->gp(), 'GET', '/api/merchant/stats', ['X-Test' => 'auth-503']);
            $this->fail('no exception');
        } catch (GembaPayException $e) {
            $this->assertSame(503, $e->getStatusCode());
            $this->assertSame('auth_unavailable', $e->getErrorCode());
            $this->assertSame(5, $e->getRetryAfter());
            $this->assertTrue($e->isRetryable());
        }
    }

    public function testAFailedRefundCarriesItsIdempotencyKey(): void
    {
        try {
            $this->gp()->createRefund('PROVIDER-DOWN', '5.00');
            $this->fail('no exception');
        } catch (GembaPayException $e) {
            $this->assertSame('provider_unavailable', $e->getErrorCode());
            $key = $e->getIdempotencyKey();
            $this->assertNotNull($key, 'the random default key is on the exception');
            $this->assertSame($e->getResponse()['echoKey'], $key, 'it is the key that was sent');
            $this->assertTrue($e->isRetryable());
            // retry with it
            try {
                $this->gp()->createRefund('PROVIDER-DOWN', '5.00', null, $key);
            } catch (GembaPayException $e2) {
                $this->assertSame($key, $e2->getResponse()['echoKey']);
                $this->assertSame($key, $e2->getIdempotencyKey());
            }
        }
        // a 400 is not retryable; a call without a key has none
        try {
            $this->gp()->createPayment('NO-METHOD', 10);
        } catch (GembaPayException $e) {
            $this->assertFalse($e->isRetryable());
            $this->assertNull($e->getIdempotencyKey());
            $this->assertNull($e->getRetryAfter());
        }
    }

    public function testATimedOutRefundCarriesItsIdempotencyKey(): void
    {
        $gp = new GembaPay('gembapay_test_0123456789abcdef0123456789abcdef0123456789abcdef', null, self::$base, 1);
        try {
            $gp->createRefund('SLOW', null, null, 'refund-SLOW-attempt-1');
            $this->fail('no exception');
        } catch (GembaPayException $e) {
            $this->assertSame('network_error', $e->getErrorCode());
            $this->assertSame('refund-SLOW-attempt-1', $e->getIdempotencyKey());
            $this->assertTrue($e->isRetryable());
        }
        sleep(3); // php -S serves one request at a time: let the slow one finish
    }

    public function testRefundFloatIsNeverRounded(): void
    {
        $r = $this->gp()->createRefund('ORDER-1', 10.005, null, 'k-float-1');
        $this->assertSame('10.005', $r['echo']['body']['amount'], 'was "10.01" — the API now refuses it (too_many_decimals)');
        $r = $this->gp()->createRefund('ORDER-1', 10.006, null, 'k-float-2');
        $this->assertSame('10.006', $r['echo']['body']['amount']);
        // unchanged: a float with ≤ 2 decimals, an int, a string
        $this->assertSame('10.50', $this->gp()->createRefund('ORDER-1', 10.5, null, 'k-float-3')['echo']['body']['amount']);
        $this->assertSame('0.30', $this->gp()->createRefund('ORDER-1', 0.1 + 0.2, null, 'k-float-4')['echo']['body']['amount']);
        $this->assertSame('12.00', $this->gp()->createRefund('ORDER-1', 12, null, 'k-float-5')['echo']['body']['amount']);
        $this->assertSame('7.25', $this->gp()->createRefund('ORDER-1', '7.25', null, 'k-float-6')['echo']['body']['amount']);
    }

    public function testOrderExistsCarriesThePaymentUrl(): void
    {
        try {
            $this->gp()->createPayment('DUP-1', 25);
            $this->fail('no exception');
        } catch (GembaPayException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertSame('order_exists', $e->getErrorCode());
            $this->assertSame('https://payment.gembapay.com/checkout/t1', $e->getResponse()['paymentUrl']);
        }
    }

    public function testReservedMetadataKeysOfTheApiAreRefusedBeforeTheRequest(): void
    {
        foreach (['channel', 'paymentRequestId', 'paymentIntentId', 'gembapayDuplicate', 'gembapayUnrecorded'] as $k) {
            try {
                $this->gp()->createPayment('ORDER-M', 10, 'EUR', null, null, [$k => 'x']);
                $this->fail("$k accepted");
            } catch (GembaPayException $e) {
                $this->assertSame('invalid_metadata', $e->getErrorCode(), $k);
            }
        }
    }
}
