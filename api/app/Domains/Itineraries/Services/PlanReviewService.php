<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use App\Domains\Experiences\Models\Experience;
use App\Domains\Places\Services\OpeningHours;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\ItineraryItem;
use Carbon\CarbonImmutable;

/**
 * Deterministic plan advice: validates the latest saved itinerary and returns
 * structured issues. Never invents hours or suppresses conflicts.
 */
final readonly class PlanReviewService
{
    public function __construct(private VisitWindowValidator $visits) {}

    /**
     * @return array{
     *   checked_at: string,
     *   coverage: 'complete'|'partial',
     *   issues: list<array<string, mixed>>,
     *   summary: string,
     *   all_clear: bool
     * }
     */
    public function review(Itinerary $itinerary): array
    {
        $itinerary->loadMissing([
            'days.items',
            'trip.journey.destination',
            'trip.journey.anchors',
        ]);

        $timezone = $itinerary->trip->journey->destination->timezone ?? 'UTC';
        $issues = [];
        $checked = 0;
        $incomplete = false;

        $experienceIds = $itinerary->days
            ->flatMap->items
            ->where('kind', 'experience')
            ->pluck('experience_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $experiences = Experience::query()
            ->with('place')
            ->whereIn('id', $experienceIds)
            ->get()
            ->keyBy(fn (Experience $experience) => strtolower((string) $experience->id));

        $byExperience = [];

        foreach ($itinerary->days as $day) {
            $items = $day->items->sortBy('starts_at')->values();

            foreach ($items as $index => $item) {
                /** @var ItineraryItem $item */
                if ($item->kind !== 'experience' || $item->experience_id === null) {
                    continue;
                }

                $checked++;
                $experience = $experiences[strtolower((string) $item->experience_id)] ?? null;
                $starts = CarbonImmutable::parse($item->starts_at)->setTimezone($timezone);
                $ends = CarbonImmutable::parse($item->ends_at)->setTimezone($timezone);
                $duration = max(1, (int) $starts->diffInMinutes($ends));

                $byExperience[strtolower((string) $item->experience_id)][] = [
                    'entry_id' => $item->id,
                    'date' => $day->date->toDateString(),
                    'starts_at' => $starts->toIso8601String(),
                    'title' => $item->title,
                ];

                $next = $items->slice($index + 1)->first();
                $nextCommitment = $next
                    ? CarbonImmutable::parse($next->starts_at)->setTimezone($timezone)
                    : null;

                $hours = new OpeningHours($experience?->place?->opening_hours);
                $result = $this->visits->validate($hours, $starts, $duration, [
                    'next_commitment_at' => $nextCommitment,
                    'travel_after_minutes' => max(0, (int) ($next?->travel_minutes_from_previous ?? 0)),
                ]);

                /* Unknown hours are a gap in what could be checked, not a
                   conflict: they mark the review partial and are not issues. */
                if ($result['code'] === 'hours_unconfirmed') {
                    $incomplete = true;

                    continue;
                }

                if (! $result['ok']) {
                    $issues[] = [
                        'entry_id' => $item->id,
                        'experience_id' => $item->experience_id,
                        'title' => $item->title,
                        'date' => $day->date->toDateString(),
                        'reason' => $result['code'],
                        'severity' => $result['severity'],
                        'message' => $result['message'],
                        'evidence' => $result['evidence'],
                        'acknowledge_required' => $result['acknowledge_required'],
                        'alternatives' => [],
                    ];
                }
            }
        }

        foreach ($byExperience as $visits) {
            if (count($visits) < 2) {
                continue;
            }

            $issues[] = [
                'entry_id' => $visits[0]['entry_id'],
                'experience_id' => null,
                'title' => $visits[0]['title'],
                'date' => $visits[0]['date'],
                'reason' => 'repeat_visit',
                'severity' => 'warning',
                'message' => sprintf(
                    '%s appears %d times on this trip. Confirm whether the repeats are intentional.',
                    $visits[0]['title'],
                    count($visits),
                ),
                'evidence' => ['visits' => $visits],
                'acknowledge_required' => true,
                'alternatives' => [
                    ['action' => 'keep_repeats', 'label' => 'Keep all visits'],
                    ['action' => 'move_existing', 'label' => 'Move one visit'],
                ],
            ];
        }

        $allClear = $issues === [] && ! $incomplete;
        $coverage = $incomplete ? 'partial' : 'complete';

        $summary = match (true) {
            $allClear => 'No conflicts found on the latest saved plan.',
            $issues === [] && $incomplete => 'Checked with incomplete opening-hours coverage. Some stops could not be verified.',
            default => sprintf('%d issue%s found on the latest saved plan.', count($issues), count($issues) === 1 ? '' : 's'),
        };

        return [
            'checked_at' => CarbonImmutable::now($timezone)->toIso8601String(),
            'coverage' => $coverage,
            'issues' => $issues,
            'summary' => $summary,
            'all_clear' => $allClear,
            'entries_checked' => $checked,
        ];
    }
}
