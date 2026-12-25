<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Destinations\Models\Destination;
use App\Domains\ExternalSources\Contracts\RoutingProvider;
use App\Domains\Identity\Models\GuestSession;
use App\Domains\Itineraries\Services\ReviewCategory;
use App\Domains\Shared\ValueObjects\Actor;
use App\Domains\Trips\Models\ItineraryDay;
use App\Domains\Trips\Models\Trip;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BuildsTravelScenarios;
use Tests\Support\FixedRoutingProvider;
use Tests\TestCase;

/**
 * ISSUE-07 / ISSUE-10: a missing route is uncertainty, not a conflict;
 * a meal placeholder is occupied time, not a place; yesterday's last stop is
 * not where this morning starts; one unknown leg is reported once.
 */
class ReviewClassificationTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 10:49:00', 'UTC'));
    }

    /** G13 — London, unknown travel only: zero confirmed conflicts, visible uncertainty. */
    public function test_g13_unknown_travel_only_is_not_a_timing_conflict(): void
    {
        [$guest, $trip, $destination] = $this->trip('Europe/London', 51.5074, -0.1278, '2026-12-27', '2026-12-28');
        $a = $this->experience($destination, ['title' => 'British Museum', 'lat' => 51.5194, 'lng' => -0.1270]);
        $b = $this->experience($destination, ['title' => 'Coram\'s Fields', 'lat' => 51.5246, 'lng' => -0.1195]);
        $c = $this->experience($destination, ['title' => 'Foundling Museum', 'lat' => 51.5246, 'lng' => -0.1218]);
        $itinerary = $this->itinerary($trip);
        $day = $itinerary->days()->create(['date' => '2026-12-27', 'summary' => 's']);
        $this->stop($day, $a, '2026-12-27 10:00', 60, 'Europe/London');
        $this->stop($day, $b, '2026-12-27 11:30', 60, 'Europe/London');
        $this->stop($day, $c, '2026-12-27 14:00', 60, 'Europe/London');

        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(fail: true));

        $review = $this->getJson("/api/trips/{$trip->id}/review", ['X-Guest-Token' => $guest->token])->assertOk()->json('data');

        $this->assertSame(0, $review['hard_conflict_count']);
        $this->assertSame(0, $review['timing_issue_count'], 'Installed clients read this as the conflict count.');
        $this->assertFalse($review['all_clear'], 'Uncertainty never reads as all clear.');
        $this->assertGreaterThan(0, $review['category_counts'][ReviewCategory::TRAVEL_UNVERIFIED]);
        $this->assertStringNotContainsString('conflict', strtolower(str_replace('No confirmed conflicts', '', $review['summary'])));
        $this->assertStringContainsString('travel time', $review['summary']);
        foreach ($review['issues'] as $issue) {
            $this->assertSame(ReviewCategory::TRAVEL_UNVERIFIED, $issue['category']);
            $this->assertSame('warning', $issue['severity']);
        }

        /* Two unknown legs (A→B, B→C), each reported once with both ends. */
        $this->assertCount(2, $review['issues']);
        foreach ($review['issues'] as $issue) {
            $this->assertCount(2, $issue['evidence']['leg_entry_ids']);
        }
        $this->assertSame(3, $review['affected_visit_count']);
        $this->assertSame(0, $review['conflicted_visit_count']);
    }

    /** G14 — meal placeholders and the start of day two. */
    public function test_g14_meal_placeholder_and_next_morning_create_no_fictitious_legs(): void
    {
        [$guest, $trip, $destination] = $this->trip('Europe/Paris', 48.8566, 2.3522, '2026-12-29', '2026-12-30');
        $louvre = $this->experience($destination, ['title' => 'Louvre', 'lat' => 48.8606, 'lng' => 2.3376]);
        $orsay = $this->experience($destination, ['title' => 'Musée d\'Orsay', 'lat' => 48.8600, 'lng' => 2.3266]);
        $montmartre = $this->experience($destination, ['title' => 'Montmartre', 'lat' => 48.8867, 'lng' => 2.3431]);
        $itinerary = $this->itinerary($trip);
        $d1 = $itinerary->days()->create(['date' => '2026-12-29', 'summary' => 's']);
        $d2 = $itinerary->days()->create(['date' => '2026-12-30', 'summary' => 's']);
        $this->stop($d1, $louvre, '2026-12-29 10:00', 90, 'Europe/Paris');
        $this->meal($d1, 'Lunch', '2026-12-29 12:30', 60, 'Europe/Paris');
        $this->stop($d1, $orsay, '2026-12-29 14:00', 90, 'Europe/Paris');
        $this->meal($d1, 'Dinner', '2026-12-29 19:00', 60, 'Europe/Paris');
        $this->stop($d2, $montmartre, '2026-12-30 10:00', 90, 'Europe/Paris');

        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(minutes: 20));

        $review = $this->getJson("/api/trips/{$trip->id}/review", ['X-Guest-Token' => $guest->token])->assertOk()->json('data');

        $this->assertSame([], $review['issues'], 'Known legs either side of lunch; nothing bridges the night.');
        $this->assertSame(2, $review['category_counts'][ReviewCategory::FLEXIBLE_BLOCK]);
        $this->assertTrue($review['all_clear']);
    }

    /** G14 — the placeholder's reserved minutes still count toward the journey. */
    public function test_g14_placeholder_time_is_reserved_not_a_zero_minute_hop(): void
    {
        [$guest, $trip, $destination] = $this->trip('Europe/Paris', 48.8566, 2.3522, '2026-12-29', '2026-12-30');
        $louvre = $this->experience($destination, ['title' => 'Louvre', 'lat' => 48.8606, 'lng' => 2.3376]);
        $orsay = $this->experience($destination, ['title' => 'Musée d\'Orsay', 'lat' => 48.8600, 'lng' => 2.3266]);
        $itinerary = $this->itinerary($trip);
        $d1 = $itinerary->days()->create(['date' => '2026-12-29', 'summary' => 's']);
        /* Louvre ends 12:00, lunch 12:00–13:00, Orsay 13:10: 60 reserved + 40 travel > 70. */
        $this->stop($d1, $louvre, '2026-12-29 10:30', 90, 'Europe/Paris');
        $this->meal($d1, 'Lunch', '2026-12-29 12:00', 60, 'Europe/Paris');
        $this->stop($d1, $orsay, '2026-12-29 13:10', 90, 'Europe/Paris');

        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(minutes: 40));

        $review = $this->getJson("/api/trips/{$trip->id}/review", ['X-Guest-Token' => $guest->token])->assertOk()->json('data');
        /* One infeasible leg, seen from each end (different rule codes). */
        $this->assertEqualsCanonicalizing(['unreachable_next', 'unreachable_previous'], array_column($review['issues'], 'reason'));
        $inbound = collect($review['issues'])->firstWhere('reason', 'unreachable_previous');
        $this->assertSame(60, $inbound['evidence']['previous_bridged_placeholder_minutes']);
        $this->assertSame(2, $review['hard_conflict_count']);
        $this->assertSame(2, $review['conflicted_visit_count']);
    }

    /** G15 — accepting uncertainty and a repeat never clears a hard conflict. */
    public function test_g15_hard_conflict_survives_accepted_uncertainty_and_repeat(): void
    {
        [$guest, $trip, $destination] = $this->trip('Europe/London', 51.5074, -0.1278, '2026-12-27', '2026-12-28');
        $unknown = $this->experience($destination, ['title' => 'Unknown Hours Gallery', 'lat' => 51.5100, 'lng' => -0.1300, 'opening_hours' => null]);
        $next = $this->experience($destination, ['title' => 'Tower', 'lat' => 51.5081, 'lng' => -0.0759]);
        $itinerary = $this->itinerary($trip);
        $d1 = $itinerary->days()->create(['date' => '2026-12-27', 'summary' => 's']);
        $d2 = $itinerary->days()->create(['date' => '2026-12-28', 'summary' => 's']);
        $this->stop($d1, $unknown, '2026-12-27 10:00', 60, 'Europe/London', ['hours_unconfirmed']);
        $this->stop($d1, $next, '2026-12-27 11:05', 60, 'Europe/London');
        $this->stop($d2, $unknown, '2026-12-28 10:00', 60, 'Europe/London', ['hours_unconfirmed']);

        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(minutes: 30));
        $headers = ['X-Guest-Token' => $guest->token];

        $review = $this->getJson("/api/trips/{$trip->id}/review", $headers)->assertOk()->json('data');
        $repeat = collect($review['issues'])->firstWhere('reason', 'repeat_visit');
        $this->assertNotNull($repeat);
        $this->postJson("/api/trips/{$trip->id}/review/repeats", ['entry_ids' => array_column($repeat['evidence']['visits'], 'entry_id')], $headers)->assertOk();

        $after = $this->getJson("/api/trips/{$trip->id}/review", $headers)->assertOk()->json('data');
        $this->assertSame(2, $after['hard_conflict_count']);
        $this->assertEqualsCanonicalizing(['unreachable_next', 'unreachable_previous'], collect($after['issues'])->where('category', ReviewCategory::HARD_CONFLICT)->pluck('reason')->values()->all());
        $this->assertSame(0, $after['repeat_issue_count']);
        $this->assertSame('partial', $after['coverage']);
        $this->assertFalse($after['all_clear']);
        $this->assertStringStartsWith('2 timing conflicts', $after['summary']);
    }

    /** Unknown codes stay visible and are never promoted or dropped. */
    public function test_unknown_codes_are_visible_and_block_all_clear(): void
    {
        $this->assertSame(ReviewCategory::NEEDS_REVIEW, ReviewCategory::of('something_new', 'warning'));
        $this->assertSame(ReviewCategory::HARD_CONFLICT, ReviewCategory::of('something_new', 'error'));
        $this->assertSame(ReviewCategory::TRAVEL_UNVERIFIED, ReviewCategory::of('travel_unavailable'));
    }

    /** An overnight commitment does bridge the night. */
    public function test_overnight_stop_is_still_a_neighbour_the_next_morning(): void
    {
        [$guest, $trip, $destination] = $this->trip('Asia/Bangkok', 13.7563, 100.5018, '2026-12-25', '2026-12-26');
        $market = $this->experience($destination, ['title' => 'Night market', 'lat' => 13.7400, 'lng' => 100.5100, 'opening_hours' => $this->openAllWeek('18:00', '03:00')]);
        $early = $this->experience($destination, ['title' => 'Dawn alms', 'lat' => 13.7600, 'lng' => 100.4900, 'opening_hours' => $this->openAllWeek('00:00', '23:59')]);
        $itinerary = $this->itinerary($trip);
        $d1 = $itinerary->days()->create(['date' => '2026-12-25', 'summary' => 's']);
        $d2 = $itinerary->days()->create(['date' => '2026-12-26', 'summary' => 's']);
        $this->stop($d1, $market, '2026-12-25 23:30', 120, 'Asia/Bangkok');
        $this->stop($d2, $early, '2026-12-26 01:40', 60, 'Asia/Bangkok');

        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(minutes: 30));
        $review = $this->getJson("/api/trips/{$trip->id}/review", ['X-Guest-Token' => $guest->token])->assertOk()->json('data');

        /* Market ends 01:30 on the 26th; 30 min travel; 01:40 is too early. */
        $this->assertContains('unreachable_previous', array_column($review['issues'], 'reason'));
    }

    /** @return array{0: GuestSession, 1: Trip, 2: Destination} */
    private function trip(string $zone, float $lat, float $lng, string $from, string $to): array
    {
        $destination = $this->destination(['name' => $zone, 'timezone' => $zone, 'lat' => $lat, 'lng' => $lng]);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $journey = $this->journey($destination, $actor, ['starts_on' => $from, 'ends_on' => $to]);
        $trip = Trip::create(array_merge($actor->ownerAttributes(), ['journey_id' => $journey->id, 'title' => 't']));

        return [$guest, $trip, $destination];
    }

    private function itinerary(Trip $trip)
    {
        return $trip->itineraries()->create(['version' => 1, 'generated_at' => now(), 'engine_version' => 'test', 'is_current' => true]);
    }

    private function stop(ItineraryDay $day, $experience, string $local, int $minutes, string $zone, array $acks = []): void
    {
        $starts = CarbonImmutable::parse($local, $zone);
        $day->items()->create([
            'kind' => 'experience',
            'experience_id' => $experience->id,
            'title' => $experience->title,
            'starts_at' => $starts->utc(),
            'ends_at' => $starts->addMinutes($minutes)->utc(),
            'travel_minutes_from_previous' => 0,
            'locked' => false,
            'acknowledgements' => $acks,
            'sort' => $day->items()->count(),
        ]);
    }

    private function meal(ItineraryDay $day, string $title, string $local, int $minutes, string $zone): void
    {
        $starts = CarbonImmutable::parse($local, $zone);
        $day->items()->create([
            'kind' => 'meal',
            'title' => $title,
            'starts_at' => $starts->utc(),
            'ends_at' => $starts->addMinutes($minutes)->utc(),
            'travel_minutes_from_previous' => 0,
            'locked' => false,
            'sort' => $day->items()->count(),
        ]);
    }
}
