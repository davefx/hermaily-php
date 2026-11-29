<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Tests\Symfony;

use Hermaily\Mailer\Transport\HermailySmtpTransport;
use Hermaily\Mailer\Webhook\WebhookParser;
use Hermaily\Mailer\Webhook\WebhookSignatureVerifier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\Transport\Transports;
use Symfony\Component\Mime\Email;

final class HermailyMailerBundleTest extends TestCase
{
    private ?TestKernel $kernel = null;

    /** Exception handlers the booted kernel registered (FrameworkBundle on Symfony 6.4 installs its ErrorHandler). */
    private int $handlersToRestore = 0;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        for (; $this->handlersToRestore > 0; --$this->handlersToRestore) {
            restore_exception_handler();
        }
        (new Filesystem())->remove(sys_get_temp_dir().'/hermaily-mailer-tests');
        RecordingResponseFactory::$requests = [];
    }

    /** @param array<string, mixed> $config */
    private function boot(string $dsn, array $config = []): \Symfony\Component\DependencyInjection\ContainerInterface
    {
        $before = self::currentExceptionHandler();
        $this->kernel = new TestKernel($dsn, $config);
        $this->kernel->boot();
        if (self::currentExceptionHandler() !== $before) {
            ++$this->handlersToRestore;
        }
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(\Symfony\Component\DependencyInjection\ContainerInterface::class, $container);

        return $container;
    }

    public function testMailerDsnSendsThroughTheHermailyApi(): void
    {
        $container = $this->boot('hermaily+api://hm_symfony_key@default');
        $transports = $container->get('mailer.transports');
        self::assertInstanceOf(Transports::class, $transports);

        $transports->send((new Email())->from('hello@acme.example')->to('lucia@example.com')->subject('Hi')->text('Hello'));

        self::assertCount(1, RecordingResponseFactory::$requests);
        $request = RecordingResponseFactory::$requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://api.hermaily.com/v1/send', $request['url']);
        self::assertIsArray($request['options']['headers']);
        self::assertContains('Authorization: Bearer hm_symfony_key', $request['options']['headers']);
        self::assertIsString($request['options']['body']);
        self::assertSame(
            ['from' => 'hello@acme.example', 'to' => ['lucia@example.com'], 'subject' => 'Hi', 'text' => 'Hello'],
            json_decode($request['options']['body'], true),
        );
    }

    public function testSmtpDsn(): void
    {
        $container = $this->boot('hermaily+smtp://hm_symfony_key@default');
        $transports = $container->get('mailer.transports');
        self::assertInstanceOf(Transports::class, $transports);

        $property = new \ReflectionProperty(Transports::class, 'transports');
        $inner = $property->getValue($transports);
        self::assertIsArray($inner);
        self::assertInstanceOf(HermailySmtpTransport::class, $inner['main']);
        self::assertSame('smtp://smtp.hermaily.com:587', (string) $inner['main']);
    }

    public function testWebhookServices(): void
    {
        $container = $this->boot('hermaily://k@default', ['webhook' => ['secret' => 'hmwh_test_secret', 'tolerance' => 60]]);

        $verifier = $container->get(WebhookSignatureVerifier::class);
        self::assertInstanceOf(WebhookSignatureVerifier::class, $verifier);
        self::assertTrue($verifier->isValid('{}', $verifier->sign('{}', time() - 30)));
        self::assertFalse($verifier->isValid('{}', $verifier->sign('{}', time() - 120)));
        self::assertInstanceOf(WebhookParser::class, $container->get(WebhookParser::class));
    }

    public function testNoVerifierWithoutSecret(): void
    {
        $container = $this->boot('hermaily://k@default');

        self::assertFalse($container->has(WebhookSignatureVerifier::class));
        self::assertInstanceOf(WebhookParser::class, $container->get(WebhookParser::class));
    }

    private static function currentExceptionHandler(): mixed
    {
        $handler = set_exception_handler(null);
        restore_exception_handler();

        return $handler;
    }
}
