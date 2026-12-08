<?php

declare(strict_types=1);

namespace Logman\Tests;

use Logman\Gen\Log\V1\IngestRequest;
use Logman\LogmanLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\InvalidArgumentException;

final class LogmanLoggerTest extends TestCase
{
    /** @return LogmanLogger&object{bodies: list<array<string, mixed>>} */
    private function logger(?string $app = 'shop', ?string $channel = null): LogmanLogger
    {
        return new class('http://logs.test/', 'lgm_test', $app, $channel) extends LogmanLogger {
            /** @var list<array<string, mixed>> */
            public array $bodies = [];

            /** Records each batch after a round trip through the binary encoding. */
            protected function send(IngestRequest $request): void
            {
                $decoded = new IngestRequest();
                $decoded->mergeFromString($request->serializeToString());
                $this->bodies[] = json_decode($decoded->serializeToJsonString(), true, flags: \JSON_THROW_ON_ERROR);
            }
        };
    }

    public function testBuffersUntilFlush(): void
    {
        $logger = $this->logger();
        $logger->info('one');
        $logger->debug('two');
        self::assertSame([], $logger->bodies);

        $logger->flush();
        self::assertCount(1, $logger->bodies);
        self::assertSame('shop', $logger->bodies[0]['app']);
        self::assertSame(['LEVEL_INFO', 'LEVEL_DEBUG'], array_column($logger->bodies[0]['entries'], 'level'));
        $time = new \DateTimeImmutable($logger->bodies[0]['entries'][0]['time']);
        self::assertEqualsWithDelta(microtime(true), (float) $time->format('U.u'), 5.0);
    }

    public function testErrorsAreSentRightAway(): void
    {
        $logger = $this->logger();
        $logger->info('before');
        $logger->error('broken');
        self::assertCount(1, $logger->bodies);
        self::assertSame(['before', 'broken'], array_column($logger->bodies[0]['entries'], 'message'));
    }

    public function testResetFlushes(): void
    {
        $logger = $this->logger();
        $logger->notice('x');
        $logger->reset();
        self::assertCount(1, $logger->bodies);
    }

    public function testTraces(): void
    {
        $logger = $this->logger();
        $logger->info('without');
        $logger->setTrace('req-1');
        $logger->info('first request');
        $job = $logger->withTrace('job-9');
        $job->info('in the job');
        $logger->info('first request again');
        $logger->setTrace('');
        $logger->info('without again');
        self::assertSame([], $logger->bodies);
        $job->flush();

        self::assertCount(1, $logger->bodies);
        $entries = $logger->bodies[0]['entries'];
        self::assertSame(
            [null, 'req-1', 'job-9', 'req-1', null],
            array_map(static fn (array $e): ?string => $e['trace'] ?? null, $entries),
        );
        self::assertSame('job-9', $job->getTrace());
        self::assertNull($logger->getTrace());

        $logger->setTrace('req-2');
        $logger->reset();
        self::assertNull($logger->getTrace());

        $job->error('urgent from the job');
        self::assertCount(2, $logger->bodies);
        self::assertSame('job-9', $logger->bodies[1]['entries'][0]['trace']);
    }

    public function testInterpolatesAndNormalizesContext(): void
    {
        $logger = $this->logger(channel: 'http');
        $logger->warning('User {user} failed {count} times ({nan})', [
            'user' => 'ada',
            'count' => 3,
            'at' => new \DateTimeImmutable('2026-01-02T03:04:05Z'),
            'exception' => new \RuntimeException('nope', 7, new \LogicException('root')),
            'obj' => new \stdClass(),
            'nan' => \NAN,
        ]);
        $logger->flush();

        $entry = $logger->bodies[0]['entries'][0];
        self::assertSame('User ada failed 3 times (NAN)', $entry['message']);
        self::assertSame('http', $entry['channel']);
        self::assertSame('2026-01-02T03:04:05.000+00:00', $entry['context']['at']);
        self::assertSame(\RuntimeException::class, $entry['context']['exception']['class']);
        self::assertEquals(7, $entry['context']['exception']['code']);
        self::assertSame('root', $entry['context']['exception']['previous']['message']);
        self::assertSame('[object stdClass]', $entry['context']['obj']);
        self::assertSame('NAN', $entry['context']['nan']);
    }

    public function testEmptyContextIsOmittedAndListContextIsAnObject(): void
    {
        $logger = $this->logger(app: null);
        $logger->info('plain');
        $logger->info('list', ['a', 'b']);
        $logger->flush();

        self::assertArrayNotHasKey('app', $logger->bodies[0]);
        self::assertArrayNotHasKey('context', $logger->bodies[0]['entries'][0]);
        // json_decode(assoc) can't show it, so check the raw shape: {"0":"a","1":"b"}.
        self::assertSame(['0' => 'a', '1' => 'b'], $logger->bodies[0]['entries'][1]['context']);
    }

    public function testUnknownLevelThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->logger()->log('verbose', 'x');
    }

    public function testSendFailuresDoNotThrow(): void
    {
        $logger = new LogmanLogger('http://127.0.0.1:1', 'lgm_test', timeout: 0.2);
        $log = tempnam(sys_get_temp_dir(), 'logman');
        $previous = ini_set('error_log', $log);
        try {
            $logger->error('nobody listens');
        } finally {
            ini_set('error_log', (string) $previous);
        }
        self::assertStringContainsString('logman: dropped 1 log entries', (string) file_get_contents($log));
        unlink($log);
    }
}
