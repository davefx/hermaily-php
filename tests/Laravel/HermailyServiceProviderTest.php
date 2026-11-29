<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Tests\Laravel;

use Hermaily\Mailer\Laravel\HermailyServiceProvider;
use Hermaily\Mailer\Transport\HermailyApiTransport;
use Hermaily\Mailer\Webhook\WebhookParser;
use Hermaily\Mailer\Webhook\WebhookSignatureVerifier;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;
use Orchestra\Testbench\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class HermailyServiceProviderTest extends TestCase
{
    /** @var list<array{method: string, url: string, options: array<mixed>}> */
    private array $requests = [];

    protected function getPackageProviders($app): array
    {
        return [HermailyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        Config::set('mail.mailers.hermaily', ['transport' => 'hermaily', 'key' => 'hm_laravel_key']);
        Config::set('mail.from', ['address' => 'hello@acme.example', 'name' => 'Acme']);
        $app->instance(HttpClientInterface::class, new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return new JsonMockResponse(['id' => '0b5e0bd8-61c8-4c4c-9f8f-2d1f1d8e9d11', 'to' => ['lucia@example.com'], 'submitted_at' => '2026-11-21T10:42:03.120Z', 'status' => 'queued'], ['http_code' => 202]);
        }));
    }

    /** @return array<mixed> */
    private function body(int $i = 0): array
    {
        $body = $this->requests[$i]['options']['body'];
        self::assertIsString($body);
        $decoded = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testMailerUsesHermailyApiTransport(): void
    {
        $mailer = Mail::mailer('hermaily');
        self::assertInstanceOf(Mailer::class, $mailer);
        $transport = $mailer->getSymfonyTransport();

        self::assertInstanceOf(HermailyApiTransport::class, $transport);
        self::assertSame('hermaily+api://api.hermaily.com', (string) $transport);
    }

    public function testSendsMailableThroughTheApi(): void
    {
        $mailable = new class extends Mailable {
            public function build(): static
            {
                return $this->subject('Welcome')->html('<p>Hi Lucía</p>')->tag('welcome')->metadata('user_id', '7');
            }
        };

        $sent = Mail::mailer('hermaily')->to('lucia@example.com')->send($mailable);

        self::assertNotNull($sent);
        self::assertSame('0b5e0bd8-61c8-4c4c-9f8f-2d1f1d8e9d11', $sent->getMessageId());
        self::assertCount(1, $this->requests);
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame('https://api.hermaily.com/v1/send', $this->requests[0]['url']);
        self::assertIsArray($this->requests[0]['options']['headers']);
        self::assertContains('Authorization: Bearer hm_laravel_key', $this->requests[0]['options']['headers']);

        $body = $this->body();
        self::assertSame('"Acme" <hello@acme.example>', $body['from']);
        self::assertSame(['lucia@example.com'], $body['to']);
        self::assertSame('Welcome', $body['subject']);
        self::assertSame('<p>Hi Lucía</p>', $body['html']);
        self::assertSame(['welcome'], $body['tags']);
        self::assertSame(['user_id' => '7'], $body['metadata']);
    }

    public function testEndpointAndLanguageOptions(): void
    {
        Config::set('mail.mailers.hermaily', [
            'transport' => 'hermaily',
            'key' => 'hm_k',
            'endpoint' => 'https://api.example.test:8443',
            'lang' => 'es',
        ]);

        Mail::mailer('hermaily')->raw('Plain', static function (Message $m): void {
            $m->to('lucia@example.com')->subject('Raw');
        });

        self::assertSame('https://api.example.test:8443/v1/send', $this->requests[0]['url']);
        self::assertIsArray($this->requests[0]['options']['headers']);
        self::assertContains('Accept-Language: es', $this->requests[0]['options']['headers']);
        self::assertSame('Plain', $this->body()['text']);
    }

    public function testMissingKeyFailsClearly(): void
    {
        Config::set('mail.mailers.hermaily', ['transport' => 'hermaily']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('HERMAILY_API_KEY');
        Mail::mailer('hermaily');
    }

    public function testWebhookServices(): void
    {
        Config::set('services.hermaily.webhook_secret', 'hmwh_test_secret');

        $verifier = $this->app?->make(WebhookSignatureVerifier::class);
        self::assertInstanceOf(WebhookSignatureVerifier::class, $verifier);
        self::assertTrue($verifier->isValid('{}', $verifier->sign('{}', time())));
        self::assertInstanceOf(WebhookParser::class, $this->app?->make(WebhookParser::class));
    }
}
