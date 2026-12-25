<?php

/**
 * What the database really holds, for the end-to-end tests. Run by Playwright
 * from the command line only; it is not part of the API and adds no route.
 *
 *   php db.php inspect <trip> [operation id…]   JSON: plans, operations, orphans
 *   php db.php hold <trip>                      locks the trip row until stdin closes
 *
 * Holding the row is how a test keeps a real build running: the build does all
 * its work and then waits to publish, with no sleep and no change to the API.
 */

declare(strict_types=1);

use App\Domains\Shared\ValueObjects\Actor;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$api = getenv('E2E_API_DIR') ?: __DIR__.'/../../../api';
require $api.'/vendor/autoload.php';
(require $api.'/bootstrap/app.php')->make(Kernel::class)->bootstrap();

$database = (string) DB::connection()->getDatabaseName();
$host = (string) config('database.connections.'.config('database.default').'.host');
if (! app()->environment('testing') || ! str_starts_with($database, 'experience_test') || ! in_array($host, ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "Refusing to touch '{$database}' on '{$host}': not a local test database.\n");
    exit(2);
}

[, $command, $tripId] = $argv;

if ($command === 'hold') {
    DB::beginTransaction();
    DB::table('trips')->where('id', $tripId)->lockForUpdate()->first() ?? exit(3);
    echo "held\n";
    stream_get_contents(STDIN);
    DB::rollBack();
    exit(0);
}

$trip = DB::table('trips')->where('id', $tripId)->first();
$actors = array_filter([
    $trip->user_id ? new Actor(userId: $trip->user_id) : null,
    $trip->guest_session_id ? new Actor(guestSessionId: (string) $trip->guest_session_id) : null,
]);

$operations = [];
foreach (array_slice($argv, 3) as $id) {
    $keys = array_map(fn (Actor $actor) => hash('sha256', $actor->key().'|'.$tripId.'|'.$id), $actors);
    $rows = DB::table('idempotency_keys')->where('scope', 'generate-itinerary')->whereIn('key', $keys)->get();
    $operations[$id] = $rows->map(fn ($row) => [
        'status' => $row->status,
        'itinerary_id' => json_decode($row->response ?? 'null', true)['itinerary_id'] ?? null,
    ])->all();
}

echo json_encode([
    'driver' => DB::connection()->getDriverName(),
    'itineraries' => DB::table('itineraries')->where('trip_id', $tripId)->orderBy('version')->get(['id', 'version', 'is_current'])
        ->map(fn ($row) => ['id' => $row->id, 'version' => (int) $row->version, 'is_current' => (bool) $row->is_current])->all(),
    'operations' => (object) $operations,
    'trips_for_journey' => DB::table('trips')->where('journey_id', $trip->journey_id)->count(),
    'orphans' => DB::table('itinerary_days')->leftJoin('itineraries', 'itineraries.id', '=', 'itinerary_days.itinerary_id')->whereNull('itineraries.id')->count()
        + DB::table('itinerary_items')->leftJoin('itinerary_days', 'itinerary_days.id', '=', 'itinerary_items.itinerary_day_id')->whereNull('itinerary_days.id')->count(),
], JSON_THROW_ON_ERROR);
