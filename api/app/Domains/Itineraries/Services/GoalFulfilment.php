<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use App\Domains\Experiences\Models\Experience;
use App\Domains\Itineraries\Support\DailyBudget;
use App\Domains\Itineraries\Support\DiningEligibility;
use App\Domains\Itineraries\Support\PriceStatus;
use App\Domains\Journeys\Models\Journey;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\ItineraryItem;
use Carbon\CarbonImmutable;

/**
 * Whether the plan does what the traveller explicitly asked for, reported
 * separately from whether it is safe to follow.
 *
 * Only goals taken from the traveller's own words are checked (the mission
 * interpreter marks those with full weight). A generic dinner block reserves
 * time; it is never credited as the dinner they asked for. Nothing here
 * implies a booking or confirmed availability.
 */
final class GoalFulfilment
{
    private const STATED_WEIGHT = 0.9;

    public static function wantsDinner(Journey $journey): bool
    {
        return in_array('memorable_dining', self::statedGoals($journey), true);
    }

    /** Venue evidence of a dinner; food affinity alone is not enough. */
    public static function isDining(Experience $experience): bool
    {
        return DiningEligibility::isEligible($experience);
    }

    /** Above this, the catalogue's romance score is evidence of a romantic setting. */
    private const ROMANTIC_EVIDENCE = 70;

    private const DINNER_UNMET = [
        'no_time' => 'We could not fit a dinner recommendation into your available time without affecting another activity.',
        'no_dining_inventory' => 'We have no suitable restaurant for dinner here yet, so none is suggested.',
        'over_budget' => 'No suitable restaurant fits what is left of your daily budget, so none is suggested.',
    ];

    /** @return list<string> */
    public static function statedGoals(Journey $journey): array
    {
        $goals = [];
        foreach ((array) $journey->mission_goals as $goal) {
            if (is_array($goal) && isset($goal['goal']) && (float) ($goal['weight'] ?? 0) >= self::STATED_WEIGHT) {
                $goals[] = (string) $goal['goal'];
            }
        }

        return array_values(array_unique($goals));
    }

    /**
     * @return list<array{goal: string, status: 'met'|'partially_met'|'unmet'|'unverified', evidence: array<string, mixed>, message: string}>
     */
    public function assess(Itinerary $itinerary): array
    {
        $itinerary->loadMissing(['days.items.experience.categories', 'days.items.experience.place', 'trip.journey.destination']);
        $journey = $itinerary->trip->journey;
        $destination = $journey->destination;
        $timezone = $destination->timezone ?? 'UTC';
        $stated = self::statedGoals($journey);
        $out = [];

        $stops = [];
        $placeholders = 0;
        foreach ($itinerary->days as $day) {
            foreach ($day->items as $item) {
                if (ScheduleEvaluator::isPlaceholder((string) $item->kind, $item->experience_id, $item->journey_anchor_id, $item->booking_id)) {
                    $placeholders += $item->title === 'Dinner' ? 1 : 0;

                    continue;
                }
                if ($item->kind === 'experience' && $item->experience !== null) {
                    $stops[] = [
                        'item' => $item,
                        'starts' => CarbonImmutable::parse($item->starts_at)->setTimezone($timezone),
                        'ends' => CarbonImmutable::parse($item->ends_at)->setTimezone($timezone),
                    ];
                }
            }
        }

        if (in_array('memorable_dining', $stated, true)) {
            $dinner = collect($stops)->first(fn (array $s) => self::isDining($s['item']->experience)
                && (int) $s['starts']->format('Hi') >= 1700);
            $out[] = $dinner === null
                ? $this->dinnerUnmet($itinerary, $placeholders)
                : $this->dinnerFound($dinner, in_array('romantic', $stated, true));
        }

        if (in_array('golden_hour', $stated, true)) {
            $match = null;
            $windowSeen = null;
            foreach ($stops as $s) {
                $sunset = $destination->sunsetOn($s['starts']);
                if ($sunset === null) {
                    continue;
                }
                $windowSeen = $sunset;
                $best = array_values(array_filter((array) $s['item']->experience->best_time_of_day, 'is_string'));
                $suits = array_intersect($best, ['golden_hour', 'evening']) !== [];
                if ($suits && $s['starts'] <= $sunset->addMinutes(15) && $s['ends'] >= $sunset->subMinutes(30)) {
                    $match = [$s, $sunset];
                    break;
                }
            }

            $out[] = match (true) {
                $match !== null => [
                    'goal' => 'golden_hour',
                    'status' => 'met',
                    'evidence' => [
                        'entry_id' => $match[0]['item']->id,
                        'title' => $match[0]['item']->title,
                        'sunset_local' => $match[1]->format('H:i'),
                        'starts_at' => $match[0]['starts']->toIso8601String(),
                    ],
                    'message' => sprintf('%s is timed for sunset (about %s local time).', $match[0]['item']->title, $match[1]->format('H:i')),
                ],
                $windowSeen === null && $stops !== [] => [
                    'goal' => 'golden_hour',
                    'status' => 'unverified',
                    'evidence' => [],
                    'message' => 'Sunset time could not be worked out for this place, so a sunset view is not promised.',
                ],
                default => [
                    'goal' => 'golden_hour',
                    'status' => 'unmet',
                    'evidence' => $windowSeen === null ? [] : ['sunset_local' => $windowSeen->format('H:i')],
                    'message' => 'No sunset viewpoint is timed for sunset in this plan.',
                ],
            };
        }

        $budget = $this->budgetAssessment($itinerary, $journey);
        if ($budget !== null) {
            $out[] = $budget;
        }

        $ages = $this->childAgeAssessment($stops, $journey);
        if ($ages !== null) {
            $out[] = $ages;
        }

        return $out;
    }

    /** @param array{item: mixed, starts: CarbonImmutable, ends: CarbonImmutable} $dinner */
    private function dinnerFound(array $dinner, bool $romantic): array
    {
        $item = $dinner['item'];
        $evidence = [
            'entry_id' => $item->id,
            'title' => $item->title,
            'starts_at' => $dinner['starts']->toIso8601String(),
        ];

        /* Hours unknown: a name is offered, an open table is not promised. */
        if ($item->experience->place !== null && $item->experience->place->opening_hours === null) {
            return [
                'goal' => 'memorable_dining',
                'status' => 'unverified',
                'evidence' => $evidence + ['opening_hours' => 'unknown'],
                'message' => sprintf('%s is suggested for dinner, but its opening hours are not known. It is not booked; check before you go.', $item->title),
            ];
        }

        if ($romantic && (int) $item->experience->romance_score < self::ROMANTIC_EVIDENCE) {
            return [
                'goal' => 'memorable_dining',
                'status' => 'partially_met',
                'evidence' => $evidence + ['romantic_evidence' => false],
                'message' => sprintf('%s is suggested for dinner, but nothing we know marks it as romantic. It is not booked; check availability.', $item->title),
            ];
        }

        return [
            'goal' => 'memorable_dining',
            'status' => 'met',
            'evidence' => $evidence,
            'message' => sprintf('%s is suggested for dinner. It is not booked; check availability.', $item->title),
        ];
    }

    private function dinnerUnmet(Itinerary $itinerary, int $placeholders): array
    {
        $reasons = [];
        foreach ((array) ($itinerary->diagnostics['days'] ?? []) as $day) {
            $reason = $day['dinner']['reason'] ?? null;
            if (is_string($reason) && isset(self::DINNER_UNMET[$reason])) {
                $reasons[] = $reason;
            }
        }
        $reason = $reasons[0] ?? null;

        $message = $reason !== null ? self::DINNER_UNMET[$reason] : 'No named dinner venue is in the plan yet.';
        if ($placeholders > 0) {
            $message .= ' The dinner time is held free, but it is not a restaurant suggestion.';
        }

        return [
            'goal' => 'memorable_dining',
            'status' => 'unmet',
            'evidence' => array_filter(['dinner_blocks' => $placeholders, 'reason' => $reason], fn ($v) => $v !== null),
            'message' => $message,
        ];
    }

    /**
     * With child ages given, a stop is suitable only if the venue states an
     * age limit the youngest child meets. Venues that state none are named
     * as unknown rather than assumed suitable. The ages themselves are not
     * repeated in the evidence.
     *
     * @param  list<array{item: ItineraryItem, starts: CarbonImmutable, ends: CarbonImmutable}>  $stops
     */
    private function childAgeAssessment(array $stops, Journey $journey): ?array
    {
        $youngest = $journey->youngestChildAge();
        if ($youngest === null || $stops === []) {
            return null;
        }

        $unknown = [];
        $tooYoung = [];
        foreach ($stops as $s) {
            $minimum = $s['item']->experience->child_min_age;
            if ($minimum === null) {
                $unknown[] = $s['item']->title;
            } elseif ((int) $minimum > $youngest) {
                $tooYoung[] = $s['item']->title;
            }
        }
        $unknown = array_values(array_unique($unknown));

        return match (true) {
            $tooYoung !== [] => [
                'goal' => 'child_age_suitability',
                'status' => 'unmet',
                'evidence' => ['age_restricted' => array_values(array_unique($tooYoung))],
                'message' => sprintf('%s states a minimum age your youngest child does not meet.', implode(', ', array_unique($tooYoung))),
            ],
            $unknown !== [] => [
                'goal' => 'child_age_suitability',
                'status' => 'unverified',
                'evidence' => ['no_stated_age_limit' => $unknown],
                'message' => sprintf('%s %s not state an age limit, so check %s your children before you go.', implode(', ', $unknown), count($unknown) === 1 ? 'does' : 'do', count($unknown) === 1 ? 'it suits' : 'they suit'),
            ],
            default => [
                'goal' => 'child_age_suitability',
                'status' => 'met',
                'evidence' => [],
                'message' => 'Every stop states an age limit your children meet.',
            ],
        };
    }

    /**
     * Whether each day stays within the stated daily budget, from prices we
     * actually know. An unknown price makes the day unverified, never free.
     */
    private function budgetAssessment(Itinerary $itinerary, Journey $journey): ?array
    {
        $base = DailyBudget::forJourney($journey);
        if (! $base->isLimited()) {
            return null;
        }

        $over = [];
        $unverified = [];
        foreach ($itinerary->days as $day) {
            $spent = 0;
            foreach ($day->items as $item) {
                if ($item->kind !== 'experience' || $item->experience === null) {
                    continue;
                }
                $cost = $base->costOf($item->experience);
                if ($cost->status === PriceStatus::Known) {
                    $spent += (int) $cost->minor;
                } elseif (! $cost->isCountable()) {
                    $unverified[] = $day->date->toDateString();
                }
            }
            if ($spent > (int) $base->limitMinor) {
                $over[] = $day->date->toDateString();
            }
        }

        $evidence = ['limit_minor' => $base->limitMinor, 'currency' => $base->currency];

        return match (true) {
            $over !== [] => ['goal' => 'daily_budget', 'status' => 'unmet', 'evidence' => $evidence + ['over_on' => array_values(array_unique($over))],
                'message' => 'Known prices on some days add up to more than your daily budget.'],
            $unverified !== [] => ['goal' => 'daily_budget', 'status' => 'unverified', 'evidence' => $evidence + ['unknown_prices_on' => array_values(array_unique($unverified))],
                'message' => 'Some visits have no known price, so we cannot confirm every day is within your budget.'],
            default => ['goal' => 'daily_budget', 'status' => 'met', 'evidence' => $evidence,
                'message' => 'Every day is within your daily budget at the prices we know.'],
        };
    }
}
