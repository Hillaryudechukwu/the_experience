<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use App\Domains\Experiences\Models\Experience;
use App\Domains\ExternalSources\Contracts\RoutingProvider;
use App\Domains\ExternalSources\DTO\TravelEstimate;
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
     * @return array{result: array<string, mixed>, travel_before_minutes: int|null, travel_after_minutes: int|null, travel_mode: string|null, previous_id: string|null, next_id: string|null}
     */
    public function evaluate(
        Itinerary $itinerary,
        Experience $experience,
        CarbonImmutable $startsAt,
        int $durationMinutes,
        ?string $excludeItemId = null,
        array $acknowledgements = [],
        ?callable $route = null,
    ): array {
        $itinerary->loadMissing(['days.items.experience.place', 'days.items.anchor.place', 'trip.journey.destination', 'trip.journey.anchors.place']);
        $timezone = $itinerary->trip->journey->destination->timezone ?? 'UTC';
        $experience->loadMissing('place');

        return $this->evaluateStops(
            $this->stopsFor($itinerary),
            $this->pointForExperience($experience),
            new OpeningHours($experience->place?->opening_hours),
            $startsAt->setTimezone($timezone),
            $durationMinutes,
            $excludeItemId,
            $acknowledgements,
            $route,
        );
    }

    /**
     * The one rule set every writer and the reviewer share. Pure over the
     * stops it is given: the only outside call is $route (default: the
     * routing provider), so a caller holding a lock can pass prefetched legs.
     *
     * A stop is: id, starts_at, ends_at, point, kind ('anchor' | 'item' |
     * 'placeholder'), buffer_before, buffer_after. A placeholder (a generic
     * meal block without a venue) is occupied time with no location: travel
     * is checked between the nearest known places either side of it, and the
     * time it reserves is added to the journey, never treated as a verified
     * zero-minute hop.
     *
     * @param  list<array<string, mixed>>  $stops
     * @param  list<string>  $acknowledgements
     * @param  (callable(GeoPoint, GeoPoint): TravelEstimate)|null  $route
     * @return array{result: array<string, mixed>, travel_before_minutes: int|null, travel_after_minutes: int|null, travel_mode: string|null, previous_id: string|null, next_id: string|null}
     */
    public function evaluateStops(
        array $stops,
        ?GeoPoint $toPoint,
        OpeningHours $hours,
        CarbonImmutable $startsAt,
        int $durationMinutes,
        ?string $excludeItemId = null,
        array $acknowledgements = [],
        ?callable $route = null,
    ): array {
        $neighbours = $this->neighbours($stops, $startsAt, $excludeItemId);
        $previous = $neighbours['previous'];
        $next = $neighbours['next'];

        $inbound = $this->travel($previous['point'] ?? null, $toPoint, $previous !== null, $route);
        $outbound = $this->travel($toPoint, $next['point'] ?? null, $next !== null, $route);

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

        $result = $this->visits->validate($hours, $startsAt, $durationMinutes, $options);

        /* Name both ends of each travel leg, so one unknown leg between two
           stops is reported once, not once from each side. */
        foreach ($result['issues'] as $i => $issue) {
            $direction = $issue['direction'] ?? null;
            if ($direction === 'inbound') {
                $result['issues'][$i]['leg'] = ['from' => $previous['id'] ?? null, 'to' => $excludeItemId];
            } elseif ($direction === 'outbound') {
                $result['issues'][$i]['leg'] = ['from' => $excludeItemId, 'to' => $next['id'] ?? null];
            }
        }
        if (($previous['bridged'] ?? 0) > 0) {
            $result['evidence']['previous_bridged_placeholder_minutes'] = $previous['bridged'];
        }
        if (($next['bridged'] ?? 0) > 0) {
            $result['evidence']['next_bridged_placeholder_minutes'] = $next['bridged'];
        }

        $result = $this->applyAcknowledgements($result, $acknowledgements);

        return [
            'result' => $result,
            'travel_before_minutes' => $inbound['minutes'],
            'travel_after_minutes' => $outbound['minutes'],
            'travel_mode' => $inbound['mode'],
            'previous_id' => $previous['id'] ?? null,
            'next_id' => $next['id'] ?? null,
        ];
    }

    /**
     * Stops of a saved itinerary, plus fixed commitments not copied into it.
     *
     * @return list<array<string, mixed>>
     */
    public function stopsFor(Itinerary $itinerary): array
    {
        $stops = [];
        $copied = [];

        foreach ($itinerary->days as $day) {
            foreach ($day->items as $item) {
                if ($item->journey_anchor_id !== null) {
                    $copied[(string) $item->journey_anchor_id] = true;
                }

                $stops[] = [
                    'id' => (string) $item->id,
                    'starts_at' => CarbonImmutable::parse($item->starts_at),
                    'ends_at' => CarbonImmutable::parse($item->ends_at),
                    'point' => $this->pointForItem($item),
                    'kind' => $this->kindOf($item),
                    'buffer_before' => (int) ($item->anchor?->buffer_before_minutes ?? 0),
                    'buffer_after' => (int) ($item->anchor?->buffer_after_minutes ?? 0),
                ];
            }
        }

        foreach ($itinerary->trip->journey->anchors as $anchor) {
            /** @var JourneyAnchor $anchor */
            if (isset($copied[(string) $anchor->id])) {
                continue;
            }

            $stops[] = [
                'id' => 'anchor:'.$anchor->id,
                'starts_at' => CarbonImmutable::parse($anchor->starts_at),
                'ends_at' => CarbonImmutable::parse($anchor->ends_at),
                'point' => $anchor->point(),
                'kind' => 'anchor',
                'buffer_before' => (int) $anchor->buffer_before_minutes,
                'buffer_after' => (int) $anchor->buffer_after_minutes,
            ];
        }

        return $stops;
    }

    /** A generic meal block with no venue and no commitment behind it. */
    public static function isPlaceholder(string $kind, ?string $experienceId, ?string $anchorId, mixed $bookingId = null): bool
    {
        return $kind === 'meal' && $experienceId === null && $anchorId === null && $bookingId === null;
    }

    private function kindOf(ItineraryItem $item): string
    {
        if ($item->kind === 'anchor' || $item->journey_anchor_id !== null) {
            return 'anchor';
        }

        return self::isPlaceholder((string) $item->kind, $item->experience_id, $item->journey_anchor_id, $item->booking_id) ? 'placeholder' : 'item';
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
     * Previous and next stops for a visit on its own local day.
     *
     * A stop from an earlier day is a neighbour only when it runs into this
     * day (an overnight commitment); the last stop of yesterday evening is not
     * where the first visit of the morning starts from. Placeholders are
     * bridged to the nearest known place, carrying their reserved minutes.
     *
     * @param  list<array<string, mixed>>  $stops
     * @return array{previous: ?array<string, mixed>, next: ?array<string, mixed>, windows: list<TimeWindow>}
     */
    private function neighbours(array $stops, CarbonImmutable $startsAt, ?string $excludeItemId): array
    {
        $timezone = $startsAt->getTimezone();
        $dayStart = $startsAt->startOfDay();
        $dayEnd = $dayStart->addDay();

        $stops = array_values(array_filter(
            $stops,
            fn (array $stop) => $excludeItemId === null || (string) ($stop['id'] ?? '') !== $excludeItemId,
        ));
        usort($stops, fn (array $a, array $b) => $a['starts_at']->getTimestamp() <=> $b['starts_at']->getTimestamp());

        $windows = [];
        $before = [];
        $after = [];

        foreach ($stops as $stop) {
            if (($stop['kind'] ?? 'item') !== 'anchor') {
                $windows[] = new TimeWindow($stop['starts_at'], $stop['ends_at']);
            }

            $localStart = $stop['starts_at']->setTimezone($timezone);
            if ($stop['starts_at'] < $startsAt) {
                $sameDay = $localStart >= $dayStart;
                $runsIntoDay = $stop['ends_at'] > $dayStart;
                if ($sameDay || $runsIntoDay) {
                    $before[] = $stop;
                }
            } elseif ($localStart < $dayEnd) {
                $after[] = $stop;
            }
        }

        return [
            'previous' => $this->bridge(array_reverse($before), 'previous'),
            'next' => $this->bridge($after, 'next'),
            'windows' => $windows,
        ];
    }

    /**
     * The nearest stop in one direction, skipping placeholders but keeping
     * their time. Only placeholders, or nothing: no neighbour to travel from.
     *
     * @param  list<array<string, mixed>>  $ordered  nearest first
     * @return array<string, mixed>|null
     */
    private function bridge(array $ordered, string $direction): ?array
    {
        $reserved = 0;

        foreach ($ordered as $stop) {
            if (($stop['kind'] ?? 'item') !== 'placeholder') {
                if ($reserved === 0) {
                    return $stop;
                }

                if ($direction === 'previous') {
                    $stop['ends_at'] = $stop['ends_at']->addMinutes($reserved);
                } else {
                    $stop['starts_at'] = $stop['starts_at']->subMinutes($reserved);
                }
                $stop['bridged'] = $reserved;

                return $stop;
            }

            $reserved += max(0, (int) $stop['starts_at']->diffInMinutes($stop['ends_at']));
        }

        return null;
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
    private function travel(?GeoPoint $from, ?GeoPoint $to, bool $needed, ?callable $route = null): array
    {
        if (! $needed) {
            return ['minutes' => null, 'unknown' => false, 'unavailable' => false, 'mode' => null];
        }

        if ($from === null || $to === null) {
            return ['minutes' => null, 'unknown' => true, 'unavailable' => false, 'mode' => null];
        }

        try {
            $estimate = $route !== null ? $route($from, $to) : $this->routing->estimate($from, $to);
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
