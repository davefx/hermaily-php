<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Tests\Transport;

use Hermaily\Mailer\Transport\HermailyApiTransport;
use Hermaily\Mailer\Transport\HermailySmtpTransport;
use Hermaily\Mailer\Transport\HermailyTransportFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mailer\Exception\IncompleteDsnException;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

final class HermailyTransportFactoryTest extends TestCase
{
    private function factory(): HermailyTransportFactory
    {
        return new HermailyTransportFactory(null, new MockHttpClient());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function supportedDsns(): iterable
    {
        yield 'api' => ['hermaily+api://KEY@default', true];
        yield 'smtp' => ['hermaily+smtp://KEY@default', true];
        yield 'smtps' => ['hermaily+smtps://KEY@default', true];
        yield 'bare' => ['hermaily://KEY@default', true];
        yield 'other' => ['postmark+api://KEY@default', false];
    }

    #[DataProvider('supportedDsns')]
    public function testSupports(string $dsn, bool $supported): void
    {
        self::assertSame($supported, $this->factory()->supports(Dsn::fromString($dsn)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function apiDsns(): iterable
    {
        yield 'api default' => ['hermaily+api://KEY@default', 'hermaily+api://api.hermaily.com'];
        yield 'bare default' => ['hermaily://KEY@default', 'hermaily+api://api.hermaily.com'];
        yield 'host override' => ['hermaily+api://KEY@api.example.test', 'hermaily+api://api.example.test'];
        yield 'host and port' => ['hermaily+api://KEY@api.example.test:8443', 'hermaily+api://api.example.test:8443'];
    }

    #[DataProvider('apiDsns')]
    public function testCreatesApiTransport(string $dsn, string $expected): void
    {
        $t = $this->factory()->create(Dsn::fromString($dsn));

        self::assertInstanceOf(HermailyApiTransport::class, $t);
        self::assertSame($expected, (string) $t);
    }

    public function testSmtpTransportUsesKeyAsPassword(): void
    {
        $t = $this->factory()->create(Dsn::fromString('hermaily+smtp://hm_KEY@default'));

        self::assertInstanceOf(HermailySmtpTransport::class, $t);
        self::assertSame('apikey', $t->getUsername());
        self::assertSame('hm_KEY', $t->getPassword());
        $stream = $t->getStream();
        self::assertInstanceOf(SocketStream::class, $stream);
        self::assertSame('smtp.hermaily.com', $stream->getHost());
        self::assertSame(587, $stream->getPort());
    }

    public function testSmtpsAndPortOverride(): void
    {
        $t = $this->factory()->create(Dsn::fromString('hermaily+smtps://KEY@default'));
        self::assertInstanceOf(HermailySmtpTransport::class, $t);
        $stream = $t->getStream();
        self::assertInstanceOf(SocketStream::class, $stream);
        self::assertSame(465, $stream->getPort());
        self::assertTrue($stream->isTLS());

        $t = $this->factory()->create(Dsn::fromString('hermaily+smtp://KEY@smtp.example.test:2525'));
        self::assertInstanceOf(HermailySmtpTransport::class, $t);
        $stream = $t->getStream();
        self::assertInstanceOf(SocketStream::class, $stream);
        self::assertSame('smtp.example.test', $stream->getHost());
        self::assertSame(2525, $stream->getPort());
    }

    public function testUrlEncodedKey(): void
    {
        $t = $this->factory()->create(Dsn::fromString('hermaily+smtp://hm_a%2Bb@default'));
        self::assertInstanceOf(HermailySmtpTransport::class, $t);
        self::assertSame('hm_a+b', $t->getPassword());
    }

    public function testMissingKey(): void
    {
        $this->expectException(IncompleteDsnException::class);
        $this->factory()->create(Dsn::fromString('hermaily+api://default'));
    }

    public function testUnsupportedScheme(): void
    {
        $this->expectException(UnsupportedSchemeException::class);
        $this->factory()->create(Dsn::fromString('hermaily+foo://KEY@default'));
    }

    public function testWorksThroughSymfonyTransportResolver(): void
    {
        $t = (new Transport([$this->factory()]))->fromString('hermaily+api://KEY@default');
        self::assertInstanceOf(HermailyApiTransport::class, $t);
    }

    public function testLanguageOption(): void
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = $options;

            return new \Symfony\Component\HttpClient\Response\JsonMockResponse(['id' => 'x', 'to' => [], 'submitted_at' => '', 'status' => 'queued'], ['http_code' => 202]);
        });
        $t = (new HermailyTransportFactory(null, $client))->create(Dsn::fromString('hermaily+api://KEY@default?lang=es'));
        $t->send((new \Symfony\Component\Mime\Email())->from('a@acme.example')->to('b@example.com')->subject('s')->text('t'));

        self::assertIsArray($requests[0]['headers']);
        self::assertContains('Accept-Language: es', $requests[0]['headers']);
    }
}
