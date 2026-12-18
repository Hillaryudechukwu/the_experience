<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use App\Domains\Itineraries\Exceptions\StalePlan;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\Trip;

/**
 * One writer protocol: lock the trip, then the current plan, then check the
 * edit revision. Generation identity stays in `version`.
 */
final readonly class ItineraryRevision
{
    public function lockTrip(Trip $trip): Trip
    {
        return Trip::query()->whereKey($trip->getKey())->lockForUpdate()->firstOrFail();
    }

    public function lockPlan(Itinerary $itinerary): Itinerary
    {
        return Itinerary::query()->whereKey($itinerary->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * Writers must target the itinerary the traveller currently sees. A rebuild
     * that was accepted since the client loaded the plan makes the old rows
     * obsolete even when their edit revision still matches.
     */
    public function lockCurrentPlan(Itinerary $itinerary): Itinerary
    {
        $plan = $this->lockPlan($itinerary);

        if (! $plan->is_current) {
            throw new StalePlan((int) $plan->edit_revision);
        }

        return $plan;
    }

    public function assertExpected(Itinerary $itinerary, mixed $expected): void
    {
        if ($expected === null || $expected === '') {
            return;
        }

        if ((int) $itinerary->edit_revision !== (int) $expected) {
            throw new StalePlan((int) $itinerary->edit_revision);
        }
    }

    public function bump(Itinerary $itinerary): Itinerary
    {
        $itinerary->increment('edit_revision');

        return $itinerary->fresh() ?? $itinerary;
    }
}
