<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Tests\Symfony;

use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Mock response factory for FrameworkBundle's http_client.mock_response_factory option. */
final class RecordingResponseFactory
{
    /** @var list<array{method: string, url: string, options: array<mixed>}> */
    public static array $requests = [];

    /** @param array<string, mixed> $options */
    public function __invoke(string $method, string $url, array $options): MockResponse
    {
        self::$requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return new JsonMockResponse(['id' => '0b5e0bd8-61c8-4c4c-9f8f-2d1f1d8e9d11', 'to' => ['lucia@example.com'], 'submitted_at' => '2026-11-21T10:42:03.120Z', 'status' => 'queued'], ['http_code' => 202]);
    }
}
