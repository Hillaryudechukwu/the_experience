<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Identity\Models\GuestSession;
use App\Domains\Shared\ValueObjects\Actor;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\ItineraryItem;
use App\Domains\Trips\Models\Trip;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

class ConcurrentEditTest extends TestCase
{
    use BuildsTravelScenarios, DatabaseTruncation;

    public function test_two_workers_editing_the_same_revision_produce_one_winner(): void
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

        $created = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(14, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'concurrent-edit-seed',
        ], ['X-Guest-Token' => $guest->token])->assertCreated()->json('data');

        $revision = (int) Itinerary::query()->where('trip_id', $trip->id)->value('edit_revision');
        $worker = base_path('tests/Support/concurrent_edit_worker.php');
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
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'BILLING_ENFORCED' => 'false',
            'EXPERIENCE_ROUTING_DRIVER' => 'estimator',
        ];

        $one = new Process(['php', $worker, $created['id'], $guest->token, $friday->setTime(15, 0)->format('Y-m-d\TH:i:s'), (string) $revision], base_path(), $env);
        $two = new Process(['php', $worker, $created['id'], $guest->token, $friday->setTime(16, 0)->format('Y-m-d\TH:i:s'), (string) $revision], base_path(), $env);

        $one->start();
        $two->start();
        $one->wait();
        $two->wait();

        $statuses = [(int) trim($one->getOutput()), (int) trim($two->getOutput())];
        sort($statuses);
        $this->assertSame([200, 409], $statuses, $one->getOutput().$one->getErrorOutput().$two->getOutput().$two->getErrorOutput());
        $this->assertSame($revision + 1, (int) Itinerary::query()->where('trip_id', $trip->id)->value('edit_revision'));
        $this->assertSame(1, ItineraryItem::query()->count());
    }

    protected function tearDown(): void
    {
        $this->truncateDatabaseTables();
        parent::tearDown();
    }
}
