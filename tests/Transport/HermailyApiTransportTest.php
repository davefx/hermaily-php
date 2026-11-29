<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Tests\Transport;

use Hermaily\Mailer\Transport\HermailyApiTransport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

final class HermailyApiTransportTest extends TestCase
{
    private const ACCEPTED = [
        'id' => '0b5e0bd8-61c8-4c4c-9f8f-2d1f1d8e9d11',
        'to' => ['lucia@example.com'],
        'submitted_at' => '2026-11-21T10:42:03.120Z',
        'status' => 'queued',
    ];

    /** @var list<array{method: string, url: string, options: array<mixed>}> */
    private array $requests = [];

    private function client(MockResponse ...$responses): MockHttpClient
    {
        $queue = $responses ?: [new JsonMockResponse(self::ACCEPTED, ['http_code' => 202])];

        return new MockHttpClient(function (string $method, string $url, array $options) use (&$queue): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($queue) ?? throw new \LogicException('Unexpected request');
        });
    }

    /** @return array<mixed> */
    private function lastBody(): array
    {
        $body = end($this->requests)['options']['body'] ?? null;
        self::assertIsString($body);
        $decoded = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @return array<string, string> lowercase name => value */
    private function lastHeaders(): array
    {
        $out = [];
        $headers = end($this->requests)['options']['headers'] ?? null;
        self::assertIsArray($headers);
        foreach ($headers as $line) {
            self::assertIsString($line);
            [$name, $value] = explode(':', $line, 2);
            $out[strtolower($name)] = trim($value);
        }

        return $out;
    }

    private function email(): Email
    {
        return (new Email())
            ->from(new Address('hello@acme.example', 'Acme'))
            ->to('lucia@example.com')
            ->subject('Your order is on its way')
            ->text('Hi Lucía, your order 48213 has shipped.')
            ->html('<p>Hi Lucía, your order 48213 has shipped.</p>');
    }

    public function testToString(): void
    {
        self::assertSame('hermaily+api://api.hermaily.com', (string) new HermailyApiTransport('hm_key'));
        $t = (new HermailyApiTransport('hm_key'))->setHost('api.example.test')->setPort(8443);
        self::assertSame('hermaily+api://api.example.test:8443', (string) $t);
    }

    public function testSendsToNativeEndpointWithBearerAuth(): void
    {
        $transport = new HermailyApiTransport('hm_secret_key', $this->client());
        $sent = $transport->send($this->email());

        self::assertNotNull($sent);
        self::assertCount(1, $this->requests);
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame('https://api.hermaily.com/v1/send', $this->requests[0]['url']);
        $headers = $this->lastHeaders();
        self::assertSame('Bearer hm_secret_key', $headers['authorization']);
        self::assertSame('application/json', $headers['content-type']);
        self::assertSame('application/json', $headers['accept']);
        self::assertSame('en', $headers['accept-language']);

        self::assertSame([
            'from' => '"Acme" <hello@acme.example>',
            'to' => ['lucia@example.com'],
            'subject' => 'Your order is on its way',
            'text' => 'Hi Lucía, your order 48213 has shipped.',
            'html' => '<p>Hi Lucía, your order 48213 has shipped.</p>',
        ], $this->lastBody());
        self::assertSame('0b5e0bd8-61c8-4c4c-9f8f-2d1f1d8e9d11', $sent->getMessageId());
    }

    public function testCustomHostPortAndLanguage(): void
    {
        $transport = (new HermailyApiTransport('k', $this->client(), language: 'es'))->setHost('api.example.test')->setPort(8443);
        $transport->send($this->email());

        self::assertSame('https://api.example.test:8443/v1/send', $this->requests[0]['url']);
        self::assertSame('es', $this->lastHeaders()['accept-language']);
    }

    public function testRecipientsReplyToAndOmittedEmptyFields(): void
    {
        $email = (new Email())
            ->from('hello@acme.example')
            ->to(new Address('ana@example.com', 'Pérez, Ana'), 'luis@example.com')
            ->cc('cc@example.com')
            ->bcc('bcc@example.com')
            ->replyTo('support@acme.example')
            ->subject('Hi')
            ->text('Only text');

        (new HermailyApiTransport('k', $this->client()))->send($email);

        self::assertSame([
            'from' => 'hello@acme.example',
            'to' => ['"Pérez, Ana" <ana@example.com>', 'luis@example.com'],
            'cc' => ['cc@example.com'],
            'bcc' => ['bcc@example.com'],
            'reply_to' => ['support@acme.example'],
            'subject' => 'Hi',
            'text' => 'Only text',
        ], $this->lastBody());
    }

    public function testBccOnlyStillSendsTheRequiredToField(): void
    {
        $email = (new Email())->from('hello@acme.example')->bcc('hidden@example.com')->subject('Hi')->text('t');

        (new HermailyApiTransport('k', $this->client()))->send($email);
        $body = $this->lastBody();

        self::assertSame([], $body['to']);
        self::assertSame(['hidden@example.com'], $body['bcc']);
    }

    public function testTagMetadataAndCustomHeaders(): void
    {
        $email = $this->email();
        $email->getHeaders()->add(new TagHeader('shipping'));
        $email->getHeaders()->add(new MetadataHeader('order_id', '48213'));
        $email->getHeaders()->add(new MetadataHeader('customer', '7'));
        $email->getHeaders()->addTextHeader('X-Entity-Ref-ID', '48213');

        (new HermailyApiTransport('k', $this->client()))->send($email);
        $body = $this->lastBody();

        self::assertSame(['shipping'], $body['tags']);
        self::assertArrayNotHasKey('tag', $body);
        self::assertSame(['order_id' => '48213', 'customer' => '7'], $body['metadata']);
        self::assertSame(['X-Entity-Ref-ID' => '48213'], $body['headers']);
    }

    public function testEveryTagIsSentInOrderWithoutDuplicates(): void
    {
        $email = $this->email();
        $email->getHeaders()->add(new TagHeader('orders'));
        $email->getHeaders()->add(new TagHeader('urgent'));
        $email->getHeaders()->add(new TagHeader('orders'));

        (new HermailyApiTransport('k', $this->client()))->send($email);

        self::assertSame(['orders', 'urgent'], $this->lastBody()['tags']);
    }

    public function testHermailyControlHeadersBecomeFields(): void
    {
        $email = $this->email();
        $email->getHeaders()->addTextHeader('X-Hermaily-Stream', 'broadcast');
        $email->getHeaders()->addTextHeader('X-Hermaily-Track-Opens', 'true');
        $email->getHeaders()->addTextHeader('X-Hermaily-Track-Clicks', 'no');
        $email->getHeaders()->addTextHeader('X-Hermaily-Tag', 'newsletter');

        (new HermailyApiTransport('k', $this->client()))->send($email);
        $body = $this->lastBody();

        self::assertSame('broadcast', $body['stream']);
        self::assertTrue($body['track_opens']);
        self::assertFalse($body['track_clicks']);
        self::assertSame(['newsletter'], $body['tags']);
        self::assertArrayNotHasKey('headers', $body);
    }

    public function testInvalidTrackingValueIsRejected(): void
    {
        $email = $this->email();
        $email->getHeaders()->addTextHeader('X-Hermaily-Track-Opens', 'maybe');

        $this->expectException(TransportException::class);
        (new HermailyApiTransport('k', $this->client()))->send($email);
    }

    public function testAttachmentsAndInlineImages(): void
    {
        $email = $this->email()
            ->html('<p><img src="cid:logo.png"><img src="cid:pixel@acme.example"></p>')
            ->attach('%PDF-1.4 fake', 'invoice-48213.pdf', 'application/pdf')
            ->embed('PNGDATA', 'logo.png', 'image/png')
            ->addPart((new DataPart('GIFDATA', 'pixel.gif', 'image/gif'))->asInline()->setContentId('pixel@acme.example'));

        (new HermailyApiTransport('k', $this->client()))->send($email);
        $body = $this->lastBody();

        self::assertSame([
            ['filename' => 'invoice-48213.pdf', 'content' => base64_encode('%PDF-1.4 fake'), 'content_type' => 'application/pdf'],
            ['filename' => 'logo.png', 'content' => base64_encode('PNGDATA'), 'content_type' => 'image/png', 'content_id' => 'logo.png'],
            ['filename' => 'pixel.gif', 'content' => base64_encode('GIFDATA'), 'content_type' => 'image/gif', 'content_id' => 'pixel@acme.example'],
        ], $body['attachments']);
        self::assertSame('<p><img src="cid:logo.png"><img src="cid:pixel@acme.example"></p>', $body['html']);
    }

    public function testResourceBodies(): void
    {
        $text = fopen('php://memory', 'r+');
        self::assertIsResource($text);
        fwrite($text, 'streamed text');
        rewind($text);
        $email = (new Email())->from('a@acme.example')->to('b@example.com')->subject('s')->text($text);

        (new HermailyApiTransport('k', $this->client()))->send($email);

        self::assertSame('streamed text', $this->lastBody()['text']);
    }

    public function testApiErrorIsMappedWithCode(): void
    {
        $client = $this->client(new JsonMockResponse(
            ['error' => ['code' => 'validation', 'message' => "The sender's domain (acme.example) is not verified in this account"]],
            ['http_code' => 422],
        ));

        try {
            (new HermailyApiTransport('k', $client))->send($this->email());
            self::fail('Expected an exception');
        } catch (HttpTransportException $e) {
            self::assertSame(
                "Unable to send an email: The sender's domain (acme.example) is not verified in this account (code validation, HTTP 422).",
                $e->getMessage(),
            );
            self::assertSame(422, $e->getCode());
            self::assertSame(422, $e->getResponse()->getStatusCode());
        }
    }

    /** @return iterable<string, array{int, string}> */
    public static function errorCodes(): iterable
    {
        yield 'unauthorized' => [401, 'unauthorized'];
        yield 'quota_exceeded' => [402, 'quota_exceeded'];
        yield 'forbidden' => [403, 'forbidden'];
        yield 'rate_limited' => [429, 'rate_limited'];
        yield 'internal' => [500, 'internal'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('errorCodes')]
    public function testEveryDocumentedErrorCode(int $status, string $code): void
    {
        $client = $this->client(new JsonMockResponse(['error' => ['code' => $code, 'message' => 'm']], ['http_code' => $status]));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage("Unable to send an email: m (code {$code}, HTTP {$status}).");
        (new HermailyApiTransport('k', $client))->send($this->email());
    }

    public function testPlainTextErrorBody(): void
    {
        $client = $this->client(new MockResponse('Failed to deserialize the JSON body into the target type: missing field `subject`', [
            'http_code' => 422,
            'response_headers' => ['content-type' => 'text/plain; charset=utf-8'],
        ]));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: Failed to deserialize the JSON body into the target type: missing field `subject` (HTTP 422).');
        (new HermailyApiTransport('k', $client))->send($this->email());
    }

    public function testUnreachableServer(): void
    {
        $client = $this->client(new MockResponse('', ['error' => 'Connection refused']));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Could not reach the remote Hermaily server.');
        (new HermailyApiTransport('k', $client))->send($this->email());
    }

    public function testSuccessWithoutIdIsAnError(): void
    {
        $client = $this->client(new JsonMockResponse(['unexpected' => true], ['http_code' => 202]));

        $this->expectException(HttpTransportException::class);
        (new HermailyApiTransport('k', $client))->send($this->email());
    }
}
