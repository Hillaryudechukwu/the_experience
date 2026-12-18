<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use App\Domains\Experiences\Models\Experience;
use App\Domains\ExternalSources\Contracts\RoutingProvider;
use App\Domains\Journeys\Models\JourneyAnchor;
use App\Domains\Places\Services\OpeningHours;
use App\Domains\Shared\ValueObjects\GeoPoint;
use App\Domains\Shared\ValueObjects\TimeWindow;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\ItineraryItem;
use Carbon\CarbonImmutable;

/**
 * Builds neighbour, travel and hours facts for one candidate visit, then
 * asks the visit-window validator. Routing stays outside database locks:
 * callers evaluate before they write, and re-evaluate on commit.
 */
final readonly class ScheduleEvaluator
{
    public function __construct(
        private VisitWindowValidator $visits,
        private RoutingProvider $routing,
    ) {}

    /**
     * @param  list<string>  $acknowledgements
     * @return array{result: array<string, mixed>, travel_before_minutes: int|null, travel_after_minutes: int|null, travel_mode: string|null}
     */
    public function evaluate(
        Itinerary $itinerary,
        Experience $experience,
        CarbonImmutable $startsAt,
        int $durationMinutes,
        ?string $excludeItemId = null,
        array $acknowledgements = [],
    ): array {
        $itinerary->loadMissing(['days.items.experience.place', 'days.items.anchor.place', 'trip.journey.destination', 'trip.journey.anchors.place']);
        $timezone = $itinerary->trip->journey->destination->timezone ?? 'UTC';
        $startsAt = $startsAt->setTimezone($timezone);
        $endsAt = $startsAt->addMinutes(max(1, $durationMinutes));

        $neighbours = $this->neighbours($itinerary, $startsAt, $excludeItemId);
        $previous = $neighbours['previous'];
        $next = $neighbours['next'];

        $toPoint = $this->pointForExperience($experience);
        $inbound = $this->travel($previous['point'] ?? null, $toPoint, $previous !== null);
        $outbound = $this->travel($toPoint, $next['point'] ?? null, $next !== null);

        /* Anchor blocked windows already include the safety buffer used for
           overlap. Travel uses the commitment's own before/after buffer so
           the latest-finish equation stays independent of that clash window. */
        $options = [
            'previous_end' => $previous['ends_at'] ?? null,
            'next_commitment_at' => $next['starts_at'] ?? null,
            'travel_before_minutes' => $inbound['minutes'],
            'travel_after_minutes' => $outbound['minutes'],
            'travel_before_unknown' => $previous !== null && $inbound['unknown'] && ! $inbound['unavailable'],
            'travel_after_unknown' => $next !== null && $outbound['unknown'] && ! $outbound['unavailable'],
            'travel_before_unavailable' => $previous !== null && $inbound['unavailable'],
            'travel_after_unavailable' => $next !== null && $outbound['unavailable'],
            'inbound_buffer_minutes' => (int) ($previous['buffer_after'] ?? 0),
            'outbound_buffer_minutes' => (int) ($next['buffer_before'] ?? 0),
            'neighbours' => $neighbours['windows'],
        ];

        $experience->loadMissing('place');
        $result = $this->visits->validate(
            new OpeningHours($experience->place?->opening_hours),
            $startsAt,
            $durationMinutes,
            $options,
        );

        $result = $this->applyAcknowledgements($result, $acknowledgements);

        return [
            'result' => $result,
            'travel_before_minutes' => $inbound['minutes'],
            'travel_after_minutes' => $outbound['minutes'],
            'travel_mode' => $inbound['mode'],
        ];
    }

    /**
     * Hours-only check used by generation, which already computed travel into
     * the candidate start. Hard hour failures still block automatic placement.
     */
    public function hoursAllow(Experience $experience, CarbonImmutable $startsAt, int $durationMinutes): bool
    {
        $experience->loadMissing('place');
        $result = $this->visits->validate(
            new OpeningHours($experience->place?->opening_hours),
            $startsAt,
            $durationMinutes,
        );

        foreach ($result['issues'] as $issue) {
            if (($issue['severity'] ?? null) === 'error') {
                return false;
            }
        }

        return true;
    }

    public function hoursAllowFrom(OpeningHours $hours, CarbonImmutable $startsAt, int $durationMinutes): bool
    {
        $result = $this->visits->validate($hours, $startsAt, $durationMinutes);

        foreach ($result['issues'] as $issue) {
            if (($issue['severity'] ?? null) === 'error') {
                return false;
            }
        }

        return true;
    }

    public function recomputeDayTravel(Itinerary $itinerary, string $date): void
    {
        $itinerary->load(['days.items.experience.place']);
        $day = $itinerary->days->first(fn ($row) => $row->date->toDateString() === $date);
        if ($day === null) {
            return;
        }

        $items = $day->items->sortBy('starts_at')->values();
        $previous = null;

        foreach ($items as $item) {
            $minutes = 0;
            $mode = null;
            if ($previous !== null) {
                $leg = $this->travel($this->pointForItem($previous), $this->pointForItem($item), true);
                if ($leg['unknown'] || $leg['minutes'] === null) {
                    $minutes = 0;
                    $mode = 'unknown';
                } else {
                    $minutes = $leg['minutes'];
                    $mode = $leg['mode'];
                }
            }

            if ((int) $item->travel_minutes_from_previous !== $minutes || $item->travel_mode !== $mode) {
                $item->update([
                    'travel_minutes_from_previous' => $minutes,
                    'travel_mode' => $mode,
                ]);
            }

            $previous = $item;
        }
    }

    /**
     * @return array{previous: ?array{starts_at: CarbonImmutable, ends_at: CarbonImmutable, point: ?GeoPoint, buffer_after: int, buffer_before: int}, next: ?array{starts_at: CarbonImmutable, ends_at: CarbonImmutable, point: ?GeoPoint, buffer_after: int, buffer_before: int}, windows: list<TimeWindow>}
     */
    private function neighbours(Itinerary $itinerary, CarbonImmutable $startsAt, ?string $excludeItemId): array
    {
        $stops = [];

        foreach ($itinerary->days as $day) {
            foreach ($day->items as $item) {
                if ($excludeItemId !== null && $item->id === $excludeItemId) {
                    continue;
                }

                $stops[] = [
                    'starts_at' => CarbonImmutable::parse($item->starts_at),
                    'ends_at' => CarbonImmutable::parse($item->ends_at),
                    'point' => $this->pointForItem($item),
                    'kind' => $item->kind === 'anchor' ? 'anchor' : 'item',
                    'buffer_before' => (int) ($item->anchor?->buffer_before_minutes ?? 0),
                    'buffer_after' => (int) ($item->anchor?->buffer_after_minutes ?? 0),
                ];
            }
        }

        foreach ($itinerary->trip->journey->anchors as $anchor) {
            /** @var JourneyAnchor $anchor */
            $already = false;
            foreach ($itinerary->days as $day) {
                foreach ($day->items as $item) {
                    if ($item->journey_anchor_id === $anchor->id) {
                        $already = true;
                        break 2;
                    }
                }
            }
            if ($already) {
                continue;
            }

            $stops[] = [
                'starts_at' => CarbonImmutable::parse($anchor->starts_at),
                'ends_at' => CarbonImmutable::parse($anchor->ends_at),
                'point' => $anchor->point(),
                'kind' => 'anchor',
                'buffer_before' => (int) $anchor->buffer_before_minutes,
                'buffer_after' => (int) $anchor->buffer_after_minutes,
            ];
        }

        usort($stops, fn (array $a, array $b) => $a['starts_at']->getTimestamp() <=> $b['starts_at']->getTimestamp());

        $previous = null;
        $next = null;
        $windows = [];

        foreach ($stops as $stop) {
            if (($stop['kind'] ?? 'item') !== 'anchor') {
                $windows[] = new TimeWindow($stop['starts_at'], $stop['ends_at']);
            }

            if ($stop['starts_at'] < $startsAt) {
                $previous = $stop;
            } elseif ($next === null && $stop['starts_at'] >= $startsAt) {
                $next = $stop;
            }
        }

        return ['previous' => $previous, 'next' => $next, 'windows' => $windows];
    }

    private function pointForItem(?ItineraryItem $item): ?GeoPoint
    {
        if ($item === null) {
            return null;
        }

        $place = $item->experience?->place;
        if ($place?->lat !== null && $place?->lng !== null) {
            return new GeoPoint((float) $place->lat, (float) $place->lng);
        }

        return $item->anchor?->point();
    }

    private function pointForExperience(Experience $experience): ?GeoPoint
    {
        $place = $experience->place;
        if ($place?->lat === null || $place?->lng === null) {
            return null;
        }

        return new GeoPoint((float) $place->lat, (float) $place->lng);
    }

    /**
     * @return array{minutes: int|null, unknown: bool, unavailable: bool, mode: string|null}
     */
    private function travel(?GeoPoint $from, ?GeoPoint $to, bool $needed): array
    {
        if (! $needed) {
            return ['minutes' => null, 'unknown' => false, 'unavailable' => false, 'mode' => null];
        }

        if ($from === null || $to === null) {
            return ['minutes' => null, 'unknown' => true, 'unavailable' => false, 'mode' => null];
        }

        try {
            $estimate = $this->routing->estimate($from, $to);
        } catch (\Throwable) {
            return ['minutes' => null, 'unknown' => true, 'unavailable' => true, 'mode' => null];
        }

        return [
            'minutes' => $estimate->minutes,
            'unknown' => false,
            'unavailable' => false,
            'mode' => $estimate->mode,
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  list<string>  $acknowledgements
     * @return array<string, mixed>
     */
    private function applyAcknowledgements(array $result, array $acknowledgements): array
    {
        $remaining = [];
        foreach ($result['issues'] as $issue) {
            $code = $issue['code'] ?? '';
            $acked = ($issue['acknowledgeable'] ?? false) && in_array($code, $acknowledgements, true);
            if (! $acked) {
                $remaining[] = $issue;
            }
        }

        $errors = array_values(array_filter($remaining, fn (array $issue) => ($issue['severity'] ?? '') === 'error'));
        $warnings = array_values(array_filter($remaining, fn (array $issue) => ($issue['severity'] ?? '') === 'warning'));

        if ($errors !== []) {
            $result['ok'] = false;
            $result['decision'] = 'blocked';
            $result['code'] = $errors[0]['code'];
            $result['message'] = $errors[0]['message'];
            $result['severity'] = 'error';
            $result['issues'] = $remaining;
            $result['acknowledge_required'] = $warnings !== [];

            return $result;
        }

        if ($warnings !== []) {
            $result['ok'] = false;
            $result['decision'] = 'warning';
            $result['code'] = $warnings[0]['code'];
            $result['message'] = $warnings[0]['message'];
            $result['severity'] = 'warning';
            $result['issues'] = $remaining;
            $result['acknowledge_required'] = true;

            return $result;
        }

        $result['ok'] = true;
        $result['decision'] = 'ok';
        $result['code'] = 'ok';
        $result['message'] = 'This visit fits the opening hours.';
        $result['severity'] = 'info';
        $result['issues'] = [];
        $result['acknowledge_required'] = false;

        return $result;
    }
}
