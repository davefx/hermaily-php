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
     * @param list<string>         $tags     every tag of the message, in order ($tag is the first one)
     */
    public function __construct(
        public readonly string $id,
        public readonly string $from,
        public readonly array $to,
        public readonly string $subject,
        public readonly ?string $tag,
        public readonly array $metadata,
        public readonly string $stream,
        public readonly array $tags = [],
    ) {
    }
}
