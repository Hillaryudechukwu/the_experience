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
use Illuminate\Support\Str;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

/**
 * ISSUE-08 (family suitability), ISSUE-09 (stated goals) and ISSUE-13
 * (typed age and travel-time requests). Synthetic fixtures.
 */
class PreferencesAndSearchTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 10:49:00', 'UTC'));
    }

    /** G16 — slow family, age six: two visits a day when feasible, never an age-restricted one. */
    public function test_g16_age_limit_is_a_hard_restriction_in_generation(): void
    {
        $london = $this->destination(['name' => 'London', 'timezone' => 'Europe/London']);
        $restricted = $this->experience($london, ['title' => 'Over-12s Escape Room', 'child_min_age' => 12, 'child_friendly_score' => 95, 'uniqueness' => 95, 'iconic_weight' => 95, 'lat' => 51.5080, 'lng' => -0.1280, 'categories' => ['family']]);
        $museum = $this->experience($london, ['title' => 'Science Museum', 'child_friendly_score' => 90, 'lat' => 51.4978, 'lng' => -0.1745, 'categories' => ['family', 'culture'], 'opening_hours' => $this->openAllWeek('10:00', '18:00')]);
        foreach ([['Coram\'s Fields', 51.5246, -0.1195], ['Diana Playground', 51.5065, -0.1880], ['Natural History Museum', 51.4967, -0.1764], ['Postal Museum', 51.5245, -0.1135]] as [$title, $lat, $lng]) {
            $this->experience($london, ['title' => $title, 'child_friendly_score' => 85, 'lat' => $lat, 'lng' => $lng, 'categories' => ['family'], 'opening_hours' => $this->openAllWeek('09:00', '18:00')]);
        }

        [$guest, $trip] = $this->trip($london, ['starts_on' => '2026-12-27', 'ends_on' => '2026-12-28', 'adults' => 2, 'children' => 1, 'child_ages' => [6], 'pace_override' => 'slow']);
        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], ['X-Guest-Token' => $guest->token])->assertCreated();

        $current = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $items = ItineraryItem::query()->whereIn('itinerary_day_id', $current->days()->pluck('id'))->where('kind', 'experience')->get();
        $this->assertNotContains($restricted->id, $items->pluck('experience_id')->all(), 'Ages 12+ never planned for a six-year-old.');
        foreach ($current->days()->with('items')->get() as $day) {
            $this->assertSame(2, $day->items->where('kind', 'experience')->count(), "Slow pace plans two visits on {$day->date->toDateString()} when inventory allows.");
        }

        /* Discovery holds the same line. */
        $ids = collect($this->postJson('/api/discovery/now', ['destination_id' => $london->id, 'child_ages' => [6], 'limit' => 40], ['X-Guest-Token' => $guest->token])->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($restricted->id, $ids);
        $this->assertContains($museum->id, $ids);
    }

    /** G17 — legacy journey without ages and no verified family venues: nothing invented. */
    public function test_g17_legacy_journey_without_ages_gets_no_invented_suitability(): void
    {
        $london = $this->destination(['name' => 'London', 'timezone' => 'Europe/London']);
        foreach ([['Gallery One', 51.5080, -0.1280], ['Gallery Two', 51.5090, -0.1290], ['Gallery Three', 51.5100, -0.1270]] as [$title, $lat, $lng]) {
            $this->experience($london, ['title' => $title, 'child_friendly_score' => 50, 'lat' => $lat, 'lng' => $lng]);
        }
        [$guest, $trip] = $this->trip($london, ['starts_on' => '2026-12-27', 'ends_on' => '2026-12-27', 'adults' => 2, 'children' => 1, 'child_ages' => []]);

        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], ['X-Guest-Token' => $guest->token])->assertCreated();
        $current = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $reasons = ItineraryItem::query()->whereIn('itinerary_day_id', $current->days()->pluck('id'))->where('kind', 'experience')->pluck('reason');
        foreach ($reasons as $reason) {
            $this->assertStringNotContainsStringIgnoringCase('works well with children', (string) $reason);
        }

        $kids = $this->postJson('/api/discovery/now', ['destination_id' => $london->id, 'categories' => ['family'], 'limit' => 40], ['X-Guest-Token' => $guest->token])->assertOk();
        $this->assertSame([], $kids->json('data'), 'Untagged galleries are not passed off as family venues.');
        $this->assertSame('Nothing matched that filter. Clear it to see everything in this city.', $kids->json('notice'));
    }

    /** G18 — Paris dinner and sunset with feasible inventory: a named dinner and a timed sunset. */
    public function test_g18_stated_dinner_and_sunset_are_fulfilled_when_feasible(): void
    {
        $paris = $this->destination(['name' => 'Paris', 'timezone' => 'Europe/Paris', 'lat' => 48.8566, 'lng' => 2.3522, 'country_code' => 'FR', 'currency' => 'EUR']);
        $this->experience($paris, ['title' => 'Le Petit Bistro', 'kind' => 'food', 'interest_affinity' => ['food' => 95], 'romance_score' => 90, 'lat' => 48.8570, 'lng' => 2.3530, 'expected_duration_minutes' => 90, 'opening_hours' => $this->openAllWeek('12:00', '23:00'), 'categories' => ['food_experience']]);
        $this->experience($paris, ['title' => 'Sacré-Cœur steps', 'best_time_of_day' => ['golden_hour'], 'romance_score' => 95, 'lat' => 48.8867, 'lng' => 2.3431, 'expected_duration_minutes' => 60, 'opening_hours' => $this->openAllWeek('06:00', '22:30')]);
        $this->experience($paris, ['title' => 'Louvre', 'lat' => 48.8606, 'lng' => 2.3376, 'opening_hours' => $this->openAllWeek('09:00', '18:00')]);
        $this->experience($paris, ['title' => 'Musée d\'Orsay', 'lat' => 48.8600, 'lng' => 2.3266, 'opening_hours' => $this->openAllWeek('09:30', '18:00')]);
        [$guest, $trip] = $this->trip($paris, ['starts_on' => '2026-12-29', 'ends_on' => '2026-12-29', 'adults' => 2, 'mission_goals' => $this->goals()]);

        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], ['X-Guest-Token' => $guest->token])->assertCreated();
        $review = $this->getJson("/api/trips/{$trip->id}/review", ['X-Guest-Token' => $guest->token])->assertOk()->json('data');
        $goals = collect($review['goals'])->keyBy('goal');

        $this->assertSame('met', $goals['memorable_dining']['status'], json_encode($goals));
        $this->assertSame('Le Petit Bistro', $goals['memorable_dining']['evidence']['title']);
        $this->assertStringContainsString('not booked', $goals['memorable_dining']['message']);
        $this->assertContains($goals['golden_hour']['status'], ['met', 'unmet']);
        if ($goals['golden_hour']['status'] === 'met') {
            $this->assertMatchesRegularExpression('/^\d{2}:\d{2}$/', $goals['golden_hour']['evidence']['sunset_local']);
        }
        $this->assertSame(0, $review['hard_conflict_count'], 'Goal fulfilment never at the cost of timing safety.');
    }

    /** G19 — no matching inventory: the dinner placeholder is never credited. */
    public function test_g19_placeholder_dinner_is_never_credited_as_the_goal(): void
    {
        $paris = $this->destination(['name' => 'Paris', 'timezone' => 'Europe/Paris', 'lat' => 48.8566, 'lng' => 2.3522]);
        $this->experience($paris, ['title' => 'Louvre', 'lat' => 48.8606, 'lng' => 2.3376, 'opening_hours' => $this->openAllWeek('09:00', '18:00')]);
        $this->experience($paris, ['title' => 'Musée d\'Orsay', 'lat' => 48.8600, 'lng' => 2.3266, 'opening_hours' => $this->openAllWeek('09:30', '18:00')]);
        [$guest, $trip] = $this->trip($paris, ['starts_on' => '2026-12-29', 'ends_on' => '2026-12-29', 'adults' => 2, 'mission_goals' => $this->goals()]);

        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [], ['X-Guest-Token' => $guest->token])->assertCreated();
        $current = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $this->assertTrue(ItineraryItem::query()->whereIn('itinerary_day_id', $current->days()->pluck('id'))->where('kind', 'meal')->where('title', 'Dinner')->exists());

        $goals = collect($this->getJson("/api/trips/{$trip->id}/review", ['X-Guest-Token' => $guest->token])->json('data.goals'))->keyBy('goal');
        $this->assertSame('unmet', $goals['memorable_dining']['status']);
        $this->assertStringContainsString('not a restaurant suggestion', $goals['memorable_dining']['message']);
        $this->assertNotSame('met', $goals['golden_hour']['status']);
    }

    /** G21 — "History within 20 minutes": applied from a real origin, explained without one. */
    public function test_g21_travel_limit_needs_an_origin(): void
    {
        $bangkok = $this->destination(['name' => 'Bangkok', 'timezone' => 'Asia/Bangkok', 'lat' => 13.7563, 'lng' => 100.5018]);
        $near = $this->experience($bangkok, ['title' => 'Old Temple', 'lat' => 13.7570, 'lng' => 100.5020, 'categories' => ['culture']]);
        $far = $this->experience($bangkok, ['title' => 'Ancient City', 'lat' => 13.8200, 'lng' => 100.5300, 'categories' => ['culture']]);
        $guest = GuestSession::create(['token' => Str::random(40)]);

        $without = $this->postJson('/api/discovery/search', ['q' => 'History within 20 minutes', 'destination_id' => $bangkok->id], ['X-Guest-Token' => $guest->token])->assertOk();
        $this->assertFalse($without->json('travel_constraint.applied'));
        $this->assertSame('origin_unknown', $without->json('travel_constraint.reason'));
        $this->assertStringContainsString('20 minutes', $without->json('notice'));
        $this->assertEqualsCanonicalizing([$near->id, $far->id], collect($without->json('data'))->pluck('id')->all());

        $with = $this->postJson('/api/discovery/search', ['q' => 'History within 20 minutes', 'destination_id' => $bangkok->id, 'lat' => 13.7563, 'lng' => 100.5018], ['X-Guest-Token' => $guest->token])->assertOk();
        $this->assertTrue($with->json('travel_constraint.applied'));
        $this->assertSame([$near->id], collect($with->json('data'))->pluck('id')->all());
        foreach ($with->json('data') as $card) {
            $this->assertLessThanOrEqual(20, $card['travel']['minutes']);
        }
    }

    /** G20 — "for my 6-year-old" searches family venues the child may enter. */
    public function test_g20_child_age_search_respects_age_limits(): void
    {
        $london = $this->destination(['name' => 'London', 'timezone' => 'Europe/London']);
        $ok = $this->experience($london, ['title' => 'Toy Museum', 'categories' => ['family']]);
        $tooOld = $this->experience($london, ['title' => 'Teen Climbing Wall', 'child_min_age' => 10, 'categories' => ['family']]);
        $guest = GuestSession::create(['token' => Str::random(40)]);

        $response = $this->postJson('/api/discovery/search', ['q' => 'A good place for my 6-year-old', 'destination_id' => $london->id], ['X-Guest-Token' => $guest->token])->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($ok->id, $ids);
        $this->assertNotContains($tooOld->id, $ids);
        $this->assertContains('suitable for age 6', $response->json('interpreted.understood_as'));
    }

    /** G22 — exact venue name, nonsense, and recovery with no stale filter. */
    public function test_g22_exact_name_nonsense_and_clear(): void
    {
        $bangkok = $this->destination(['name' => 'Bangkok', 'timezone' => 'Asia/Bangkok', 'lat' => 13.7563, 'lng' => 100.5018]);
        $siam = $this->experience($bangkok, ['title' => 'Museum Siam', 'lat' => 13.7440, 'lng' => 100.4940, 'categories' => ['culture']]);
        $other = $this->experience($bangkok, ['title' => 'National Museum Bangkok', 'lat' => 13.7570, 'lng' => 100.4920, 'categories' => ['culture']]);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $headers = ['X-Guest-Token' => $guest->token];

        $exact = $this->postJson('/api/discovery/search', ['q' => 'Museum Siam', 'destination_id' => $bangkok->id], $headers)->assertOk();
        $this->assertSame($siam->id, $exact->json('data.0.id'), json_encode($exact->json()));

        $nonsense = $this->postJson('/api/discovery/search', ['q' => 'qzxv wplk', 'destination_id' => $bangkok->id], $headers)->assertOk();
        $this->assertSame([], $nonsense->json('data'));

        /* Rapid switch: the next request carries none of the last one's filters. */
        $after = $this->postJson('/api/discovery/search', ['q' => 'museum', 'destination_id' => $bangkok->id], $headers)->assertOk();
        $this->assertEqualsCanonicalizing([$siam->id, $other->id], collect($after->json('data'))->pluck('id')->all());
        $this->assertArrayNotHasKey('query', $after->json('interpreted.filters'));
    }

    private function goals(): array
    {
        return [
            ['goal' => 'romantic', 'weight' => 0.9, 'evidence' => "From what you wrote: 'romantic'"],
            ['goal' => 'golden_hour', 'weight' => 0.9, 'evidence' => "From what you wrote: 'sunset'"],
            ['goal' => 'memorable_dining', 'weight' => 0.9, 'evidence' => "From what you wrote: 'dinner'"],
        ];
    }

    /** @return array{0: GuestSession, 1: Trip} */
    private function trip(Destination $destination, array $attributes): array
    {
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $journey = $this->journey($destination, $actor, $attributes);
        $trip = Trip::create(array_merge($actor->ownerAttributes(), ['journey_id' => $journey->id, 'title' => 't']));

        return [$guest, $trip];
    }
}
