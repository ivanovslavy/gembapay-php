<?php

namespace GembaPay\Tests;

use GembaPay\GembaPay;
use GembaPay\GembaPayException;
use PHPUnit\Framework\TestCase;

/**
 * Signatures in fixtures/webhook-v2.json were computed by the GembaPay backend's own signing code.
 */
final class WebhookTest extends TestCase
{
    /** @var array */
    private $f;

    /** @var string */
    private $body;

    protected function setUp(): void
    {
        $this->f = json_decode((string) file_get_contents(__DIR__ . '/fixtures/webhook-v2.json'), true);
        $this->body = base64_decode($this->f['body_base64']);
    }

    private function client($secret): GembaPay
    {
        return new GembaPay('gembapay_test_' . str_repeat('a', 48), $secret);
    }

    public function testV2ValidWithCurrentSecret(): void
    {
        $gp = $this->client($this->f['secret_current']);
        $this->assertTrue($gp->verifyWebhookV2($this->body, $this->f['signature_v2_single'], 300, $this->f['t']));
        $this->assertTrue($gp->verifyWebhookV2($this->body, $this->f['signature_v2_rotation'], 300, $this->f['t']));
    }

    public function testV2ValidWithPreviousSecretDuringRotation(): void
    {
        $gp = $this->client($this->f['secret_previous']);
        $this->assertTrue($gp->verifyWebhookV2($this->body, $this->f['signature_v2_rotation'], 300, $this->f['t']));
        $this->assertFalse($gp->verifyWebhookV2($this->body, $this->f['signature_v2_single'], 300, $this->f['t']));
    }

    public function testV2AcceptsSecretList(): void
    {
        $gp = $this->client(['whsec_unrelated', $this->f['secret_current']]);
        $this->assertTrue($gp->verifyWebhookV2($this->body, $this->f['signature_v2_single'], 300, $this->f['t']));
    }

    public function testV2RejectsWrongSecret(): void
    {
        $gp = $this->client('whsec_wrong');
        $this->assertFalse($gp->verifyWebhookV2($this->body, $this->f['signature_v2_rotation'], 300, $this->f['t']));
    }

    public function testV2RejectsTamperedBody(): void
    {
        $gp = $this->client($this->f['secret_current']);
        $tampered = str_replace('49.9', '4.99', $this->body);
        $this->assertFalse($gp->verifyWebhookV2($tampered, $this->f['signature_v2_single'], 300, $this->f['t']));
        // Re-encoding the JSON changes the bytes (unicode/slashes) — always verify the RAW body.
        $reencoded = json_encode(json_decode($this->body, true));
        $this->assertNotSame($this->body, $reencoded);
        $this->assertFalse($gp->verifyWebhookV2($reencoded, $this->f['signature_v2_single'], 300, $this->f['t']));
    }

    public function testV2RejectsReplayOutsideTolerance(): void
    {
        $gp = $this->client($this->f['secret_current']);
        $this->assertTrue($gp->verifyWebhookV2($this->body, $this->f['signature_v2_single'], 300, $this->f['t'] + 300));
        $this->assertFalse($gp->verifyWebhookV2($this->body, $this->f['signature_v2_single'], 300, $this->f['t'] + 301));
        $this->assertFalse($gp->verifyWebhookV2($this->body, $this->f['signature_v2_single'], 300, $this->f['t'] - 301));
        // Real clock: the fixture is old, so it must be refused.
        $this->assertFalse($gp->verifyWebhookV2($this->body, $this->f['signature_v2_single']));
    }

    public function testV2RejectsMalformedHeaders(): void
    {
        $gp = $this->client($this->f['secret_current']);
        $sig = substr($this->f['signature_v2_single'], strlen('t=1764489600,'));
        foreach (['', $sig, 't=abc,' . $sig, 't=-5,' . $sig, 't=1764489600', 't=1764489600,v2=' . substr($sig, 3)] as $h) {
            $this->assertFalse($gp->verifyWebhookV2($this->body, $h, 300, $this->f['t']), $h);
        }
        // A changed timestamp breaks the signature (t is signed).
        $this->assertFalse($gp->verifyWebhookV2($this->body, 't=1764489601,' . $sig, 300, $this->f['t']));
    }

    // 1.4.9 (audit №3 N3-116): GembaPay no longer sends the legacy X-GembaPay-Signature; verifyWebhook() checks V2 only.
    public function testVerifyWebhookIsV2Only(): void
    {
        $gp = $this->client($this->f['secret_current']);
        $this->assertFalse($gp->verifyWebhook($this->body, $this->f['signature_legacy']), 'legacy body-only signature refused');
        $this->assertFalse($gp->verifyWebhook($this->body, 'sha256=' . $this->f['signature_legacy']));
        $this->assertFalse($gp->verifyWebhook($this->body, ''));
        $t = time();
        $this->assertTrue($gp->verifyWebhook($this->body, 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $this->body, $this->f['secret_current'])));
        $old = $t - 3600;
        $this->assertFalse($gp->verifyWebhook($this->body, 't=' . $old . ',v1=' . hash_hmac('sha256', $old . '.' . $this->body, $this->f['secret_current'])));
    }

    public function testParseWebhookRequiresV2ByDefault(): void
    {
        $gp = $this->client($this->f['secret_current']);
        try {
            $gp->parseWebhook($this->body, ['X-GembaPay-Signature' => $this->f['signature_legacy']]);
            $this->fail('legacy-only webhook accepted');
        } catch (GembaPayException $e) {
            $this->assertSame(401, $e->getStatusCode());
            $this->assertSame('invalid_signature', $e->getErrorCode());
        }
        // 1.4.9: $requireV2 = false no longer allows the legacy header (GembaPay does not send it any more)
        try {
            $gp->parseWebhook($this->body, ['X-GembaPay-Signature' => $this->f['signature_legacy']], false);
            $this->fail('legacy-only webhook accepted with $requireV2 = false');
        } catch (GembaPayException $e) {
            $this->assertSame('invalid_signature', $e->getErrorCode());
        }
        $this->assertSame(401, $gp->processWebhook($this->body, ['X-GembaPay-Signature' => $this->f['signature_legacy']], function (): void {
            $this->fail('handler called for a legacy-only webhook');
        }, null, false));
    }

    public function testParseWebhookWithV2HeaderAnyCase(): void
    {
        $gp = $this->client($this->f['secret_current']);
        $t = time();
        $header = 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $this->body, $this->f['secret_current']);
        $event = $gp->parseWebhook($this->body, ['x-gembapay-signature-v2' => $header]);
        $this->assertSame('WC-42-1764489600', $event['payment']['orderId']);
        $this->assertSame('evt_fixture_0001', $event['eventId']);
        $event = $gp->parseWebhook($this->body, ['X-GEMBAPAY-SIGNATURE-V2' => [$header]]);
        $this->assertTrue($event['testMode']);
    }

    public function testMissingSecretThrows(): void
    {
        $this->expectException(GembaPayException::class);
        $this->client(null)->verifyWebhookV2($this->body, $this->f['signature_v2_single']);
    }

    private function v2Header(string $secret): string
    {
        $t = time();

        return 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $this->body, $secret);
    }

    public function testProcessWebhookCallsHandler(): void
    {
        $gp = $this->client($this->f['secret_current']);
        $got = null;
        $status = $gp->processWebhook($this->body, ['X-GembaPay-Signature-V2' => $this->v2Header($this->f['secret_current'])], function (array $e) use (&$got) {
            $got = $e;
        });
        $this->assertSame(200, $status);
        $this->assertSame('evt_fixture_0001', $got['eventId']);
    }

    public function testProcessWebhookSkipsSeenEvent(): void
    {
        $gp = $this->client($this->f['secret_current']);
        $called = false;
        $asked = null;
        $status = $gp->processWebhook(
            $this->body,
            ['X-GembaPay-Signature-V2' => $this->v2Header($this->f['secret_current'])],
            function () use (&$called) {
                $called = true;
            },
            function (string $id) use (&$asked) {
                $asked = $id;
                return true;
            }
        );
        $this->assertSame(200, $status);
        $this->assertFalse($called);
        $this->assertSame('evt_fixture_0001', $asked);
    }

    public function testProcessWebhookStatuses(): void
    {
        $gp = $this->client($this->f['secret_current']);
        $seenAsked = false;
        $seen = function () use (&$seenAsked) {
            $seenAsked = true;
            return true;
        };
        $this->assertSame(401, $gp->processWebhook($this->body, ['X-GembaPay-Signature-V2' => $this->v2Header('whsec_wrong')], function () {
        }, $seen));
        $this->assertFalse($seenAsked, 'seen() must not be asked for a forged webhook');
        $this->assertSame(500, $gp->processWebhook($this->body, ['X-GembaPay-Signature-V2' => $this->v2Header($this->f['secret_current'])], function () {
            throw new \RuntimeException('db down');
        }));
        $this->assertSame(500, $this->client(null)->processWebhook($this->body, ['X-GembaPay-Signature-V2' => $this->v2Header('whsec_x')], function () {
        }), 'no webhook secret configured');
        $this->assertSame(401, $gp->processWebhook($this->body, [], function () {
        }), 'no signature header');
    }

    public function testDebugInfoHidesSecrets(): void
    {
        $gp = new GembaPay('gembapay_live_SECRETKEY0123456789', 'whsec_SECRETWEBHOOK');
        $out = print_r($gp, true) . var_export($gp->__debugInfo(), true);
        ob_start();
        var_dump($gp);
        $out .= (string) ob_get_clean();
        $this->assertStringNotContainsString('SECRETKEY', $out);
        $this->assertStringNotContainsString('SECRETWEBHOOK', $out);
    }

    // 1.4.7 (audit 26.12.2026 A26-133): the key and the secret never appear in a stack trace (PHP 8.2+ #[\SensitiveParameter]).
    public function testKeyAndSecretAreRedactedInStackTraces(): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('#[\\SensitiveParameter] needs PHP 8.2 (a comment on 7.4 – 8.1)');
        }
        $prev = ini_set('zend.exception_ignore_args', '0');
        try {
            // dummy values, built at runtime (not credentials): only their markers are looked for in the trace
            new GembaPay('gembapay_test_' . 'marker' . 'KEY', 'whsec_' . 'marker' . 'SECRET', 'http://evil.example.com');
            $this->fail('no exception');
        } catch (\GembaPay\GembaPayException $e) {
            $frame = null;
            foreach ($e->getTrace() as $f) {
                if (($f['function'] ?? '') === '__construct' && ($f['class'] ?? '') === GembaPay::class) {
                    $frame = $f;
                }
            }
            $this->assertNotNull($frame, 'constructor frame');
            $this->assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][0]);
            $this->assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][1]);
            $this->assertStringNotContainsString('markerKEY', $e->getTraceAsString());
            $this->assertStringNotContainsString('markerSECRET', $e->getTraceAsString());
        } finally {
            ini_set('zend.exception_ignore_args', (string) $prev);
        }
    }

    public function testComposerSupportLinksPointToThisRepository(): void
    {
        $c = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);
        $this->assertSame('https://github.com/ivanovslavy/gembapay-php', $c['support']['source']);
        $this->assertSame('https://github.com/ivanovslavy/gembapay-php/issues', $c['support']['issues']);
    }

    public function testBaseUrlMustBeHttps(): void
    {
        foreach (['http://api.example.com', 'ftp://api.example.com', 'api.example.com', 'file:///etc/passwd'] as $url) {
            try {
                new GembaPay('gembapay_test_x', null, $url);
                $this->fail('accepted ' . $url);
            } catch (GembaPayException $e) {
                $this->assertSame('invalid_base_url', $e->getErrorCode());
            }
        }
        new GembaPay('gembapay_test_x', null, 'https://api.example.com/');
        new GembaPay('gembapay_test_x', null, 'http://localhost:8080');
        new GembaPay('gembapay_test_x', null, 'http://[::1]:8080');
        $this->addToAssertionCount(1);
    }
}
