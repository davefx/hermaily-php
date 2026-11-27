<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Webhook;

/**
 * One event of Hermaily's native webhook format. Delivery is at least once: use $id to discard duplicates.
 */
final class WebhookEvent
{
    /**
     * @param array<string, mixed> $data the type-dependent details (smtp_response, diagnostic, url...)
     * @param array<string, mixed> $raw  the decoded body as received
     */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly \DateTimeImmutable $occurredAt,
        public readonly WebhookMessage $message,
        public readonly ?string $recipient,
        public readonly array $data,
        private readonly array $raw,
    ) {
    }

    /**
     * The type as an enum, or null for a type this version of the library does not know yet.
     */
    public function eventType(): ?EventType
    {
        return EventType::tryFrom($this->type);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->raw;
    }
}
