# gregorbg/logman

A PSR-3 logger (`Psr\Log\AbstractLogger`) that sends log entries to a logman server: a
small log server with a web interface, which receives entries over connect-rpc
(`log.v1.LogService/Ingest`) authenticated with API tokens.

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
