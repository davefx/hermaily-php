<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Transport;

use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport\AbstractTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * DSNs: hermaily+api://KEY@default, hermaily://KEY@default (API), hermaily+smtp://KEY@default (port 587)
 * and hermaily+smtps://KEY@default (port 465). "default" can be replaced by a host, with an optional port.
 * The API transport accepts ?lang=es|en for the language of error messages.
 */
final class HermailyTransportFactory extends AbstractTransportFactory
{
    public function create(Dsn $dsn): TransportInterface
    {
        $scheme = $dsn->getScheme();
        if (!\in_array($scheme, $this->getSupportedSchemes(), true)) {
            throw new UnsupportedSchemeException($dsn, 'hermaily', $this->getSupportedSchemes());
        }

        $key = $this->getUser($dsn);
        $host = 'default' === $dsn->getHost() ? null : $dsn->getHost();

        if ('hermaily+smtp' === $scheme || 'hermaily+smtps' === $scheme) {
            $port = $dsn->getPort('hermaily+smtps' === $scheme ? 465 : HermailySmtpTransport::DEFAULT_PORT);

            return new HermailySmtpTransport($key, $host, $port, $this->dispatcher, $this->logger);
        }

        $language = $dsn->getOption('lang', 'en');

        return (new HermailyApiTransport($key, $this->client, $this->dispatcher, $this->logger, \is_string($language) ? $language : 'en'))
            ->setHost($host)
            ->setPort($dsn->getPort());
    }

    /**
     * @return list<string>
     */
    protected function getSupportedSchemes(): array
    {
        return ['hermaily', 'hermaily+api', 'hermaily+smtp', 'hermaily+smtps'];
    }
}
