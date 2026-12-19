<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use App\Domains\Bookings\BookingState;
use App\Domains\Bookings\Models\Booking;
use App\Domains\Bookings\Models\BookingItem;
use App\Domains\Discovery\Services\CandidateBuilder;
use App\Domains\Discovery\Services\ContextEngine;
use App\Domains\ExternalSources\Contracts\RoutingProvider;
use App\Domains\Journeys\Models\Journey;
use App\Domains\Journeys\Models\JourneyAnchor;
use App\Domains\Recommendations\DTO\ExperienceCandidate;
use App\Domains\Recommendations\DTO\ScoringContext;
use App\Domains\Recommendations\Scoring\ExperienceScorer;
use App\Domains\Shared\ValueObjects\Actor;
use App\Domains\Shared\ValueObjects\GeoPoint;
use App\Domains\Shared\ValueObjects\TimeWindow;
use App\Domains\Experiences\Models\Experience;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\Trip;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Itinerary generation as constrained optimisation (spec s8).
 *
 * Anchors are immutable: the planner carves the day into the free windows
 * *between* them and fills those windows with feasible, well-scoring
 * experiences. Feasibility — travel time, opening hours, budget, buffers — is
 * computed from structured data, never generated as text. Before anything is
 * written, the result is checked against the anchors again (acceptance 56).
 */
class ItineraryPlanner
{
    public function __construct(
        private readonly ContextEngine $contextEngine,
        private readonly CandidateBuilder $candidateBuilder,
        private readonly ExperienceScorer $scorer,
        private readonly RoutingProvider $routing,
        private readonly ScheduleEvaluator $schedule,
    ) {}

    public function generate(Actor $actor, Trip $trip, array $options = []): Itinerary
    {
        $journey = $trip->journey()->with(['destination', 'anchors'])->firstOrFail();
        $dates = $this->dateRange($journey, $options);

        $baseContext = $this->contextEngine->build($actor, array_merge($options, [
            'journey_id' => $journey->id,
            'surface' => 'itinerary',
        ]));

        $plans = [];
        $booked = $this->bookedItems($actor, $journey, $dates);
        $protected = $this->protectedItems($trip, $dates);

        /* A ticket already bought is in the plan as itself, never suggested
           again an hour later as if it were still a choice. */
        $placed = array_values(array_filter(array_column(array_merge([], ...array_values($booked), ...array_values($protected)), 'experience_id')));
        $repeatAllowance = $this->repeatAllowance($trip);
        foreach ($protected as $held) {
            foreach ($held as $item) {
                $id = (string) ($item['experience_id'] ?? '');
                if ($id !== '' && ($repeatAllowance[$id] ?? $repeatAllowance[strtolower($id)] ?? 0) > 0) {
                    $key = array_key_exists($id, $repeatAllowance) ? $id : strtolower($id);
                    $repeatAllowance[$key]--;
                }
            }
        }

        foreach ($dates as $date) {
            $held = array_merge($booked[$date->toDateString()] ?? [], $protected[$date->toDateString()] ?? []);
            $plan = $this->planDay($journey, $date, $baseContext, $placed, $options, $held, $repeatAllowance);
            $plans[] = $plan;

            foreach ($plan->items as $item) {
                if ($item['kind'] === 'experience') {
                    $already = in_array($item['experience_id'], $placed, true);
                    $placed[] = $item['experience_id'];
                    if ($already && ($repeatAllowance[$item['experience_id']] ?? 0) > 0) {
                        $repeatAllowance[$item['experience_id']]--;
                    }
                }
            }
        }

        return $this->persist($trip, $plans, $journey, (bool) ($options['make_current'] ?? true));
    }

    /** @param list<string> $alreadyPlaced */
    private function planDay(
        Journey $journey,
        CarbonImmutable $date,
        ScoringContext $baseContext,
        array $alreadyPlaced,
        array $options,
        array $booked = [],
        array $repeatAllowance = [],
    ): DayPlan {
        $plan = new DayPlan($date);
        $timezone = $journey->destination->timezone;

        $anchors = $journey->anchors->filter(
            fn (JourneyAnchor $a) => $a->starts_at->setTimezone($timezone)->isSameDay($date),
        )->values();

        foreach ($anchors as $anchor) {
            $plan->add([
                'kind' => 'anchor',
                'experience_id' => null,
                'journey_anchor_id' => $anchor->id,
                'title' => $anchor->title,
                'starts_at' => CarbonImmutable::parse($anchor->starts_at),
                'ends_at' => CarbonImmutable::parse($anchor->ends_at),
                'locked' => true,
                'score' => null,
                'reason' => 'Fixed commitment',
                'travel_minutes_from_previous' => 0,
                'travel_mode' => null,
                'meta' => [],
            ]);
        }

        foreach ($booked as $booking) {
            $plan->add([
                'kind' => ($booking['kind'] ?? 'anchor'),
                'experience_id' => $booking['experience_id'],
                'journey_anchor_id' => null,
                'title' => $booking['title'],
                'starts_at' => $booking['starts_at'],
                'ends_at' => $booking['ends_at'],
                'locked' => true,
                'score' => null,
                'reason' => $booking['reason'] ?? 'Booked',
                'travel_minutes_from_previous' => 0,
                'travel_mode' => null,
                'booking_id' => $booking['booking_id'] ?? null,
                'meta' => ['booking_reference' => $booking['reference'] ?? null],
            ]);
        }

        $windows = $this->freeWindows(
            $date,
            $anchors,
            $journey,
            $options,
            array_map(fn (array $b) => new TimeWindow($b['starts_at'], $b['ends_at']), $booked),
        );

        $maxItems = config('experience.itinerary.max_items_per_day')[$journey->pace_override ?? $baseContext->profile?->travel_pace ?? 'moderate'] ?? 3;
        $gap = (int) config('experience.itinerary.min_gap_between_items_minutes', 10);

        $pool = $this->candidateBuilder->build(
            $baseContext->at($date->setTime(10, 0)),
            array_merge($options, ['destination_id' => $journey->destination_id, 'limit' => 200, 'radius_metres' => 20000]),
        );

        $pool = array_values(array_filter(
            $pool,
            fn (ExperienceCandidate $c) => ! in_array($c->experience->id, $alreadyPlaced, true)
                || ($repeatAllowance[$c->experience->id] ?? $repeatAllowance[strtolower((string) $c->experience->id)] ?? 0) > 0,
        ));

        /* A viewpoint that is only worth it at sunset must not be spent at
           11:00 just because the morning slot is filled first. One place is
           held until that hour, and the rest of the day is planned around it. */
        $notBefore = $this->laterNotBefore($date, $journey->destination->sunsetOn($date));
        $holding = $this->hasLaterOnly($pool) && $this->windowReaches($windows, $notBefore);
        /* The last slot is kept for that place, until it turns out not to fit. */
        $reserveLast = $holding;

        $budgetRemaining = $journey->daily_budget_minor;
        $usedCategories = [];
        $consecutiveHighEnergy = 0;

        foreach ($windows as $window) {
            $cursor = $window->start;
            $position = $this->startingPointFor($window, $anchors, $journey);

            while ($plan->experienceCount() < $maxItems) {
                $onlyLater = $holding && $reserveLast && $plan->experienceCount() >= $maxItems - 1;
                $beforeHold = $cursor;
                if ($onlyLater && $cursor < $notBefore) {
                    if ($notBefore >= $window->end) {
                        break;
                    }
                    $cursor = $notBefore;
                }

                $remaining = new TimeWindow($cursor, $window->end);
                if ($remaining->minutes() < 30) {
                    break;
                }

                $best = $this->bestFor(
                    $pool,
                    $baseContext->at($cursor, $position, $remaining, $budgetRemaining)
                        ->withAnchor($this->anchorAfter($anchors, $cursor)),
                    $usedCategories,
                    $consecutiveHighEnergy,
                    $position,
                    $remaining,
                    $holding ? $notBefore : null,
                    $onlyLater,
                );

                if ($best === null) {
                    /* The held place cannot be scheduled after all: give the
                       slot back to the rest of the day rather than leave it
                       empty. The place itself still may not take a morning slot. */
                    if ($onlyLater) {
                        $reserveLast = false;
                        $cursor = $beforeHold;
                        continue;
                    }
                    /* Nothing left that belongs in the morning. Move to the
                       held hour instead of ending the day without it. */
                    if ($holding && $cursor < $notBefore && $notBefore < $window->end) {
                        $cursor = $notBefore;
                        continue;
                    }
                    break;
                }

                [$candidate, $score, $travelMinutes] = $best;
                $start = $cursor->addMinutes($travelMinutes);
                $end = $start->addMinutes($candidate->experience->expected_duration_minutes);

                $plan->add([
                    'kind' => 'experience',
                    'experience_id' => $candidate->experience->id,
                    'journey_anchor_id' => null,
                    'title' => $candidate->experience->title,
                    'starts_at' => $start,
                    'ends_at' => $end,
                    'locked' => false,
                    'score' => $score,
                    'reason' => $this->reasonFor($candidate, $baseContext),
                    'travel_minutes_from_previous' => $travelMinutes,
                    'travel_mode' => $candidate->travel?->mode,
                    'meta' => ['is_food' => ($candidate->experience->interest_affinity['food'] ?? 0) >= 70],
                ]);

                $plan->objective += $score;
                if ($this->isLaterOnly($candidate)) {
                    $holding = false;
                }
                $pool = array_values(array_filter($pool, fn ($c) => $c->experience->id !== $candidate->experience->id));
                $usedCategories = array_merge($usedCategories, $candidate->categoryKeys);
                $consecutiveHighEnergy = $candidate->experience->energy_level === 'high' ? $consecutiveHighEnergy + 1 : 0;

                if ($candidate->experience->price_from_minor !== null && $budgetRemaining !== null) {
                    $budgetRemaining = max(0, $budgetRemaining - $candidate->experience->price_from_minor * max(1, $journey->partySize()));
                }

                $position = $candidate->point ?? $position;
                $cursor = $end->addMinutes($gap);
            }
        }

        $this->insertMeals($plan, $date, $journey);
        $plan->diagnostics = [
            'free_windows' => array_map(fn (TimeWindow $w) => $w->toArray(), $windows),
            'anchors' => $anchors->count(),
            'pool_size' => count($pool),
            'max_items' => $maxItems,
        ];

        return $plan;
    }

    /**
     * Pick the best feasible candidate for the moment.
     *
     * @return array{0: ExperienceCandidate, 1: int, 2: int}|null
     */
    private function bestFor(
        array $pool,
        ScoringContext $context,
        array $usedCategories,
        int $consecutiveHighEnergy,
        ?GeoPoint $position,
        TimeWindow $remaining,
        ?CarbonImmutable $laterNotBefore = null,
        bool $onlyLater = false,
    ): ?array {
        $beam = (int) config('experience.itinerary.beam_width', 4);
        $energyLimit = (int) config('experience.itinerary.consecutive_high_energy_limit', 2);

        $feasible = [];

        foreach ($pool as $candidate) {
            if ($candidate->point === null) {
                continue;
            }

            $laterOnly = $this->isLaterOnly($candidate);
            if ($onlyLater && ! $laterOnly) {
                continue;
            }
            /* Still morning: leave the sunset place in the pool for its hour. */
            if ($laterNotBefore !== null && $laterOnly && $remaining->start < $this->notBeforeFor($candidate, $laterNotBefore)) {
                continue;
            }

            try {
                $travel = $position === null
                    ? 0
                    : $this->routing->estimate($position, $candidate->point, $context->walkingTolerance)->minutes;
            } catch (\Throwable) {
                /* Missing travel is unknown. Do not place the stop as if the
                   route were a verified zero-minute hop. */
                continue;
            }

            $start = $remaining->start->addMinutes($travel);
            $end = $start->addMinutes($candidate->experience->expected_duration_minutes);

            if ($end > $remaining->end) {
                continue;
            }

            /* Same hours decision as preview, add, move and review. Unknown
               hours stay eligible; a hard hours failure does not. */
            if (! $this->schedule->hoursAllowFrom($candidate->openingHours, $start, $candidate->experience->expected_duration_minutes)) {
                continue;
            }

            if ($consecutiveHighEnergy >= $energyLimit && $candidate->experience->energy_level === 'high') {
                continue;
            }

            $feasible[] = [$candidate, $travel, $start];
        }

        if ($feasible === []) {
            return null;
        }

        /* Score the shortlist in its actual planned slot, then apply the
           planner's own penalties: travel cost and repetition. */
        $scored = [];
        foreach (array_slice($feasible, 0, max($beam * 8, 40)) as [$candidate, $travel, $start]) {
            $slotContext = $context->at($start, $position, new TimeWindow($start, $remaining->end));
            $result = $this->scorer->score($candidate, $slotContext);

            $penalty = $travel * 0.35;
            $repeats = count(array_intersect($candidate->categoryKeys, $usedCategories));
            $penalty += $repeats * 4;

            $scored[] = [$candidate, $result->score, $travel, $result->score - $penalty];
        }

        usort($scored, fn (array $a, array $b) => $b[3] <=> $a[3]);

        $winner = $scored[0];

        /* A slot is only worth filling if the option is genuinely decent. */
        if ($winner[1] < 40) {
            return null;
        }

        return [$winner[0], $winner[1], $winner[2]];
    }

    /** A place whose listed times are only sunset, evening, or night. */
    private function isLaterOnly(ExperienceCandidate $candidate): bool
    {
        $best = array_values(array_filter((array) $candidate->experience->best_time_of_day, 'is_string'));

        return $best !== [] && array_diff($best, ['golden_hour', 'evening', 'night']) === [];
    }

    /** @param list<ExperienceCandidate> $pool */
    private function hasLaterOnly(array $pool): bool
    {
        foreach ($pool as $candidate) {
            if ($this->isLaterOnly($candidate)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<TimeWindow> $windows */
    private function windowReaches(array $windows, CarbonImmutable $moment): bool
    {
        foreach ($windows as $window) {
            if ($window->end > $moment->addMinutes(30)) {
                return true;
            }
        }

        return false;
    }

    /** A night-only place waits for 21:00, not for sunset, which can be daylight-late in summer. */
    private function notBeforeFor(ExperienceCandidate $candidate, CarbonImmutable $notBefore): CarbonImmutable
    {
        $best = array_values(array_filter((array) $candidate->experience->best_time_of_day, 'is_string'));
        if ($best !== [] && array_diff($best, ['night']) === []) {
            return $notBefore->max($notBefore->setTime(21, 0));
        }

        return $notBefore;
    }

    /** When a sunset place may start: 45 minutes before sunset, or 18:00 where the sun does not set. */
    private function laterNotBefore(CarbonImmutable $date, ?CarbonImmutable $sunset): CarbonImmutable
    {
        return $sunset !== null ? $sunset->subMinutes(45) : $date->setTime(18, 0);
    }

    /** @return list<TimeWindow> */
    /** @param list<TimeWindow> $extraBlocks */
    private function freeWindows(CarbonImmutable $date, $anchors, Journey $journey, array $options, array $extraBlocks = []): array
    {
        $dayStart = $date->setTimeFromTimeString($options['day_start'] ?? config('experience.itinerary.default_day_start'));
        $dayEnd = $date->setTimeFromTimeString($options['day_end'] ?? config('experience.itinerary.default_day_end'));

        /* Lunch is held back before anything is placed. Filling the day first
           and fitting meals into what was left meant the busiest days were
           exactly the ones that lost lunch. */
        $lunch = config('experience.itinerary.protected_lunch');
        if (is_array($lunch) && count($lunch) === 2) {
            $extraBlocks[] = new TimeWindow($date->setTimeFromTimeString($lunch[0]), $date->setTimeFromTimeString($lunch[1]));
        }

        $blocked = collect($anchors->map(fn (JourneyAnchor $a) => $a->blockedWindow())->all())
            ->concat($extraBlocks)
            ->sortBy(fn (TimeWindow $w) => $w->start)
            ->values();

        $windows = [];
        $cursor = $dayStart;

        foreach ($blocked as $block) {
            if ($block->start > $cursor) {
                $windows[] = new TimeWindow($cursor, $block->start->min($dayEnd));
            }
            $cursor = $cursor->max($block->end);
        }

        if ($cursor < $dayEnd) {
            $windows[] = new TimeWindow($cursor, $dayEnd);
        }

        return array_values(array_filter(
            $windows,
            fn (TimeWindow $w) => $w->isPositive() && $w->minutes() >= 45,
        ));
    }

    private function startingPointFor(TimeWindow $window, $anchors, Journey $journey): ?GeoPoint
    {
        /* Start from wherever the previous anchor left the traveller. */
        $previous = $anchors
            ->filter(fn (JourneyAnchor $a) => $a->ends_at <= $window->start)
            ->sortByDesc('ends_at')
            ->first();

        return $previous?->point() ?? $journey->destination->point();
    }

    private function anchorAfter($anchors, CarbonImmutable $moment): ?JourneyAnchor
    {
        return $anchors->filter(fn (JourneyAnchor $a) => $a->starts_at > $moment)->sortBy('starts_at')->first();
    }

    private function insertMeals(DayPlan $plan, CarbonImmutable $date, Journey $journey): void
    {
        foreach (config('experience.itinerary.meal_windows') as $meal => [$from, $to]) {
            if ($plan->hasMeal($meal)) {
                continue;
            }

            $end = $date->setTimeFromTimeString($to);
            $slot = null;

            /* The first free hour in the window, not only one at its opening. */
            for ($start = $date->setTimeFromTimeString($from); $start->addMinutes(60) <= $end; $start = $start->addMinutes(15)) {
                $candidate = new TimeWindow($start, $start->addMinutes(60));
                $clashes = false;

                foreach ($plan->occupiedWindows() as $occupied) {
                    if ($occupied->overlaps($candidate)) {
                        $clashes = true;
                        break;
                    }
                }

                if (! $clashes) {
                    $slot = $candidate;
                    break;
                }
            }

            if ($slot === null) {
                continue;
            }

            $plan->add([
                'kind' => 'meal',
                'experience_id' => null,
                'journey_anchor_id' => null,
                'title' => ucfirst($meal),
                'starts_at' => $slot->start,
                'ends_at' => $slot->end,
                'locked' => false,
                'score' => null,
                'reason' => 'Kept free so the day is realistic',
                'travel_minutes_from_previous' => 0,
                'travel_mode' => null,
                'meta' => ['meal' => $meal],
            ]);
        }
    }

    private function reasonFor(ExperienceCandidate $candidate, ScoringContext $context): string
    {
        $result = $this->scorer->score($candidate, $context);
        $positive = $result->reasons('positive');

        return $positive === []
            ? 'Fits the shape of this day'
            : implode('. ', array_slice(array_map(fn ($r) => $r->message, $positive), 0, 2));
    }

    /** @param list<DayPlan> $plans */
    private function persist(Trip $trip, array $plans, Journey $journey, bool $makeCurrent = true): Itinerary
    {
        $this->assertNoAnchorConflicts($plans, $journey);

        return DB::transaction(function () use ($trip, $plans, $makeCurrent) {
            // Serialise concurrent generations for one trip so they can't both claim the next version.
            $trip->newQuery()->whereKey($trip->getKey())->lockForUpdate()->first();

            if ($makeCurrent) {
                $trip->itineraries()->update(['is_current' => false]);
            }
            $version = (int) $trip->itineraries()->max('version') + 1;

            $itinerary = $trip->itineraries()->create([
                'version' => $version,
                'generated_at' => CarbonImmutable::now(),
                'engine_version' => config('experience.itinerary.engine_version'),
                'objective_value' => array_sum(array_map(fn (DayPlan $p) => $p->objective, $plans)),
                'diagnostics' => ['days' => array_map(fn (DayPlan $p) => $p->diagnostics, $plans)],
                'is_current' => $makeCurrent,
            ]);

            foreach ($plans as $plan) {
                $day = $itinerary->days()->create([
                    'date' => $plan->date->toDateString(),
                    'summary' => $this->summarise($plan),
                ]);

                foreach ($plan->items as $sort => $item) {
                    /* Times are planned in the city's own zone, but the column
                       is saved without an offset and read back as UTC. */
                    $day->items()->create([
                        'kind' => $item['kind'],
                        'experience_id' => $item['experience_id'],
                        'journey_anchor_id' => $item['journey_anchor_id'],
                        'title' => $item['title'],
                        'starts_at' => CarbonImmutable::instance($item['starts_at'])->utc(),
                        'ends_at' => CarbonImmutable::instance($item['ends_at'])->utc(),
                        'travel_minutes_from_previous' => $item['travel_minutes_from_previous'],
                        'travel_mode' => $item['travel_mode'],
                        'locked' => $item['locked'],
                        'booking_id' => $item['booking_id'] ?? null,
                        'score' => $item['score'],
                        'reason' => $item['reason'],
                        'sort' => $sort,
                    ]);
                }
            }

            $itinerary = $itinerary->fresh(['days.items.experience.place', 'days.items.anchor', 'trip.journey.destination', 'trip.journey.anchors']);
            $this->recordAcceptedWarnings($itinerary);

            return $itinerary->fresh(['days.items']);
        });
    }

    /**
     * Generation may place a stop whose hours are unknown. Record those
     * warnings so undo can put the same stop back without treating a later
     * travel failure as already accepted.
     */
    private function recordAcceptedWarnings(Itinerary $itinerary): void
    {
        $timezone = $itinerary->trip->journey->destination->timezone ?? 'UTC';

        foreach ($itinerary->days as $day) {
            foreach ($day->items as $item) {
                if ($item->experience_id === null) {
                    continue;
                }

                $experience = $item->experience ?? Experience::with('place')->find($item->experience_id);
                if ($experience === null) {
                    continue;
                }

                $starts = CarbonImmutable::parse($item->starts_at)->setTimezone($timezone);
                $duration = max(1, (int) CarbonImmutable::parse($item->starts_at)->diffInMinutes(CarbonImmutable::parse($item->ends_at)));
                $evaluated = $this->schedule->evaluate($itinerary, $experience, $starts, $duration, $item->id);
                $acks = [];

                foreach ($evaluated['result']['issues'] ?? [] as $issue) {
                    $code = (string) ($issue['code'] ?? '');
                    if (($issue['acknowledgeable'] ?? false) && in_array($code, ['hours_unconfirmed', 'travel_unconfirmed', 'travel_unavailable'], true)) {
                        $acks[] = $code;
                    }
                }

                $item->update(['acknowledgements' => array_values(array_unique($acks))]);
            }
        }
    }

    /** @param list<DayPlan> $plans */
    private function assertNoAnchorConflicts(array $plans, Journey $journey): void
    {
        $blocked = $journey->anchors->map(fn (JourneyAnchor $a) => [$a, $a->blockedWindow()]);

        foreach ($plans as $plan) {
            foreach ($plan->items as $item) {
                if ($item['kind'] === 'anchor') {
                    continue;
                }

                $window = new TimeWindow($item['starts_at'], $item['ends_at']);

                foreach ($blocked as [$anchor, $blockedWindow]) {
                    if ($window->overlaps($blockedWindow)) {
                        throw new DomainException(sprintf(
                            'Planner produced "%s" (%s-%s) overlapping the protected window of anchor "%s".',
                            $item['title'],
                            $window->start->format('H:i'),
                            $window->end->format('H:i'),
                            $anchor->title,
                        ));
                    }
                }
            }
        }
    }

    /**
     * Confirmed tickets in the journey's dates, by local day.
     *
     * @param  list<CarbonImmutable>  $dates
     * @return array<string, list<array{experience_id: ?string, title: string, reference: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable}>>
     */
    private function bookedItems(Actor $actor, Journey $journey, array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $timezone = $journey->destination->timezone;
        $bookings = Booking::query()->ownedBy($actor)->where('state', BookingState::Confirmed->value);

        /* Only tickets for this city's experiences. A Rome booking must not
           lock a slot on a London plan just because the dates overlap. */
        $items = BookingItem::query()
            ->with('experience')
            ->whereIn('booking_id', (clone $bookings)->select('id'))
            ->whereNotNull('starts_at')
            ->whereBetween('starts_at', [$dates[0]->startOfDay()->utc(), end($dates)->endOfDay()->utc()])
            ->whereHas('experience', fn ($q) => $q->where('destination_id', $journey->destination_id))
            ->get();

        $references = $bookings->whereIn('id', $items->pluck('booking_id'))->pluck('reference', 'id');
        $byDay = [];

        foreach ($items as $item) {
            $start = $item->starts_at->setTimezone($timezone);

            $byDay[$start->toDateString()][] = [
                'experience_id' => $item->experience_id,
                'title' => $item->experience?->title ?? $item->title,
                'reference' => (string) ($references[$item->booking_id] ?? ''),
                'starts_at' => $start,
                'ends_at' => $start->addMinutes($item->experience?->expected_duration_minutes ?? 90),
            ];
        }

        return $byDay;
    }

    /**
     * Locked visits and acknowledged repeats stay on a rebuild. The planner
     * may rearrange the rest of the day around them.
     *
     * @param  list<CarbonImmutable>  $dates
     * @return array<string, list<array<string, mixed>>>
     */
    private function protectedItems(Trip $trip, array $dates): array
    {
        $current = $trip->currentItinerary()?->load('days.items');
        if ($current === null || $dates === []) {
            return [];
        }

        $timezone = $trip->journey->destination->timezone ?? 'UTC';
        $acks = $current->repeat_acknowledgements ?? [];
        $acked = [];
        foreach ($acks as $ids) {
            foreach ((array) $ids as $id) {
                $acked[(string) $id] = true;
            }
        }

        $allowedDates = array_map(fn (CarbonImmutable $date) => $date->toDateString(), $dates);
        $byDay = [];

        foreach ($current->days as $day) {
            $date = $day->date->toDateString();
            if (! in_array($date, $allowedDates, true)) {
                continue;
            }
            foreach ($day->items as $item) {
                if ($item->kind !== 'experience') {
                    continue;
                }
                if (! $item->locked && $item->booking_id === null && ! isset($acked[(string) $item->id])) {
                    continue;
                }

                $start = CarbonImmutable::parse($item->starts_at)->setTimezone($timezone);
                $end = CarbonImmutable::parse($item->ends_at)->setTimezone($timezone);
                $byDay[$date][] = [
                    'kind' => 'experience',
                    'experience_id' => $item->experience_id,
                    'title' => $item->title,
                    'reference' => '',
                    'reason' => $item->locked ? 'Kept because you locked this visit' : 'Kept as an intended repeat',
                    'booking_id' => $item->booking_id,
                    'starts_at' => $start,
                    'ends_at' => $end,
                ];
            }
        }

        return $byDay;
    }

    private function summarise(DayPlan $plan): string
    {
        $experiences = $plan->experienceCount();
        $anchors = count(array_filter($plan->items, fn ($i) => $i['kind'] === 'anchor'));

        $planned = sprintf('%d experience%s planned', $experiences, $experiences === 1 ? '' : 's');

        return match (true) {
            $experiences === 0 && $anchors > 0 => 'Built around your fixed commitments',
            $experiences === 0 && ($plan->diagnostics['pool_size'] ?? 1) === 0 => 'A free day: everything we would suggest is already earlier in your plan',
            $experiences === 0 => 'A free day: nothing else fits around your commitments',
            $anchors === 0 => $planned,
            default => sprintf('%s around %d fixed commitment%s', $planned, $anchors, $anchors === 1 ? '' : 's'),
        };
    }

    /**
     * @return array<string, int>
     */
    private function repeatAllowance(Trip $trip): array
    {
        $acks = $trip->currentItinerary()?->repeat_acknowledgements ?? [];
        $allow = [];
        foreach ($acks as $experienceId => $ids) {
            $allow[(string) $experienceId] = max(0, count((array) $ids) - 1);
        }

        return $allow;
    }

    /** @return list<CarbonImmutable> */
    private function dateRange(Journey $journey, array $options): array
    {
        $timezone = $journey->destination->timezone;
        $start = isset($options['from'])
            ? CarbonImmutable::parse($options['from'], $timezone)
            : ($journey->starts_on ? CarbonImmutable::parse($journey->starts_on, $timezone) : CarbonImmutable::now($timezone));
        $end = isset($options['to'])
            ? CarbonImmutable::parse($options['to'], $timezone)
            : ($journey->ends_on ? CarbonImmutable::parse($journey->ends_on, $timezone) : $start->addDays(2));

        /* Requests are validated against this limit; the clamp keeps journeys
           stored before it existed from planning an unbounded range. */
        $lastDay = $start->startOfDay()->addDays((int) config('experience.itinerary.max_planned_days') - 1);
        $end = $end->startOfDay()->min($lastDay);

        $dates = [];
        for ($d = $start->startOfDay(); $d <= $end; $d = $d->addDay()) {
            $dates[] = $d;
        }

        return $dates;
    }
}
