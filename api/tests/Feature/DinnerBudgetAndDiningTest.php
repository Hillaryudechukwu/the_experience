<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Bookings\Models\Booking;
use App\Domains\Bookings\Models\BookingItem;
use App\Domains\Destinations\Models\Destination;
use App\Domains\Experiences\Models\Experience;
use App\Domains\Identity\Models\GuestSession;
use App\Domains\Journeys\Models\Journey;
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
 * PR #99 follow-up: PR99-01 (dinner inside the traveller's time), PR99-02
 * (remaining daily budget) and PR99-06 (dinner needs a dining venue).
 *
 * Synthetic fixtures, frozen clock, estimator routing. A restaurant placed
 * at the destination's own coordinates is a zero-minute walk from the start,
 * so boundaries can be asserted to the minute.
 */
class DinnerBudgetAndDiningTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    private const DAY = '2026-12-29';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 10:49:00', 'UTC'));
    }

    /** D01: the traveller's day ends at 18:00; dinner starts at 18:30 at the earliest. */
    public function test_d01_no_dinner_after_the_travellers_day_ends(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Late Table']);
        [$guest, $trip] = $this->tripFor($city);

        $items = $this->generate($guest, $trip, ['day_end' => '18:00']);

        $this->assertNull($this->dinner($items), 'Nothing is scheduled after 18:00.');
        $this->assertTrue($items->where('kind', 'experience')->every(fn (ItineraryItem $i) => $this->local($i->ends_at, $city) <= self::DAY.' 18:00'), 'No recommendation after the day ends.');
        $goal = $this->goal($guest, $trip, 'memorable_dining');
        $this->assertSame('unmet', $goal['status']);
        $this->assertSame('no_time', $goal['evidence']['reason']);
        $this->assertStringContainsString('could not fit a dinner', $goal['message']);
    }

    /** D02: a 90-minute dinner that can only begin at 19:00 does not fit a day ending at 20:00. */
    public function test_d02_dinner_that_would_overrun_the_day_is_rejected(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Opens Late', 'opening_hours' => $this->openAllWeek('19:00', '23:30')]);
        [$guest, $trip] = $this->tripFor($city);
        $this->assertNull($this->dinner($this->generate($guest, $trip, ['day_end' => '20:00'])));

        /* Control: the same place with an hour more is tried at 19:00, not only at 18:30. */
        [$guest2, $trip2] = $this->tripFor($city);
        $dinner = $this->dinner($this->generate($guest2, $trip2, ['day_end' => '21:00']));
        $this->assertNotNull($dinner);
        $this->assertSame(self::DAY.' 19:00', $this->local($dinner->starts_at, $city));
        $this->assertSame(self::DAY.' 20:30', $this->local($dinner->ends_at, $city));
    }

    /** D03: finishing exactly at the end of the traveller's day is allowed. */
    public function test_d03_dinner_ending_exactly_at_day_end_is_accepted(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'On Time']);
        [$guest, $trip] = $this->tripFor($city);

        $dinner = $this->dinner($this->generate($guest, $trip, ['day_end' => '20:00']));

        $this->assertNotNull($dinner);
        $this->assertSame(self::DAY.' 18:30', $this->local($dinner->starts_at, $city));
        $this->assertSame(self::DAY.' 20:00', $this->local($dinner->ends_at, $city));
        $this->assertSame(0, $this->review($guest, $trip)['hard_conflict_count']);
    }

    /** D04: a fixed commitment at 21:00: dinner and the walk to it end before its buffer. */
    public function test_d04_dinner_and_outbound_travel_finish_before_a_commitment(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Before The Show']);
        [$guest, $trip, $journey] = $this->tripFor($city);
        $journey->anchors()->create([
            'type' => 'event', 'title' => 'Theatre', 'lat' => 51.5110, 'lng' => -0.1230,
            'starts_at' => CarbonImmutable::parse(self::DAY.' 21:00', 'Europe/London')->utc(),
            'ends_at' => CarbonImmutable::parse(self::DAY.' 23:00', 'Europe/London')->utc(),
            'buffer_before_minutes' => 20,
        ]);

        $dinner = $this->dinner($this->generate($guest, $trip, ['day_end' => '23:30']));

        $this->assertNotNull($dinner);
        /* 21:00 less the 20-minute buffer and the 15-minute safety margin. */
        $this->assertLessThanOrEqual(self::DAY.' 20:25', $this->local($dinner->ends_at, $city));
        $this->assertSame(0, $this->review($guest, $trip)['hard_conflict_count']);
    }

    /** D05: a venue that closes before the meal would end is not used. */
    public function test_d05_venue_closing_before_dinner_ends_is_rejected(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Early Close', 'opening_hours' => $this->openAllWeek('17:00', '19:30')]);
        [$guest, $trip] = $this->tripFor($city);

        $this->assertNull($this->dinner($this->generate($guest, $trip)));
        $this->assertSame('unmet', $this->goal($guest, $trip, 'memorable_dining')['status']);
    }

    /** D06: of several feasible restaurants, the best-ranked one is chosen. */
    public function test_d06_highest_ranked_feasible_candidate_is_selected(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Ordinary Canteen', 'uniqueness' => 20, 'iconic_weight' => 20, 'value_signal' => 20, 'rating' => 3.1, 'rating_count' => 40]);
        $this->restaurant($city, ['title' => 'Celebrated Bistro', 'uniqueness' => 95, 'iconic_weight' => 90, 'value_signal' => 90, 'rating' => 4.8, 'rating_count' => 9000]);
        $this->restaurant($city, ['title' => 'Closed Tonight', 'uniqueness' => 99, 'iconic_weight' => 99, 'opening_hours' => $this->openAllWeek('11:00', '15:00')]);
        [$guest, $trip] = $this->tripFor($city);

        $this->assertSame('Celebrated Bistro', $this->dinner($this->generate($guest, $trip))?->title);
    }

    /** D07 / DIN06: no dining inventory: nothing invented, and the goal says why. */
    public function test_d07_no_dining_inventory_is_an_explicit_unmet_goal(): void
    {
        $city = $this->destination();
        $this->experience($city, ['title' => 'Museum', 'opening_hours' => $this->openAllWeek('09:00', '18:00')]);
        [$guest, $trip] = $this->tripFor($city);

        $items = $this->generate($guest, $trip);

        $this->assertNull($this->dinner($items));
        $goal = $this->goal($guest, $trip, 'memorable_dining');
        $this->assertSame('unmet', $goal['status']);
        $this->assertSame('no_dining_inventory', $goal['evidence']['reason']);
    }

    /** D08: a dinner the traveller locked is kept as it is, and no second one is added. */
    public function test_d08_locked_dinner_is_preserved_without_duplication(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Our Place', 'uniqueness' => 90]);
        $this->restaurant($city, ['title' => 'Other Place', 'uniqueness' => 40]);
        [$guest, $trip] = $this->tripFor($city);

        $first = $this->dinner($this->generate($guest, $trip));
        $this->assertNotNull($first);
        $first->update(['locked' => true]);

        $items = $this->generate($guest, $trip);
        $dinners = $items->filter(fn (ItineraryItem $i) => in_array($i->experience?->title, ['Our Place', 'Other Place'], true));

        $this->assertCount(1, $dinners, 'Exactly one dinner after a rebuild.');
        $kept = $dinners->first();
        $this->assertSame($first->experience_id, $kept->experience_id);
        $this->assertTrue((bool) $kept->locked);
        $this->assertTrue(CarbonImmutable::parse($kept->starts_at)->equalTo(CarbonImmutable::parse($first->starts_at)));
    }

    /** D09: the same rules on the destination's own clock, including a negative UTC offset. */
    public function test_d09_same_dinner_rules_in_four_zones(): void
    {
        $zones = [
            'Europe/London' => [51.5074, -0.1278, 'GBP'],
            'Europe/Paris' => [48.8566, 2.3522, 'EUR'],
            'Asia/Bangkok' => [13.7563, 100.5018, 'THB'],
            'America/New_York' => [40.7128, -74.0060, 'USD'],
        ];

        foreach ($zones as $zone => [$lat, $lng, $currency]) {
            $city = $this->destination(['name' => $zone, 'timezone' => $zone, 'lat' => $lat, 'lng' => $lng, 'currency' => $currency]);
            $this->restaurant($city, ['title' => "Dinner in {$zone}", 'currency' => $currency]);

            [$guest, $trip] = $this->tripFor($city, ['currency' => $currency]);
            $dinner = $this->dinner($this->generate($guest, $trip, ['day_end' => '20:00']));
            $this->assertNotNull($dinner, $zone);
            $this->assertSame(self::DAY.' 18:30', $this->local($dinner->starts_at, $city), $zone);
            $this->assertSame(self::DAY.' 20:00', $this->local($dinner->ends_at, $city), $zone);

            [$guest2, $trip2] = $this->tripFor($city, ['currency' => $currency]);
            $this->assertNull($this->dinner($this->generate($guest2, $trip2, ['day_end' => '18:00'])), $zone);
        }
    }

    /** BUD01: £100 a day, £85 already booked, £40 dinner: rejected. */
    public function test_bud01_dinner_over_the_remaining_budget_is_rejected(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Forty Pounds', 'is_free' => false, 'price_from_minor' => 4000]);
        [$guest, $trip] = $this->tripFor($city, ['adults' => 1, 'daily_budget_minor' => 10000]);
        $this->confirmedBooking($guest, $city, 8500, 1, '10:00');

        $this->assertNull($this->dinner($this->generate($guest, $trip)));
        $goal = $this->goal($guest, $trip, 'memorable_dining');
        $this->assertSame('unmet', $goal['status']);
        $this->assertSame('over_budget', $goal['evidence']['reason']);
    }

    /** BUD02: the same day with a £15 dinner: accepted. */
    public function test_bud02_dinner_within_the_remaining_budget_is_accepted(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Fifteen Pounds', 'is_free' => false, 'price_from_minor' => 1500]);
        [$guest, $trip] = $this->tripFor($city, ['adults' => 1, 'daily_budget_minor' => 10000]);
        $this->confirmedBooking($guest, $city, 8500, 1, '10:00');

        $this->assertSame('Fifteen Pounds', $this->dinner($this->generate($guest, $trip))?->title);
        $this->assertSame(0, $this->dayDiagnostics($trip)['budget']['remaining_minor']);
    }

    /** BUD03 / DIN05: two adults at £25 each is £50, over £40 left: rejected. */
    public function test_bud03_per_person_price_is_multiplied_by_the_party(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Twenty Five Each', 'is_free' => false, 'price_from_minor' => 2500]);
        [$guest, $trip] = $this->tripFor($city, ['adults' => 2, 'daily_budget_minor' => 4000]);

        $this->assertNull($this->dinner($this->generate($guest, $trip)));
    }

    /** BUD04: a group total of £40 for two is £40, not multiplied again; £40 left takes a £40 dinner. */
    public function test_bud04_group_total_is_not_multiplied_twice(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Twenty Each', 'is_free' => false, 'price_from_minor' => 2000]);
        [$guest, $trip] = $this->tripFor($city, ['adults' => 2, 'daily_budget_minor' => 8000]);
        /* Two tickets at £20: £40 paid for the party. */
        $this->confirmedBooking($guest, $city, 2000, 2, '10:00');

        $this->assertSame('Twenty Each', $this->dinner($this->generate($guest, $trip))?->title, '£80 − £40 paid = £40; dinner for two at £20 each = £40.');
        $this->assertSame(0, $this->dayDiagnostics($trip)['budget']['remaining_minor']);
    }

    /** BUD05: an unknown price is never treated as free, nor claimed to be within budget. */
    public function test_bud05_unknown_price_is_never_assumed_free(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'No Price Listed', 'is_free' => false, 'price_from_minor' => null]);
        [$guest, $trip] = $this->tripFor($city, ['adults' => 1, 'daily_budget_minor' => 5000]);

        $dinner = $this->dinner($this->generate($guest, $trip));

        $this->assertNotNull($dinner);
        $this->assertSame('unknown', $this->placement($trip, $dinner)['price_status']);
        $this->assertSame(5000, $this->dayDiagnostics($trip)['budget']['remaining_minor'], 'Nothing deducted, nothing invented.');
        $budget = $this->goal($guest, $trip, 'daily_budget');
        $this->assertSame('unverified', $budget['status']);
        $this->assertStringContainsString('no known price', $budget['message']);
    }

    /** BUD06: a free visit is eligible on a zero budget and costs nothing; a priced one is not. */
    public function test_bud06_free_experience_is_eligible_without_spending(): void
    {
        $city = $this->destination();
        $this->experience($city, ['title' => 'Free Gallery', 'is_free' => true, 'opening_hours' => $this->openAllWeek('09:00', '18:00')]);
        $this->experience($city, ['title' => 'Paid Tower', 'is_free' => false, 'price_from_minor' => 100, 'uniqueness' => 99, 'iconic_weight' => 99, 'opening_hours' => $this->openAllWeek('09:00', '18:00')]);
        [$guest, $trip] = $this->tripFor($city, ['adults' => 1, 'daily_budget_minor' => 0, 'mission_goals' => []]);

        $titles = $this->generate($guest, $trip)->pluck('title')->all();

        $this->assertContains('Free Gallery', $titles);
        $this->assertNotContains('Paid Tower', $titles);
        $this->assertSame('met', $this->goal($guest, $trip, 'daily_budget')['status']);
    }

    /** BUD07: a paid booking that is also kept in the plan is deducted once. */
    public function test_bud07_paid_booking_is_not_deducted_twice(): void
    {
        $city = $this->destination();
        [$guest, $trip] = $this->tripFor($city, ['adults' => 1, 'daily_budget_minor' => 10000, 'mission_goals' => []]);
        $booked = $this->confirmedBooking($guest, $city, 3000, 1, '10:00');

        $this->generate($guest, $trip);
        $this->assertSame(7000, $this->dayDiagnostics($trip)['budget']['remaining_minor']);

        /* Lock the booked row too, so it reaches the next build twice: as a booking and as a kept visit. */
        $row = $this->currentItems($trip)->firstWhere('experience_id', $booked->id);
        $this->assertNotNull($row);
        $row->update(['locked' => true]);

        $this->generate($guest, $trip);
        $this->assertSame(7000, $this->dayDiagnostics($trip)['budget']['remaining_minor']);
    }

    /** BUD08: rebuilding the same facts gives the same budget and the same dinner. */
    public function test_bud08_rebuild_gives_consistent_budget(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Steady', 'is_free' => false, 'price_from_minor' => 2000]);
        [$guest, $trip] = $this->tripFor($city, ['adults' => 1, 'daily_budget_minor' => 6000]);

        $first = $this->dinner($this->generate($guest, $trip));
        $budgetFirst = $this->dayDiagnostics($trip)['budget'];
        $second = $this->dinner($this->generate($guest, $trip));

        $this->assertSame($first?->experience_id, $second?->experience_id);
        $this->assertSame($budgetFirst, $this->dayDiagnostics($trip)['budget']);
        $this->assertSame(4000, $budgetFirst['remaining_minor']);
    }

    /** BUD09: no daily budget: an expensive dinner is still offered, as before. */
    public function test_bud09_no_budget_preserves_existing_behaviour(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Splurge', 'is_free' => false, 'price_from_minor' => 20000]);
        [$guest, $trip] = $this->tripFor($city, ['adults' => 2, 'daily_budget_minor' => null]);

        $this->assertSame('Splurge', $this->dinner($this->generate($guest, $trip))?->title);
        $this->assertArrayNotHasKey('budget', $this->dayDiagnostics($trip));
        $this->assertNotContains('daily_budget', collect($this->review($guest, $trip)['goals'])->pluck('goal')->all());
    }

    /** BUD10: a price in another currency is never compared with the budget as if it were the same. */
    public function test_bud10_currency_mismatch_is_not_compared(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Euro Bistro', 'is_free' => false, 'price_from_minor' => 9000, 'currency' => 'EUR']);
        [$guest, $trip] = $this->tripFor($city, ['adults' => 1, 'daily_budget_minor' => 1000, 'currency' => 'GBP']);

        $dinner = $this->dinner($this->generate($guest, $trip));

        $this->assertNotNull($dinner, 'Not rejected on a false comparison of €90 with £10.');
        $this->assertSame('incomparable', $this->placement($trip, $dinner)['price_status']);
        $this->assertSame(1000, $this->dayDiagnostics($trip)['budget']['remaining_minor'], 'Not deducted as pounds either.');
        $this->assertSame('unverified', $this->goal($guest, $trip, 'daily_budget')['status']);
    }

    /** DIN01: a market with top food affinity is not a dinner. */
    public function test_din01_food_market_is_not_dinner(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Night Market', 'kind' => 'market', 'interest_affinity' => ['food' => 99], 'categories' => ['food_experience'], 'uniqueness' => 99]);
        [$guest, $trip] = $this->tripFor($city);

        $this->assertNull($this->dinner($this->generate($guest, $trip)));
        $this->assertSame('no_dining_inventory', $this->goal($guest, $trip, 'memorable_dining')['evidence']['reason']);
    }

    /** DIN02: a dessert stop or food tour, tagged food, is not a full dinner. */
    public function test_din02_dessert_shop_and_food_tour_are_not_dinner(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Gelato Corner', 'kind' => 'attraction', 'interest_affinity' => ['food' => 97], 'categories' => ['food_experience'], 'expected_duration_minutes' => 30]);
        $this->restaurant($city, ['title' => 'Evening Food Tour', 'kind' => 'attraction', 'interest_affinity' => ['food' => 98], 'categories' => ['food_experience'], 'expected_duration_minutes' => 150]);
        [$guest, $trip] = $this->tripFor($city);

        $this->assertNull($this->dinner($this->generate($guest, $trip)));
        $this->assertSame('unmet', $this->goal($guest, $trip, 'memorable_dining')['status']);
    }

    /** DIN03: a restaurant open in the evening is offered and the goal is met, without implying a booking. */
    public function test_din03_verified_evening_restaurant_meets_the_goal(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Brasserie Verte']);
        [$guest, $trip] = $this->tripFor($city);

        $this->assertSame('Brasserie Verte', $this->dinner($this->generate($guest, $trip))?->title);
        $goal = $this->goal($guest, $trip, 'memorable_dining');
        $this->assertSame('met', $goal['status']);
        $this->assertStringContainsString('not booked', $goal['message']);
    }

    /** DIN04: a restaurant only open at lunch is not offered for dinner. */
    public function test_din04_restaurant_closed_in_the_evening_is_excluded(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Lunch Only', 'opening_hours' => $this->openAllWeek('11:30', '15:00')]);
        [$guest, $trip] = $this->tripFor($city);

        $items = $this->generate($guest, $trip);

        $this->assertNull($this->dinner($items));
        $this->assertTrue($items->where('title', 'Lunch Only')->every(fn ($i) => $this->local($i->starts_at, $city) < self::DAY.' 15:00'));
    }

    /** DIN08 (romantic): a dinner with no romantic evidence is only partly what was asked for. */
    public function test_din08_romantic_request_without_evidence_is_partially_met(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Plain Diner', 'romance_score' => 40]);
        [$guest, $trip] = $this->tripFor($city, ['mission_goals' => [
            ['goal' => 'romantic', 'weight' => 0.9],
            ['goal' => 'memorable_dining', 'weight' => 0.9],
        ]]);

        $this->generate($guest, $trip);
        $goal = $this->goal($guest, $trip, 'memorable_dining');

        $this->assertSame('partially_met', $goal['status']);
        $this->assertFalse($goal['evidence']['romantic_evidence']);
    }

    /** DIN05: a stated romantic goal moves the dinner choice towards the romantic place. */
    public function test_din05_romantic_goal_prefers_the_romantic_restaurant(): void
    {
        $city = $this->destination();
        /* Without romance asked for, the busier, more distinctive diner ranks first. */
        $plain = $this->restaurant($city, ['title' => 'Bright Canteen', 'romance_score' => 30, 'uniqueness' => 80]);
        $romantic = $this->restaurant($city, ['title' => 'Candlelit Room', 'romance_score' => 95, 'uniqueness' => 70]);

        [$guest, $trip] = $this->tripFor($city);
        $this->assertSame($plain->id, $this->dinner($this->generate($guest, $trip))?->experience_id, 'Baseline: no romance asked for.');

        [$guest, $trip] = $this->tripFor($city, ['mission_goals' => [
            ['goal' => 'romantic', 'weight' => 0.9],
            ['goal' => 'memorable_dining', 'weight' => 0.9],
        ]]);
        $this->assertSame($romantic->id, $this->dinner($this->generate($guest, $trip))?->experience_id);
        $this->assertSame('met', $this->goal($guest, $trip, 'memorable_dining')['status']);
    }

    /** Unknown hours: never offered as a dinner; the goal is unmet, not met. */
    public function test_din_unknown_opening_hours_are_not_offered_for_dinner(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'Hours Unknown', 'opening_hours' => null]);
        [$guest, $trip] = $this->tripFor($city);

        $this->assertNull($this->dinner($this->generate($guest, $trip)));
        $this->assertSame('unmet', $this->goal($guest, $trip, 'memorable_dining')['status']);
    }

    /** DIN09: one dinner, no repeated place, and sightseeing still within the pace limit. */
    public function test_din09_dinner_creates_no_duplicates_and_respects_pace(): void
    {
        $city = $this->destination();
        $this->restaurant($city, ['title' => 'The Dinner']);
        foreach ([['Gallery', 51.5089, -0.1283], ['Abbey', 51.4993, -0.1273], ['Bridge', 51.5055, -0.0754], ['Market Hall', 51.5055, -0.0910]] as [$title, $lat, $lng]) {
            $this->experience($city, ['title' => $title, 'lat' => $lat, 'lng' => $lng, 'opening_hours' => $this->openAllWeek('09:00', '18:00')]);
        }
        [$guest, $trip] = $this->tripFor($city, ['pace_override' => 'slow']);

        $experiences = $this->generate($guest, $trip)->where('kind', 'experience');

        $this->assertSame($experiences->count(), $experiences->pluck('experience_id')->unique()->count(), 'No place twice.');
        $this->assertCount(1, $experiences->where('title', 'The Dinner'));
        $this->assertLessThanOrEqual(2, $experiences->where('title', '!=', 'The Dinner')->count(), 'Slow pace: at most two visits besides the dinner asked for.');
    }

    // ── fixtures ─────────────────────────────────────────────────────────

    private function restaurant(Destination $city, array $attributes = []): Experience
    {
        return $this->experience($city, array_merge([
            'kind' => 'food',
            'lat' => (float) $city->lat,
            'lng' => (float) $city->lng,
            'expected_duration_minutes' => 90,
            'min_duration_minutes' => 75,
            'max_duration_minutes' => 120,
            'interest_affinity' => ['food' => 90],
            'categories' => ['food_experience'],
            'opening_hours' => $this->openAllWeek('18:00', '23:30'),
            'is_free' => false,
            'price_from_minor' => null,
            'currency' => $city->currency,
            'uniqueness' => 70,
        ], $attributes));
    }

    /** @return array{0: GuestSession, 1: Trip, 2: Journey} */
    private function tripFor(Destination $city, array $attributes = []): array
    {
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $journey = $this->journey($city, $actor, array_merge([
            'starts_on' => self::DAY,
            'ends_on' => self::DAY,
            'adults' => 2,
            'currency' => $city->currency,
            'mission_goals' => [['goal' => 'memorable_dining', 'weight' => 0.9, 'evidence' => "From what you wrote: 'dinner'"]],
        ], $attributes));
        $trip = Trip::create(array_merge($actor->ownerAttributes(), ['journey_id' => $journey->id, 'title' => 't']));

        return [$guest, $trip, $journey];
    }

    /** @return Collection<int, ItineraryItem> */
    private function generate(GuestSession $guest, Trip $trip, array $options = []): Collection
    {
        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", $options, ['X-Guest-Token' => $guest->token])->assertCreated();

        return $this->currentItems($trip);
    }

    /** @return Collection<int, ItineraryItem> */
    private function currentItems(Trip $trip): Collection
    {
        $current = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();

        return ItineraryItem::query()->with('experience')->whereIn('itinerary_day_id', $current->days()->pluck('id'))->orderBy('starts_at')->get();
    }

    private function dinner(Collection $items): ?ItineraryItem
    {
        return $items->first(fn (ItineraryItem $i) => $i->kind === 'experience' && str_contains((string) $i->reason, 'dinner you asked for')
            || ($i->locked && $i->experience?->place?->kind === 'food'));
    }

    private function review(GuestSession $guest, Trip $trip): array
    {
        return $this->getJson("/api/trips/{$trip->id}/review", ['X-Guest-Token' => $guest->token])->assertOk()->json('data');
    }

    private function goal(GuestSession $guest, Trip $trip, string $goal): array
    {
        $found = collect($this->review($guest, $trip)['goals'])->firstWhere('goal', $goal);
        $this->assertNotNull($found, "Goal {$goal} is reported.");

        return $found;
    }

    private function dayDiagnostics(Trip $trip): array
    {
        return Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail()->diagnostics['days'][0];
    }

    private function placement(Trip $trip, ItineraryItem $item): array
    {
        $placements = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail()->diagnostics['placements'];

        return collect($placements)->firstWhere('experience_id', $item->experience_id);
    }

    private function local($instant, Destination $city): string
    {
        return CarbonImmutable::parse($instant)->setTimezone($city->timezone)->format('Y-m-d H:i');
    }

    private function confirmedBooking(GuestSession $guest, Destination $city, int $unitMinor, int $quantity, string $time): Experience
    {
        $experience = $this->experience($city, ['title' => 'Booked Tour '.Str::random(4), 'is_free' => false, 'price_from_minor' => $unitMinor, 'expected_duration_minutes' => 60]);
        $booking = Booking::create([
            'reference' => strtoupper(Str::random(10)),
            'guest_session_id' => $guest->id,
            'state' => 'confirmed',
            'provider' => 'sandbox',
            'total_minor' => $unitMinor * $quantity,
            'currency' => $city->currency,
        ]);
        BookingItem::create([
            'booking_id' => $booking->id,
            'experience_id' => $experience->id,
            'title' => $experience->title,
            'quantity' => $quantity,
            'unit_price_minor' => $unitMinor,
            'currency' => $city->currency,
            'starts_at' => CarbonImmutable::parse(self::DAY.' '.$time, $city->timezone)->utc(),
            'state' => 'confirmed',
        ]);

        return $experience;
    }
}
