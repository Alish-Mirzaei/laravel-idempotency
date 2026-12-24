<?php

declare(strict_types=1);

namespace AliMirzaei\Idempotency;

/** The result of trying to claim a key. */
final readonly class Claim
{
    /** @param array<string, string> $headers */
    private function __construct(
        public ClaimResult $result,
        public string $owner = '',
        public int $status = 0,
        public array $headers = [],
        public string $body = '',
    ) {}

    public static function acquired(string $owner): self
    {
        return new self(ClaimResult::Acquired, $owner);
    }

    public static function rejected(ClaimResult $result): self
    {
        return new self($result);
    }

    /** @param array<string, string> $headers */
    public static function replay(int $status, array $headers, string $body): self
    {
        return new self(ClaimResult::Replay, '', $status, $headers, $body);
    }
}
