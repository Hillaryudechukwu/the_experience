<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use App\Domains\Experiences\Models\Experience;
use App\Domains\Journeys\Models\Journey;
use App\Domains\Trips\Models\Itinerary;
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

    public static function isDining(Experience $experience): bool
    {
        return ($experience->interest_affinity['food'] ?? 0) >= 70
            || $experience->relationLoaded('categories') && $experience->categories->contains(fn ($c) => in_array($c->key, ['food_experience', 'restaurant', 'dining'], true));
    }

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
     * @return list<array{goal: string, status: 'met'|'unmet'|'unverified', evidence: array<string, mixed>, message: string}>
     */
    public function assess(Itinerary $itinerary): array
    {
        $itinerary->loadMissing(['days.items.experience.categories', 'trip.journey.destination']);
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
                ? [
                    'goal' => 'memorable_dining',
                    'status' => 'unmet',
                    'evidence' => ['dinner_blocks' => $placeholders],
                    'message' => $placeholders > 0
                        ? 'No named dinner venue is in the plan yet. The dinner time is held free, but it is not a restaurant suggestion.'
                        : 'No named dinner venue is in the plan yet.',
                ]
                : [
                    'goal' => 'memorable_dining',
                    'status' => 'met',
                    'evidence' => [
                        'entry_id' => $dinner['item']->id,
                        'title' => $dinner['item']->title,
                        'starts_at' => $dinner['starts']->toIso8601String(),
                    ],
                    'message' => sprintf('%s is suggested for dinner. It is not booked; check availability.', $dinner['item']->title),
                ];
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

        return $out;
    }
}
