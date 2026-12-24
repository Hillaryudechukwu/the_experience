<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Bookings\Models\IdempotencyKey;
use App\Domains\Bookings\Services\IdempotencyGuard;
use App\Domains\Destinations\Models\Destination;
use App\Domains\Identity\Models\GuestSession;
use App\Domains\Itineraries\Services\ItineraryPlanner;
use App\Domains\Journeys\Models\Journey;
use App\Domains\Shared\ValueObjects\Actor;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\ItineraryItem;
use App\Domains\Trips\Models\Trip;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

/**
 * ISSUE-11 (24 Dec 2026 audit): a freshly generated plan must survive an
 * immediate fresh read and review with no hard errors under unchanged facts.
 *
 * The Bangkok fixture is synthetic. Hours are chosen so that the four
 * historical placements (Thonburi canal 25 Dec 17:49, K. Panich 25 Dec 20:42,
 * Sampheng Market 26 Dec 18:19, Wat Mangkon 26 Dec 20:45) fall outside them.
 * They describe this fixture only, not the real venues.
 */
class GenerationReviewAgreementTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    private const HARD = ['closed', 'outside_hours', 'after_last_admission', 'visit_overruns_close', 'split_interval', 'unreachable_previous', 'unreachable_next', 'overlaps_stop'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 10:49:00', 'UTC'));
    }

    /** G01 — generation via the real API with the journey's own (cast) dates. */
    public function test_g01_generated_bangkok_plan_survives_fresh_read_and_review(): void
    {
        [$guest, $trip] = $this->bangkokFixture();
        $headers = ['X-Guest-Token' => $guest->token];

        $generated = $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], $headers)->assertCreated()->json('data');
        $this->assertSame(['2026-12-25', '2026-12-26'], array_column($generated['days'], 'date'));

        /* Fresh read: nothing cached on the model. */
        $itinerary = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $items = ItineraryItem::query()->whereIn('itinerary_day_id', $itinerary->days()->pluck('id'))->where('kind', 'experience')->get();
        $this->assertGreaterThan(0, $items->count(), 'The fixture has feasible daytime inventory.');

        foreach ($items as $item) {
            $local = CarbonImmutable::parse($item->starts_at)->setTimezone('Asia/Bangkok');
            $this->assertGreaterThanOrEqual('09:00', $local->format('H:i'), "{$item->title} starts at {$local->format('H:i')} Bangkok time, before the planning day.");
        }

        $review = $this->getJson("/api/trips/{$trip->id}/review", $headers)->assertOk()->json('data');
        $hard = array_values(array_filter($review['issues'], fn (array $i) => in_array($i['reason'], self::HARD, true)));
        $this->assertSame([], $hard, 'Generated plan has hard errors on immediate review: '.json_encode(array_map(fn ($i) => [$i['title'], $i['reason'], $i['evidence']['starts_at'] ?? null], $hard)));

        /* Browser reload = another fresh GET of trip + review. Same answer. */
        $again = $this->getJson("/api/trips/{$trip->id}/review", $headers)->assertOk()->json('data');
        $this->assertSame(array_column($review['issues'], 'reason'), array_column($again['issues'], 'reason'));
    }

    /** G02 — the historical invalid plan keeps all four closures visible. */
    public function test_g02_historical_invalid_bangkok_plan_still_flags_four_closures(): void
    {
        [$guest, $trip, $venues] = $this->bangkokFixture();
        $itinerary = $trip->itineraries()->create(['version' => 1, 'generated_at' => now(), 'engine_version' => 'historical', 'is_current' => true]);
        $d1 = $itinerary->days()->create(['date' => '2026-12-25', 'summary' => 'historical']);
        $d2 = $itinerary->days()->create(['date' => '2026-12-26', 'summary' => 'historical']);

        foreach ([
            [$d1, 'thonburi', '2026-12-25 17:49'],
            [$d1, 'kpanich', '2026-12-25 20:42'],
            [$d2, 'sampheng', '2026-12-26 18:19'],
            [$d2, 'mangkon', '2026-12-26 20:45'],
        ] as $sort => [$day, $key, $local]) {
            $starts = CarbonImmutable::parse($local, 'Asia/Bangkok');
            $day->items()->create([
                'kind' => 'experience',
                'experience_id' => $venues[$key]->id,
                'title' => $venues[$key]->title,
                'starts_at' => $starts->utc(),
                'ends_at' => $starts->addMinutes($venues[$key]->expected_duration_minutes)->utc(),
                'travel_minutes_from_previous' => 0,
                'locked' => false,
                'sort' => $sort,
            ]);
        }

        $review = $this->getJson("/api/trips/{$trip->id}/review", ['X-Guest-Token' => $guest->token])->assertOk()->json('data');
        $closures = collect($review['issues'])->filter(fn ($i) => in_array($i['reason'], ['closed', 'outside_hours', 'visit_overruns_close', 'after_last_admission'], true));

        $this->assertEqualsCanonicalizing(
            ['Thonburi canal long-tail', 'K. Panich', 'Sampheng Market', 'Wat Mangkon'],
            $closures->pluck('title')->unique()->values()->all(),
        );
        $this->assertFalse($review['all_clear']);
        $this->assertGreaterThanOrEqual(4, $review['hard_conflict_count']);
    }

    /** G03 — model casts and explicit strings plan the same local days, east and west of UTC. */
    public function test_g03_model_dates_and_explicit_dates_give_the_same_local_days(): void
    {
        foreach (['Asia/Bangkok' => [13.7563, 100.5018], 'America/New_York' => [40.7128, -74.0060]] as $zone => [$lat, $lng]) {
            $destination = $this->destination(['name' => $zone, 'timezone' => $zone, 'lat' => $lat, 'lng' => $lng]);
            $this->experience($destination, ['title' => 'Hall '.$zone, 'lat' => $lat, 'lng' => $lng, 'opening_hours' => $this->openAllWeek('09:00', '18:00')]);
            $guest = GuestSession::create(['token' => Str::random(40)]);
            $actor = new Actor(guestSessionId: $guest->id);
            $journey = $this->journey($destination, $actor, ['starts_on' => '2026-12-25', 'ends_on' => '2026-12-26', 'adults' => 1]);

            $model = $this->generateDays($actor, $journey, []);
            $explicit = $this->generateDays($actor, $journey, ['from' => '2026-12-25', 'to' => '2026-12-26']);

            $this->assertSame(['2026-12-25', '2026-12-26'], array_keys($model), "{$zone}: model-cast dates");
            $this->assertSame(array_keys($explicit), array_keys($model), "{$zone}: same local days");
            foreach ($model as $date => $starts) {
                foreach ($starts as $start) {
                    $this->assertSame($date, $start->format('Y-m-d'), "{$zone}: item on its own local day");
                    $this->assertSame($zone, $start->getTimezone()->getName());
                    $this->assertGreaterThanOrEqual('09:00', $start->format('H:i'), "{$zone}: within the local planning day");
                }
                $this->assertSame(
                    array_map(fn ($s) => $s->getTimestamp(), $explicit[$date] ?? []),
                    array_map(fn ($s) => $s->getTimestamp(), $starts),
                    "{$zone}: identical instants on {$date}",
                );
            }
        }
    }

    /** G03 — an offset-bearing `from` is an instant, converted, never re-read as wall time. */
    public function test_g03_offset_bearing_from_is_converted_to_the_destination_day(): void
    {
        $destination = $this->destination(['name' => 'Bangkok', 'timezone' => 'Asia/Bangkok', 'lat' => 13.7563, 'lng' => 100.5018]);
        $this->experience($destination, ['title' => 'Hall', 'lat' => 13.7563, 'lng' => 100.5018]);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $journey = $this->journey($destination, $actor, ['starts_on' => '2026-12-25', 'ends_on' => '2026-12-26', 'adults' => 1]);

        /* 2026-12-24T20:00Z is already 25 Dec 03:00 in Bangkok. */
        $days = $this->generateDays($actor, $journey, ['from' => '2026-12-24T20:00:00Z', 'to' => '2026-12-26']);
        $this->assertSame(['2026-12-25', '2026-12-26'], array_keys($days));
    }

    /** G04 — saved instants are exactly the instants the planner validated. */
    public function test_g04_persisted_instants_round_trip_unchanged(): void
    {
        [$guest, $trip] = $this->bangkokFixture();
        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], ['X-Guest-Token' => $guest->token])->assertCreated();

        $itinerary = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $trace = $itinerary->diagnostics['placements'] ?? null;
        $this->assertIsArray($trace, 'Planner records the instants it validated.');

        $rows = ItineraryItem::query()->whereIn('itinerary_day_id', $itinerary->days()->pluck('id'))->get()->keyBy('sort');
        foreach ($trace as $placement) {
            $row = ItineraryItem::query()->whereIn('itinerary_day_id', $itinerary->days()->pluck('id'))
                ->where('title', $placement['title'])->firstOrFail();
            $this->assertSame($placement['starts_at_epoch'], CarbonImmutable::parse($row->starts_at)->getTimestamp(), $placement['title']);
            $this->assertSame($placement['ends_at_epoch'], CarbonImmutable::parse($row->ends_at)->getTimestamp(), $placement['title']);
            $this->assertSame($placement['local_date'], CarbonImmutable::parse($row->starts_at)->setTimezone('Asia/Bangkok')->toDateString());
        }
        $this->assertNotEmpty($rows);
    }

    /** G07 — no feasible inventory: no forced closed stop, previous plan stays current. */
    public function test_g07_no_feasible_inventory_keeps_previous_plan_and_places_nothing_closed(): void
    {
        [$guest, $trip, $venues] = $this->bangkokFixture();
        $headers = ['X-Guest-Token' => $guest->token];
        $first = $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], $headers)->assertCreated()->json('data');

        /* Every venue now closed on both days. */
        foreach ($venues as $venue) {
            $venue->place->update(['opening_hours' => ['exceptions' => ['2026-12-25' => [], '2026-12-26' => []], 'mon' => [], 'tue' => [], 'wed' => [], 'thu' => [], 'fri' => [], 'sat' => [], 'sun' => []]]);
        }

        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], $headers);

        $current = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $closedPlaced = ItineraryItem::query()->whereIn('itinerary_day_id', $current->days()->pluck('id'))->where('kind', 'experience')->count();
        $this->assertTrue(
            $current->id === $first['id'] || $closedPlaced === 0,
            'Either the previous plan stays current or the new plan places no closed stop.',
        );

        $review = $this->getJson("/api/trips/{$trip->id}/review", $headers)->assertOk()->json('data');
        if ($current->id !== $first['id']) {
            $this->assertSame(0, $review['hard_conflict_count']);
        }
    }

    /** G08 — a forced post-save mismatch rolls back and the previous plan stays current. */
    public function test_g08_post_save_invariant_failure_rolls_back_and_preserves_previous_plan(): void
    {
        [$guest, $trip, $venues] = $this->bangkokFixture();
        $headers = ['X-Guest-Token' => $guest->token];
        $first = $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], $headers)->assertCreated()->json('data');
        $countBefore = ItineraryItem::query()->count();
        $itinerariesBefore = Itinerary::query()->where('trip_id', $trip->id)->count();

        /* Simulate a persistence layer that shifts saved instants. */
        ItineraryItem::saving(function (ItineraryItem $item) {
            if (app()->bound('test.shift_saved_items') && $item->kind === 'experience') {
                $item->starts_at = CarbonImmutable::parse($item->starts_at)->addHours(7);
                $item->ends_at = CarbonImmutable::parse($item->ends_at)->addHours(7);
            }
        });
        app()->instance('test.shift_saved_items', true);

        $response = $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], $headers);
        app()->forgetInstance('test.shift_saved_items');

        $response->assertStatus(409);
        $this->assertSame('plan_not_published', $response->json('code'));
        $this->assertTrue($response->json('retryable'));
        $this->assertSame($first['id'], Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->value('id'));
        $this->assertSame($countBefore, ItineraryItem::query()->count(), 'Rolled back: no orphaned rows.');
        $this->assertSame($itinerariesBefore, Itinerary::query()->where('trip_id', $trip->id)->count());
    }

    /** G05 — split periods, a holiday exception and exact close: only fully feasible visits. */
    public function test_g05_split_periods_holiday_exception_and_exact_close(): void
    {
        $destination = $this->destination(['name' => 'Bangkok', 'timezone' => 'Asia/Bangkok', 'lat' => 13.7563, 'lng' => 100.5018]);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $journey = $this->journey($destination, $actor, ['starts_on' => '2026-12-25', 'ends_on' => '2026-12-26', 'adults' => 1]);

        $split = $this->venue($destination, 'Split Hall', 13.7563, 100.5018, 150, $this->week([['09:00', '11:00'], ['14:00', '16:30']]), ['culture' => 90]);
        $holiday = $this->venue($destination, 'Holiday Shrine', 13.7570, 100.5020, 60, $this->week([['09:00', '18:00']]) + ['exceptions' => ['2026-12-25' => []]], ['culture' => 90]);
        $exact = $this->venue($destination, 'Exact Close Gallery', 13.7560, 100.5010, 120, $this->week([['09:00', '11:00']]), ['culture' => 90]);

        $trip = Trip::create(array_merge($actor->ownerAttributes(), ['journey_id' => $journey->id, 'title' => 't']));
        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], ['X-Guest-Token' => $guest->token])->assertCreated();
        $review = $this->getJson("/api/trips/{$trip->id}/review", ['X-Guest-Token' => $guest->token])->assertOk()->json('data');
        $this->assertSame(0, $review['hard_conflict_count'], json_encode($review['issues']));

        $current = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $rows = ItineraryItem::query()->whereIn('itinerary_day_id', $current->days()->pluck('id'))->where('kind', 'experience')->get();
        foreach ($rows as $row) {
            $local = CarbonImmutable::parse($row->starts_at)->setTimezone('Asia/Bangkok');
            $end = CarbonImmutable::parse($row->ends_at)->setTimezone('Asia/Bangkok');
            if ($row->experience_id === $split->id) {
                /* 150 minutes fits only in the afternoon period, exactly to close. */
                $this->assertSame('14:00', $local->format('H:i'));
                $this->assertSame('16:30', $end->format('H:i'));
            }
            if ($row->experience_id === $holiday->id) {
                $this->assertNotSame('2026-12-25', $local->toDateString(), 'Closed on the holiday exception.');
            }
            if ($row->experience_id === $exact->id) {
                $this->assertLessThanOrEqual('11:00', $end->format('H:i'));
            }
        }
    }

    /** G06 — London across the spring DST gap: correct local days, no hard errors. */
    public function test_g06_dst_gap_days_plan_on_the_right_local_dates(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-03-20 10:00:00', 'UTC'));
        $destination = $this->destination(['name' => 'London', 'timezone' => 'Europe/London']);
        $this->experience($destination, ['title' => 'Museum A', 'lat' => 51.5194, 'lng' => -0.1270, 'opening_hours' => $this->openAllWeek('10:00', '17:00')]);
        $this->experience($destination, ['title' => 'Museum B', 'lat' => 51.5200, 'lng' => -0.1280, 'opening_hours' => $this->openAllWeek('10:00', '17:00')]);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $journey = $this->journey($destination, $actor, ['starts_on' => '2027-03-27', 'ends_on' => '2027-03-28']);
        $trip = Trip::create(array_merge($actor->ownerAttributes(), ['journey_id' => $journey->id, 'title' => 't']));

        $data = $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], ['X-Guest-Token' => $guest->token])->assertCreated()->json('data');
        $this->assertSame(['2027-03-27', '2027-03-28'], array_column($data['days'], 'date'));
        $review = $this->getJson("/api/trips/{$trip->id}/review", ['X-Guest-Token' => $guest->token])->assertOk()->json('data');
        $this->assertSame(0, $review['hard_conflict_count'], json_encode($review['issues']));

        $current = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        foreach ($current->days()->with('items')->get() as $day) {
            foreach ($day->items->where('kind', 'experience') as $item) {
                $this->assertSame($day->date->toDateString(), CarbonImmutable::parse($item->starts_at)->setTimezone('Europe/London')->toDateString());
            }
        }
    }

    /** G06 — a skipped hour is refused; a repeated hour needs an explicit offset. */
    public function test_g06_manual_times_in_dst_gap_and_repeated_hour_are_explicit(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-03-20 10:00:00', 'UTC'));
        $destination = $this->destination(['name' => 'London', 'timezone' => 'Europe/London']);
        $venue = $this->experience($destination, ['title' => 'Night Club', 'opening_hours' => $this->openAllWeek('00:00', '23:59')]);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $journey = $this->journey($destination, $actor, ['starts_on' => '2027-03-28', 'ends_on' => '2027-03-28']);
        $trip = Trip::create(array_merge($actor->ownerAttributes(), ['journey_id' => $journey->id, 'title' => 't']));
        $headers = ['X-Guest-Token' => $guest->token];

        $gap = $this->postJson("/api/trips/{$trip->id}/items", ['experience_id' => $venue->id, 'date' => '2027-03-28', 'starts_at' => '2027-03-28T01:30:00'], $headers);
        $gap->assertStatus(422);
        $this->assertStringContainsString('clocks change', json_encode($gap->json()));

        $journey->update(['starts_on' => '2026-10-25', 'ends_on' => '2026-10-25']);
        $repeat = $this->postJson("/api/trips/{$trip->id}/items", ['experience_id' => $venue->id, 'date' => '2026-10-25', 'starts_at' => '2026-10-25T01:30:00'], $headers);
        $repeat->assertStatus(422);
        $this->assertStringContainsString('happens twice', json_encode($repeat->json()));
    }

    /** G09 — a rebuild keeps locked visits and fixed commitments and adds no hard errors. */
    public function test_g09_rebuild_keeps_locks_and_anchors_without_new_conflicts(): void
    {
        [$guest, $trip, $venues] = $this->bangkokFixture();
        $headers = ['X-Guest-Token' => $guest->token];
        $trip->journey->anchors()->create([
            'type' => 'restaurant',
            'title' => 'Fixed lunch booking',
            'starts_at' => CarbonImmutable::parse('2026-12-25 11:00', 'Asia/Bangkok'),
            'ends_at' => CarbonImmutable::parse('2026-12-25 12:00', 'Asia/Bangkok'),
            'lat' => 13.7500,
            'lng' => 100.4950,
        ]);

        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], $headers)->assertCreated();
        $first = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $lockedRow = ItineraryItem::query()->whereIn('itinerary_day_id', $first->days()->pluck('id'))->where('kind', 'experience')->orderBy('starts_at')->firstOrFail();
        $this->patchJson("/api/itinerary-items/{$lockedRow->id}", ['locked' => true], $headers)->assertOk();
        $lockedStart = CarbonImmutable::parse($lockedRow->fresh()->starts_at)->getTimestamp();

        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], $headers)->assertCreated();
        $second = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $this->assertNotSame($first->id, $second->id);

        $kept = ItineraryItem::query()->whereIn('itinerary_day_id', $second->days()->pluck('id'))->where('experience_id', $lockedRow->experience_id)->get();
        $this->assertCount(1, $kept);
        $this->assertTrue((bool) $kept->first()->locked);
        $this->assertSame($lockedStart, CarbonImmutable::parse($kept->first()->starts_at)->getTimestamp());
        $this->assertTrue(ItineraryItem::query()->whereIn('itinerary_day_id', $second->days()->pluck('id'))->where('kind', 'anchor')->exists());

        $review = $this->getJson("/api/trips/{$trip->id}/review", $headers)->assertOk()->json('data');
        $this->assertSame(0, $review['hard_conflict_count'], json_encode($review['issues']));
    }

    /** G08 — a manual edit saved while generation runs wins; the older job does not publish. */
    public function test_g08_concurrent_manual_edit_wins_over_older_generation(): void
    {
        [$guest, $trip] = $this->bangkokFixture();
        $headers = ['X-Guest-Token' => $guest->token];
        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], $headers)->assertCreated();
        $current = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();

        /* The edit lands after the planner has read the plan, before it publishes. */
        $bumped = false;
        \Illuminate\Support\Facades\DB::listen(function ($query) use ($current, &$bumped) {
            if (! $bumped && str_contains($query->sql, 'trips') && str_contains(strtolower($query->sql), 'for update')) {
                $bumped = true;
                Itinerary::query()->whereKey($current->id)->increment('edit_revision');
            }
        });

        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], $headers)->assertStatus(409)->assertJsonPath('code', 'stale_revision');
        $this->assertSame($current->id, Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->value('id'));
    }

    /** G23 — double tap and a lost success response: one durable plan. */
    public function test_g23_retry_with_the_same_operation_returns_the_same_plan(): void
    {
        [$guest, $trip] = $this->bangkokFixture();
        $headers = ['X-Guest-Token' => $guest->token];

        $firstResponse = $this->postJson("/api/trips/{$trip->id}/generate-itinerary", ['operation_id' => 'gen-1'], $headers);
        $this->assertSame(201, $firstResponse->status(), json_encode($firstResponse->json()));
        $first = $firstResponse->json();
        /* Response lost; the client retries with the same id. */
        $retry = $this->postJson("/api/trips/{$trip->id}/generate-itinerary", ['operation_id' => 'gen-1'], $headers)->assertOk()->json();

        $this->assertSame($first['data']['id'], $retry['data']['id']);
        $this->assertTrue($retry['meta']['replayed']);
        $this->assertSame(1, Itinerary::query()->where('trip_id', $trip->id)->count());

        /* Another traveller using the same id never replays this plan. */
        $other = GuestSession::create(['token' => Str::random(40)]);
        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", ['operation_id' => 'gen-1'], ['X-Guest-Token' => $other->token])->assertNotFound();

        /* A new id is a new plan. */
        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", ['operation_id' => 'gen-2'], $headers)->assertCreated();
        $this->assertSame(2, Itinerary::query()->where('trip_id', $trip->id)->count());
    }

    /**
     * G23: a build whose process died leaves its key "in progress". Generation
     * takes it over once stale; a fresh lock, and bookings (no expiry), never.
     */
    public function test_g23_a_stale_in_progress_generation_key_is_taken_over(): void
    {
        $guard = app(IdempotencyGuard::class);
        $request = ['from' => '2026-12-26'];
        $hash = hash('sha256', json_encode($request, JSON_THROW_ON_ERROR));
        $seed = fn (string $key, int $minutesAgo) => IdempotencyKey::create([
            'scope' => 'generate-itinerary', 'key' => $key, 'request_hash' => $hash,
            'status' => 'in_progress', 'locked_at' => CarbonImmutable::now()->subMinutes($minutesAgo),
        ]);

        $seed('stale', 10);
        $result = $guard->run('generate-itinerary', 'stale', $request, fn () => ['itinerary_id' => 'new'], null, 300);
        $this->assertFalse($result['replayed']);
        $this->assertSame('completed', IdempotencyKey::where('key', 'stale')->value('status'));

        $seed('fresh', 1);
        try {
            $guard->run('generate-itinerary', 'fresh', $request, fn () => $this->fail('A live build must not run twice.'), null, 300);
            $this->fail('Expected in progress.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already in progress', $e->getMessage());
        }

        $seed('booking-like', 60);
        try {
            $guard->run('generate-itinerary', 'booking-like', $request, fn () => $this->fail('No expiry without a stale window.'));
            $this->fail('Expected in progress.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already in progress', $e->getMessage());
        }
    }

    /** G23 — a failed attempt can be retried with the same id. */
    public function test_g23_failed_attempt_is_retryable_with_the_same_operation(): void
    {
        [$guest, $trip] = $this->bangkokFixture();
        $headers = ['X-Guest-Token' => $guest->token];
        ItineraryItem::saving(function (ItineraryItem $item) {
            if (app()->bound('test.shift_saved_items') && $item->kind === 'experience') {
                $item->starts_at = CarbonImmutable::parse($item->starts_at)->addHours(7);
                $item->ends_at = CarbonImmutable::parse($item->ends_at)->addHours(7);
            }
        });
        app()->instance('test.shift_saved_items', true);
        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", ['operation_id' => 'gen-x'], $headers)->assertStatus(409)->assertJsonPath('code', 'plan_not_published');
        app()->forgetInstance('test.shift_saved_items');

        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", ['operation_id' => 'gen-x'], $headers)->assertCreated();
        $this->assertSame(1, Itinerary::query()->where('trip_id', $trip->id)->count());
    }

    /** GEN03/GEN04: the status endpoint confirms the operation, scoped to caller and trip. */
    public function test_gen_operation_status_is_bound_to_the_operation_actor_and_trip(): void
    {
        [$guest, $trip] = $this->bangkokFixture();
        $headers = ['X-Guest-Token' => $guest->token];

        $this->getJson("/api/trips/{$trip->id}/generation-operations/op-1", $headers)->assertOk()
            ->assertJsonPath('data.status', 'unknown')->assertJsonPath('data.itinerary_id', null);

        $made = $this->postJson("/api/trips/{$trip->id}/generate-itinerary", ['operation_id' => 'op-1'], $headers)->assertCreated()->json('data.id');

        $status = $this->getJson("/api/trips/{$trip->id}/generation-operations/op-1", $headers)->assertOk()->json('data');
        $this->assertSame(['operation_id' => 'op-1', 'status' => 'completed', 'itinerary_id' => $made, 'is_current' => true], $status);
        $this->assertArrayNotHasKey('lease', $status);

        /* A different operation on the same trip says nothing about this one. */
        $this->getJson("/api/trips/{$trip->id}/generation-operations/op-2", $headers)->assertJsonPath('data.status', 'unknown');

        /* Another traveller cannot read it, even with the same operation id. */
        $other = GuestSession::create(['token' => Str::random(40)]);
        $this->getJson("/api/trips/{$trip->id}/generation-operations/op-1", ['X-Guest-Token' => $other->token])->assertNotFound();
    }

    /** GEN05: an operation id reused for a different request is refused, and nothing is made. */
    public function test_gen_operation_reused_with_a_different_payload_is_rejected(): void
    {
        [$guest, $trip] = $this->bangkokFixture();
        $headers = ['X-Guest-Token' => $guest->token];
        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", ['operation_id' => 'op-r', 'from' => '2026-12-25', 'to' => '2026-12-25'], $headers)->assertCreated();

        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", ['operation_id' => 'op-r', 'from' => '2026-12-26', 'to' => '2026-12-26'], $headers)
            ->assertStatus(409)->assertJsonPath('code', 'operation_reused')->assertJsonPath('retryable', false);
        $this->assertSame(1, Itinerary::query()->where('trip_id', $trip->id)->count());
    }

    /** GEN06/GEN07: a worker whose operation was taken over rolls back; the previous plan stays current. */
    public function test_gen_superseded_generation_publishes_nothing(): void
    {
        [$guest, $trip] = $this->bangkokFixture();
        $headers = ['X-Guest-Token' => $guest->token];
        $previous = $this->postJson("/api/trips/{$trip->id}/generate-itinerary", ['operation_id' => 'op-old'], $headers)->assertCreated()->json('data.id');

        /* While this build is saving, another worker takes the operation over. */
        ItineraryItem::saving(function () {
            if (app()->bound('test.take_over')) {
                IdempotencyKey::where('scope', 'generate-itinerary')->where('status', 'in_progress')
                    ->update(['response' => json_encode(['lease' => 'someone-else'])]);
            }
        });
        app()->instance('test.take_over', true);
        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", ['operation_id' => 'op-new'], $headers)
            ->assertStatus(409)->assertJsonPath('code', 'generation_superseded');
        app()->forgetInstance('test.take_over');

        $this->assertSame(1, Itinerary::query()->where('trip_id', $trip->id)->count(), 'The superseded plan rolled back entirely.');
        $this->assertSame($previous, Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->value('id'));
        /* The loser recorded no result. (Here the takeover shares the loser's
           connection and is rolled back with it; ownership across real
           connections is GenerationLeaseConcurrencyTest::test_gen11.) */
        $newKey = hash('sha256', (new Actor(guestSessionId: $guest->id))->key().'|'.$trip->id.'|op-new');
        $this->assertNotSame('completed', IdempotencyKey::where('key', $newKey)->value('status'));
    }

    /** GEN08: an attempt still running answers "in progress", never a second build. */
    public function test_gen_attempt_in_progress_is_not_built_twice(): void
    {
        [$guest, $trip] = $this->bangkokFixture();
        $headers = ['X-Guest-Token' => $guest->token];
        $actor = new Actor(guestSessionId: $guest->id);
        IdempotencyKey::create([
            'scope' => 'generate-itinerary',
            'key' => hash('sha256', $actor->key().'|'.$trip->id.'|op-live'),
            'request_hash' => hash('sha256', json_encode([], JSON_THROW_ON_ERROR)),
            'status' => 'in_progress',
            'locked_at' => CarbonImmutable::now()->subSeconds(20),
            'response' => ['lease' => 'live-worker'],
        ]);

        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", ['operation_id' => 'op-live'], $headers)
            ->assertStatus(409)->assertJsonPath('code', 'generation_in_progress');
        $this->getJson("/api/trips/{$trip->id}/generation-operations/op-live", $headers)->assertJsonPath('data.status', 'in_progress');
        $this->assertSame(0, Itinerary::query()->where('trip_id', $trip->id)->count());
    }

    /** G23 / metrics — provider calls are counted and each leg is asked once. */
    public function test_generation_records_latency_and_routing_call_counts(): void
    {
        [$guest, $trip] = $this->bangkokFixture();
        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], ['X-Guest-Token' => $guest->token])->assertCreated();
        $metrics = Itinerary::query()->where('trip_id', $trip->id)->value('diagnostics')['metrics'] ?? null;
        $this->assertIsArray($metrics);
        $this->assertArrayHasKey('elapsed_ms', $metrics);
        $this->assertSame($metrics['routing_legs'], $metrics['routing_provider_calls'], 'No leg is routed twice.');
    }

    /** @param list<array{0: string, 1: string}> $periods */
    private function week(array $periods): array
    {
        $out = [];
        foreach (['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'] as $day) {
            $out[$day] = $periods;
        }

        return $out;
    }

    /** @return array<string, list<CarbonImmutable>> local starts by local date */
    private function generateDays(Actor $actor, Journey $journey, array $options): array
    {
        $trip = Trip::create(array_merge($actor->ownerAttributes(), ['journey_id' => $journey->id, 'title' => 't']));
        $itinerary = app(ItineraryPlanner::class)->generate($actor, $trip, $options);
        $zone = $journey->destination->timezone;
        $out = [];
        foreach ($itinerary->fresh(['days.items'])->days->sortBy('date') as $day) {
            $out[$day->date->toDateString()] = $day->items
                ->where('kind', 'experience')
                ->sortBy('starts_at')
                ->map(fn ($i) => CarbonImmutable::parse($i->starts_at)->setTimezone($zone))
                ->values()
                ->all();
        }

        return $out;
    }

    /**
     * @return array{0: GuestSession, 1: Trip, 2: array<string, \App\Domains\Experiences\Models\Experience>}
     */
    private function bangkokFixture(): array
    {
        $destination = $this->destination([
            'name' => 'Bangkok',
            'timezone' => 'Asia/Bangkok',
            'lat' => 13.7563,
            'lng' => 100.5018,
            'currency' => 'THB',
            'country_code' => 'TH',
        ]);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $journey = $this->journey($destination, $actor, [
            'starts_on' => '2026-12-25',
            'ends_on' => '2026-12-26',
            'adults' => 1,
            'children' => 0,
        ]);

        $food = ['food' => 90, 'culture' => 60];
        $temple = ['culture' => 90, 'history' => 80];
        $venues = [
            'thonburi' => $this->venue($destination, 'Thonburi canal long-tail', 13.7460, 100.4880, 60, $this->openAllWeek('09:00', '17:00'), $food),
            'kpanich' => $this->venue($destination, 'K. Panich', 13.7560, 100.5030, 45, $this->openAllWeek('07:00', '19:00'), $food),
            'sampheng' => $this->venue($destination, 'Sampheng Market', 13.7420, 100.5050, 75, $this->openAllWeek('08:00', '18:00'), $food),
            'mangkon' => $this->venue($destination, 'Wat Mangkon', 13.7440, 100.5100, 45, $this->openAllWeek('08:00', '17:30'), $temple),
            'phonghand' => $this->venue($destination, 'Wat Pho', 13.7465, 100.4930, 90, $this->openAllWeek('08:00', '18:30'), $temple),
            'arun' => $this->venue($destination, 'Wat Arun', 13.7437, 100.4889, 60, $this->openAllWeek('08:00', '17:30'), $temple),
        ];

        $trip = Trip::create(array_merge($actor->ownerAttributes(), ['journey_id' => $journey->id, 'title' => 'Bangkok']));

        return [$guest, $trip, $venues];
    }

    private function venue(Destination $destination, string $title, float $lat, float $lng, int $minutes, array $hours, array $affinity): \App\Domains\Experiences\Models\Experience
    {
        return $this->experience($destination, [
            'slug' => Str::slug($title).'-'.Str::random(4),
            'title' => $title,
            'lat' => $lat,
            'lng' => $lng,
            'expected_duration_minutes' => $minutes,
            'opening_hours' => $hours,
            'interest_affinity' => $affinity,
            'uniqueness' => 80,
            'iconic_weight' => 80,
            'currency' => 'THB',
            'categories' => ['culture'],
        ]);
    }
}
