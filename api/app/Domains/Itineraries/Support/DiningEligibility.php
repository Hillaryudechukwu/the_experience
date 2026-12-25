<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Support;

use App\Domains\Experiences\Models\Experience;

/**
 * Whether a place can be offered as a dinner, from venue evidence alone.
 *
 * Food affinity is a preference signal, not evidence of a meal: markets,
 * dessert shops, food tours and cooking classes all score high on it. A
 * dinner needs a dining venue (the place data's restaurant kind, or an
 * explicit restaurant or dining category), nothing that marks it as a market
 * or another kind of food stop, and time for a full meal.
 * Opening hours, travel and budget are checked where the slot is chosen.
 */
final class DiningEligibility
{
    /** Evidence of a sit-down meal. `food` is the place kind for restaurants. */
    private const DINING_KINDS = ['food', 'restaurant'];

    /* Not `food_experience`: that category also covers food tours, cooking
       classes and markets, so it says "about food", not "serves dinner". */
    private const DINING_CATEGORIES = ['restaurant', 'dining'];

    /** Food-related, but not a dinner. */
    private const NOT_DINNER = [
        'market', 'markets', 'marketplace', 'food_market', 'street_food',
        'dessert', 'desserts', 'bakery', 'ice_cream', 'patisserie',
        'food_tour', 'cooking_class', 'grocery', 'supermarket',
    ];

    private const NOT_DINNER_KINDS = ['market'];

    public static function isEligible(Experience $experience): bool
    {
        $kind = $experience->relationLoaded('place') ? $experience->place?->kind : null;
        $categories = self::categoryKeys($experience);

        if (in_array($kind, self::NOT_DINNER_KINDS, true) || array_intersect($categories, self::NOT_DINNER) !== []) {
            return false;
        }

        $evidence = in_array($kind, self::DINING_KINDS, true) || array_intersect($categories, self::DINING_CATEGORIES) !== [];

        return $evidence && (int) $experience->expected_duration_minutes >= self::minimumMinutes();
    }

    /** A full meal: the date-night dinner slot's lower bound, else an hour. */
    public static function minimumMinutes(): int
    {
        return (int) config('experience.date_night.stops.dinner.min', 60);
    }

    /** @return list<string> */
    private static function categoryKeys(Experience $experience): array
    {
        if (! $experience->relationLoaded('categories')) {
            return [];
        }

        return $experience->categories->pluck('key')->map(fn ($k) => (string) $k)->all();
    }
}
