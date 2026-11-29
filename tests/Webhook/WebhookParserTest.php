<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Tests\Webhook;

use Hermaily\Mailer\Webhook\EventType;
use Hermaily\Mailer\Webhook\Exception\InvalidPayloadException;
use Hermaily\Mailer\Webhook\Exception\InvalidSignatureException;
use Hermaily\Mailer\Webhook\WebhookParser;
use Hermaily\Mailer\Webhook\WebhookSignatureVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhookParserTest extends TestCase
{
    private static function body(): string
    {
        return (string) file_get_contents(__DIR__.'/../Fixtures/delivery.json');
    }

    public function testParsesTheDocumentedDeliveryExample(): void
    {
        $event = (new WebhookParser())->parse(self::body());

        self::assertSame('91342', $event->id);
        self::assertSame('delivery', $event->type);
        self::assertSame(EventType::Delivery, $event->eventType());
        self::assertSame('2026-11-21T10:42:03.120+00:00', $event->occurredAt->format('Y-m-d\TH:i:s.vP'));
        self::assertSame('lucia@example.com', $event->recipient);
        self::assertSame('250 2.0.0 OK', $event->data['smtp_response']);
        self::assertSame(1840, $event->data['processing_ms']);
        self::assertFalse($event->data['permanent']);

        self::assertSame('0b5e0bd8-61c8-4c4c-9f8f-2d1f1d8e9d11', $event->message->id);
        self::assertSame('Acme <hello@acme.example>', $event->message->from);
        self::assertSame(['lucia@example.com'], $event->message->to);
        self::assertSame('Your order is on its way', $event->message->subject);
        self::assertSame('shipping', $event->message->tag);
        self::assertSame(['shipping'], $event->message->tags);
        self::assertSame(['order_id' => '48213'], $event->message->metadata);
        self::assertSame('transactional', $event->message->stream);
        self::assertSame('91342', $event->toArray()['id']);
    }

    /** @return iterable<string, array{string}> */
    public static function eventTypes(): iterable
    {
        foreach (['send', 'delivery', 'delivery_delay', 'bounce', 'complaint', 'reject', 'open', 'click', 'rendering_failure', 'unsubscribe'] as $t) {
            yield $t => [$t];
        }
    }

    #[DataProvider('eventTypes')]
    public function testEveryContractEventType(string $type): void
    {
        $payload = json_encode(['id' => '1', 'type' => $type, 'occurred_at' => '2026-11-21T10:42:03.120Z', 'message' => [], 'recipient' => null, 'data' => []]);
        $event = (new WebhookParser())->parse((string) $payload);

        self::assertSame($type, $event->eventType()?->value);
        self::assertNull($event->recipient);
        self::assertSame('', $event->message->id);
        self::assertNull($event->message->tag);
        self::assertSame([], $event->message->metadata);
    }

    public function testUnknownTypeIsKeptAsString(): void
    {
        $event = (new WebhookParser())->parse('{"id":"1","type":"something_new","occurred_at":"2026-11-21T10:42:03Z","message":{},"data":{}}');

        self::assertSame('something_new', $event->type);
        self::assertNull($event->eventType());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPayloads(): iterable
    {
        yield 'not json' => ['nope'];
        yield 'json list' => ['[1,2]'];
        yield 'no id' => ['{"type":"delivery","occurred_at":"2026-11-21T10:42:03Z","message":{},"data":{}}'];
        yield 'no type' => ['{"id":"1","occurred_at":"2026-11-21T10:42:03Z","message":{},"data":{}}'];
        yield 'bad date' => ['{"id":"1","type":"delivery","occurred_at":"yesterday-ish","message":{},"data":{}}'];
        yield 'message not object' => ['{"id":"1","type":"delivery","occurred_at":"2026-11-21T10:42:03Z","message":"x","data":{}}'];
    }

    #[DataProvider('invalidPayloads')]
    public function testInvalidPayloads(string $payload): void
    {
        $this->expectException(InvalidPayloadException::class);
        (new WebhookParser())->parse($payload);
    }

    public function testVerifyAndParse(): void
    {
        $verifier = new WebhookSignatureVerifier('hmwh_test_secret');
        $parser = new WebhookParser($verifier);
        $header = 't=1763721723,v1=14afe491d00c29bbc72cd82c46752623c6d7f62417883292558f5d930edea812';

        self::assertSame('91342', $parser->verifyAndParse(self::body(), $header, 1763721723)->id);

        $this->expectException(InvalidSignatureException::class);
        $parser->verifyAndParse(self::body(), $header);
    }

    public function testVerifyAndParseWithoutVerifier(): void
    {
        $this->expectException(\LogicException::class);
        (new WebhookParser())->verifyAndParse(self::body(), 't=1,v1=x');
    }

    public function testAllTagsAreRead(): void
    {
        $body = '{"id":"1","type":"delivery","occurred_at":"2026-11-29T10:00:00Z","message":{"id":"m","from":"a@acme.example","to":["b@example.com"],"subject":"s","tag":"orders","tags":["orders","urgent"],"metadata":{},"stream":"transactional"},"recipient":"b@example.com","data":{}}';
        $event = (new WebhookParser())->parse($body);

        self::assertSame(['orders', 'urgent'], $event->message->tags);
        self::assertSame('orders', $event->message->tag);
    }
}
