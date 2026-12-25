<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use App\Domains\Bookings\BookingState;
use App\Domains\Bookings\Models\Booking;
use App\Domains\Bookings\Models\BookingItem;
use App\Domains\Discovery\Services\CandidateBuilder;
use App\Domains\Discovery\Services\ContextEngine;
use App\Domains\ExternalSources\Contracts\RoutingProvider;
use App\Domains\ExternalSources\DTO\TravelEstimate;
use App\Domains\Itineraries\Exceptions\PlanNotPublished;
use App\Domains\Itineraries\Support\DailyBudget;
use App\Domains\Itineraries\Support\DiningEligibility;
use App\Domains\Itineraries\Support\PartyCost;
use App\Domains\Itineraries\Exceptions\JourneyChanged;
use App\Domains\Itineraries\Exceptions\StalePlan;
use App\Domains\Places\Services\OpeningHours;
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
use App\Domains\Trips\Models\ItineraryItem;
use App\Domains\Trips\Models\Trip;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Support\Collection;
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

    /** Route answers for one generation, so each leg is asked for once. */
    private array $legs = [];

    private int $providerCalls = 0;

    /**
     * @param  Closure(Itinerary): void|null  $beforePublish  runs inside the publishing
     *                                                       transaction, after the plan is verified and before it becomes
     *                                                       current; throwing rolls the whole plan back. Used to fence a
     *                                                       retried operation so a superseded worker cannot publish.
     */
    public function generate(Actor $actor, Trip $trip, array $options = [], ?Closure $beforePublish = null): Itinerary
    {
        $this->legs = [];
        $this->providerCalls = 0;
        $startedAt = microtime(true);

        $journey = $trip->journey()->with(['destination', 'anchors'])->firstOrFail();
        $dates = $this->dateRange($journey, $options);
        $answers = $journey->planningRevision();

        /* What the plan was when this generation started. A manual edit that
           lands while we plan wins: publishing over it would lose that edit. */
        $basis = $trip->currentItinerary();
        $basisIdentity = $basis === null ? null : [(string) $basis->id, (int) ($basis->edit_revision ?? 0)];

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

            /* Plan, then check the whole day exactly as review will. A venue
               that fails is excluded for the day and the day is planned
               again; the attempts are bounded by the venues that failed. */
            $excluded = [];
            $attempts = 0;
            do {
                $plan = $this->planDay($journey, $date, $baseContext, array_merge($placed, $excluded), $options, $held, $repeatAllowance);
                $failed = $this->hardFailures($plan, $plans, $journey);
                $fresh = array_values(array_diff($failed, $excluded));
                $excluded = array_values(array_unique(array_merge($excluded, $failed)));
                $attempts++;
            } while ($fresh !== [] && $attempts < 4);

            /* Still failing after the bounded retries: drop those visits and
               leave the time free rather than publish a known conflict. */
            $plan = $this->withoutFailures($plan, $plans, $journey);
            $plan->diagnostics['rejected_experience_ids'] = $excluded;
            $plan->diagnostics['attempts'] = $attempts;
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

        $metrics = [
            'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'routing_provider_calls' => $this->providerCalls,
            'routing_legs' => count($this->legs),
        ];

        return $this->persist($trip, $plans, $journey, (bool) ($options['make_current'] ?? true), $basisIdentity, $metrics, $beforePublish, $answers);
    }

    /**
     * Ids of planner-placed visits in the day that review would block.
     * Locked, booked and repeat-protected visits are the traveller's own and
     * are never removed here.
     *
     * @param  list<DayPlan>  $earlier
     * @return list<string>
     */
    private function hardFailures(DayPlan $plan, array $earlier, Journey $journey): array
    {
        $failed = [];
        foreach ($this->evaluatePlan($plan, $earlier, $journey) as $index => $result) {
            if ($result['blocked']) {
                $failed[] = (string) $plan->items[$index]['experience_id'];
            }
        }

        return array_values(array_unique($failed));
    }

    /** @param list<DayPlan> $earlier */
    private function withoutFailures(DayPlan $plan, array $earlier, Journey $journey): DayPlan
    {
        $guard = count($plan->items) + 1;
        while ($guard-- > 0) {
            $blocked = array_keys(array_filter($this->evaluatePlan($plan, $earlier, $journey), fn (array $r) => $r['blocked']));
            if ($blocked === []) {
                return $plan;
            }

            $index = $blocked[0];
            $plan->diagnostics['unfilled'][] = [
                'starts_at' => $plan->items[$index]['starts_at']->toIso8601String(),
                'ends_at' => $plan->items[$index]['ends_at']->toIso8601String(),
                'reason' => 'no_feasible_visit',
            ];
            $plan->objective -= (float) ($plan->items[$index]['score'] ?? 0);
            unset($plan->items[$index]);
            $plan->items = array_values($plan->items);
        }

        return $plan;
    }

    /**
     * Review's own rules, applied to the in-memory day before anything is
     * written. Uses the same evaluator, hours data and default route leg.
     *
     * @param  list<DayPlan>  $earlier
     * @return array<int, array{blocked: bool, codes: list<string>}>
     */
    private function evaluatePlan(DayPlan $plan, array $earlier, Journey $journey): array
    {
        $timezone = $journey->destination->timezone;
        $stops = [];
        $copied = [];

        foreach ([...$earlier, $plan] as $p => $dayPlan) {
            foreach ($dayPlan->items as $i => $item) {
                if (($item['journey_anchor_id'] ?? null) !== null) {
                    $copied[(string) $item['journey_anchor_id']] = true;
                }
                $stops[] = [
                    'id' => $dayPlan === $plan ? 'current:'.$i : 'earlier:'.$p.':'.$i,
                    'starts_at' => CarbonImmutable::instance($item['starts_at']),
                    'ends_at' => CarbonImmutable::instance($item['ends_at']),
                    'point' => $item['point'] ?? $this->pointOf($item, $journey),
                    'kind' => $item['kind'] === 'anchor' ? 'anchor'
                        : (ScheduleEvaluator::isPlaceholder($item['kind'], $item['experience_id'] ?? null, $item['journey_anchor_id'] ?? null, $item['booking_id'] ?? null) ? 'placeholder' : 'item'),
                    'buffer_before' => 0,
                    'buffer_after' => 0,
                ];
            }
        }

        foreach ($journey->anchors as $anchor) {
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

        $results = [];
        foreach ($plan->items as $i => $item) {
            if ($item['kind'] !== 'experience' || $item['locked'] || ($item['booking_id'] ?? null) !== null) {
                continue;
            }

            $starts = CarbonImmutable::instance($item['starts_at'])->setTimezone($timezone);
            $duration = max(1, (int) $starts->diffInMinutes(CarbonImmutable::instance($item['ends_at'])));
            $evaluated = $this->schedule->evaluateStops(
                $stops,
                $item['point'] ?? $this->pointOf($item, $journey),
                $item['hours'] ?? $this->hoursOf($item),
                $starts,
                $duration,
                'current:'.$i,
                [],
                fn (GeoPoint $from, GeoPoint $to) => $this->leg($from, $to),
            );

            $codes = [];
            foreach ($evaluated['result']['issues'] as $issue) {
                if (($issue['severity'] ?? null) === 'error') {
                    $codes[] = (string) $issue['code'];
                }
            }
            $results[$i] = ['blocked' => $codes !== [], 'codes' => $codes, 'warnings' => array_values(array_filter(array_map(
                fn (array $issue) => ($issue['severity'] ?? null) === 'warning' ? (string) $issue['code'] : null,
                $evaluated['result']['issues'],
            )))];
        }

        return $results;
    }

    /** @param array<string, mixed> $item */
    private function pointOf(array $item, Journey $journey): ?GeoPoint
    {
        if (($item['experience_id'] ?? null) !== null) {
            return Experience::with('place')->find($item['experience_id'])?->place?->point();
        }

        if (($item['journey_anchor_id'] ?? null) !== null) {
            return $journey->anchors->firstWhere('id', $item['journey_anchor_id'])?->point();
        }

        return null;
    }

    /** @param array<string, mixed> $item */
    private function hoursOf(array $item): OpeningHours
    {
        return new OpeningHours(Experience::with('place')->find($item['experience_id'])?->place?->opening_hours);
    }

    /**
     * The route leg review will use (default walking tolerance), asked once
     * per generation. A failure is remembered as a failure.
     */
    private function leg(GeoPoint $from, GeoPoint $to, string $tolerance = 'medium'): TravelEstimate
    {
        $key = sprintf('%.5f,%.5f>%.5f,%.5f:%s', $from->lat, $from->lng, $to->lat, $to->lng, $tolerance);
        if (! array_key_exists($key, $this->legs)) {
            $this->providerCalls++;
            try {
                $this->legs[$key] = $this->routing->estimate($from, $to, $tolerance);
            } catch (\Throwable $e) {
                $this->legs[$key] = $e;
            }
        }

        if ($this->legs[$key] instanceof \Throwable) {
            throw $this->legs[$key];
        }

        return $this->legs[$key];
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

        $heldExperiences = $this->heldExperiences($booked);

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
                'dining' => ($e = $heldExperiences->get($booking['experience_id'] ?? '')) !== null && DiningEligibility::isEligible($e),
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

        $budget = $this->budgetAfterHeld(DailyBudget::forJourney($journey), $booked, $heldExperiences);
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
                    $baseContext->at($cursor, $position, $remaining, $budget->remainingMinor)
                        ->withAnchor($this->anchorAfter($anchors, $cursor)),
                    $usedCategories,
                    $consecutiveHighEnergy,
                    $position,
                    $remaining,
                    $holding ? $notBefore : null,
                    $onlyLater,
                    $budget,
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
                    'meta' => [
                        'is_food' => ($candidate->experience->interest_affinity['food'] ?? 0) >= 70,
                        'price_status' => $budget->costOf($candidate->experience)->status->value,
                    ],
                    'point' => $candidate->point,
                    'hours' => $candidate->openingHours,
                ]);

                $plan->objective += $score;
                if ($this->isLaterOnly($candidate)) {
                    $holding = false;
                }
                $pool = array_values(array_filter($pool, fn ($c) => $c->experience->id !== $candidate->experience->id));
                $usedCategories = array_merge($usedCategories, $candidate->categoryKeys);
                $consecutiveHighEnergy = $candidate->experience->energy_level === 'high' ? $consecutiveHighEnergy + 1 : 0;

                $budget = $budget->spend($budget->costOf($candidate->experience), 'visit:'.$candidate->experience->id.'|'.$start->getTimestamp());

                $position = $candidate->point ?? $position;
                $cursor = $end->addMinutes($gap);
            }
        }

        /* A dinner the traveller asked for is a named place, not a held hour. */
        $dinner = null;
        if (GoalFulfilment::wantsDinner($journey)) {
            $dinner = $this->placeDinner($plan, $date, $journey, $pool, $baseContext, $gap, $windows, $budget, $anchors);
            if ($dinner['reason'] === 'placed') {
                foreach ($plan->items as $item) {
                    if (($item['dining'] ?? false) && $item['experience_id'] === $dinner['experience_id']) {
                        $chosen = collect($pool)->first(fn (ExperienceCandidate $c) => $c->experience->id === $item['experience_id']);
                        if ($chosen !== null) {
                            $budget = $budget->spend($budget->costOf($chosen->experience), 'visit:'.$item['experience_id'].'|'.$item['starts_at']->getTimestamp());
                        }
                    }
                }
            }
        }

        $this->insertMeals($plan, $date, $journey);
        $plan->diagnostics = array_filter([
            'free_windows' => array_map(fn (TimeWindow $w) => $w->toArray(), $windows),
            'anchors' => $anchors->count(),
            'pool_size' => count($pool),
            'max_items' => $maxItems,
            'dinner' => $dinner,
            'budget' => $budget->isLimited() ? ['limit_minor' => $budget->limitMinor, 'remaining_minor' => $budget->remainingMinor, 'currency' => $budget->currency] : null,
        ], fn ($v) => $v !== null);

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
        ?DailyBudget $budget = null,
    ): ?array {
        $beam = (int) config('experience.itinerary.beam_width', 4);
        $energyLimit = (int) config('experience.itinerary.consecutive_high_energy_limit', 2);

        $feasible = [];

        foreach ($pool as $candidate) {
            if ($candidate->point === null) {
                continue;
            }

            /* A known cost over what is left of the day's budget is never
               placed; an unknown price is not treated as free (see DailyBudget). */
            if ($budget !== null && ! $budget->allows($budget->costOf($candidate->experience))) {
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
                /* Timing uses the longer of the traveller's preferred leg and
                   the leg review checks, so the slot is reachable by both. */
                $travel = 0;
                if ($position !== null) {
                    $travel = $this->leg($position, $candidate->point)->minutes;
                    if ($context->walkingTolerance !== 'medium') {
                        $travel = max($travel, $this->leg($position, $candidate->point, $context->walkingTolerance)->minutes);
                    }
                }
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

    /**
     * Place the dinner the traveller asked for, inside the time they actually
     * have.
     *
     * The window is the intersection of every constraint, never widened:
     * the day's free windows (traveller day start and end, fixed commitments
     * and their buffers, bookings, protected lunch) minus everything already
     * placed, within the configured dinner start times. Each candidate passes
     * the same feasibility as every other slot (travel in, opening hours for
     * the whole meal, budget left) and must leave time to reach whatever
     * comes next. The whole day is then checked by the shared evaluator like
     * any other visit. If nothing fits, nothing is placed and the reason is
     * kept so review can say the goal is unmet and why.
     *
     * @param  list<ExperienceCandidate>  $pool
     * @param  list<TimeWindow>  $windows
     * @return array{placed: bool, reason: string, experience_id?: string}
     */
    private function placeDinner(DayPlan $plan, CarbonImmutable $date, Journey $journey, array $pool, ScoringContext $context, int $gap, array $windows, DailyBudget $budget, $anchors): array
    {
        [$from, $to] = config('experience.itinerary.meal_windows.dinner', ['18:30', '21:00']);
        $earliest = $date->setTimeFromTimeString($from);
        /* Dinner starts by the end of the dinner window; it may run past it,
           but never past the traveller's day or the next commitment. */
        $latestStart = $date->setTimeFromTimeString($to);

        /* Already there (locked, booked or kept): never a second one. */
        foreach ($plan->items as $item) {
            if ($item['kind'] === 'experience' && $item['ends_at'] > $earliest && ($item['dining'] ?? false)) {
                return ['placed' => true, 'reason' => 'kept', 'experience_id' => (string) $item['experience_id']];
            }
        }

        /* Verified opening hours only: a table is never offered at a time we
           cannot show the place is open. */
        $dining = array_values(array_filter($pool, fn (ExperienceCandidate $c) => $c->openingHours !== null && DiningEligibility::isEligible($c->experience)));
        if ($dining === []) {
            return ['placed' => false, 'reason' => 'no_dining_inventory'];
        }

        $affordable = array_values(array_filter($dining, fn (ExperienceCandidate $c) => $budget->allows($budget->costOf($c->experience))));
        if ($affordable === []) {
            return ['placed' => false, 'reason' => 'over_budget'];
        }

        foreach ($this->openIntervals($windows, $plan, $gap) as $interval) {
            $start = $interval->start->max($earliest);
            if ($start > $latestStart || $interval->end <= $start) {
                continue;
            }

            $position = $this->positionBefore($plan, $start) ?? $this->startingPointFor($interval, $anchors, $journey);
            $next = $this->locatedAfter($plan, $interval->end);

            /* Later starts too, in 15-minute steps up to the last dinner start:
               a restaurant that opens at 19:00 is tried at 19:00. */
            for ($from = $start; $from <= $latestStart && $from < $interval->end; $from = $from->addMinutes(15)) {
                $remaining = new TimeWindow($from, $interval->end);
                $candidates = $affordable;

                /* Bounded: each rejected venue leaves the list. */
                while ($candidates !== []) {
                    $best = $this->bestFor($candidates, $context->at($from, $position, $remaining, $budget->remainingMinor), [], 0, $position, $remaining, null, false, $budget);
                    if ($best === null) {
                        break;
                    }

                    [$candidate, $score, $travel] = $best;
                    $begin = $from->addMinutes($travel);
                    $end = $begin->addMinutes($candidate->experience->expected_duration_minutes);
                    $candidates = array_values(array_filter($candidates, fn ($c) => $c->experience->id !== $candidate->experience->id));

                    if ($begin > $latestStart || ! $this->reachesNext($candidate, $end, $next, $gap)) {
                        continue;
                    }

                    $plan->add([
                        'kind' => 'experience',
                        'experience_id' => $candidate->experience->id,
                        'journey_anchor_id' => null,
                        'title' => $candidate->experience->title,
                        'starts_at' => $begin,
                        'ends_at' => $end,
                        'locked' => false,
                        'score' => $score,
                        'reason' => 'For the dinner you asked for. Not booked: check availability',
                        'travel_minutes_from_previous' => $travel,
                        'travel_mode' => $candidate->travel?->mode,
                        'meta' => [
                            'is_food' => true,
                            'goal' => 'memorable_dining',
                            'price_status' => $budget->costOf($candidate->experience)->status->value,
                        ],
                        'point' => $candidate->point,
                        'hours' => $candidate->openingHours,
                        'dining' => true,
                    ]);
                    $plan->objective += $score;

                    return ['placed' => true, 'reason' => 'placed', 'experience_id' => (string) $candidate->experience->id];
                }
            }
        }

        return ['placed' => false, 'reason' => 'no_time'];
    }

    /**
     * The free windows with every placed item (and the gap around it) cut out.
     *
     * @param  list<TimeWindow>  $windows
     * @return list<TimeWindow>
     */
    private function openIntervals(array $windows, DayPlan $plan, int $gap): array
    {
        $open = [];
        foreach ($windows as $window) {
            $cursor = $window->start;
            foreach ($plan->items as $item) {
                $busyStart = $item['starts_at']->subMinutes($gap);
                $busyEnd = $item['ends_at']->addMinutes($gap);
                if ($busyEnd <= $cursor || $busyStart >= $window->end) {
                    continue;
                }
                if ($busyStart > $cursor) {
                    $open[] = new TimeWindow($cursor, $busyStart->min($window->end));
                }
                $cursor = $cursor->max($busyEnd);
            }
            if ($cursor < $window->end) {
                $open[] = new TimeWindow($cursor, $window->end);
            }
        }

        return array_values(array_filter($open, fn (TimeWindow $w) => $w->isPositive()));
    }

    private function positionBefore(DayPlan $plan, CarbonImmutable $moment): ?GeoPoint
    {
        $point = null;
        foreach ($plan->items as $item) {
            if (($item['point'] ?? null) !== null && $item['ends_at'] <= $moment) {
                $point = $item['point'];
            }
        }

        return $point;
    }

    /** @return array{point: GeoPoint, starts_at: CarbonImmutable}|null */
    private function locatedAfter(DayPlan $plan, CarbonImmutable $moment): ?array
    {
        foreach ($plan->items as $item) {
            if ($item['starts_at'] >= $moment && ($item['point'] ?? null) !== null) {
                return ['point' => $item['point'], 'starts_at' => $item['starts_at']];
            }
        }

        return null;
    }

    /** Leaving dinner, the next located stop must still be reachable in time. */
    private function reachesNext(ExperienceCandidate $candidate, CarbonImmutable $end, ?array $next, int $gap): bool
    {
        if ($next === null || $candidate->point === null) {
            return true;
        }

        try {
            $minutes = $this->leg($candidate->point, $next['point'])->minutes;
        } catch (\Throwable) {
            return false;
        }

        return $end->addMinutes($minutes + $gap) <= $next['starts_at'];
    }

    /**
     * The places behind the day's held items, for dining and price checks.
     *
     * @param  list<array<string, mixed>>  $held
     * @return Collection<string, Experience>
     */
    private function heldExperiences(array $held)
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($h) => $h['experience_id'] ?? null, $held))));

        return $ids === []
            ? collect()
            : Experience::query()->with(['place', 'categories'])->whereIn('id', $ids)->get()->keyBy('id');
    }

    /**
     * Take what is already committed for the day off the budget, once each:
     * a confirmed booking by what was paid, a kept visit by its price.
     *
     * @param  list<array<string, mixed>>  $held
     */
    private function budgetAfterHeld(DailyBudget $budget, array $held, $experiences): DailyBudget
    {
        if (! $budget->isLimited() || $held === []) {
            return $budget;
        }

        foreach ($held as $item) {
            $key = 'visit:'.($item['experience_id'] ?? 'none').'|'.CarbonImmutable::parse($item['starts_at'])->getTimestamp();
            if (array_key_exists('cost_minor', $item)) {
                $cost = $budget->costOfTotal($item['cost_minor'], $item['cost_currency'] ?? null);
            } else {
                $experience = $experiences->get($item['experience_id'] ?? '');
                $cost = $experience === null ? PartyCost::unknown() : $budget->costOf($experience);
            }
            $budget = $budget->spend($cost, $key);
        }

        return $budget;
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

    /**
     * @param  list<DayPlan>  $plans
     * @param  array{0: string, 1: int}|null  $basis  current plan id and revision when generation began
     * @param  array<string, int>  $metrics
     */
    private function persist(Trip $trip, array $plans, Journey $journey, bool $makeCurrent = true, ?array $basis = null, array $metrics = [], ?Closure $beforePublish = null, ?string $answers = null): Itinerary
    {
        $this->assertNoAnchorConflicts($plans, $journey);
        $timezone = $journey->destination->timezone;

        /* What was validated, as instants. The saved rows must say exactly this. */
        $placements = [];
        foreach ($plans as $plan) {
            foreach ($plan->items as $item) {
                if ($item['kind'] !== 'experience') {
                    continue;
                }
                $starts = CarbonImmutable::instance($item['starts_at']);
                $placements[] = [
                    'experience_id' => $item['experience_id'],
                    'title' => $item['title'],
                    'starts_at_epoch' => $starts->getTimestamp(),
                    'ends_at_epoch' => CarbonImmutable::instance($item['ends_at'])->getTimestamp(),
                    'local_date' => $starts->setTimezone($timezone)->toDateString(),
                    'protected' => (bool) $item['locked'] || ($item['booking_id'] ?? null) !== null,
                    'price_status' => $item['meta']['price_status'] ?? null,
                ];
            }
        }

        /* On MariaDB/MySQL the empty reads below take gap locks, and new trips
           sit side by side at the end of the index, so first builds of two
           different trips can deadlock on insert. InnoDB rolls one back whole
           (the fenced operation result with it), and Laravel retries only such
           concurrency errors, so that build simply runs again. */
        $itinerary = DB::transaction(function () use ($trip, $plans, $makeCurrent, $basis, $placements, $metrics, $journey, $beforePublish, $answers) {
            // Serialise concurrent generations for one trip so they can't both claim the next version.
            $trip->newQuery()->whereKey($trip->getKey())->lockForUpdate()->first();

            /* A manual change saved while this plan was being built wins. */
            if ($makeCurrent) {
                $current = $trip->itineraries()->where('is_current', true)->lockForUpdate()->first();
                $now = $current === null ? null : [(string) $current->id, (int) ($current->edit_revision ?? 0)];
                if ($now !== $basis) {
                    throw new StalePlan((int) ($current->edit_revision ?? 0));
                }

                /* So does an edit to the trip itself: a plan for the old dates
                   or party must not replace one the traveller can still use.
                   Locked, so an edit waits for this publish or is seen by it. */
                $latest = Journey::query()->whereKey($journey->getKey())->lockForUpdate()->firstOrFail();
                $latest->setRelation('anchors', $latest->anchors()->lockForUpdate()->get());
                if ($answers !== null && $latest->planningRevision() !== $answers) {
                    throw new JourneyChanged;
                }
            }

            $version = (int) $trip->itineraries()->max('version') + 1;

            /* Written as not current first: nothing switches until the saved
               rows have been read back and checked. */
            $itinerary = $trip->itineraries()->create([
                'version' => $version,
                'generated_at' => CarbonImmutable::now(),
                'engine_version' => config('experience.itinerary.engine_version'),
                'objective_value' => array_sum(array_map(fn (DayPlan $p) => $p->objective, $plans)),
                'diagnostics' => [
                    'days' => array_map(fn (DayPlan $p) => $p->diagnostics, $plans),
                    'placements' => $placements,
                    'metrics' => $metrics,
                ],
                'is_current' => false,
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

            $this->verifyPersisted($itinerary, $placements, $journey);

            if ($beforePublish !== null) {
                $beforePublish($itinerary);
            }

            if ($makeCurrent) {
                $trip->itineraries()->where('id', '!=', $itinerary->id)->update(['is_current' => false]);
                $itinerary->update(['is_current' => true]);
            }

            return $itinerary;
        }, 3);

        /* Acknowledgements are recorded after commit: they may ask the
           routing provider, which must not happen while the trip is locked.
           They reuse this generation's legs, so no route is asked twice.
           The plan is already published, so a failure here must not turn
           into an error that invites a second build: the warnings are then
           simply shown unacknowledged, which errs towards telling more. */
        $itinerary = $itinerary->fresh(['days.items.experience.place', 'days.items.anchor', 'trip.journey.destination', 'trip.journey.anchors']);
        try {
            $this->recordAcceptedWarnings($itinerary);
        } catch (\Throwable $e) {
            report($e);
        }

        return $itinerary->fresh(['days.items']);
    }

    /**
     * Read the saved rows back and check them against what was validated:
     * the same instants, the same local day, and no hard hours or overlap
     * failure against the place data as it is now in the database. Any
     * mismatch rolls the whole attempt back.
     *
     * Pure: no routing call happens here (travel was validated before the
     * lock, on the same legs).
     *
     * @param  list<array<string, mixed>>  $placements
     */
    private function verifyPersisted(Itinerary $itinerary, array $placements, Journey $journey): void
    {
        $timezone = $journey->destination->timezone;
        $rows = ItineraryItem::query()
            ->whereIn('itinerary_day_id', $itinerary->days()->select('id'))
            ->with('experience.place')
            ->get();

        $saved = $rows->where('kind', 'experience')
            ->map(fn (ItineraryItem $row) => [
                'experience_id' => $row->experience_id,
                'starts_at_epoch' => CarbonImmutable::parse($row->starts_at)->getTimestamp(),
                'ends_at_epoch' => CarbonImmutable::parse($row->ends_at)->getTimestamp(),
            ])
            ->sortBy(fn (array $r) => $r['starts_at_epoch'].'|'.$r['experience_id'])
            ->values()
            ->all();
        $expected = collect($placements)
            ->map(fn (array $p) => [
                'experience_id' => $p['experience_id'],
                'starts_at_epoch' => $p['starts_at_epoch'],
                'ends_at_epoch' => $p['ends_at_epoch'],
            ])
            ->sortBy(fn (array $r) => $r['starts_at_epoch'].'|'.$r['experience_id'])
            ->values()
            ->all();

        if ($saved !== $expected) {
            throw new PlanNotPublished('saved_times_differ');
        }

        $protected = collect($placements)->where('protected', true)->pluck('starts_at_epoch', 'experience_id')->all();
        $windows = [];
        foreach ($rows as $row) {
            if ($row->kind !== 'anchor') {
                $windows[(string) $row->id] = $row->window();
            }
        }

        foreach ($rows as $row) {
            if ($row->kind !== 'experience' || $row->locked || $row->booking_id !== null) {
                continue;
            }
            if (isset($protected[$row->experience_id]) && $protected[$row->experience_id] === CarbonImmutable::parse($row->starts_at)->getTimestamp()) {
                continue;
            }

            $starts = CarbonImmutable::parse($row->starts_at)->setTimezone($timezone);
            $duration = max(1, (int) $starts->diffInMinutes(CarbonImmutable::parse($row->ends_at)));
            $result = app(VisitWindowValidator::class)->validate(
                new OpeningHours($row->experience?->place?->opening_hours),
                $starts,
                $duration,
                ['neighbours' => array_values(array_diff_key($windows, [(string) $row->id => true]))],
            );

            foreach ($result['issues'] as $issue) {
                if (($issue['severity'] ?? null) === 'error') {
                    throw new PlanNotPublished((string) $issue['code']);
                }
            }
        }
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
                $evaluated = $this->schedule->evaluate($itinerary, $experience, $starts, $duration, $item->id, [], fn (GeoPoint $from, GeoPoint $to) => $this->leg($from, $to));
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
                /* What was paid, for the day's budget: deducted once. */
                'cost_minor' => $item->unit_price_minor === null ? null : (int) $item->unit_price_minor * max(1, (int) $item->quantity),
                'cost_currency' => $item->currency,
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

        return app(ItineraryDayPresenter::class)->generatedSummary(
            $experiences,
            $anchors,
            $plan->diagnostics,
            count($plan->items),
        );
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
            ? $this->localDate($options['from'], $timezone)
            : ($journey->starts_on ? $this->localDate($journey->starts_on, $timezone) : CarbonImmutable::now($timezone)->startOfDay());
        $end = isset($options['to'])
            ? $this->localDate($options['to'], $timezone)
            : ($journey->ends_on ? $this->localDate($journey->ends_on, $timezone) : $start->addDays(2));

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

    /**
     * Midnight of a calendar day in the destination's zone.
     *
     * A date (a cast date column, or "2026-12-25") is a calendar day, not an
     * instant: its Y-m-d is taken as written. CarbonImmutable::parse() keeps
     * a date object's own zone and ignores the one passed, so the cast
     * starts_on (UTC midnight) used to stay in UTC and the whole day was
     * planned on a UTC clock. A string with a time and offset is an instant,
     * converted to the destination's zone, never re-read as wall time.
     */
    private function localDate(mixed $value, string $timezone): CarbonImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value->format('Y-m-d'), $timezone);
        }

        $text = trim((string) $value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1) {
            return CarbonImmutable::createFromFormat('!Y-m-d', $text, $timezone);
        }

        if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $text) === 1) {
            return CarbonImmutable::parse($text)->setTimezone($timezone)->startOfDay();
        }

        return CarbonImmutable::parse($text, $timezone)->startOfDay();
    }
}
