<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domains\Experiences\Models\Experience;
use App\Domains\Experiences\Models\ExperienceCategory;
use App\Domains\Itineraries\Support\DailyBudget;
use App\Domains\Itineraries\Support\DiningEligibility;
use App\Domains\Itineraries\Support\PriceStatus;
use App\Domains\Journeys\Models\Journey;
use App\Domains\Places\Models\Place;
use Tests\TestCase;

/** PR99-02 and PR99-06: the budget and dining rules on their own, no database. */
class DinnerRulesTest extends TestCase
{
    public function test_food_affinity_alone_is_not_a_dinner(): void
    {
        $this->assertFalse(DiningEligibility::isEligible($this->venue('attraction', [], ['food' => 99])));
        $this->assertFalse(DiningEligibility::isEligible($this->venue('attraction', ['food_experience'], ['food' => 99])), 'A food category is "about food", not a restaurant.');
        $this->assertTrue(DiningEligibility::isEligible($this->venue('food', [])));
        $this->assertTrue(DiningEligibility::isEligible($this->venue('attraction', ['restaurant'])));
    }

    public function test_food_stops_that_are_not_dinner_are_excluded_even_with_restaurant_evidence(): void
    {
        foreach (['food_tour', 'cooking_class', 'dessert', 'bakery', 'grocery', 'street_food', 'market'] as $category) {
            $this->assertFalse(DiningEligibility::isEligible($this->venue('food', [$category])), $category);
        }
        $this->assertFalse(DiningEligibility::isEligible($this->venue('market', ['restaurant'])));
    }

    public function test_a_short_stop_is_not_a_full_meal(): void
    {
        $this->assertFalse(DiningEligibility::isEligible($this->venue('food', [], [], DiningEligibility::minimumMinutes() - 1)));
        $this->assertTrue(DiningEligibility::isEligible($this->venue('food', [], [], DiningEligibility::minimumMinutes())));
    }

    public function test_budget_counts_known_costs_once_and_never_invents_a_price(): void
    {
        $budget = DailyBudget::forJourney($this->journey(10000, 2));

        $known = $budget->costOf($this->priced(2500));
        $this->assertSame(PriceStatus::Known, $known->status);
        $this->assertSame(5000, $known->minor, 'Per person times the party.');

        $after = $budget->spend($known, 'visit:a|1')->spend($known, 'visit:a|1');
        $this->assertSame(5000, $after->remainingMinor, 'The same item is deducted once (BUD07).');
        $this->assertSame(10000, $budget->remainingMinor, 'Immutable.');

        $this->assertSame(PriceStatus::Unknown, $budget->costOf($this->priced(null))->status);
        $this->assertSame(10000, $budget->spend($budget->costOf($this->priced(null)), 'visit:b|1')->remainingMinor, 'Unknown is not zero and not deducted.');

        $this->assertSame(PriceStatus::Free, $budget->costOf($this->priced(null, true))->status);

        $euro = $budget->costOf($this->priced(100, false, 'EUR'));
        $this->assertSame(PriceStatus::Incomparable, $euro->status);
        $this->assertTrue($budget->allows($euro), 'Not compared at all (BUD10).');

        $total = $budget->costOfTotal(4000, 'GBP');
        $this->assertSame(4000, $total->minor, 'A total paid is not multiplied by the party (BUD04).');

        $this->assertTrue($budget->spend($known, 'x')->allows($known), '£50 left takes £50: exactly at the limit is allowed.');
        $this->assertFalse($budget->spend($known, 'x')->spend($budget->costOfTotal(1, 'GBP'), 'y')->allows($known));
    }

    public function test_no_stated_budget_allows_everything(): void
    {
        $budget = DailyBudget::forJourney($this->journey(null, 4));
        $this->assertFalse($budget->isLimited());
        $this->assertTrue($budget->allows($budget->costOf($this->priced(999999))));
    }

    private function venue(string $kind, array $categories, array $affinity = ['food' => 80], int $minutes = 90): Experience
    {
        $experience = new Experience(['interest_affinity' => $affinity, 'expected_duration_minutes' => $minutes]);
        $experience->setRelation('place', new Place(['kind' => $kind]));
        $experience->setRelation('categories', collect(array_map(fn ($k) => new ExperienceCategory(['key' => $k]), $categories)));

        return $experience;
    }

    private function priced(?int $minor, bool $free = false, string $currency = 'GBP'): Experience
    {
        return new Experience(['price_from_minor' => $minor, 'is_free' => $free, 'currency' => $currency]);
    }

    private function journey(?int $daily, int $adults): Journey
    {
        return new Journey(['daily_budget_minor' => $daily, 'adults' => $adults, 'children' => 0, 'currency' => 'GBP']);
    }
}
