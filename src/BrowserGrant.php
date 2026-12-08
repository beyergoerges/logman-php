<?php

declare(strict_types=1);

namespace Logman;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A browser grant (LogmanLogger::browserGrant()): a short-lived credential a browser sends
 * logs with instead of an API token. Answer it as JSON from your endpoint
 * (json_encode($grant), or new JsonResponse($grant) in Symfony): that is what the
 * TypeScript package's grantUrl expects.
 */
#[Exclude]
final class BrowserGrant implements \JsonSerializable
{
    public function __construct(
        /** lgg_… */
        public readonly string $grant,
        public readonly \DateTimeImmutable $expiresAt,
    ) {
    }

    /** @return array{grant: string, expiresAt: string} */
    public function jsonSerialize(): array
    {
        return [
            'grant' => $this->grant,
            'expiresAt' => $this->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }
}
