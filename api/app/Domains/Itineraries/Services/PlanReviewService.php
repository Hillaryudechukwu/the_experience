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
        $legs = [];
        $placeholders = 0;
        $acks = $itinerary->repeat_acknowledgements ?? [];

        foreach ($itinerary->days as $day) {
            $items = $day->items->sortBy('starts_at')->values();

            foreach ($items as $item) {
                /** @var ItineraryItem $item */
                if (ScheduleEvaluator::isPlaceholder((string) $item->kind, $item->experience_id, $item->journey_anchor_id, $item->booking_id)) {
                    $placeholders++;
                }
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

                    /* One unknown leg between two stops is one fact. Report
                       it once, naming both ends, not once from each side. */
                    $leg = $issue['leg'] ?? null;
                    if (is_array($leg) && ($leg['from'] ?? null) !== null && ($leg['to'] ?? null) !== null) {
                        $legKey = implode('|', [$day->date->toDateString(), $leg['from'], $leg['to'], $issue['code']]);
                        if (isset($legs[$legKey])) {
                            $issues[$legs[$legKey]]['evidence']['leg_entry_ids'] = array_values(array_unique([
                                ...($issues[$legs[$legKey]]['evidence']['leg_entry_ids'] ?? []),
                                (string) $item->id,
                            ]));

                            continue;
                        }
                        $legs[$legKey] = count($issues);
                    }

                    $evidence = $result['evidence'];
                    if (is_array($leg)) {
                        $evidence['leg'] = $leg;
                        $evidence['leg_entry_ids'] = array_values(array_filter([
                            str_starts_with((string) ($leg['from'] ?? ''), 'anchor:') ? null : $leg['from'],
                            str_starts_with((string) ($leg['to'] ?? ''), 'anchor:') ? null : $leg['to'],
                        ]));
                    }

                    $issues[] = [
                        'entry_id' => $item->id,
                        'experience_id' => $item->experience_id,
                        'title' => $item->title,
                        'date' => $day->date->toDateString(),
                        'reason' => $issue['code'],
                        'severity' => $issue['severity'],
                        'category' => ReviewCategory::of((string) $issue['code'], (string) $issue['severity']),
                        'message' => $issue['message'],
                        'evidence' => $evidence,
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
                'category' => ReviewCategory::CHOICE_REQUIRED,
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

        $counts = array_fill_keys(ReviewCategory::ALL, 0);
        foreach ($issues as $issue) {
            $counts[$issue['category']] = ($counts[$issue['category']] ?? 0) + 1;
        }
        foreach ($unverified as $row) {
            if (in_array($row['reason'] ?? '', ['hours_unconfirmed', 'hours_stale'], true)) {
                $counts[ReviewCategory::HOURS_UNVERIFIED]++;
            }
        }
        $counts[ReviewCategory::FLEXIBLE_BLOCK] = $placeholders;

        /* Only confirmed failures are timing conflicts. An unknown route is
           uncertainty, reported as such; it is never counted as a conflict
           and it never produces an all-clear either. */
        $hard = $counts[ReviewCategory::HARD_CONFLICT];
        $repeats = $counts[ReviewCategory::CHOICE_REQUIRED];
        $affected = [];
        $affectedHard = [];
        foreach ($issues as $issue) {
            $ids = [(string) $issue['entry_id']];
            foreach ($issue['evidence']['visits'] ?? [] as $visit) {
                if (isset($visit['entry_id'])) {
                    $ids[] = (string) $visit['entry_id'];
                }
            }
            foreach ($issue['evidence']['leg_entry_ids'] ?? [] as $id) {
                $ids[] = (string) $id;
            }
            foreach ($ids as $id) {
                $affected[$id] = true;
                if ($issue['category'] === ReviewCategory::HARD_CONFLICT) {
                    $affectedHard[$id] = true;
                }
            }
        }

        $summary = match (true) {
            $allClear => 'No conflicts found on the latest saved plan.',
            $issues === [] && $incomplete => 'Checked with incomplete opening-hours coverage. Some stops could not be verified.',
            default => $this->issueSummary($counts, $incomplete),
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
            'timing_issue_count' => $hard,
            'repeat_issue_count' => $repeats,
            'affected_visit_count' => count($affected),
            'hard_conflict_count' => $hard,
            'warning_count' => count($issues) - $hard - $repeats,
            'conflicted_visit_count' => count($affectedHard),
            'category_counts' => $counts,
            /* What the traveller asked for, kept apart from timing safety. */
            'goals' => app(GoalFulfilment::class)->assess($itinerary),
            'writes' => 0,
        ];
    }

    /** @param array<string, int> $counts */
    private function issueSummary(array $counts, bool $incomplete): string
    {
        $timing = $counts[ReviewCategory::HARD_CONFLICT];
        $repeats = $counts[ReviewCategory::CHOICE_REQUIRED];
        $travel = $counts[ReviewCategory::TRAVEL_UNVERIFIED];
        $other = $counts[ReviewCategory::NEEDS_REVIEW];

        $parts = [];
        if ($timing > 0) {
            $parts[] = sprintf('%d timing conflict%s', $timing, $timing === 1 ? '' : 's');
        }
        if ($repeats > 0) {
            $parts[] = sprintf('%d repeat%s to review', $repeats, $repeats === 1 ? '' : 's');
        }

        $text = $parts === []
            ? 'No confirmed conflicts'
            : implode(' and ', $parts);

        $notes = [];
        if ($travel > 0) {
            $notes[] = sprintf('%d travel time%s could not be checked', $travel, $travel === 1 ? '' : 's');
        }
        if ($other > 0) {
            $notes[] = sprintf('%d other item%s need%s a look', $other, $other === 1 ? '' : 's', $other === 1 ? 's' : '');
        }
        if ($incomplete) {
            $notes[] = 'some stops could not be verified';
        }

        if ($notes === []) {
            return $parts === [] ? 'Issues found on the latest saved plan.' : $text;
        }

        return $text.'. '.ucfirst(implode('; ', $notes)).'.';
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
