# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [0.1.0] - 2026-11-27

### Added

- `HermailyApiTransport` for Symfony Mailer: sends through `POST /v1/send` with from, to, cc, bcc, reply-to, subject,
  text, HTML, attachments, inline images (`content_id`), custom headers, one tag (`TagHeader`), metadata
  (`MetadataHeader`), stream and open/click tracking; returns Hermaily's message id and maps API errors to
  `HttpTransportException` with the error code.
- `HermailySmtpTransport`: `smtp.hermaily.com`, port 587 (STARTTLS) or 465 (implicit TLS), user `apikey`;
  `TagHeader` becomes `X-Hermaily-Tag`.
- `HermailyTransportFactory` with the DSNs `hermaily://`, `hermaily+api://`, `hermaily+smtp://` and `hermaily+smtps://`.
- `HermailyMailerBundle` for Symfony: registers the transport factory and, with a configured secret, the webhook
  verifier and parser.
- `HermailyServiceProvider` for Laravel 10, 11 and 12 (auto-discovered): the `hermaily` mail transport and the
  webhook services.
- `WebhookSignatureVerifier` (`X-Hermaily-Signature`, constant-time comparison, timestamp tolerance) and
  `WebhookParser` with typed `WebhookEvent`, `WebhookMessage` and `EventType`.
