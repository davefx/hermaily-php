<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Tests\Transport;

use Hermaily\Mailer\Transport\HermailySmtpTransport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;

final class HermailySmtpTransportTest extends TestCase
{
    public function testDefaultsToSubmissionPortWithStartTls(): void
    {
        $t = new HermailySmtpTransport('hm_secret_key');
        $stream = $t->getStream();

        self::assertInstanceOf(SocketStream::class, $stream);
        self::assertSame('smtp.hermaily.com', $stream->getHost());
        self::assertSame(587, $stream->getPort());
        self::assertFalse($stream->isTLS());
        if (method_exists($t, 'isTlsRequired')) { // Symfony 7.1+
            self::assertTrue($t->isAutoTls());
            self::assertTrue($t->isTlsRequired());
        }
        self::assertSame('apikey', $t->getUsername());
        self::assertSame('hm_secret_key', $t->getPassword());
        self::assertSame('smtp://smtp.hermaily.com:587', (string) $t);
    }

    public function testPort465UsesImplicitTls(): void
    {
        $t = new HermailySmtpTransport('k', port: 465);
        $stream = $t->getStream();

        self::assertInstanceOf(SocketStream::class, $stream);
        self::assertSame(465, $stream->getPort());
        self::assertTrue($stream->isTLS());
        self::assertSame('smtps://smtp.hermaily.com', (string) $t);
    }

    public function testCustomHost(): void
    {
        $stream = (new HermailySmtpTransport('k', 'smtp.example.test', 2525))->getStream();

        self::assertInstanceOf(SocketStream::class, $stream);
        self::assertSame('smtp.example.test', $stream->getHost());
        self::assertSame(2525, $stream->getPort());
    }

    public function testTagHeaderBecomesHermailyTag(): void
    {
        $email = (new Email())->from('a@acme.example')->to('b@example.com')->subject('s')->text('t');
        $email->getHeaders()->add(new TagHeader('shipping'));
        $email->getHeaders()->add(new MetadataHeader('order_id', '1'));

        $this->prepare(new HermailySmtpTransport('k'), $email);

        self::assertFalse($email->getHeaders()->has('X-Tag'));
        self::assertSame('shipping', $email->getHeaders()->getHeaderBody('X-Hermaily-Tag'));
        // Hermaily's SMTP relay has no metadata channel: metadata headers are left as Symfony renders them.
        self::assertTrue($email->getHeaders()->has('X-Metadata-order_id'));
    }

    public function testEveryTagBecomesItsOwnHermailyTagHeader(): void
    {
        $email = (new Email())->from('a@acme.example')->to('b@example.com')->subject('s')->text('t');
        $email->getHeaders()->add(new TagHeader('orders'));
        $email->getHeaders()->add(new TagHeader('urgent'));

        $this->prepare(new HermailySmtpTransport('k'), $email);

        $values = [];
        foreach ($email->getHeaders()->all('X-Hermaily-Tag') as $header) {
            self::assertInstanceOf(\Symfony\Component\Mime\Header\HeaderInterface::class, $header);
            $values[] = $header->getBodyAsString();
        }
        self::assertSame(['orders', 'urgent'], $values);
        self::assertFalse($email->getHeaders()->has('X-Tag'));
    }

    private function prepare(HermailySmtpTransport $t, Email $email): void
    {
        $method = new \ReflectionMethod($t, 'addHermailyHeaders');
        $method->invoke($t, $email);
    }
}
