# Hermaily Mailer para Symfony y Laravel

Transporte de [Hermaily](https://hermaily.com) para Symfony Mailer y Laravel, con un verificador y un lector de los
webhooks de Hermaily.

- `hermaily+api://` envía por la API nativa de Hermaily (`POST https://api.hermaily.com/v1/send`) sobre HTTPS.
- `hermaily+smtp://` envía por el relay SMTP (`smtp.hermaily.com`, puerto 587 con STARTTLS, o 465).
- En Laravel aparece el transporte `hermaily` por el descubrimiento automático de paquetes.

[Read in English](README.md)

## Requisitos

- PHP 8.2 o posterior
- Symfony Mailer 6.4, 7.x u 8.x (aplicaciones Symfony 6.4+, o Laravel 11 y 12, que usan Symfony Mailer)
- Una clave de API de Hermaily (`hm_...`) de un dominio verificado: https://app.hermaily.com/api-keys

## Instalación

```bash
composer require hermaily/hermaily-mailer
```

## Symfony

Registra el bundle en `config/bundles.php` (todavía no hay receta de Flex):

```php
return [
    // ...
    Hermaily\Mailer\Symfony\HermailyMailerBundle::class => ['all' => true],
];
```

Y pon el DSN en `.env`:

```dotenv
MAILER_DSN=hermaily+api://TU_CLAVE@default
```

| DSN | Transporte |
| --- | --- |
| `hermaily+api://CLAVE@default` o `hermaily://CLAVE@default` | API, `https://api.hermaily.com/v1/send` |
| `hermaily+smtp://CLAVE@default` | SMTP, `smtp.hermaily.com:587` (STARTTLS), usuario `apikey` |
| `hermaily+smtps://CLAVE@default` | SMTP, `smtp.hermaily.com:465` (TLS implícito) |

Cambia `default` por otro host (y, si quieres, `:puerto`) para apuntar a otro sitio. Con el transporte de API,
`?lang=es` devuelve los mensajes de error en español (por defecto, `en`). Si la clave lleva caracteres reservados,
codifícala para URL.

Las etiquetas y los metadatos usan las cabeceras estándar de Symfony:

```php
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;

$email = (new Email())
    ->from('Acme <hola@acme.example>')
    ->to('lucia@example.com')
    ->subject('Tu pedido va de camino')
    ->html('<p>Hola, Lucía: tu pedido 48213 ya ha salido.</p>');
$email->getHeaders()->add(new TagHeader('envios'));
$email->getHeaders()->add(new MetadataHeader('order_id', '48213'));

$sent = $mailer->send($email); // con el transporte directamente, $sent->getMessageId() es el id del mensaje en Hermaily
```

## Laravel

El proveedor de servicios se descubre solo. Añade un mailer en `config/mail.php`:

```php
'mailers' => [
    // ...
    'hermaily' => [
        'transport' => 'hermaily',
        'key' => env('HERMAILY_API_KEY'),
        // 'endpoint' => 'api.hermaily.com', // host[:puerto] opcional; siempre HTTPS
        // 'lang' => 'es',                    // idioma de los errores de la API: en o es
    ],
],
```

y en `.env`:

```dotenv
MAIL_MAILER=hermaily
HERMAILY_API_KEY=hm_...
```

Los Mailables funcionan como siempre; `->tag('bienvenida')` y `->metadata('user_id', '7')` pasan a ser las `tags` y los
`metadata` de Hermaily (llama a `->tag()` varias veces para poner varias). Para SMTP, usa el mailer `smtp` de Laravel con host `smtp.hermaily.com`, puerto `587`, usuario
`apikey` y tu clave de API como contraseña.

## Qué se envía

El transporte de API construye la petición nativa (ver https://hermaily.com/openapi.yaml, `SendRequest`):

| `Email` de Symfony | Campo de Hermaily |
| --- | --- |
| From (primera dirección) | `from` |
| destinatarios del sobre sin Cc/Bcc, Cc, Bcc | `to`, `cc`, `bcc` |
| Reply-To | `reply_to` (Hermaily usa la primera dirección) |
| asunto, texto, HTML | `subject`, `text`, `html` |
| adjuntos | `attachments[]` con `filename`, `content` en base64 y `content_type` |
| partes en línea (`embed()`, `asInline()`) | lo mismo, más `content_id` (refiérete a ellas con `cid:...`) |
| `TagHeader` (uno o varios) | `tags` (hasta 10 por mensaje, en orden y sin repetidas) |
| `MetadataHeader` | `metadata` |
| `X-Hermaily-Stream: broadcast` | `stream` |
| `X-Hermaily-Track-Opens` / `X-Hermaily-Track-Clicks: true\|false` | `track_opens` / `track_clicks` |
| cualquier otra cabecera | `headers` |

La clave va en `Authorization: Bearer`. Una respuesta `202` fija el id del mensaje; cualquier otra lanza
`HttpTransportException` con el mensaje de Hermaily, el código de error y el estado HTTP, por ejemplo
`Unable to send an email: Invalid API key (code unauthorized, HTTP 401).` Códigos: `unauthorized`, `forbidden`,
`validation`, `quota_exceeded`, `rate_limited`, `internal`.

Un `202` significa aceptado, no entregado. Si todos los destinatarios están en la lista de supresión, Hermaily responde
igualmente `202` (estado `suppressed`) y no se envía nada; sigue los mensajes con webhooks.

Por SMTP, cada `TagHeader` se convierte en una cabecera `X-Hermaily-Tag`, y `X-Hermaily-Stream: broadcast` elige el flujo masivo. El
relay SMTP no tiene campo de metadatos ni reescribe enlaces (no hay seguimiento de clics); para eso, usa la API.

## Webhooks

Hermaily firma cada webhook con `X-Hermaily-Signature: t=<segundos unix>,v1=<hex de HMAC-SHA256(secreto, "<t>." + cuerpo)>`.
`WebhookSignatureVerifier` la comprueba sobre el cuerpo en crudo, en tiempo constante, y rechaza firmas de hace más de
5 minutos (configurable; `0` desactiva la comprobación). Todos los formatos de webhook llevan esta cabecera, así que el
verificador sirve sea cual sea el formato elegido en el panel. `WebhookParser` lee el formato nativo en un
`WebhookEvent`.

```php
use Hermaily\Mailer\Webhook\EventType;
use Hermaily\Mailer\Webhook\Exception\InvalidSignatureException;
use Hermaily\Mailer\Webhook\WebhookParser;
use Hermaily\Mailer\Webhook\WebhookSignatureVerifier;

$parser = new WebhookParser(new WebhookSignatureVerifier($_ENV['HERMAILY_WEBHOOK_SECRET']));

try {
    $event = $parser->verifyAndParse(file_get_contents('php://input'), $_SERVER['HTTP_X_HERMAILY_SIGNATURE'] ?? '');
} catch (InvalidSignatureException) {
    http_response_code(401);
    exit;
}

if (EventType::Bounce === $event->eventType()) {
    // $event->recipient, $event->data['diagnostic'], $event->message->metadata['order_id'] ...
}
http_response_code(204);
```

Tipos de evento: `send`, `delivery`, `delivery_delay`, `bounce`, `complaint`, `reject`, `open`, `click`,
`rendering_failure`, `unsubscribe`. La entrega es al menos una vez: usa `$event->id` para descartar duplicados.

**Symfony.** Configura el secreto e inyecta `WebhookParser` (o `WebhookSignatureVerifier`) en tu controlador:

```yaml
# config/packages/hermaily_mailer.yaml
hermaily_mailer:
    webhook:
        secret: '%env(HERMAILY_WEBHOOK_SECRET)%'
        # tolerance: 300
```

```php
#[Route('/webhooks/hermaily', methods: ['POST'])]
public function __invoke(Request $request, WebhookParser $parser): Response
{
    try {
        $event = $parser->verifyAndParse($request->getContent(), (string) $request->headers->get('X-Hermaily-Signature'));
    } catch (InvalidSignatureException) {
        return new Response('', 401);
    }
    // ...
    return new Response('', 204);
}
```

**Laravel.** Añade el secreto en `config/services.php` y excluye la ruta de la protección CSRF (o ponla en
`routes/api.php`):

```php
'hermaily' => [
    'webhook_secret' => env('HERMAILY_WEBHOOK_SECRET'),
    // 'webhook_tolerance' => 300,
],
```

```php
Route::post('/webhooks/hermaily', function (Request $request, WebhookParser $parser) {
    try {
        $event = $parser->verifyAndParse($request->getContent(), (string) $request->header('X-Hermaily-Signature'));
    } catch (InvalidSignatureException) {
        abort(401);
    }
    // ...
    return response()->noContent();
});
```

Para probar tu endpoint, `$verifier->sign($body)` devuelve la cabecera que enviaría Hermaily.

## PHP sin framework

```php
use Hermaily\Mailer\Transport\HermailyApiTransport;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mime\Email;

$transport = new HermailyApiTransport($_ENV['HERMAILY_API_KEY']);
$sent = $transport->send(
    (new Email())->from('hola@acme.example')->to('lucia@example.com')->subject('Hola')->text('Hola, Lucía')
);
echo $sent?->getMessageId();

// o desde un DSN, con el Mailer de Symfony
$transport = (new Symfony\Component\Mailer\Transport([new Hermaily\Mailer\Transport\HermailyTransportFactory()]))
    ->fromString('hermaily+api://'.$_ENV['HERMAILY_API_KEY'].'@default');
$mailer = new Mailer($transport);
```

## Desarrollo

```bash
composer install
composer test      # PHPUnit
composer phpstan   # PHPStan, nivel max
composer cs        # PHP CS Fixer (sin aplicar cambios)
```

## Licencia

MIT. Ver [LICENSE](LICENSE).
