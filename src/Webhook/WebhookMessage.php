<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Webhook;

/**
 * The message an event refers to ("message" in the webhook body).
 */
final class WebhookMessage
{
    /**
     * @param list<string>         $to
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public readonly string $id,
        public readonly string $from,
        public readonly array $to,
        public readonly string $subject,
        public readonly ?string $tag,
        public readonly array $metadata,
        public readonly string $stream,
    ) {
    }
}
