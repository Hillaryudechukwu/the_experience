<?php

declare(strict_types=1);

/*
 * Test-only worker: a separate PHP process with its own database connection,
 * so two attempts at one generation operation genuinely race.
 *
 * Usage: php generation-lease-worker.php <key> <hold-ms> <label>
 * Holds the operation for <hold-ms>, then publishes a marker row and records
 * the result through the lease in one transaction. Prints one JSON line.
 */

use App\Domains\Bookings\Services\IdempotencyGuard;
use App\Domains\Bookings\Services\IdempotencyLease;
use App\Domains\Bookings\Services\LeaseLost;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $key, $holdMs, $label] = $argv;

try {
    $result = app(IdempotencyGuard::class)->run(
        'generate-itinerary',
        $key,
        ['test' => 'lease'],
        function (IdempotencyLease $lease) use ($holdMs, $label, $key) {
            usleep((int) $holdMs * 1000);
            DB::transaction(function () use ($lease, $label, $key) {
                /* Stands in for the published plan. */
                DB::table('idempotency_keys')->insert([
                    'id' => (string) Str::uuid(),
                    'scope' => 'lease-test-publish',
                    'key' => $key.'|'.$label,
                    'request_hash' => str_repeat('0', 64),
                    'status' => 'completed',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $lease->completeWithin(['itinerary_id' => $label]);
            });

            return ['itinerary_id' => $label];
        },
        null,
        300,
        leased: true,
    );
    echo json_encode(['outcome' => $result['replayed'] ? 'replayed' : 'performed', 'itinerary_id' => $result['response']['itinerary_id'] ?? null]), "\n";
} catch (LeaseLost) {
    echo json_encode(['outcome' => 'lease_lost']), "\n";
} catch (RuntimeException $e) {
    echo json_encode(['outcome' => str_contains($e->getMessage(), 'already in progress') ? 'in_progress' : 'error', 'message' => $e->getMessage()]), "\n";
}
