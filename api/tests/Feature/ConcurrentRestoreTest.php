<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Identity\Models\GuestSession;
use App\Domains\Shared\ValueObjects\Actor;
use App\Domains\Trips\Models\ItineraryItem;
use App\Domains\Trips\Models\Trip;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

class ConcurrentRestoreTest extends TestCase
{
    use BuildsTravelScenarios, DatabaseTruncation;

    public function test_two_workers_restore_the_same_stop_once(): void
    {
        if (config('database.default') !== 'pgsql' && config('database.default') !== 'mysql') {
            $this->markTestSkipped('Concurrency needs a real database engine.');
        }

        $destination = $this->destination([
            'timezone' => 'Asia/Bangkok',
            'name' => 'Bangkok',
        ]);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $friday = CarbonImmutable::parse('2026-12-25', 'Asia/Bangkok');
        $journey = $this->journey($destination, $actor, [
            'starts_on' => $friday->toDateString(),
            'ends_on' => $friday->toDateString(),
            'adults' => 1,
        ]);
        $experience = $this->experience($destination, [
            'opening_hours' => ['fri' => [['09:00', '18:00']]],
            'expected_duration_minutes' => 60,
        ]);
        $trip = Trip::create(array_merge($actor->ownerAttributes(), [
            'journey_id' => $journey->id,
            'title' => 'Bangkok',
        ]));

        config(['cache.default' => 'file']);
        Cache::flush();

        $created = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(14, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'concurrent-seed',
        ], ['X-Guest-Token' => $guest->token])->assertCreated()->json('data');

        $token = $this->deleteJson("/api/itinerary-items/{$created['id']}", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('undo.token');

        $worker = base_path('tests/Support/concurrent_restore_worker.php');
        $connection = config('database.default');
        $env = [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => $connection,
            'DB_HOST' => (string) config("database.connections.{$connection}.host"),
            'DB_PORT' => (string) config("database.connections.{$connection}.port"),
            'DB_DATABASE' => (string) config("database.connections.{$connection}.database"),
            'DB_USERNAME' => (string) config("database.connections.{$connection}.username"),
            'DB_PASSWORD' => (string) config("database.connections.{$connection}.password"),
            'CACHE_STORE' => 'file',
            'QUEUE_CONNECTION' => 'sync',
            'BILLING_ENFORCED' => 'false',
            'EXPERIENCE_ROUTING_DRIVER' => 'estimator',
        ];
        $one = new Process(['php', $worker, $token, $guest->token], base_path(), $env);
        $two = new Process(['php', $worker, $token, $guest->token], base_path(), $env);

        $one->start();
        $two->start();
        $one->wait();
        $two->wait();

        $this->assertSame(1, ItineraryItem::query()->where('id', $created['id'])->count());
        $this->assertSame(1, ItineraryItem::query()->count());
        $statuses = [(int) trim($one->getOutput()), (int) trim($two->getOutput())];
        $this->assertContains(201, $statuses);

        $revision = (int) \App\Domains\Trips\Models\Itinerary::query()->value('edit_revision');
        $this->postJson('/api/itinerary-items/restore', ['token' => $token], ['X-Guest-Token' => $guest->token])
            ->assertCreated();
        $this->assertSame(1, ItineraryItem::query()->count());
        $this->assertSame($revision, (int) \App\Domains\Trips\Models\Itinerary::query()->value('edit_revision'));
    }

    protected function tearDown(): void
    {
        $this->truncateDatabaseTables();
        parent::tearDown();
    }
}
