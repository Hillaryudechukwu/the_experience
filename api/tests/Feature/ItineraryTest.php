<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\ExternalSources\Models\ProviderProduct;
use App\Domains\Identity\Models\GuestSession;
use App\Domains\Itineraries\Services\ItineraryPlanner;
use App\Domains\Itineraries\Support\ItineraryTimesToUtc;
use App\Domains\Journeys\Models\Journey;
use App\Domains\Notifications\Models\NotificationOutbox;
use App\Domains\Shared\ValueObjects\Actor;
use App\Domains\Shared\ValueObjects\TimeWindow;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\ItineraryItem;
use App\Domains\Trips\Models\Trip;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

/** Acceptance 56: an itinerary never overlaps a fixed anchor. */
class ItineraryTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    public function test_the_planner_builds_around_anchors_and_never_through_them(): void
    {
        [$actor, $guest, $trip, $journey, $date] = $this->scenario();

        $itinerary = app(ItineraryPlanner::class)->generate($actor, $trip, [
            'from' => $date->toDateString(),
            'to' => $date->toDateString(),
        ]);

        $items = $itinerary->days->flatMap->items;

        $this->assertGreaterThan(0, $items->where('kind', 'experience')->count(), 'The planner should fill the free window.');

        foreach ($items->where('kind', '!=', 'anchor') as $item) {
            $window = new TimeWindow(CarbonImmutable::parse($item->starts_at), CarbonImmutable::parse($item->ends_at));

            foreach ($journey->anchors as $anchor) {
                $this->assertFalse(
                    $window->overlaps($anchor->blockedWindow()),
                    sprintf('"%s" overlaps the protected window of "%s".', $item->title, $anchor->title),
                );
            }
        }
    }

    /** Two generations at once must not both claim the next version, so the trip row is locked first. */
    public function test_the_trip_is_locked_before_the_next_version_is_chosen(): void
    {
        [$actor, $guest, $trip, $journey, $date] = $this->scenario();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            /* Strip identifier quoting so the match survives grammar changes. */
            $queries[] = strtolower(str_replace(['"', '`', '[', ']'], '', $query->sql));
        });
        $trips = strtolower(DB::getTablePrefix().$trip->getTable());

        app(ItineraryPlanner::class)->generate($actor, $trip, ['from' => $date->toDateString(), 'to' => $date->toDateString()]);
        $second = app(ItineraryPlanner::class)->generate($actor, $trip, ['from' => $date->toDateString(), 'to' => $date->toDateString()]);

        $lock = collect($queries)->search(fn ($sql) => str_contains($sql, "from {$trips} ") && str_contains($sql, 'for update'));
        $version = collect($queries)->search(fn ($sql) => str_contains($sql, 'max(version)'));

        $this->assertNotFalse($lock, 'The trip row should be locked for update.');
        $this->assertNotFalse($version);
        $this->assertLessThan($version, $lock, 'The lock must be taken before the version is read.');
        $this->assertSame(2, $second->version);
    }

    public function test_anchors_appear_in_the_plan_as_locked_items(): void
    {
        [$actor, $guest, $trip, $journey, $date] = $this->scenario();

        $itinerary = app(ItineraryPlanner::class)->generate($actor, $trip, [
            'from' => $date->toDateString(),
            'to' => $date->toDateString(),
        ]);

        $anchors = $itinerary->days->flatMap->items->where('kind', 'anchor');

        $this->assertCount(2, $anchors);
        $this->assertTrue($anchors->every(fn ($item) => $item->locked === true));
    }

    public function test_manually_adding_an_item_over_an_anchor_is_refused(): void
    {
        [$actor, $guest, $trip, $journey, $date] = $this->scenario();

        $itinerary = app(ItineraryPlanner::class)->generate($actor, $trip, [
            'from' => $date->toDateString(),
            'to' => $date->toDateString(),
        ]);

        $experienceId = $trip->journey->destination->experiences()->first()->id;

        $response = $this->postJson("/api/itineraries/{$itinerary->id}/items", [
            'experience_id' => $experienceId,
            'date' => $date->toDateString(),
            'starts_at' => $date->setTime(10, 0)->toIso8601String(),
            /* The planner may already have placed this place; this case is about
               the anchor clash, not the repeat-visit prompt. */
            'repeat_mode' => 'add_another',
        ], ['X-Guest-Token' => $guest->token]);

        $response->assertStatus(422);
        $this->assertStringContainsString('clashes', $response->json('message'));
    }

    /* A city ahead of UTC, so local midnight is the day before in UTC. Sunset there is 19:12. */
    public function test_a_sunset_place_is_held_until_late_in_the_day(): void
    {
        $sunset = $this->planSunsetDay()->days->flatMap->items->firstWhere('title', 'Sunset viewpoint');

        $this->assertNotNull($sunset, 'The sunset place should be on the day.');
        $start = CarbonImmutable::parse($sunset->starts_at)->setTimezone('Europe/Paris');
        $this->assertSame('2027-10-10', $start->toDateString(), 'The sunset place is on the day being planned.');
        $this->assertGreaterThanOrEqual(18, (int) $start->format('G'), 'A sunset place starts in the evening, not the morning.');
        /* Held from 18:27 local; read back two hours late if saved as Paris clock time in a UTC column. */
        $this->assertLessThan(20, (int) $start->format('G'), 'Saved at the local time it was planned for.');
    }

    public function test_a_sunset_place_that_cannot_make_its_hour_is_not_spent_in_the_afternoon(): void
    {
        /* Three ordinary places for a three-place day: the third only fits if the reserved slot is given back. */
        $afternoon = fn (string $slug, string $title, string $category, float $lat) => [
            'slug' => $slug,
            'title' => $title,
            'best_time_of_day' => ['afternoon'],
            'expected_duration_minutes' => 60,
            'interest_affinity' => ['culture' => 85],
            'uniqueness' => 75,
            'iconic_weight' => 75,
            'value_signal' => 75,
            'categories' => [$category],
            'lat' => $lat,
            'lng' => 2.3525,
        ];

        $items = $this->planSunsetDay(['opening_hours' => $this->openAllWeek('09:00', '17:00')], [
            $afternoon('covered-market', 'Covered market', 'food_experience', 48.8560),
            $afternoon('botanic-garden', 'Botanic garden', 'nature', 48.8575),
        ])->days->flatMap->items;

        $this->assertNull($items->firstWhere('title', 'Sunset viewpoint'), 'Closed by its hour, it must not take an afternoon slot instead.');
        foreach (['Morning gallery', 'Covered market', 'Botanic garden'] as $title) {
            $this->assertNotNull($items->firstWhere('title', $title), "{$title} should fill the day, the freed slot included.");
        }
    }

    /**
     * @param  array<string, mixed>  $viewpoint
     * @param  list<array<string, mixed>>  $others
     */
    private function planSunsetDay(array $viewpoint = [], array $others = []): Itinerary
    {
        $destination = $this->destination(['timezone' => 'Europe/Paris', 'lat' => 48.8566, 'lng' => 2.3522]);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $date = CarbonImmutable::parse('2027-10-10', 'Europe/Paris');

        $journey = $this->journey($destination, $actor, [
            'reason' => 'romantic',
            'starts_on' => $date->toDateString(),
            'ends_on' => $date->toDateString(),
        ]);

        $this->experience($destination, [
            'slug' => 'morning-gallery',
            'title' => 'Morning gallery',
            'best_time_of_day' => ['morning'],
            'expected_duration_minutes' => 60,
            'interest_affinity' => ['culture' => 90],
            'uniqueness' => 80,
            'iconic_weight' => 80,
            'value_signal' => 80,
            'categories' => ['culture'],
            'lat' => 48.8570,
            'lng' => 2.3530,
        ]);
        $this->experience($destination, array_merge([
            'slug' => 'sunset-viewpoint',
            'title' => 'Sunset viewpoint',
            'best_time_of_day' => ['golden_hour', 'evening'],
            'expected_duration_minutes' => 40,
            'min_duration_minutes' => 20,
            'romance_score' => 95,
            'interest_affinity' => ['photography' => 95],
            'mood_affinity' => ['romantic' => 95],
            'uniqueness' => 90,
            'categories' => ['romantic'],
            'lat' => 48.8580,
            'lng' => 2.3540,
        ], $viewpoint));
        foreach ($others as $attributes) {
            $this->experience($destination, $attributes);
        }

        $trip = Trip::create(array_merge($actor->ownerAttributes(), [
            'journey_id' => $journey->id,
            'title' => 'Sunset day',
        ]));

        return app(ItineraryPlanner::class)->generate($actor, $trip, [
            'from' => $date->toDateString(),
            'to' => $date->toDateString(),
        ]);
    }

    public function test_adding_to_a_trip_with_no_plan_yet_puts_the_place_on_that_day(): void
    {
        $destination = $this->destination();
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $date = CarbonImmutable::parse('2026-12-14', 'Europe/London');

        $journey = $this->journey($destination, $actor, [
            'starts_on' => $date->toDateString(),
            'ends_on' => $date->toDateString(),
        ]);
        $experience = $this->experience($destination, [
            'slug' => 'viewpoint',
            'title' => 'Sunset viewpoint',
            'expected_duration_minutes' => 40,
        ]);
        $trip = Trip::create(array_merge($actor->ownerAttributes(), [
            'journey_id' => $journey->id,
            'title' => 'Lisbon',
        ]));

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $date->toDateString(),
            'starts_at' => '2026-12-14T17:00:00',
        ], ['X-Guest-Token' => $guest->token])->assertCreated();

        $item = $trip->fresh()->currentItinerary()->days->flatMap->items->first();
        $this->assertSame('Sunset viewpoint', $item->title);
        $this->assertTrue(
            CarbonImmutable::parse($item->starts_at)->setTimezone('Europe/London')->equalTo($date->setTime(17, 0)),
        );
    }

    public function test_a_sunset_place_added_without_a_time_starts_before_sunset(): void
    {
        $destination = $this->destination();
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $date = CarbonImmutable::parse('2027-07-10', 'Europe/London');

        $journey = $this->journey($destination, $actor, [
            'starts_on' => $date->toDateString(),
            'ends_on' => $date->toDateString(),
        ]);
        $experience = $this->experience($destination, [
            'slug' => 'viewpoint',
            'title' => 'Sunset viewpoint',
            'expected_duration_minutes' => 40,
        ]);
        $trip = Trip::create(array_merge($actor->ownerAttributes(), [
            'journey_id' => $journey->id,
            'title' => 'London',
        ]));

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $date->toDateString(),
        ], ['X-Guest-Token' => $guest->token])->assertCreated();

        $item = $trip->fresh()->currentItinerary()->days->flatMap->items->first();
        $start = CarbonImmutable::parse($item->starts_at)->setTimezone('Europe/London');
        $this->assertTrue($start->isSameDay($date));
        /* London's sunset on 10 July 2027 is 21:16, so 45 minutes before is 20:31. */
        $this->assertSame('20:31', $start->format('H:i'), 'Set from that day\'s sunset, not today\'s.');
    }

    public function test_a_night_only_place_added_without_a_time_starts_at_nine(): void
    {
        [$guest, $trip, $date] = $this->tripOnOneDay();
        $bar = $this->experience($trip->journey->destination, [
            'slug' => 'jazz-bar',
            'title' => 'Jazz bar',
            'best_time_of_day' => ['night'],
        ]);

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $bar->id,
            'date' => $date->toDateString(),
        ], ['X-Guest-Token' => $guest->token])->assertCreated();

        $item = $trip->fresh()->currentItinerary()->days->flatMap->items->first();
        $this->assertSame('21:00', CarbonImmutable::parse($item->starts_at)->setTimezone('Europe/London')->format('H:i'));
    }

    public function test_a_start_time_on_another_day_is_refused(): void
    {
        [$guest, $trip, $date] = $this->tripOnOneDay();
        $gallery = $this->experience($trip->journey->destination, ['slug' => 'gallery', 'title' => 'Gallery']);

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $gallery->id,
            'date' => $date->toDateString(),
            'starts_at' => $date->addDays(2)->format('Y-m-d') . 'T10:00:00',
        ], ['X-Guest-Token' => $guest->token])->assertStatus(422);
    }

    public function test_editing_an_item_reads_a_time_without_offset_as_the_city_s(): void
    {
        [$guest, $trip, $date] = $this->tripOnOneDay();
        $item = $this->addedAtTen($guest, $trip, $date);

        $this->patchJson("/api/itinerary-items/{$item->id}", [
            'starts_at' => '2027-07-10T18:00:00',
            'ends_at' => '2027-07-10T19:00:00',
        ], ['X-Guest-Token' => $guest->token])->assertOk();

        $this->assertSame('18:00', CarbonImmutable::parse($item->fresh()->starts_at)->setTimezone('Europe/London')->format('H:i'));

        $this->patchJson("/api/itinerary-items/{$item->id}", [
            'starts_at' => '2027-07-11T18:00:00',
            'ends_at' => '2027-07-11T19:00:00',
        ], ['X-Guest-Token' => $guest->token])->assertStatus(422);
    }

    public function test_times_saved_as_city_clock_time_are_moved_to_utc_once(): void
    {
        [$guest, $trip, $date] = $this->tripOnOneDay();
        $planned = $this->addedAtTen($guest, $trip, $date);
        $itinerary = $trip->fresh()->currentItinerary();

        /* As the old code left it: not marked, and 10:00 London clock time read back as 10:00 UTC. */
        DB::table('itinerary_items')->where('id', $planned->id)->update([
            'times_in_utc' => false,
            'reason' => 'Your date night',
            'starts_at' => CarbonImmutable::parse('2027-07-10 10:00:00', 'UTC'),
            'ends_at' => CarbonImmutable::parse('2027-07-10 11:00:00', 'UTC'),
        ]);
        /* A place added by hand: its time was read as UTC, the instant meant, so it must not move. */
        $handAdded = $planned->day->items()->create([
            'kind' => 'experience',
            'title' => 'Hand-added',
            'reason' => 'You added this',
            'starts_at' => CarbonImmutable::parse('2027-07-10 13:00:00', 'UTC'),
            'ends_at' => CarbonImmutable::parse('2027-07-10 14:00:00', 'UTC'),
            'sort' => 1,
            'times_in_utc' => false,
        ]);
        $reminder = NotificationOutbox::query()->create(array_merge((new Actor(guestSessionId: $guest->id))->ownerAttributes(), [
            'kind' => 'date_night_reminder',
            'idempotency_key' => 'date_night_reminder:'.$planned->id,
            'title' => 'Date night tonight',
            'body' => 'Your evening starts at 11:00 with Gallery.',
            'payload' => ['itinerary_id' => $itinerary->id, 'item_ids' => [$planned->id], 'starts_at' => '2027-07-10T11:00:00+01:00'],
            'scheduled_for' => CarbonImmutable::parse('2027-07-10 09:00:00', 'UTC'),
            'status' => 'scheduled',
        ]));

        $this->assertSame(['items' => 1, 'reminders' => 1], app(ItineraryTimesToUtc::class)->run());

        $local = fn ($value) => CarbonImmutable::parse($value)->setTimezone('Europe/London')->format('H:i');
        $this->assertSame('10:00', $local($planned->fresh()->starts_at));
        $this->assertSame('11:00', $local($planned->fresh()->ends_at));
        $this->assertSame('13:00', CarbonImmutable::parse($handAdded->fresh()->starts_at)->utc()->format('H:i'));
        $this->assertTrue($planned->fresh()->times_in_utc);
        $this->assertTrue($handAdded->fresh()->times_in_utc, 'Marked, though not moved.');

        /* Reminder worked out again from the corrected time: two hours before 10:00. */
        $this->assertSame('08:00', $local($reminder->fresh()->scheduled_for));
        $this->assertSame('Your evening starts at 10:00 with Gallery.', $reminder->fresh()->body);

        $this->assertSame(['items' => 0, 'reminders' => 0], app(ItineraryTimesToUtc::class)->run(), 'A second run changes nothing.');
        $this->assertSame('10:00', $local($planned->fresh()->starts_at));
    }

    /* Everything saved now is UTC already, so the catch-up command must leave it alone. */
    public function test_new_plans_are_marked_as_utc_and_left_alone_by_the_conversion(): void
    {
        $items = $this->planSunsetDay()->days->flatMap->items;
        [$guest, $trip, $date] = $this->tripOnOneDay();
        $added = $this->addedAtTen($guest, $trip, $date);
        $before = $items->mapWithKeys(fn ($item) => [$item->id => (string) $item->fresh()->starts_at]);

        $this->assertNotEmpty($items);
        $items->each(fn ($item) => $this->assertTrue($item->fresh()->times_in_utc, "{$item->title} should be marked."));
        $this->assertTrue($added->fresh()->times_in_utc);

        $this->assertSame(['items' => 0, 'reminders' => 0], app(ItineraryTimesToUtc::class)->run());
        $items->each(fn ($item) => $this->assertSame($before[$item->id], (string) $item->fresh()->starts_at));
    }

    private function addedAtTen(GuestSession $guest, Trip $trip, CarbonImmutable $date): ItineraryItem
    {
        $gallery = $this->experience($trip->journey->destination, [
            'slug' => 'gallery-' . Str::random(4),
            'title' => 'Gallery',
            'expected_duration_minutes' => 60,
        ]);

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $gallery->id,
            'date' => $date->toDateString(),
            'starts_at' => $date->toDateString() . 'T10:00:00',
        ], ['X-Guest-Token' => $guest->token])->assertCreated();

        return $trip->fresh()->currentItinerary()->days->flatMap->items->first();
    }

    /** @return array{0: GuestSession, 1: Trip, 2: CarbonImmutable} */
    private function tripOnOneDay(): array
    {
        $destination = $this->destination();
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $date = CarbonImmutable::parse('2027-07-10', 'Europe/London');

        $journey = $this->journey($destination, $actor, [
            'starts_on' => $date->toDateString(),
            'ends_on' => '2027-07-14',
        ]);
        $trip = Trip::create(array_merge($actor->ownerAttributes(), [
            'journey_id' => $journey->id,
            'title' => 'London',
        ]));

        return [$guest, $trip, $date];
    }

    public function test_adding_to_a_day_outside_the_trip_is_refused(): void
    {
        $destination = $this->destination();
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);

        $journey = $this->journey($destination, $actor, [
            'starts_on' => '2027-07-10',
            'ends_on' => '2027-07-12',
        ]);
        $experience = $this->experience($destination, ['slug' => 'gallery', 'title' => 'Gallery']);
        $trip = Trip::create(array_merge($actor->ownerAttributes(), [
            'journey_id' => $journey->id,
            'title' => 'London',
        ]));

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => '2027-07-20',
            'starts_at' => '2027-07-20T10:00:00',
        ], ['X-Guest-Token' => $guest->token])->assertStatus(422);

        $this->assertNull($trip->fresh()->currentItinerary());
    }

    public function test_an_item_in_a_genuinely_free_slot_is_accepted(): void
    {
        [$actor, $guest, $trip, $journey, $date] = $this->scenario();

        $itinerary = app(ItineraryPlanner::class)->generate($actor, $trip, [
            'from' => $date->toDateString(),
            'to' => $date->toDateString(),
        ]);

        $experienceId = $trip->journey->destination->experiences()->first()->id;

        /* Generation now fills the afternoon, so clear flexible stops and keep
           the anchors. 17:30 is then free of commitments; travel to the dinner
           anchor is unknown because that anchor has no coordinates. */
        $itinerary->days->flatMap->items->where('kind', 'experience')->each->delete();

        $this->postJson("/api/itineraries/{$itinerary->id}/items", [
            'experience_id' => $experienceId,
            'date' => $date->toDateString(),
            'starts_at' => $date->setTime(17, 30)->toIso8601String(),
            'repeat_mode' => 'add_another',
            'acknowledgements' => ['travel_unconfirmed'],
        ], ['X-Guest-Token' => $guest->token])->assertCreated();
    }

    /** A ticket the traveller bought is a fixed point, not a suggestion to repeat. */
    public function test_a_booked_ticket_is_planned_around_and_not_suggested_again(): void
    {
        $this->seed(DatabaseSeeder::class);
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');
        $headers = ['X-Guest-Token' => $token];
        $destinationId = $this->getJson('/api/destinations?q=london')->json('data.0.id');
        $day = CarbonImmutable::now('Europe/London')->addDays(4)->toDateString();

        $journeyId = $this->postJson('/api/journeys', [
            'destination_id' => $destinationId,
            'reason' => 'holiday',
            'starts_on' => $day,
            'ends_on' => $day,
        ], $headers)->assertCreated()->json('data.id');
        $tripId = $this->postJson('/api/trips', ['journey_id' => $journeyId], $headers)->assertCreated()->json('data.id');

        $product = ProviderProduct::where('provider', 'sandbox')
            ->whereHas('experience', fn ($q) => $q->where('destination_id', $destinationId))
            ->firstOrFail();
        $this->postJson('/api/bookings', [
            'provider' => 'sandbox',
            'provider_product_id' => $product->provider_product_id,
            'quantity' => 1,
            'starts_at' => "{$day}T11:30:00",
        ], $headers + ['Idempotency-Key' => 'planned-booking'])->assertCreated();

        $items = collect($this->postJson("/api/trips/{$tripId}/generate-itinerary", [], $headers)
            ->assertCreated()->json('data.days.0.items'));

        $forProduct = $items->filter(fn (array $item) => ($item['experience']['id'] ?? null) === $product->experience_id);

        $this->assertCount(1, $forProduct);
        $this->assertSame('anchor', $forProduct->first()['kind']);
        $this->assertTrue($forProduct->first()['locked']);
        $this->assertTrue(CarbonImmutable::parse($forProduct->first()['starts_at'])->equalTo(CarbonImmutable::parse("{$day} 11:30", 'Europe/London')));
    }

    /** A ticket in another city must not lock a slot on this plan. */
    public function test_a_booking_in_another_city_is_not_planned_here(): void
    {
        $this->seed(DatabaseSeeder::class);
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');
        $headers = ['X-Guest-Token' => $token];
        $londonId = $this->getJson('/api/destinations?q=london')->json('data.0.id');
        $romeId = $this->getJson('/api/destinations?q=rome')->json('data.0.id');
        $day = CarbonImmutable::now('Europe/London')->addDays(4)->toDateString();

        $journeyId = $this->postJson('/api/journeys', [
            'destination_id' => $londonId,
            'reason' => 'holiday',
            'starts_on' => $day,
            'ends_on' => $day,
        ], $headers)->assertCreated()->json('data.id');
        $tripId = $this->postJson('/api/trips', ['journey_id' => $journeyId], $headers)->assertCreated()->json('data.id');

        $romeProduct = ProviderProduct::where('provider', 'sandbox')
            ->whereHas('experience', fn ($q) => $q->where('destination_id', $romeId))
            ->firstOrFail();
        $this->postJson('/api/bookings', [
            'provider' => 'sandbox',
            'provider_product_id' => $romeProduct->provider_product_id,
            'quantity' => 1,
            'starts_at' => "{$day}T11:30:00",
        ], $headers + ['Idempotency-Key' => 'rome-booking'])->assertCreated();

        $items = collect($this->postJson("/api/trips/{$tripId}/generate-itinerary", [], $headers)
            ->assertCreated()->json('data.days.0.items'));

        $this->assertTrue(
            $items->every(fn (array $item) => ($item['experience']['id'] ?? null) !== $romeProduct->experience_id),
            'A Rome ticket must not appear as a locked item on a London plan.',
        );
    }

    /** The busiest days are the ones that most need lunch kept free. */
    public function test_a_planned_day_keeps_lunch(): void
    {
        $this->seed(DatabaseSeeder::class);
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');
        $headers = ['X-Guest-Token' => $token];
        $destinationId = $this->getJson('/api/destinations?q=london')->json('data.0.id');
        $day = CarbonImmutable::now('Europe/London')->addDays(4)->toDateString();

        $journeyId = $this->postJson('/api/journeys', [
            'destination_id' => $destinationId,
            'reason' => 'holiday',
            'starts_on' => $day,
            'ends_on' => $day,
        ], $headers)->assertCreated()->json('data.id');
        $tripId = $this->postJson('/api/trips', ['journey_id' => $journeyId], $headers)->assertCreated()->json('data.id');

        $items = collect($this->postJson("/api/trips/{$tripId}/generate-itinerary", [], $headers)
            ->assertCreated()->json('data.days.0.items'));

        $this->assertNotEmpty($items->where('kind', 'experience'));
        $this->assertNotNull($items->first(fn (array $item) => $item['kind'] === 'meal' && $item['title'] === 'Lunch'));
    }

    public function test_generating_without_overrides_uses_journey_stay_dates(): void
    {
        $destination = $this->destination();
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);

        $start = CarbonImmutable::now('UTC')->addDay()->startOfDay();
        $end = $start->addDays(6);

        $journey = $this->journey($destination, $actor, [
            'reason' => 'holiday',
            'starts_on' => $start->toDateString(),
            'ends_on' => $end->toDateString(),
        ]);

        foreach ([['near-stop', 51.5080, -0.1280, 60], ['second-stop', 51.5095, -0.1300, 45]] as [$slug, $lat, $lng, $duration]) {
            $this->experience($destination, [
                'slug' => $slug,
                'title' => ucfirst(str_replace('-', ' ', $slug)),
                'min_duration_minutes' => (int) ($duration * 0.6),
                'expected_duration_minutes' => $duration,
                'max_duration_minutes' => $duration * 2,
                'lat' => $lat,
                'lng' => $lng,
                'interest_affinity' => ['culture' => 80],
                'uniqueness' => 70,
                'iconic_weight' => 70,
                'value_signal' => 80,
                'categories' => ['quick_experience', 'culture'],
            ]);
        }

        $trip = Trip::create(array_merge($actor->ownerAttributes(), [
            'journey_id' => $journey->id,
            'title' => 'Week in town',
        ]));

        $response = $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], [
            'X-Guest-Token' => $guest->token,
        ]);

        $response->assertCreated();
        $this->assertCount(7, $response->json('data.days'));
        $this->assertSame($start->toDateString(), $response->json('data.days.0.date'));
        $this->assertSame($end->toDateString(), $response->json('data.days.6.date'));
    }

    /** @return array{0:Actor,1:GuestSession,2:Trip,3:Journey,4:CarbonImmutable} */
    private function scenario(): array
    {
        $destination = $this->destination();
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);

        $date = CarbonImmutable::now('UTC')->addDay()->startOfDay();

        $journey = $this->journey($destination, $actor, [
            'reason' => 'conference',
            'starts_on' => $date->toDateString(),
            'ends_on' => $date->toDateString(),
            'daily_budget_minor' => 10000,
        ]);

        $journey->anchors()->create([
            'type' => 'conference',
            'title' => 'Conference programme',
            'starts_at' => $date->setTime(9, 0),
            'ends_at' => $date->setTime(16, 0),
            'buffer_before_minutes' => 30,
        ]);

        $journey->anchors()->create([
            'type' => 'restaurant',
            'title' => 'Team dinner',
            'starts_at' => $date->setTime(20, 0),
            'ends_at' => $date->setTime(22, 0),
            'buffer_before_minutes' => 20,
        ]);

        foreach ([['near-stop', 51.5080, -0.1280, 60], ['second-stop', 51.5095, -0.1300, 45], ['third-stop', 51.5060, -0.1250, 50]] as [$slug, $lat, $lng, $duration]) {
            $this->experience($destination, [
                'slug' => $slug,
                'title' => ucfirst(str_replace('-', ' ', $slug)),
                'min_duration_minutes' => (int) ($duration * 0.6),
                'expected_duration_minutes' => $duration,
                'max_duration_minutes' => $duration * 2,
                'lat' => $lat,
                'lng' => $lng,
                'interest_affinity' => ['culture' => 80, 'history' => 70],
                'uniqueness' => 70,
                'iconic_weight' => 70,
                'value_signal' => 80,
                'categories' => ['quick_experience', 'culture'],
            ]);
        }

        $journey->refresh()->load('anchors');

        $trip = Trip::create(array_merge($actor->ownerAttributes(), [
            'journey_id' => $journey->id,
            'title' => 'Test trip',
        ]));

        return [$actor, $guest, $trip->load('journey.destination'), $journey, $date];
    }
}
