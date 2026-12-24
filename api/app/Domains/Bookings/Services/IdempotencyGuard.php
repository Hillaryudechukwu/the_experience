<?php

declare(strict_types=1);

namespace App\Domains\Bookings\Services;

use App\Domains\Bookings\Models\IdempotencyKey;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Exactly-once semantics for provider and payment calls (spec s9.4, s23.1).
 *
 * The same key with the same request body replays the stored response; the same
 * key with a different body is a client bug and is rejected loudly.
 */
class IdempotencyGuard
{
    /**
     * @param  Closure|null  $isRetryable  given the response, may this key be used again?
     * @param  int|null  $staleAfterSeconds  an in-progress key not renewed for this long
     *                                       is taken over, for work whose process can die
     *                                       without reaching the catch below. Null (bookings)
     *                                       never expires one: a supplier call may still land.
     * @param  bool  $leased  hand the operation an IdempotencyLease: it renews to stay
     *                        alive and completes inside its own transaction, and a worker
     *                        that lost its lease can neither complete nor mark it failed.
     */
    public function run(
        string $scope,
        string $key,
        array $request,
        Closure $operation,
        ?Closure $isRetryable = null,
        ?int $staleAfterSeconds = null,
        bool $leased = false,
    ): array {
        $hash = hash('sha256', json_encode($request, JSON_THROW_ON_ERROR));

        $existing = IdempotencyKey::where('scope', $scope)->where('key', $key)->first();

        if ($existing !== null) {
            if ($existing->request_hash !== $hash) {
                throw new RuntimeException("Idempotency key '{$key}' was reused with a different request body.");
            }

            if ($existing->status === 'completed') {
                return ['replayed' => true, 'response' => $existing->response];
            }

            if ($existing->status === 'in_progress') {
                $stale = $staleAfterSeconds !== null
                    && $existing->locked_at !== null
                    && CarbonImmutable::parse($existing->locked_at)->addSeconds($staleAfterSeconds)->isPast();

                /* Take over only if nobody else did first (the row must still
                   carry the lock time we read), and claim it in the same
                   statement, so two takers can never both own it. */
                $token = (string) Str::uuid();
                $taken = $stale && IdempotencyKey::whereKey($existing->getKey())
                    ->where('status', 'in_progress')
                    ->where('locked_at', $existing->getRawOriginal('locked_at'))
                    ->update([
                        'locked_at' => CarbonImmutable::now(),
                        'response' => json_encode(['lease' => $token]),
                    ]) === 1;

                if (! $taken) {
                    throw new RuntimeException("Idempotency key '{$key}' is already in progress.");
                }

                return $this->perform($existing->fresh(), $token, $operation, $isRetryable, $leased);
            }
        }

        /*
         * A previous attempt that failed is exactly what a retry is for.
         *
         * Only 'completed' and 'in_progress' were handled, so a 'failed' key
         * fell through to the insert below, collided with the unique index on
         * (scope, key), and was reported as already in progress — permanently.
         * A traveller whose booking failed because a supplier timed out could
         * never try that booking again, which is the opposite of what
         * idempotency is meant to buy them.
         *
         * Retrying is safe because the same key is handed to the supplier as
         * their idempotency header: if the failure happened after they had
         * already accepted it, they return the original rather than booking it
         * twice.
         */
        $token = (string) Str::uuid();

        if ($existing !== null && $existing->status === 'failed') {
            /* Retake only if it is still failed: a concurrent retry may have
               claimed it a moment ago. */
            $claimed = IdempotencyKey::whereKey($existing->getKey())
                ->where('status', 'failed')
                ->update([
                    'status' => 'in_progress',
                    'locked_at' => CarbonImmutable::now(),
                    'response' => $leased ? json_encode(['lease' => $token]) : null,
                ]) === 1;

            if (! $claimed) {
                throw new RuntimeException("Idempotency key '{$key}' is already in progress.");
            }

            $record = $existing->fresh();
        } else {
            try {
                $record = IdempotencyKey::create([
                    'scope' => $scope,
                    'key' => $key,
                    'request_hash' => $hash,
                    'status' => 'in_progress',
                    'locked_at' => CarbonImmutable::now(),
                    'response' => $leased ? ['lease' => $token] : null,
                ]);
            } catch (QueryException) {
                // Lost the race with a concurrent identical request.
                throw new RuntimeException("Idempotency key '{$key}' is already in progress.");
            }
        }

        return $this->perform($record, $token, $operation, $isRetryable, $leased);
    }

    private function perform(IdempotencyKey $record, string $token, Closure $operation, ?Closure $isRetryable, bool $leased): array
    {
        $lease = $leased ? new IdempotencyLease((string) $record->getKey(), $token) : null;
        /* Only the current owner may write the outcome. */
        $owned = fn () => $lease === null
            ? IdempotencyKey::whereKey($record->getKey())
            : IdempotencyKey::whereKey($record->getKey())->where('response->lease', $token);

        try {
            $response = $lease === null ? $operation() : $operation($lease);
        } catch (\Throwable $e) {
            $owned()->where('status', 'in_progress')->update(['status' => 'failed', 'response' => json_encode(['error' => $e->getMessage()])]);
            throw $e;
        }

        /*
         * An outcome that failed is not one worth replaying.
         *
         * Without this, a booking that failed because a supplier was
         * unreachable was stored as a completed result and handed straight
         * back on every retry — so the traveller's second attempt returned the
         * first attempt's failure without anyone being asked again. Marking it
         * failed lets the same key be used to try once more, which is what a
         * traveller pressing the button again means by it.
         */
        $retryable = $isRetryable !== null && $isRetryable($response);

        $owned()->update([
            'status' => $retryable ? 'failed' : 'completed',
            'response' => json_encode($lease === null ? $response : $response + ['lease' => $token]),
        ]);

        return ['replayed' => false, 'response' => $response];
    }
}
