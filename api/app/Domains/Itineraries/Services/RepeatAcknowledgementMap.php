<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use App\Domains\Trips\Models\Itinerary;
use Carbon\CarbonImmutable;

/**
 * Rebuilds create new occurrence ids. Consent stays with the visit when the
 * venue, local day and start still match.
 */
final readonly class RepeatAcknowledgementMap
{
    /**
     * @return array<string, list<string>>
     */
    public function remap(?Itinerary $from, Itinerary $to): array
    {
        $acks = $from?->repeat_acknowledgements ?? [];
        if ($from === null || $acks === []) {
            return [];
        }

        $from->loadMissing(['days.items', 'trip.journey.destination']);
        $to->loadMissing(['days.items', 'trip.journey.destination']);
        $timezone = $to->trip->journey->destination->timezone ?? 'UTC';

        $old = $this->index($from, $timezone);
        $fresh = $this->index($to, $timezone);
        $mapped = [];

        foreach ($acks as $experienceId => $ids) {
            $kept = [];
            foreach ((array) $ids as $id) {
                $fingerprint = $old[(string) $id] ?? null;
                if ($fingerprint === null) {
                    continue;
                }
                foreach ($fresh as $newId => $candidate) {
                    if ($candidate === $fingerprint) {
                        $kept[] = $newId;
                    }
                }
            }
            if ($kept !== []) {
                $mapped[strtolower((string) $experienceId)] = array_values(array_unique($kept));
            }
        }

        return $mapped;
    }

    /**
     * @return array<string, string>
     */
    private function index(Itinerary $itinerary, string $timezone): array
    {
        $rows = [];
        foreach ($itinerary->days as $day) {
            foreach ($day->items as $item) {
                if ($item->kind !== 'experience' || $item->experience_id === null) {
                    continue;
                }
                $starts = CarbonImmutable::parse($item->starts_at)->setTimezone($timezone);
                $rows[(string) $item->id] = strtolower((string) $item->experience_id).'|'.$day->date->toDateString().'|'.$starts->format('H:i');
            }
        }

        return $rows;
    }
}
