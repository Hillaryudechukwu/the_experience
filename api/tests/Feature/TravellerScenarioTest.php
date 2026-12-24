<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Destinations\Models\Destination;
use App\Domains\Identity\Models\GuestSession;
use App\Domains\Shared\ValueObjects\Actor;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\ItineraryItem;
use App\Domains\Trips\Models\Trip;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

/**
 * PR99 §13: the original traveller journeys, end to end through the API,
 * with synthetic fixtures and a frozen clock. Scenario C (Bangkok) is
 * GenerationReviewAgreementTest::test_g01 (fresh read and review agree) and
 * test_g02 (the historical invalid plan still shows its four closures).
 */
class TravellerScenarioTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    private const HARD = ['closed', 'outside_hours', 'after_last_admission', 'visit_overruns_close', 'split_interval', 'unreachable_previous', 'unreachable_next', 'overlaps_stop'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 10:49:00', 'UTC'));
    }

    /** Scenario A: London, 27–28 Dec, two adults and a six-year-old, slow pace, family and museums. */
    public function test_scenario_a_london_family_slow_pace(): void
    {
        $london = $this->destination(['name' => 'London', 'timezone' => 'Europe/London', 'lat' => 51.5074, 'lng' => -0.1278]);
        $family = ['interest_affinity' => ['museums' => 85, 'family' => 85], 'child_friendly_score' => 90];
        $stated = [];
        foreach (['Toy Museum' => 6, 'Science Galleries' => 5, 'Model Railway Hall' => 4] as $title => $minimum) {
            $stated[] = $this->experience($london, array_merge($family, ['title' => $title, 'child_min_age' => $minimum, 'categories' => ['family', 'culture'], 'lat' => 51.5080, 'lng' => -0.1270]))->id;
        }
        $unknown = $this->experience($london, array_merge($family, ['title' => 'Riverside Short Walk', 'categories' => ['family', 'nature'], 'lat' => 51.5070, 'lng' => -0.1260, 'weather_exposure' => 'outdoor']))->id;
        $restricted = $this->experience($london, array_merge($family, ['title' => 'Escape Room', 'child_min_age' => 12, 'categories' => ['family'], 'uniqueness' => 95]))->id;

        [$guest, $trip] = $this->trip($london, [
            'starts_on' => '2026-12-27', 'ends_on' => '2026-12-28', 'reason' => 'family',
            'adults' => 2, 'children' => 1, 'child_ages' => [6], 'pace_override' => 'slow',
        ]);

        $items = $this->generate($guest, $trip);
        $byDay = $items->groupBy(fn (ItineraryItem $i) => CarbonImmutable::parse($i->starts_at)->setTimezone('Europe/London')->toDateString());

        $this->assertSame(['2026-12-27', '2026-12-28'], $byDay->keys()->sort()->values()->all());
        foreach ($byDay as $date => $day) {
            $this->assertCount(2, $day, "Slow pace with enough inventory: two experiences on {$date}.");
        }
        $this->assertNotContains($restricted, $items->pluck('experience_id')->all(), 'A 12+ venue is never planned for a six-year-old.');
        $this->assertSame([], array_diff($items->pluck('experience_id')->all(), [...$stated, $unknown]));

        $review = $this->review($guest, $trip);
        $this->assertSame([], $this->hard($review), 'No hard timing conflicts.');
        $this->assertArrayHasKey('hard_conflict_count', $review);
        $this->assertSame(0, $review['hard_conflict_count'], 'The shown count matches the issues.');
        $this->assertSame(0, $review['conflicted_visit_count']);

        $suitability = collect($review['goals'])->firstWhere('goal', 'child_age_suitability');
        $this->assertNotNull($suitability);
        if ($items->pluck('experience_id')->contains($unknown)) {
            $this->assertSame('unverified', $suitability['status']);
            $this->assertStringContainsString('Riverside Short Walk does not state an age limit', $suitability['message']);
        } else {
            $this->assertSame('met', $suitability['status']);
        }
        $this->assertStringNotContainsString('6', json_encode($suitability['evidence']), 'The age is not repeated in the evidence.');
    }

    /** Scenario B: Paris, 29–30 Dec, two adults, balanced, romantic dinner and sunset, budget and availability. */
    public function test_scenario_b_paris_romantic_dinner_and_sunset(): void
    {
        $paris = $this->destination(['name' => 'Paris', 'timezone' => 'Europe/Paris', 'lat' => 48.8566, 'lng' => 2.3522, 'currency' => 'EUR', 'country_code' => 'FR']);
        $dinner = $this->experience($paris, [
            'title' => 'Candlelit Bistro', 'kind' => 'food', 'categories' => ['food_experience', 'romantic'],
            'romance_score' => 92, 'interest_affinity' => ['food' => 90], 'is_free' => false, 'price_from_minor' => 4500, 'currency' => 'EUR',
            'min_duration_minutes' => 75, 'expected_duration_minutes' => 90, 'max_duration_minutes' => 120,
            'opening_hours' => $this->openAllWeek('18:30', '23:30'), 'lat' => 48.8570, 'lng' => 2.3525,
        ]);
        $sunset = $this->experience($paris, [
            'title' => 'Hilltop Viewpoint', 'kind' => 'viewpoint', 'categories' => ['romantic', 'nature'], 'best_time_of_day' => ['golden_hour'],
            'romance_score' => 90, 'interest_affinity' => ['photography' => 90], 'weather_exposure' => 'outdoor',
            'expected_duration_minutes' => 45, 'min_duration_minutes' => 30, 'lat' => 48.8580, 'lng' => 2.3530,
        ]);
        $tooDear = $this->experience($paris, [
            'title' => 'Private Seine Cruise', 'categories' => ['romantic'], 'romance_score' => 99, 'uniqueness' => 99,
            'is_free' => false, 'price_from_minor' => 30000, 'currency' => 'EUR', 'lat' => 48.8560, 'lng' => 2.3520,
        ]);
        foreach (['Covered Passage', 'Small Gallery'] as $title) {
            $this->experience($paris, ['title' => $title, 'categories' => ['culture'], 'romance_score' => 70, 'lat' => 48.8568, 'lng' => 2.3518]);
        }

        [$guest, $trip] = $this->trip($paris, [
            'starts_on' => '2026-12-29', 'ends_on' => '2026-12-30', 'reason' => 'romantic', 'adults' => 2, 'currency' => 'EUR',
            'pace_override' => 'moderate', 'daily_budget_minor' => 15000,
            'mission_goals' => [
                ['goal' => 'romantic', 'weight' => 0.9],
                ['goal' => 'memorable_dining', 'weight' => 0.9],
                ['goal' => 'golden_hour', 'weight' => 0.9],
            ],
        ]);

        /* The traveller is free from 11:00 to 23:00, Paris time. */
        $items = $this->generate($guest, $trip, ['day_start' => '11:00', 'day_end' => '23:00']);

        foreach ($items as $item) {
            $local = CarbonImmutable::parse($item->starts_at)->setTimezone('Europe/Paris');
            $this->assertGreaterThanOrEqual('11:00', $local->format('H:i'), "{$item->title} respects the traveller's start.");
            $this->assertLessThanOrEqual('23:00', CarbonImmutable::parse($item->ends_at)->setTimezone('Europe/Paris')->format('H:i'));
        }
        $this->assertNotContains($tooDear->id, $items->pluck('experience_id')->all(), 'A 600 EUR cruise for two never fits a 150 EUR day.');

        $dinners = $items->where('experience_id', $dinner->id);
        $this->assertNotEmpty($dinners, 'The named restaurant is suggested for dinner.');
        $this->assertGreaterThanOrEqual('18:30', CarbonImmutable::parse($dinners->first()->starts_at)->setTimezone('Europe/Paris')->format('H:i'));

        $view = $items->firstWhere('experience_id', $sunset->id);
        $this->assertNotNull($view, 'The sunset viewpoint is planned.');
        $sunsetLocal = $paris->sunsetOn(CarbonImmutable::parse($view->starts_at)->setTimezone('Europe/Paris'));
        $this->assertNotNull($sunsetLocal);
        $viewStart = CarbonImmutable::parse($view->starts_at);
        $this->assertTrue($viewStart->greaterThanOrEqualTo($sunsetLocal->subMinutes(45)) && $viewStart->lessThanOrEqualTo($sunsetLocal->addMinutes(15)), 'Timed around Paris sunset, not server time.');

        $review = $this->review($guest, $trip);
        $this->assertSame([], $this->hard($review));
        $goals = collect($review['goals'])->keyBy('goal');
        $this->assertSame('met', $goals['memorable_dining']['status']);
        $this->assertSame('met', $goals['golden_hour']['status']);
        $this->assertSame('met', $goals['daily_budget']['status']);
        $this->assertStringContainsString('Paris', $paris->timezone);
    }

    /** Scenario B without a restaurant: the dinner goal is reported unmet, never fabricated. */
    public function test_scenario_b_without_inventory_does_not_fabricate_a_dinner(): void
    {
        $paris = $this->destination(['name' => 'Paris', 'timezone' => 'Europe/Paris', 'lat' => 48.8566, 'lng' => 2.3522, 'currency' => 'EUR']);
        $this->experience($paris, ['title' => 'Covered Passage', 'categories' => ['culture'], 'lat' => 48.8568, 'lng' => 2.3518]);
        [$guest, $trip] = $this->trip($paris, [
            'starts_on' => '2026-12-29', 'ends_on' => '2026-12-29', 'adults' => 2, 'currency' => 'EUR',
            'mission_goals' => [['goal' => 'memorable_dining', 'weight' => 0.9]],
        ]);

        $this->generate($guest, $trip);
        $goal = collect($this->review($guest, $trip)['goals'])->firstWhere('goal', 'memorable_dining');

        $this->assertSame('unmet', $goal['status']);
        $this->assertStringContainsString('no suitable restaurant', strtolower($goal['message']));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array{0: GuestSession, 1: Trip} */
    private function trip(Destination $destination, array $attributes): array
    {
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $journey = $this->journey($destination, $actor, $attributes);

        return [$guest, Trip::create(array_merge($actor->ownerAttributes(), ['journey_id' => $journey->id, 'title' => 'Scenario']))];
    }

    /** @return Collection<int, ItineraryItem> */
    private function generate(GuestSession $guest, Trip $trip, array $options = []): Collection
    {
        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", $options, ['X-Guest-Token' => $guest->token])->assertCreated();
        $itinerary = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();

        return ItineraryItem::query()->whereIn('itinerary_day_id', $itinerary->days()->pluck('id'))->where('kind', 'experience')->orderBy('starts_at')->get();
    }

    private function review(GuestSession $guest, Trip $trip): array
    {
        return $this->getJson("/api/trips/{$trip->id}/review", ['X-Guest-Token' => $guest->token])->assertOk()->json('data');
    }

    private function hard(array $review): array
    {
        return array_values(array_filter($review['issues'], fn (array $i) => in_array($i['reason'], self::HARD, true)));
    }
}
