# gregorbg/logman

A PSR-3 logger (`Psr\Log\AbstractLogger`) that sends log entries to a logman server: a
small log server with a web interface, which receives entries over connect-rpc
(`log.v1.LogService/Ingest`) authenticated with API tokens. It also gets
[browser grants](#browser-grants) for your web pages to send logs with.

```sh
composer require gregorbg/logman
```

> This repository is a read-only mirror, published automatically on each release. Changes
> are made in the logman repository.

## Symfony

The class carries `#[AsAlias(LoggerInterface::class)]`, and every constructor argument has
`#[Autowire(env: …)]`, so the only setup is registering the package's classes and the
environment:

```yaml
# config/services.yaml
services:
    _defaults:
        autowire: true
        autoconfigure: true

    Logman\:
        resource: '../vendor/gregorbg/logman/src/'
```

```sh
# .env.local
LOGMAN_URL=https://logs.example.com
LOGMAN_TOKEN=lgm_…            # the server's web interface → Tokens
LOGMAN_APP=shop               # optional: the app name shown in logman (default: the token's name)
LOGMAN_CHANNEL=http           # optional
LOGMAN_TIMEOUT=2              # optional: seconds per batch
```

Every service that asks for `Psr\Log\LoggerInterface` now gets `Logman\LogmanLogger`.
`#[AsAlias]` only applies to classes registered through `resource:` as above. If another
bundle (e.g. MonologBundle) also defines the `LoggerInterface` alias, set it explicitly:
`Psr\Log\LoggerInterface: '@Logman\LogmanLogger'`.

## Without a framework

```php
$logger = new Logman\LogmanLogger('https://logs.example.com', 'lgm_…', app: 'shop');
$logger->error('Checkout failed for order {id}', ['id' => 42, 'exception' => $e]);
```

## Traces

A trace groups the entries of one request, job or other unit of work: the web interface shows
all entries of a trace when you click its badge. Use a request id, an OpenTelemetry trace id
or any other string (at most 200 bytes).

```php
$logger->setTrace($request->headers->get('X-Request-Id')); // entries from now on
$logger->info('Checkout started');

$job = $logger->withTrace('import-' . $importId); // a logger for one job
$job->warning('Row {row} skipped', ['row' => 17]);
```

`setTrace()` applies to what is logged afterwards; `reset()` (between requests in Symfony
workers) clears it. `withTrace()` returns a logger whose entries have that trace and are sent
together with the original's; the original keeps its own trace. Without a trace nothing
changes: entries are sent exactly as before.

## Browser grants

Web pages log with the TypeScript package (`@gregorbg/logman`), but shouldn't hold an API token,
which anyone could copy from the page. Instead, your backend gets a short-lived browser grant
for each browser and hands it to the page, which sends logs with it. Your endpoint decides who
gets one; the grant fixes the app, the most severe level and how many entries a minute the page
may send. See [Browser grants](../../README.md#browser-grants) for the details, and what to do on
public sites.

First allow the token to issue grants: web interface → *API tokens* → *Browser grants*. Then
answer grants from an endpoint, here with Symfony:

```php
use App\Entity\User;
use Logman\LogmanLogger;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class LogmanGrantController extends AbstractController
{
    #[Route('/logman-grant', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED')]
    public function __invoke(#[CurrentUser] User $user, LogmanLogger $logman): JsonResponse
    {
        $grant = $logman->browserGrant(subject: (string) $user->getId(), app: 'shop-web');

        // {"grant":"lgg_…","expiresAt":"…"}: what the TypeScript package's grantUrl expects.
        return new JsonResponse($grant, headers: ['Cache-Control' => 'no-store']);
    }
}
```

or without a framework:

```php
header('Cache-Control: no-store');
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    exit;
}
header('Content-Type: application/json');
echo json_encode($logger->browserGrant(subject: (string) $_SESSION['user_id'], app: 'shop-web'));
```

In the page: `new LogmanLogger({ url: "https://logs.example.com", grantUrl: "/logman-grant" })`.

`browserGrant()` takes, all optional:

| Parameter | Default | |
|---|---|---|
| `subject` | none | Who the browser belongs to, e.g. a user id: stored and shown with its entries |
| `app` | the logger's app, else the token's name | The app its entries are logged under |
| `channel` | the page's | Pins the channel of its entries |
| `maxLevel` | `LogLevel::ERROR` | More severe entries are stored at this level |
| `ttl` | 900 | Seconds the grant is valid, 60 to 3600 |
| `entriesPerMinute` | 60 | 1 to 1000; more are dropped |

Unlike logging, it throws a `RuntimeException` when the server refuses (the token may not issue
grants, this server isn't an allowed source, …) or can't be reached.

## Behaviour

- Requests are built from message classes generated from the server's proto files
  (`gen/`, namespace `Logman\Gen`) and sent as binary protobuf over the Connect protocol.
  The pure-PHP `google/protobuf` runtime is enough; the `protobuf` extension makes it faster.

- Entries are buffered and sent in batches: at 50 entries, immediately for `error` and
  worse, on `reset()` (Symfony calls it between requests in long-running workers), and when
  the process ends.
- Logging never throws because of the server: when a batch can't be delivered, the reason
  goes to PHP's `error_log` and the batch is dropped. Unknown levels throw
  `Psr\Log\InvalidArgumentException`, as PSR-3 requires.
- `{placeholders}` in messages are replaced from the context. Context values are made
  JSON-safe: exceptions become class, message, code, file, trace and previous; dates are
  RFC 3339; enums, `JsonSerializable` and `Stringable` objects are converted; other objects
  become `[object Class]`.

## Development

`gen/` holds the message classes generated from logman's proto files; it is never edited
by hand. Tests: `composer install && vendor/bin/phpunit`.

## License

MIT
