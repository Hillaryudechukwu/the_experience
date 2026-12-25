<?php

declare(strict_types=1);

namespace App\Domains\Bookings\Services;

use App\Domains\Bookings\Models\IdempotencyKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Ownership of one in-progress operation, fenced by a token.
 *
 * Whoever holds the current token is the only worker that may finish the
 * operation. A worker that renews regularly is never taken over as stale; a
 * worker whose lease was taken over (because it stopped renewing) finds its
 * token gone and cannot complete, so it can never publish over the new
 * owner's result. The token lives in the key's own response column while the
 * operation runs, so no other storage is needed.
 */
final class IdempotencyLease
{
    public function __construct(
        public readonly string $keyId,
        public readonly string $token,
    ) {}

    /** Heartbeat: proves the worker is alive. False once the lease is lost. */
    public function renew(): bool
    {
        return IdempotencyKey::query()
            ->whereKey($this->keyId)
            ->where('status', 'in_progress')
            ->where('response->lease', $this->token)
            ->update(['locked_at' => CarbonImmutable::now()]) === 1;
    }

    public function holds(): bool
    {
        return IdempotencyKey::query()
            ->whereKey($this->keyId)
            ->where('status', 'in_progress')
            ->where('response->lease', $this->token)
            ->exists();
    }

    /**
     * Record the result as this operation's, inside the caller's
     * transaction, so the result and the ownership check commit together.
     *
     * @throws LeaseLost
     */
    public function completeWithin(array $response): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Complete a lease inside the transaction that writes its result.');
        }

        $row = IdempotencyKey::query()->whereKey($this->keyId)->lockForUpdate()->first();
        if ($row === null || $row->status !== 'in_progress' || ($row->response['lease'] ?? null) !== $this->token) {
            throw new LeaseLost('This operation is no longer owned by this worker.');
        }

        $row->update(['status' => 'completed', 'response' => $response + ['lease' => $this->token]]);
    }
}
