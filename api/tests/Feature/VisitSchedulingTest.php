<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Experiences\Models\Experience;
use App\Domains\Identity\Models\GuestSession;
use App\Domains\Shared\ValueObjects\Actor;
use App\Domains\Trips\Models\ItineraryItem;
use App\Domains\Trips\Models\Trip;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

class VisitSchedulingTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    public function test_manual_add_refuses_a_visit_outside_opening_hours(): void
    {
        [$guest, $trip, $experience, $date] = $this->bangkokFixture([
            'fri' => [['08:00', '10:00']],
            'sat' => [['08:00', '18:00']],
        ]);

        $response = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $date->toDateString(),
            'starts_at' => $date->setTime(14, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'add-outside-hours',
        ], ['X-Guest-Token' => $guest->token]);

        $response->assertStatus(422);
        $this->assertStringContainsString('not open', $response->json('message'));
        $this->assertSame(0, ItineraryItem::query()->count());
    }

    public function test_manual_add_accepts_a_feasible_saturday_slot(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkokFixture([
            'fri' => [['08:00', '10:00']],
            'sat' => [['08:00', '18:00']],
        ]);
        $saturday = $friday->addDay();

        $response = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $saturday->toDateString(),
            'starts_at' => $saturday->setTime(14, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'add-saturday',
        ], ['X-Guest-Token' => $guest->token]);

        $response->assertCreated();
        $this->assertSame(1, ItineraryItem::query()->count());
    }

    public function test_double_submit_with_the_same_operation_id_creates_one_entry(): void
    {
        [$guest, $trip, $experience, $date] = $this->bangkokFixture([
            'fri' => [['09:00', '18:00']],
        ]);

        $payload = [
            'experience_id' => $experience->id,
            'date' => $date->toDateString(),
            'starts_at' => $date->setTime(14, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'add-once-only',
        ];

        $this->postJson("/api/trips/{$trip->id}/items", $payload, ['X-Guest-Token' => $guest->token])->assertCreated();
        $this->postJson("/api/trips/{$trip->id}/items", $payload, ['X-Guest-Token' => $guest->token])->assertCreated();

        $this->assertSame(1, ItineraryItem::query()->where('experience_id', $experience->id)->count());
    }

    public function test_repeat_visit_requires_an_explicit_choice(): void
    {
        [$guest, $trip, $experience, $date] = $this->bangkokFixture([
            'fri' => [['09:00', '18:00']],
            'sat' => [['09:00', '18:00']],
        ]);

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $date->toDateString(),
            'starts_at' => $date->setTime(14, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'first-visit',
        ], ['X-Guest-Token' => $guest->token])->assertCreated();

        $response = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $date->addDay()->toDateString(),
            'starts_at' => $date->addDay()->setTime(15, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'second-attempt',
        ], ['X-Guest-Token' => $guest->token]);

        $response->assertStatus(409);
        $this->assertSame('repeat_visit', $response->json('code'));
        $this->assertNotEmpty($response->json('existing_visits'));
    }

    public function test_removing_an_item_can_be_undone(): void
    {
        [$guest, $trip, $experience, $date] = $this->bangkokFixture([
            'fri' => [['09:00', '18:00']],
        ]);

        $created = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $date->toDateString(),
            'starts_at' => $date->setTime(14, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'to-remove',
        ], ['X-Guest-Token' => $guest->token])->assertCreated()->json('data');

        $deleted = $this->deleteJson("/api/itinerary-items/{$created['id']}", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json();

        $this->assertSame(0, ItineraryItem::query()->count());

        $this->postJson('/api/itinerary-items/restore', [
            'token' => $deleted['undo']['token'],
        ], ['X-Guest-Token' => $guest->token])->assertCreated();

        $this->assertSame(1, ItineraryItem::query()->count());
        $this->assertSame($created['id'], ItineraryItem::query()->first()->id);
    }

    public function test_moving_an_item_to_another_day_updates_counts(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkokFixture([
            'fri' => [['09:00', '18:00']],
            'sat' => [['09:00', '18:00']],
        ]);
        $saturday = $friday->addDay();

        $created = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(14, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'move-me',
        ], ['X-Guest-Token' => $guest->token])->assertCreated()->json('data');

        $this->patchJson("/api/itinerary-items/{$created['id']}", [
            'date' => $saturday->toDateString(),
            'starts_at' => $saturday->setTime(15, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'moved',
        ], ['X-Guest-Token' => $guest->token])->assertOk();

        $shown = $this->getJson("/api/trips/{$trip->id}", ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data.itinerary.days');

        $byDate = collect($shown)->keyBy('date');
        $this->assertCount(0, $byDate[$friday->toDateString()]['items'] ?? []);
        $this->assertCount(1, $byDate[$saturday->toDateString()]['items'] ?? []);
    }

    public function test_plan_review_flags_an_invalid_late_visit(): void
    {
        [$guest, $trip, $experience, $date] = $this->bangkokFixture([
            'fri' => [['09:00', '12:00']],
        ]);

        /* Seed a valid add, then force the stored times past closing. */
        $created = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $date->toDateString(),
            'starts_at' => $date->setTime(10, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'review-seed',
        ], ['X-Guest-Token' => $guest->token])->assertCreated()->json('data');

        $item = ItineraryItem::query()->findOrFail($created['id']);
        $item->update([
            'starts_at' => $date->setTime(14, 0)->utc(),
            'ends_at' => $date->setTime(15, 0)->utc(),
        ]);

        $review = $this->postJson("/api/trips/{$trip->id}/review", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data');

        $this->assertFalse($review['all_clear']);
        $this->assertNotEmpty($review['issues']);
        $this->assertSame($created['id'], $review['issues'][0]['entry_id']);
    }

    public function test_schedule_preview_does_not_write_the_itinerary(): void
    {
        [$guest, $trip, $experience] = $this->bangkokFixture([
            'fri' => [['09:00', '17:00']],
        ]);

        $this->getJson("/api/trips/{$trip->id}/schedule-preview?experience_id={$experience->id}", [
            'X-Guest-Token' => $guest->token,
        ])->assertOk()->assertJsonPath('data.title', $experience->title);

        $this->assertSame(0, ItineraryItem::query()->count());
    }

    /**
     * @param  array<string, list<list<string>>>  $hours
     * @return array{0: GuestSession, 1: Trip, 2: Experience, 3: CarbonImmutable}
     */
    private function bangkokFixture(array $hours): array
    {
        $destination = $this->destination([
            'name' => 'Bangkok',
            'timezone' => 'Asia/Bangkok',
            'lat' => 13.7563,
            'lng' => 100.5018,
            'currency' => 'THB',
        ]);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $friday = CarbonImmutable::parse('2026-12-25', 'Asia/Bangkok');

        $journey = $this->journey($destination, $actor, [
            'starts_on' => $friday->toDateString(),
            'ends_on' => $friday->addDay()->toDateString(),
            'adults' => 1,
        ]);
        $experience = $this->experience($destination, [
            'slug' => 'sticky-rice',
            'title' => 'K. Panich Sticky Rice',
            'expected_duration_minutes' => 60,
            'opening_hours' => $hours,
        ]);
        $trip = Trip::create(array_merge($actor->ownerAttributes(), [
            'journey_id' => $journey->id,
            'title' => 'Bangkok',
        ]));

        return [$guest, $trip, $experience, $friday];
    }
}
