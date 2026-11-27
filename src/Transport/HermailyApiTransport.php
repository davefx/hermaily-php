<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractApiTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\HeaderInterface;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Sends messages with Hermaily's native API: POST https://api.hermaily.com/v1/send.
 */
final class HermailyApiTransport extends AbstractApiTransport
{
    public const DEFAULT_HOST = 'api.hermaily.com';

    /** Headers that are fields of the request (or that Hermaily sets itself), never copied to "headers". */
    private const HEADERS_TO_BYPASS = [
        'from', 'to', 'cc', 'bcc', 'reply-to', 'sender', 'subject', 'date', 'message-id', 'return-path',
        'mime-version', 'content-type', 'content-transfer-encoding',
        'x-hermaily-stream', 'x-hermaily-tag', 'x-hermaily-track-opens', 'x-hermaily-track-clicks',
    ];

    public function __construct(
        #[\SensitiveParameter] private readonly string $key,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        private readonly string $language = 'en',
    ) {
        parent::__construct($client, $dispatcher, $logger);
    }

    public function __toString(): string
    {
        return \sprintf('hermaily+api://%s', $this->getEndpoint());
    }

    protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
    {
        $client = $this->client ?? throw new \LogicException('No HTTP client available: install symfony/http-client.');
        $response = $client->request('POST', 'https://'.$this->getEndpoint().'/v1/send', [
            'headers' => [
                'Authorization' => 'Bearer '.$this->key,
                'Accept' => 'application/json',
                'Accept-Language' => $this->language,
            ],
            'json' => $this->getPayload($email, $envelope),
        ]);

        try {
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new HttpTransportException('Could not reach the remote Hermaily server.', $response, 0, $e);
        }

        if (202 !== $statusCode) {
            throw new HttpTransportException('Unable to send an email: '.$this->describeError($response, $statusCode).'.', $response, $statusCode);
        }

        try {
            $result = $response->toArray(false);
        } catch (DecodingExceptionInterface $e) {
            throw new HttpTransportException('Unable to send an email: '.$response->getContent(false).\sprintf(' (HTTP %d).', $statusCode), $response, $statusCode, $e);
        }

        if (!isset($result['id']) || !\is_string($result['id'])) {
            throw new HttpTransportException('Unable to send an email: the Hermaily API answered without a message id.', $response, $statusCode);
        }
        $sentMessage->setMessageId($result['id']);

        return $response;
    }

    private function getEndpoint(): string
    {
        return ($this->host ?: self::DEFAULT_HOST).($this->port ? ':'.$this->port : '');
    }

    private function describeError(ResponseInterface $response, int $statusCode): string
    {
        try {
            $error = $response->toArray(false)['error'] ?? null;
            if (\is_array($error) && \is_string($error['message'] ?? null) && \is_string($error['code'] ?? null)) {
                return \sprintf('%s (code %s, HTTP %d)', $error['message'], $error['code'], $statusCode);
            }
        } catch (DecodingExceptionInterface) {
            // Bodies that cannot be parsed are rejected by the API with a plain-text explanation.
        }

        return \sprintf('%s (HTTP %d)', trim($response->getContent(false)), $statusCode);
    }

    /**
     * @return array<string, mixed>
     */
    private function getPayload(Email $email, Envelope $envelope): array
    {
        $from = $email->getFrom()[0] ?? $envelope->getSender();
        $payload = [
            'from' => $from->toString(),
            'to' => self::addresses($this->getRecipients($email, $envelope)),
            'cc' => self::addresses($email->getCc()),
            'bcc' => self::addresses($email->getBcc()),
            'reply_to' => self::addresses($email->getReplyTo()),
            'subject' => (string) $email->getSubject(),
            'text' => self::body($email->getTextBody()),
            'html' => self::body($email->getHtmlBody()),
            'attachments' => $this->getAttachments($email),
        ];

        $headers = [];
        $metadata = [];
        $tags = [];
        foreach ($email->getHeaders()->all() as $header) {
            if (!$header instanceof HeaderInterface) {
                continue;
            }
            $name = strtolower($header->getName());
            if ($header instanceof TagHeader) {
                $tags[] = $header->getValue();
                continue;
            }
            if ($header instanceof MetadataHeader) {
                $metadata[$header->getKey()] = $header->getValue();
                continue;
            }
            $value = $header->getBodyAsString();
            switch ($name) {
                case 'x-hermaily-stream':
                    $payload['stream'] = $value;
                    break;
                case 'x-hermaily-tag':
                    $tags[] = $value;
                    break;
                case 'x-hermaily-track-opens':
                    $payload['track_opens'] = self::flag($header->getName(), $value);
                    break;
                case 'x-hermaily-track-clicks':
                    $payload['track_clicks'] = self::flag($header->getName(), $value);
                    break;
            }
            if (!\in_array($name, self::HEADERS_TO_BYPASS, true)) {
                $headers[$header->getName()] = $value;
            }
        }

        if (\count($tags) > 1) {
            throw new TransportException('Hermaily allows only one tag per email.');
        }
        $payload['tag'] = $tags[0] ?? null;
        $payload['headers'] = $headers;
        $payload['metadata'] = $metadata;

        // Empty values are left out ("headers" and "metadata" must be JSON objects, never []), except the required "to".
        return array_filter($payload, static fn (mixed $v, string $k): bool => 'to' === $k || (null !== $v && [] !== $v), \ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @return list<array<string, string>>
     */
    private function getAttachments(Email $email): array
    {
        $html = self::body($email->getHtmlBody()) ?? '';
        $attachments = [];
        foreach ($email->getAttachments() as $attachment) {
            $filename = $attachment->getFilename() ?? $attachment->getName() ?? 'attachment';
            $item = [
                'filename' => $filename,
                'content' => base64_encode($attachment->getBody()),
                'content_type' => $attachment->getMediaType().'/'.$attachment->getMediaSubtype(),
            ];
            if ('inline' === $attachment->getDisposition()) {
                $item['content_id'] = self::contentId($attachment, $filename, $html);
            }
            $attachments[] = $item;
        }

        return $attachments;
    }

    /**
     * The id the HTML refers to: an explicit Content-ID, or the name given to embed() (cid:name).
     */
    private static function contentId(DataPart $part, string $filename, string $html): string
    {
        if ($part->hasContentId() && str_contains($html, 'cid:'.$part->getContentId())) {
            return $part->getContentId();
        }

        return $part->getName() ?? $filename;
    }

    /**
     * @param Address[] $addresses
     *
     * @return list<string>
     */
    private static function addresses(array $addresses): array
    {
        return array_values(array_map(static fn (Address $a): string => $a->toString(), $addresses));
    }

    /**
     * @param resource|string|null $body
     */
    private static function body(mixed $body): ?string
    {
        if (\is_resource($body)) {
            if (stream_get_meta_data($body)['seekable']) {
                rewind($body);
            }

            return (string) stream_get_contents($body);
        }

        return \is_string($body) ? $body : null;
    }

    private static function flag(string $header, string $value): bool
    {
        return match (strtolower(trim($value))) {
            'true', '1', 'yes', 'on' => true,
            'false', '0', 'no', 'off' => false,
            default => throw new TransportException(\sprintf('Header "%s" must be "true" or "false", got "%s".', $header, $value)),
        };
    }
}
