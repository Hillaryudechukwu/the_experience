<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use App\Domains\Experiences\Models\Experience;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\ItineraryItem;
use Carbon\CarbonImmutable;

/**
 * Deterministic plan advice: validates the latest saved itinerary and returns
 * structured issues. Never invents hours or suppresses conflicts.
 */
class PlanReviewService
{
    public function __construct(private ScheduleEvaluator $schedule) {}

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
            'days.items.experience.place',
            'trip.journey.destination',
            'trip.journey.anchors.place',
        ]);

        $timezone = $itinerary->trip->journey->destination->timezone ?? 'UTC';
        $issues = [];
        $unverified = [];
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
        $acks = $itinerary->repeat_acknowledgements ?? [];

        foreach ($itinerary->days as $day) {
            $items = $day->items->sortBy('starts_at')->values();

            foreach ($items as $item) {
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

                if ($experience === null) {
                    $incomplete = true;
                    $unverified[] = [
                        'entry_id' => $item->id,
                        'title' => $item->title,
                        'reason' => 'experience_missing',
                    ];

                    continue;
                }

                $evaluated = $this->schedule->evaluate($itinerary, $experience, $starts, $duration, $item->id);
                $result = $evaluated['result'];

                $hasUnknownHours = collect($result['issues'])->contains(
                    fn (array $issue) => ($issue['code'] ?? '') === 'hours_unconfirmed',
                );

                /* Unknown hours stay a coverage gap even when a hard conflict
                   is also present. A definite issue does not restore all-clear. */
                if ($hasUnknownHours) {
                    $incomplete = true;
                    $unverified[] = [
                        'entry_id' => $item->id,
                        'title' => $item->title,
                        'date' => $day->date->toDateString(),
                        'reason' => 'hours_unconfirmed',
                    ];
                } elseif ($experience->place?->openingHoursFreshness()->isStale()) {
                    $incomplete = true;
                    $unverified[] = [
                        'entry_id' => $item->id,
                        'title' => $item->title,
                        'date' => $day->date->toDateString(),
                        'reason' => 'hours_stale',
                    ];
                }

                foreach ($result['issues'] as $issue) {
                    if (($issue['code'] ?? '') === 'hours_unconfirmed') {
                        continue;
                    }

                    $issues[] = [
                        'entry_id' => $item->id,
                        'experience_id' => $item->experience_id,
                        'title' => $item->title,
                        'date' => $day->date->toDateString(),
                        'reason' => $issue['code'],
                        'severity' => $issue['severity'],
                        'message' => $issue['message'],
                        'evidence' => $result['evidence'],
                        'acknowledge_required' => (bool) ($issue['acknowledgeable'] ?? false),
                        'alternatives' => [],
                    ];
                }
            }
        }

        foreach ($byExperience as $experienceId => $visits) {
            if (count($visits) < 2) {
                continue;
            }

            $acked = array_map('strval', $acks[$experienceId] ?? $acks[strtolower((string) $experienceId)] ?? []);
            $currentIds = array_map(fn (array $visit) => (string) $visit['entry_id'], $visits);
            $unapproved = array_values(array_diff($currentIds, $acked));

            if ($unapproved === [] && count($acked) >= count($currentIds)) {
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
                'evidence' => ['visits' => $visits, 'unapproved_entry_ids' => $unapproved],
                'acknowledge_required' => true,
                'alternatives' => [
                    ['action' => 'keep_repeats', 'label' => 'Keep all visits'],
                    ['action' => 'move_existing', 'label' => 'Move one visit'],
                ],
            ];
        }

        $allClear = $issues === [] && ! $incomplete;
        $coverage = $incomplete ? 'partial' : 'complete';

        $timingIssues = array_values(array_filter(
            $issues,
            fn (array $issue) => ($issue['reason'] ?? '') !== 'repeat_visit',
        ));
        $repeatIssues = array_values(array_filter(
            $issues,
            fn (array $issue) => ($issue['reason'] ?? '') === 'repeat_visit',
        ));
        $affected = [];
        foreach ($issues as $issue) {
            $affected[(string) $issue['entry_id']] = true;
            foreach ($issue['evidence']['visits'] ?? [] as $visit) {
                if (isset($visit['entry_id'])) {
                    $affected[(string) $visit['entry_id']] = true;
                }
            }
        }

        $summary = match (true) {
            $allClear => 'No conflicts found on the latest saved plan.',
            $issues === [] && $incomplete => 'Checked with incomplete opening-hours coverage. Some stops could not be verified.',
            default => $this->issueSummary(count($timingIssues), count($repeatIssues), $incomplete),
        };

        return [
            'checked_at' => CarbonImmutable::now($timezone)->toIso8601String(),
            'coverage' => $coverage,
            'issues' => $issues,
            'unverified' => $unverified,
            'summary' => $summary,
            'all_clear' => $allClear,
            'entries_checked' => $checked,
            'revision' => (int) ($itinerary->edit_revision ?? 0),
            'itinerary_id' => $itinerary->id,
            'timing_issue_count' => count($timingIssues),
            'repeat_issue_count' => count($repeatIssues),
            'affected_visit_count' => count($affected),
            'writes' => 0,
        ];
    }

    private function issueSummary(int $timing, int $repeats, bool $incomplete): string
    {
        $parts = [];
        if ($timing > 0) {
            $parts[] = sprintf('%d timing conflict%s', $timing, $timing === 1 ? '' : 's');
        }
        if ($repeats > 0) {
            $parts[] = sprintf('%d repeat%s to review', $repeats, $repeats === 1 ? '' : 's');
        }

        $text = $parts === []
            ? 'Issues found on the latest saved plan.'
            : implode(' and ', $parts);

        if ($incomplete && $parts !== []) {
            return $text.'. Some stops could not be verified.';
        }

        return $text;
    }

    /**
     * @param  list<string>  $entryIds
     */
    public function acknowledgeRepeats(Itinerary $itinerary, array $entryIds): Itinerary
    {
        $itinerary->loadMissing('days.items');
        $wanted = array_values(array_unique(array_map('strval', $entryIds)));
        $acks = $itinerary->repeat_acknowledgements ?? [];

        $byExperience = [];
        foreach ($itinerary->days as $day) {
            foreach ($day->items as $item) {
                if ($item->kind !== 'experience' || $item->experience_id === null) {
                    continue;
                }
                if (! in_array((string) $item->id, $wanted, true)) {
                    continue;
                }
                $byExperience[strtolower((string) $item->experience_id)][] = (string) $item->id;
            }
        }

        foreach ($byExperience as $experienceId => $ids) {
            $existing = array_map('strval', $acks[$experienceId] ?? []);
            $acks[$experienceId] = array_values(array_unique([...$existing, ...$ids]));
        }

        $itinerary->update(['repeat_acknowledgements' => $acks]);

        return $itinerary->fresh() ?? $itinerary;
    }
}
