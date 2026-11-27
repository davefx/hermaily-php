<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Webhook;

use Hermaily\Mailer\Webhook\Exception\InvalidSignatureException;

/**
 * Verifies X-Hermaily-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256(secret, "<t>." + raw body)>.
 */
final class WebhookSignatureVerifier
{
    public const HEADER = 'X-Hermaily-Signature';
    public const DEFAULT_TOLERANCE = 300;

    /**
     * @param int $tolerance maximum age (or clock skew) of a signature in seconds; 0 disables the check
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $secret,
        private readonly int $tolerance = self::DEFAULT_TOLERANCE,
    ) {
        if ('' === $secret) {
            throw new \InvalidArgumentException('The Hermaily webhook secret cannot be empty.');
        }
    }

    /**
     * @param string $payload the raw request body, exactly as received
     *
     * @throws InvalidSignatureException
     */
    public function verify(string $payload, string $signatureHeader, ?int $now = null): void
    {
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signatureHeader) as $part) {
            [$key, $value] = array_map('trim', explode('=', $part, 2)) + [1 => ''];
            if ('t' === $key && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ('v1' === $key && '' !== $value) {
                $signatures[] = $value;
            }
        }
        if (null === $timestamp || !$signatures) {
            throw new InvalidSignatureException('The X-Hermaily-Signature header is missing or malformed.');
        }

        if ($this->tolerance > 0 && abs(($now ?? time()) - $timestamp) > $this->tolerance) {
            throw new InvalidSignatureException('The webhook signature timestamp is outside the tolerance window.');
        }

        $expected = $this->compute($payload, $timestamp);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return;
            }
        }

        throw new InvalidSignatureException('The webhook signature does not match.');
    }

    public function isValid(string $payload, string $signatureHeader, ?int $now = null): bool
    {
        try {
            $this->verify($payload, $signatureHeader, $now);

            return true;
        } catch (InvalidSignatureException) {
            return false;
        }
    }

    /**
     * Builds the header Hermaily would send, to test your own endpoint.
     */
    public function sign(string $payload, ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return \sprintf('t=%d,v1=%s', $timestamp, $this->compute($payload, $timestamp));
    }

    private function compute(string $payload, int $timestamp): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$payload, $this->secret);
    }
}
