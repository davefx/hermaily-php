<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Tests\Webhook;

use Hermaily\Mailer\Webhook\Exception\InvalidSignatureException;
use Hermaily\Mailer\Webhook\WebhookSignatureVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Vectors computed independently with openssl, exactly as Hermaily signs (src/webhooks_out.rs, sign()):
 * printf '%s.%s' "$T" "$BODY" | openssl dgst -sha256 -hmac "$SECRET".
 */
final class WebhookSignatureVerifierTest extends TestCase
{
    private const T = 1763721723;
    private const DELIVERY_SIG = '14afe491d00c29bbc72cd82c46752623c6d7f62417883292558f5d930edea812';

    private static function body(): string
    {
        return (string) file_get_contents(__DIR__.'/../Fixtures/delivery.json');
    }

    public function testValidSignature(): void
    {
        $v = new WebhookSignatureVerifier('hmwh_test_secret');
        $header = 't='.self::T.',v1='.self::DELIVERY_SIG;

        self::assertTrue($v->isValid(self::body(), $header, self::T + 10));
        $v->verify(self::body(), $header, self::T);
        $this->addToAssertionCount(1);
    }

    public function testVectorFromHermailyRustTest(): void
    {
        // Same body and secret as hermaily_signature_verifiable() in src/webhooks_out.rs.
        $v = new WebhookSignatureVerifier('secreto');
        $header = 't=1763721723,v1=75986bced284653d47ce611276e19d005be81f565dfaf3bba0382f60b47353a7';

        self::assertTrue($v->isValid('{"a":1}', $header, 1763721723));
    }

    public function testSignProducesHermailyHeader(): void
    {
        $v = new WebhookSignatureVerifier('hmwh_test_secret');

        self::assertSame('t='.self::T.',v1='.self::DELIVERY_SIG, $v->sign(self::body(), self::T));
    }

    public function testToleratesSpacesAndExtraParts(): void
    {
        $v = new WebhookSignatureVerifier('hmwh_test_secret');

        self::assertTrue($v->isValid(self::body(), ' t='.self::T.' , v0=abc , v1='.self::DELIVERY_SIG.' ', self::T));
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalid(): iterable
    {
        $sig = 'v1='.self::DELIVERY_SIG;
        yield 'empty header' => ['', 'missing'];
        yield 'no timestamp' => [$sig, 'missing'];
        yield 'no v1' => ['t='.self::T, 'missing'];
        yield 'bad timestamp' => ['t=abc,'.$sig, 'missing'];
        yield 'wrong signature' => ['t='.self::T.',v1='.str_repeat('0', 64), 'does not match'];
        yield 'uppercase hex' => ['t='.self::T.',v1='.strtoupper(self::DELIVERY_SIG), 'does not match'];
        yield 'other timestamp' => ['t='.(self::T + 1).','.$sig, 'does not match'];
    }

    #[DataProvider('invalid')]
    public function testInvalidHeaders(string $header, string $message): void
    {
        $v = new WebhookSignatureVerifier('hmwh_test_secret');

        self::assertFalse($v->isValid(self::body(), $header, self::T));
        $this->expectException(InvalidSignatureException::class);
        $this->expectExceptionMessage($message);
        $v->verify(self::body(), $header, self::T);
    }

    public function testTamperedBody(): void
    {
        $v = new WebhookSignatureVerifier('hmwh_test_secret');

        self::assertFalse($v->isValid(str_replace('delivery', 'bounce', self::body()), 't='.self::T.',v1='.self::DELIVERY_SIG, self::T));
    }

    public function testWrongSecret(): void
    {
        self::assertFalse((new WebhookSignatureVerifier('hmwh_other'))->isValid(self::body(), 't='.self::T.',v1='.self::DELIVERY_SIG, self::T));
    }

    public function testTimestampTolerance(): void
    {
        $v = new WebhookSignatureVerifier('hmwh_test_secret');
        $header = 't='.self::T.',v1='.self::DELIVERY_SIG;

        self::assertTrue($v->isValid(self::body(), $header, self::T + 300));
        self::assertTrue($v->isValid(self::body(), $header, self::T - 300));
        self::assertFalse($v->isValid(self::body(), $header, self::T + 301));
        self::assertFalse($v->isValid(self::body(), $header, self::T - 301));

        $this->expectException(InvalidSignatureException::class);
        $this->expectExceptionMessage('tolerance');
        $v->verify(self::body(), $header, self::T + 3600);
    }

    public function testCustomAndDisabledTolerance(): void
    {
        $header = 't='.self::T.',v1='.self::DELIVERY_SIG;

        self::assertFalse((new WebhookSignatureVerifier('hmwh_test_secret', 10))->isValid(self::body(), $header, self::T + 11));
        self::assertTrue((new WebhookSignatureVerifier('hmwh_test_secret', 0))->isValid(self::body(), $header, self::T + 86400 * 365));
    }

    public function testUsesCurrentTimeByDefault(): void
    {
        $v = new WebhookSignatureVerifier('hmwh_test_secret');

        self::assertTrue($v->isValid('{}', $v->sign('{}', time())));
        self::assertFalse($v->isValid('{}', $v->sign('{}', time() - 3600)));
    }

    public function testEmptySecretIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new WebhookSignatureVerifier('');
    }
}
