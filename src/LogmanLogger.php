<?php

declare(strict_types=1);

namespace Logman;

use Google\Protobuf\Struct;
use Google\Protobuf\Timestamp;
use Logman\Gen\Log\V1\CreateBrowserGrantRequest;
use Logman\Gen\Log\V1\CreateBrowserGrantResponse;
use Logman\Gen\Log\V1\Entry;
use Logman\Gen\Log\V1\IngestRequest;
use Logman\Gen\Log\V1\Level;
use Psr\Log\AbstractLogger;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * PSR-3 logger that sends entries to a logman server: log.v1.LogService/Ingest over the
 * Connect protocol, as binary protobuf. The message classes in Logman\Gen are generated
 * by buf from packages/proto (never edit them).
 *
 * Entries are buffered and sent in batches: when 50 have collected, right away for
 * "error" and worse, on reset() (Symfony calls it between requests in long-running
 * workers) and when the process ends. Sending never throws: if the server can't be
 * reached, the failure goes to PHP's error_log and the entries are dropped.
 *
 * Entries of one request, job or other unit of work can share a trace (setTrace() or
 * withTrace()): the web interface shows all entries of a trace together.
 *
 * browserGrant() gets a short-lived grant for a browser to send logs with (the TypeScript
 * package), so pages never hold the API token.
 *
 * In Symfony, the attributes make this the LoggerInterface service, configured by the
 * environment: LOGMAN_URL, LOGMAN_TOKEN and optionally LOGMAN_APP, LOGMAN_CHANNEL and
 * LOGMAN_TIMEOUT (seconds).
 */
#[AsAlias(LoggerInterface::class)]
class LogmanLogger extends AbstractLogger implements ResetInterface
{
    public const INGEST_PATH = '/api/log.v1.LogService/Ingest';
    public const GRANT_PATH = '/api/log.v1.LogService/CreateBrowserGrant';

    private const LEVELS = [
        LogLevel::EMERGENCY => Level::LEVEL_EMERGENCY,
        LogLevel::ALERT => Level::LEVEL_ALERT,
        LogLevel::CRITICAL => Level::LEVEL_CRITICAL,
        LogLevel::ERROR => Level::LEVEL_ERROR,
        LogLevel::WARNING => Level::LEVEL_WARNING,
        LogLevel::NOTICE => Level::LEVEL_NOTICE,
        LogLevel::INFO => Level::LEVEL_INFO,
        LogLevel::DEBUG => Level::LEVEL_DEBUG,
    ];

    /** Levels sent right away instead of waiting for the batch. */
    private const URGENT = [LogLevel::EMERGENCY, LogLevel::ALERT, LogLevel::CRITICAL, LogLevel::ERROR];

    private const BATCH_SIZE = 50;
    private const MAX_DEPTH = 8;

    private const JSON_FLAGS = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE
        | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION;

    /** @var list<Entry> */
    private array $buffer = [];
    private bool $shutdownRegistered = false;
    private bool $sending = false;
    private ?string $trace = null;
    /** The logger withTrace() was called on: it holds the buffer. */
    private ?self $root = null;
    private readonly string $serverUrl;
    private readonly float $timeout;

    /**
     * @param string                $serverUrl base URL of the logman server, e.g. https://logs.example.com
     * @param string                $token     API token (lgm_…) from the server's web interface or `logman token create`
     * @param string|null           $app       name of the application the logs come from (default: the token's name)
     * @param string|null           $channel   optional sub-division of the app (e.g. "http", "worker")
     * @param float|int|string|null $timeout   seconds to wait for the server per batch (default 2)
     */
    public function __construct(
        #[Autowire(env: 'LOGMAN_URL')]
        string $serverUrl,
        #[Autowire(env: 'LOGMAN_TOKEN')]
        private readonly string $token,
        #[Autowire(env: 'default::LOGMAN_APP')]
        private readonly ?string $app = null,
        #[Autowire(env: 'default::LOGMAN_CHANNEL')]
        private readonly ?string $channel = null,
        #[Autowire(env: 'default::LOGMAN_TIMEOUT')]
        float|int|string|null $timeout = null,
    ) {
        $this->serverUrl = rtrim($serverUrl, '/');
        $this->timeout = (null === $timeout || '' === $timeout) ? 2.0 : max(0.1, (float) $timeout);
    }

    public function __destruct()
    {
        $this->flush();
    }

    /**
     * @param mixed               $level
     * @param array<mixed, mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if (!\is_string($level) || !isset(self::LEVELS[$level])) {
            throw new InvalidArgumentException(sprintf('Unknown log level "%s".', get_debug_type($level) === 'string' ? $level : get_debug_type($level)));
        }

        $entry = (new Entry())
            ->setTime(self::now())
            ->setLevel(self::LEVELS[$level])
            ->setMessage(self::interpolate((string) $message, $context));
        if ([] !== $context) {
            $entry->setContext(self::struct($context));
        }
        if (null !== $this->channel && '' !== $this->channel) {
            $entry->setChannel($this->channel);
        }
        if (null !== $this->trace) {
            $entry->setTrace($this->trace);
        }
        $batch = $this->root ?? $this;
        $batch->buffer[] = $entry;

        if (!$batch->shutdownRegistered) {
            $batch->shutdownRegistered = true;
            register_shutdown_function($batch->flush(...));
        }
        if (\count($batch->buffer) >= self::BATCH_SIZE || \in_array($level, self::URGENT, true)) {
            $batch->flush();
        }
    }

    /**
     * The trace of the entries logged from now on: e.g. a request id or an OpenTelemetry
     * trace id; null or '' for none. reset() clears it (Symfony calls it between requests).
     */
    public function setTrace(?string $trace): void
    {
        $this->trace = (null === $trace || '' === $trace) ? null : $trace;
    }

    public function getTrace(): ?string
    {
        return $this->trace;
    }

    /**
     * A logger whose entries have this trace; it sends them together with this logger's
     * (same batches, same settings). This logger's own trace stays as it is.
     */
    public function withTrace(?string $trace): static
    {
        $traced = clone $this;
        $traced->root = $this->root ?? $this;
        $traced->buffer = [];
        $traced->setTrace($trace);

        return $traced;
    }

    /**
     * Gets a browser grant from the server: a short-lived credential for a browser to send
     * logs with (the TypeScript package's grantUrl), so the page never holds the API token.
     * Call it in an endpoint of your own and answer the result as JSON; decide there who may
     * have one. The token has to be allowed to issue grants (web interface → API tokens),
     * and this server has to be an allowed source. Unlike logging, this throws when it fails.
     *
     * @param string|null $subject          who the browser belongs to, e.g. a user id: stored and shown with its entries (better an id than an email)
     * @param string|null $app              the app its entries are logged under (default: this logger's app, else the token's name)
     * @param string|null $channel          pins the channel of its entries (default: the browser chooses)
     * @param string|null $maxLevel         the most severe level it may send, a Psr\Log\LogLevel (default: error); more severe entries are stored at it
     * @param int|null    $ttl              seconds the grant is valid, 60 to 3600 (default 900)
     * @param int|null    $entriesPerMinute entries it may send a minute, 1 to 1000 (default 60); more are dropped
     *
     * @throws InvalidArgumentException for an unknown level
     * @throws \RuntimeException        when the server refuses or can't be reached
     */
    public function browserGrant(
        ?string $subject = null,
        ?string $app = null,
        ?string $channel = null,
        ?string $maxLevel = null,
        ?int $ttl = null,
        ?int $entriesPerMinute = null,
    ): BrowserGrant {
        if (null !== $maxLevel && !isset(self::LEVELS[$maxLevel])) {
            throw new InvalidArgumentException(sprintf('Unknown log level "%s".', $maxLevel));
        }
        $request = (new CreateBrowserGrantRequest())
            ->setApp($app ?? $this->app ?? '')
            ->setChannel($channel ?? '')
            ->setMaxLevel(null === $maxLevel ? Level::LEVEL_UNSPECIFIED : self::LEVELS[$maxLevel])
            ->setSubject($subject ?? '')
            ->setTtlSeconds($ttl ?? 0)
            ->setEntriesPerMinute($entriesPerMinute ?? 0);
        $response = new CreateBrowserGrantResponse();
        $response->mergeFromString($this->post(self::GRANT_PATH, $request->serializeToString()));
        $expiresAt = $response->getExpiresAt();
        if ('' === $response->getGrant() || null === $expiresAt) {
            throw new \RuntimeException('logman answered no browser grant');
        }

        return new BrowserGrant($response->getGrant(), \DateTimeImmutable::createFromMutable($expiresAt->toDateTime()));
    }

    /** Sends the buffered entries. */
    public function flush(): void
    {
        if (null !== $this->root) {
            $this->root->flush();

            return;
        }
        if ([] === $this->buffer || $this->sending) {
            return;
        }
        $entries = $this->buffer;
        $this->buffer = [];
        $this->sending = true;
        try {
            $request = (new IngestRequest())->setEntries($entries);
            if (null !== $this->app && '' !== $this->app) {
                $request->setApp($this->app);
            }
            $this->send($request);
        } catch (\Throwable $e) {
            error_log(sprintf('logman: dropped %d log entries: %s', \count($entries), $e->getMessage()));
        } finally {
            $this->sending = false;
        }
    }

    /** Sends the buffered entries and clears the trace. */
    public function reset(): void
    {
        $this->flush();
        $this->trace = null;
    }

    /**
     * POSTs one batch to the server. Throws when it isn't accepted.
     */
    protected function send(IngestRequest $request): void
    {
        $this->post(self::INGEST_PATH, $request->serializeToString());
    }

    /**
     * POSTs a binary protobuf message to a procedure of the server and returns the answer's
     * body. Throws when the server doesn't answer 200.
     */
    protected function post(string $path, string $body): string
    {
        $endpoint = $this->serverUrl . $path;
        $ch = curl_init($endpoint);
        if (false === $ch) {
            throw new \RuntimeException('curl_init failed');
        }
        curl_setopt_array($ch, [
            \CURLOPT_POST => true,
            \CURLOPT_POSTFIELDS => $body,
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_HTTPHEADER => [
                'Content-Type: application/proto',
                'Connect-Protocol-Version: 1',
                'Authorization: Bearer ' . $this->token,
                'User-Agent: logman-php',
            ],
            \CURLOPT_TIMEOUT_MS => (int) ($this->timeout * 1000),
            \CURLOPT_CONNECTTIMEOUT_MS => (int) min($this->timeout * 1000, 1000),
            \CURLOPT_NOSIGNAL => true,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, \CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        if (false === $response || !\is_string($response)) {
            throw new \RuntimeException(sprintf('%s: %s', $endpoint, $error));
        }
        if (200 !== $status) {
            // Connect sends errors of unary calls as JSON, whatever the request's encoding.
            $detail = json_decode($response, true)['message'] ?? $response;
            throw new \RuntimeException(sprintf('%s answered %d: %s', $endpoint, $status, \is_string($detail) ? trim($detail) : ''));
        }

        return $response;
    }

    /**
     * Replaces {placeholders} in the message with context values (PSR-3 §1.2).
     *
     * @param array<mixed, mixed> $context
     */
    private static function interpolate(string $message, array $context): string
    {
        if (!str_contains($message, '{')) {
            return $message;
        }
        $replace = [];
        foreach ($context as $key => $value) {
            if (\is_float($value)) {
                $replace['{' . $key . '}'] = self::floatString($value);
            } elseif (null === $value || \is_scalar($value) || $value instanceof \Stringable) {
                $replace['{' . $key . '}'] = \is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            } elseif ($value instanceof \DateTimeInterface) {
                $replace['{' . $key . '}'] = $value->format(\DateTimeInterface::RFC3339);
            } elseif (\is_object($value)) {
                $replace['{' . $key . '}'] = '[object ' . $value::class . ']';
            } else {
                $replace['{' . $key . '}'] = '[' . get_debug_type($value) . ']';
            }
        }

        return strtr($message, $replace);
    }

    private static function now(): Timestamp
    {
        [$micro, $seconds] = explode(' ', microtime());

        return (new Timestamp())->setSeconds((int) $seconds)->setNanos((int) round((float) $micro * 1e6) * 1000 % 1_000_000_000);
    }

    /**
     * The context as a google.protobuf.Struct (always an object, even for list-shaped context).
     *
     * @param array<mixed, mixed> $context
     */
    private static function struct(array $context): Struct
    {
        $struct = new Struct();
        try {
            $json = json_encode((object) self::normalize($context, 0), self::JSON_FLAGS);
            $struct->mergeFromJsonString(false === $json ? '{}' : $json);
        } catch (\Throwable $e) {
            $struct = new Struct();
            $struct->mergeFromJsonString((string) json_encode(['_logman' => 'context could not be encoded: ' . $e->getMessage()], self::JSON_FLAGS));
        }

        return $struct;
    }

    private static function floatString(float $value): string
    {
        return match (true) {
            is_nan($value) => 'NAN',
            is_infinite($value) => $value > 0 ? 'INF' : '-INF',
            default => (string) $value,
        };
    }

    /** Turns context values into something JSON can carry. */
    private static function normalize(mixed $value, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            return '[too deep]';
        }

        return match (true) {
            null === $value, \is_bool($value), \is_int($value), \is_string($value) => $value,
            \is_float($value) => is_finite($value) ? $value : self::floatString($value),
            \is_array($value) => array_map(static fn (mixed $v): mixed => self::normalize($v, $depth + 1), $value),
            $value instanceof \Throwable => self::normalizeThrowable($value, $depth),
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::RFC3339_EXTENDED),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \UnitEnum => $value->name,
            $value instanceof \JsonSerializable => self::normalize($value->jsonSerialize(), $depth + 1),
            $value instanceof \Stringable => (string) $value,
            \is_object($value) => '[object ' . $value::class . ']',
            default => '[' . get_debug_type($value) . ']',
        };
    }

    /** @return array<string, mixed> */
    private static function normalizeThrowable(\Throwable $e, int $depth): array
    {
        $out = [
            'class' => $e::class,
            'message' => $e->getMessage(),
            'code' => $e->getCode(),
            'file' => $e->getFile() . ':' . $e->getLine(),
            'trace' => $e->getTraceAsString(),
        ];
        if (null !== $e->getPrevious()) {
            $out['previous'] = self::normalize($e->getPrevious(), $depth + 1);
        }

        return $out;
    }
}
