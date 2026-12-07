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
}
