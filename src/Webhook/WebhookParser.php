<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Webhook;

use Hermaily\Mailer\Webhook\Exception\InvalidPayloadException;
use Hermaily\Mailer\Webhook\Exception\InvalidSignatureException;

/**
 * Parses webhooks in Hermaily's native format (WebhookEvent in openapi.yaml).
 */
final class WebhookParser
{
    public function __construct(private readonly ?WebhookSignatureVerifier $verifier = null)
    {
    }

    /**
     * @throws InvalidSignatureException
     * @throws InvalidPayloadException
     */
    public function verifyAndParse(string $payload, string $signatureHeader, ?int $now = null): WebhookEvent
    {
        if (null === $this->verifier) {
            throw new \LogicException('No webhook secret configured: pass a WebhookSignatureVerifier to WebhookParser.');
        }
        $this->verifier->verify($payload, $signatureHeader, $now);

        return $this->parse($payload);
    }

    /**
     * @throws InvalidPayloadException
     */
    public function parse(string $payload): WebhookEvent
    {
        try {
            $data = json_decode($payload, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidPayloadException('The webhook body is not valid JSON.', 0, $e);
        }
        if (!\is_array($data) || array_is_list($data)) {
            throw new InvalidPayloadException('The webhook body is not a JSON object.');
        }
        /** @var array<string, mixed> $data */
        $id = $data['id'] ?? null;
        $type = $data['type'] ?? null;
        $occurredAt = $data['occurred_at'] ?? null;
        $message = $data['message'] ?? [];
        $recipient = $data['recipient'] ?? null;
        $details = $data['data'] ?? [];
        if (!\is_string($id) || !\is_string($type) || !\is_string($occurredAt)) {
            throw new InvalidPayloadException('The webhook body lacks "id", "type" or "occurred_at".');
        }
        if (!\is_array($message) || !\is_array($details) || (null !== $recipient && !\is_string($recipient))) {
            throw new InvalidPayloadException('The webhook body has an invalid "message", "recipient" or "data".');
        }
        try {
            $at = new \DateTimeImmutable($occurredAt);
        } catch (\Exception $e) {
            throw new InvalidPayloadException('The webhook "occurred_at" is not a valid date.', 0, $e);
        }

        /** @var array<string, mixed> $details */
        return new WebhookEvent($id, $type, $at, self::message($message), $recipient, $details, $data);
    }

    /**
     * @param array<mixed> $m
     */
    private static function message(array $m): WebhookMessage
    {
        $to = \is_array($m['to'] ?? null) ? array_values(array_filter($m['to'], 'is_string')) : [];
        $metadata = \is_array($m['metadata'] ?? null) ? $m['metadata'] : [];
        $tag = $m['tag'] ?? null;
        $tags = \is_array($m['tags'] ?? null) ? array_values(array_filter($m['tags'], 'is_string')) : [];
        if (!$tags && \is_string($tag) && '' !== $tag) {
            $tags = [$tag];
        }

        /** @var array<string, mixed> $metadata */
        return new WebhookMessage(
            self::str($m['id'] ?? null),
            self::str($m['from'] ?? null),
            $to,
            self::str($m['subject'] ?? null),
            \is_string($tag) ? $tag : null,
            $metadata,
            self::str($m['stream'] ?? null),
            $tags,
        );
    }

    private static function str(mixed $v): string
    {
        return \is_string($v) ? $v : '';
    }
}
