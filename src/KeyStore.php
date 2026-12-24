<?php

declare(strict_types=1);

namespace AliMirzaei\Idempotency;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

class KeyStore
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * The primary key decides the winner, so two simultaneous requests cannot both
     * acquire it. An expired row is taken over with a compare-and-swap on its owner.
     */
    public function claim(string $id, string $fingerprint, int $lockSeconds): Claim
    {
        $owner = (string) Str::uuid();
        $fresh = [
            'fingerprint' => $fingerprint,
            'owner' => $owner,
            'response_status' => null,
            'response_headers' => null,
            'response_body' => null,
            'expires_at' => $this->now() + $lockSeconds,
        ];

        if ($this->table()->insertOrIgnore(['id' => $id, ...$fresh]) === 1) {
            return Claim::acquired($owner);
        }

        $row = $this->table()->where('id', $id)->first();

        if ($row === null) {
            // The first request failed and released the key a moment ago.
            return Claim::rejected(ClaimResult::InProgress);
        }

        if ((int) $row->expires_at <= $this->now()) {
            $won = $this->table()->where('id', $id)->where('owner', $row->owner)->update($fresh);

            return $won === 1 ? Claim::acquired($owner) : Claim::rejected(ClaimResult::InProgress);
        }

        if (! hash_equals((string) $row->fingerprint, $fingerprint)) {
            return Claim::rejected(ClaimResult::DifferentRequest);
        }

        if ($row->response_status === null) {
            return Claim::rejected(ClaimResult::InProgress);
        }

        /** @var array<string, string> $headers */
        $headers = json_decode((string) $row->response_headers, true, flags: JSON_THROW_ON_ERROR);

        return Claim::replay((int) $row->response_status, $headers, (string) $row->response_body);
    }

    /**
     * Matching the owner stops a slow request from overwriting the result of the
     * request that replaced it.
     *
     * @param  array<string, string>  $headers
     */
    public function complete(string $id, string $owner, int $status, array $headers, string $body, int $ttlSeconds): void
    {
        $this->table()->where('id', $id)->where('owner', $owner)->update([
            'response_status' => $status,
            'response_headers' => json_encode((object) $headers, JSON_THROW_ON_ERROR),
            'response_body' => $body,
            'expires_at' => $this->now() + $ttlSeconds,
        ]);
    }

    public function release(string $id, string $owner): void
    {
        $this->table()->where('id', $id)->where('owner', $owner)->delete();
    }

    public function prune(): int
    {
        return $this->table()->where('expires_at', '<=', $this->now())->delete();
    }

    private function table(): Builder
    {
        return $this->db->table('idempotency_keys');
    }

    private function now(): int
    {
        return (int) now()->getTimestamp();
    }
}
