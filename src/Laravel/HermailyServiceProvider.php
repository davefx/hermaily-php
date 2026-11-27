<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Laravel;

use Hermaily\Mailer\Transport\HermailyApiTransport;
use Hermaily\Mailer\Webhook\WebhookParser;
use Hermaily\Mailer\Webhook\WebhookSignatureVerifier;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Mail\MailManager;
use Illuminate\Support\ServiceProvider;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Adds the "hermaily" mail transport (config/mail.php: 'transport' => 'hermaily', 'key' => env('HERMAILY_API_KEY'))
 * and binds the webhook verifier and parser (config/services.php: 'hermaily' => ['webhook_secret' => ...]).
 */
final class HermailyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(WebhookSignatureVerifier::class, function (): WebhookSignatureVerifier {
            $secret = $this->webhookSecret();
            if (null === $secret) {
                throw new \InvalidArgumentException('Set services.hermaily.webhook_secret (HERMAILY_WEBHOOK_SECRET) to verify Hermaily webhooks.');
            }
            $tolerance = $this->config()->get('services.hermaily.webhook_tolerance');

            return new WebhookSignatureVerifier($secret, is_numeric($tolerance) ? (int) $tolerance : WebhookSignatureVerifier::DEFAULT_TOLERANCE);
        });

        $this->app->singleton(WebhookParser::class, function (): WebhookParser {
            $verifier = null === $this->webhookSecret() ? null : $this->app->make(WebhookSignatureVerifier::class);

            return new WebhookParser($verifier instanceof WebhookSignatureVerifier ? $verifier : null);
        });
    }

    public function boot(): void
    {
        $this->callAfterResolving('mail.manager', function (MailManager $manager): void {
            $manager->extend('hermaily', fn (array $config): HermailyApiTransport => $this->createTransport($config));
        });
    }

    /**
     * @param array<mixed> $config the mail.mailers.hermaily entry
     */
    private function createTransport(array $config): HermailyApiTransport
    {
        $key = $config['key'] ?? null;
        if (!\is_string($key) || '' === $key) {
            throw new \InvalidArgumentException('The "hermaily" mailer needs a "key" (set HERMAILY_API_KEY).');
        }
        $language = $config['lang'] ?? 'en';
        $client = $this->app->bound(HttpClientInterface::class) ? $this->app->make(HttpClientInterface::class) : null;

        $transport = new HermailyApiTransport(
            $key,
            $client instanceof HttpClientInterface ? $client : null,
            null,
            null,
            \is_string($language) ? $language : 'en',
        );

        $endpoint = $config['endpoint'] ?? null;
        if (\is_string($endpoint) && '' !== $endpoint) {
            $url = parse_url(str_contains($endpoint, '://') ? $endpoint : 'https://'.$endpoint);
            if (false === $url || !isset($url['host'])) {
                throw new \InvalidArgumentException(\sprintf('Invalid Hermaily endpoint "%s".', $endpoint));
            }
            $transport->setHost($url['host'])->setPort($url['port'] ?? null);
        }

        return $transport;
    }

    private function config(): Repository
    {
        $config = $this->app->make('config');
        if (!$config instanceof Repository) {
            throw new \LogicException('The Laravel configuration repository is not available.');
        }

        return $config;
    }

    private function webhookSecret(): ?string
    {
        $secret = $this->config()->get('services.hermaily.webhook_secret');

        return \is_string($secret) && '' !== $secret ? $secret : null;
    }
}
