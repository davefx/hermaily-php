<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;

/**
 * Hermaily's SMTP relay: smtp.hermaily.com, port 587 (STARTTLS) or 465 (implicit TLS),
 * user "apikey" and the API key as password.
 */
final class HermailySmtpTransport extends EsmtpTransport
{
    public const DEFAULT_HOST = 'smtp.hermaily.com';
    public const DEFAULT_PORT = 587;
    public const USERNAME = 'apikey';

    public function __construct(
        #[\SensitiveParameter] string $key,
        ?string $host = null,
        ?int $port = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        $port ??= self::DEFAULT_PORT;
        parent::__construct($host ?: self::DEFAULT_HOST, $port, 465 === $port, $dispatcher, $logger);
        // Never authenticate in clear text. setRequireTls() exists since Symfony 7.1.
        if (method_exists($this, 'setRequireTls')) {
            $this->setRequireTls(true);
        }
        $this->setUsername(self::USERNAME);
        $this->setPassword($key);
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if ($message instanceof Message) {
            $this->addHermailyHeaders($message);
        }

        return parent::send($message, $envelope);
    }

    /**
     * Hermaily reads the tags of an SMTP message from X-Hermaily-Tag headers (one per tag).
     */
    private function addHermailyHeaders(Message $message): void
    {
        $headers = $message->getHeaders();
        $tags = [];
        foreach ($headers->all() as $header) {
            if ($header instanceof TagHeader) {
                $tags[] = $header->getValue();
            }
        }
        if ($tags) {
            $headers->remove('X-Tag');
            foreach (array_unique($tags) as $tag) {
                $headers->addTextHeader('X-Hermaily-Tag', $tag);
            }
        }
    }
}
