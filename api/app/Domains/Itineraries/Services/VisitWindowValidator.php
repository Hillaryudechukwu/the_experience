<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use App\Domains\Places\Services\OpeningHours;
use App\Domains\Shared\ValueObjects\TimeWindow;
use Carbon\CarbonImmutable;

/**
 * Deterministic check that a planned visit fits a single open interval and
 * remains reachable from its neighbours.
 *
 * Hard constraints are evaluated independently of unknown opening hours.
 * Acknowledging unconfirmed hours never clears a travel or overlap error.
 */
final readonly class VisitWindowValidator
{
    /**
     * @param  array{
     *   last_admission_minutes_before_close?: int|null,
     *   travel_before_minutes?: int|null,
     *   travel_after_minutes?: int|null,
     *   inbound_buffer_minutes?: int|null,
     *   outbound_buffer_minutes?: int|null,
     *   previous_end?: CarbonImmutable|null,
     *   next_commitment_at?: CarbonImmutable|null,
     *   travel_before_unknown?: bool,
     *   travel_after_unknown?: bool,
     *   travel_before_unavailable?: bool,
     *   travel_after_unavailable?: bool,
     *   neighbours?: list<TimeWindow>,
     *   last_admission_inclusive?: bool
     * }  $options
     * @return array{
     *   ok: bool,
     *   code: string,
     *   message: string,
     *   severity: 'error'|'warning'|'info',
     *   evidence: array<string, mixed>,
     *   acknowledge_required: bool,
     *   decision: 'ok'|'warning'|'blocked',
     *   issues: list<array<string, mixed>>
     * }
     */
    public function validate(
        OpeningHours $hours,
        CarbonImmutable $startsAt,
        int $durationMinutes,
        array $options = [],
    ): array {
        $timezone = $startsAt->getTimezone()->getName();
        $localDate = $startsAt->toDateString();
        $endsAt = $startsAt->addMinutes(max(1, $durationMinutes));
        $visit = new TimeWindow($startsAt, $endsAt);

        $evidence = [
            'local_date' => $localDate,
            'timezone' => $timezone,
            'starts_at' => $startsAt->toIso8601String(),
            'ends_at' => $endsAt->toIso8601String(),
            'duration_minutes' => $durationMinutes,
            'hours_known' => $hours->isKnown(),
        ];

        $issues = [];

        $this->collectHoursIssues($hours, $startsAt, $endsAt, $visit, $durationMinutes, $options, $evidence, $issues);
        $this->collectTravelIssues($startsAt, $endsAt, $options, $evidence, $issues);
        $this->collectOverlapIssues($visit, $options, $issues);

        return $this->summarise($issues, $evidence);
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $evidence
     * @param  list<array<string, mixed>>  $issues
     */
    private function collectHoursIssues(
        OpeningHours $hours,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
        TimeWindow $visit,
        int $durationMinutes,
        array $options,
        array &$evidence,
        array &$issues,
    ): void {
        if (! $hours->isKnown()) {
            $issues[] = $this->issue(
                'hours_unconfirmed',
                'warning',
                'Opening hours unconfirmed for this date. You can still plan tentatively.',
                true,
            );

            return;
        }

        $dayStart = $startsAt->startOfDay();
        $spill = array_values(array_filter(
            $hours->windowsOn($dayStart->subDay()),
            fn (TimeWindow $window) => $window->end > $dayStart,
        ));
        $windows = [...$spill, ...$hours->windowsOn($dayStart)];

        $evidence['open_intervals'] = array_map(
            fn (TimeWindow $window) => [
                'open' => $window->start->format('H:i'),
                'close' => $window->end->format('H:i'),
            ],
            $windows,
        );

        if ($windows === []) {
            $issues[] = $this->issue('closed', 'error', 'This place is closed on '.$startsAt->toDateString().'.', false);

            return;
        }

        $containing = null;
        foreach ($windows as $window) {
            if ($startsAt >= $window->start && $startsAt < $window->end) {
                $containing = $window;
                break;
            }
        }

        if ($containing === null) {
            $issues[] = $this->issue(
                'outside_hours',
                'error',
                sprintf('This place is not open at %s on %s.', $startsAt->format('H:i'), $startsAt->toDateString()),
                false,
            );

            return;
        }

        $lastAdmissionLead = isset($options['last_admission_minutes_before_close'])
            ? max(0, (int) $options['last_admission_minutes_before_close'])
            : 0;
        $inclusive = (bool) ($options['last_admission_inclusive'] ?? false);
        $lastAdmission = $containing->end->subMinutes($lastAdmissionLead);
        $evidence['closes_at'] = $containing->end->toIso8601String();
        $evidence['last_admission_at'] = $lastAdmission->toIso8601String();

        $tooLate = $inclusive ? $startsAt > $lastAdmission : $startsAt >= $lastAdmission;
        if ($lastAdmissionLead > 0 && $tooLate) {
            $issues[] = $this->issue(
                'after_last_admission',
                'error',
                sprintf(
                    'Last admission is %s; a visit starting at %s is too late.',
                    $lastAdmission->format('H:i'),
                    $startsAt->format('H:i'),
                ),
                false,
            );
        }

        if ($endsAt > $containing->end) {
            $issues[] = $this->issue(
                'visit_overruns_close',
                'error',
                sprintf(
                    'A %d-minute visit from %s would run past closing at %s.',
                    $durationMinutes,
                    $startsAt->format('H:i'),
                    $containing->end->format('H:i'),
                ),
                false,
            );
        }

        if (! $containing->contains($visit) && $endsAt <= $containing->end) {
            $issues[] = $this->issue(
                'split_interval',
                'error',
                'The visit must fit inside a single opening period.',
                false,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $evidence
     * @param  list<array<string, mixed>>  $issues
     */
    private function collectTravelIssues(
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
        array $options,
        array &$evidence,
        array &$issues,
    ): void {
        $previousEnd = $options['previous_end'] ?? null;
        $travelBeforeUnknown = (bool) ($options['travel_before_unknown'] ?? false);
        $travelAfterUnknown = (bool) ($options['travel_after_unknown'] ?? false);
        $travelBeforeUnavailable = (bool) ($options['travel_before_unavailable'] ?? false);
        $travelAfterUnavailable = (bool) ($options['travel_after_unavailable'] ?? false);
        $travelBefore = array_key_exists('travel_before_minutes', $options) && $options['travel_before_minutes'] !== null
            ? max(0, (int) $options['travel_before_minutes'])
            : null;
        $travelAfter = array_key_exists('travel_after_minutes', $options) && $options['travel_after_minutes'] !== null
            ? max(0, (int) $options['travel_after_minutes'])
            : null;
        $inboundBuffer = max(0, (int) ($options['inbound_buffer_minutes'] ?? 0));
        $outboundBuffer = max(0, (int) ($options['outbound_buffer_minutes'] ?? 0));

        if ($previousEnd instanceof CarbonImmutable) {
            $evidence['previous_end'] = $previousEnd->toIso8601String();

            if ($travelBeforeUnavailable) {
                $issues[] = $this->issue(
                    'travel_unavailable',
                    'warning',
                    'Travel time from the previous stop could not be checked.',
                    true,
                    ['direction' => 'inbound'],
                );
            } elseif ($travelBeforeUnknown || $travelBefore === null) {
                $issues[] = $this->issue(
                    'travel_unconfirmed',
                    'warning',
                    'Travel time from the previous stop is unknown.',
                    true,
                    ['direction' => 'inbound'],
                );
            } else {
                $earliest = $previousEnd->addMinutes($travelBefore + $inboundBuffer);
                $evidence['earliest_arrival'] = $earliest->toIso8601String();
                $evidence['travel_before_minutes'] = $travelBefore;
                $evidence['inbound_buffer_minutes'] = $inboundBuffer;

                if ($startsAt < $earliest) {
                    $shortfall = (int) $startsAt->diffInMinutes($earliest);
                    $issues[] = $this->issue(
                        'unreachable_previous',
                        'error',
                        sprintf(
                            'You cannot arrive before %s. This start is %d minutes too early.',
                            $earliest->format('H:i'),
                            $shortfall,
                        ),
                        false,
                        ['shortfall_minutes' => $shortfall, 'direction' => 'inbound'],
                    );
                }
            }
        }

        $nextCommitment = $options['next_commitment_at'] ?? null;
        if ($nextCommitment instanceof CarbonImmutable) {
            $evidence['next_commitment_at'] = $nextCommitment->toIso8601String();

            if ($travelAfterUnavailable) {
                $issues[] = $this->issue(
                    'travel_unavailable',
                    'warning',
                    'Travel time to the next stop could not be checked.',
                    true,
                    ['direction' => 'outbound'],
                );
            } elseif ($travelAfterUnknown || $travelAfter === null) {
                $issues[] = $this->issue(
                    'travel_unconfirmed',
                    'warning',
                    'Travel time to the next stop is unknown.',
                    true,
                    ['direction' => 'outbound'],
                );
            } else {
                $latestFinish = $nextCommitment->subMinutes($travelAfter + $outboundBuffer);
                $evidence['latest_finish'] = $latestFinish->toIso8601String();
                $evidence['travel_after_minutes'] = $travelAfter;
                $evidence['outbound_buffer_minutes'] = $outboundBuffer;
                $evidence['leave_by'] = $endsAt->addMinutes($travelAfter)->toIso8601String();

                if ($endsAt > $latestFinish) {
                    $shortfall = (int) $latestFinish->diffInMinutes($endsAt);
                    $issues[] = $this->issue(
                        'unreachable_next',
                        'error',
                        sprintf(
                            'There is not enough time to finish and reach your next commitment by %s.',
                            $nextCommitment->format('H:i'),
                        ),
                        false,
                        ['shortfall_minutes' => $shortfall, 'direction' => 'outbound'],
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  list<array<string, mixed>>  $issues
     */
    private function collectOverlapIssues(TimeWindow $visit, array $options, array &$issues): void
    {
        foreach ($options['neighbours'] ?? [] as $neighbour) {
            if ($neighbour instanceof TimeWindow && $visit->overlaps($neighbour)) {
                $issues[] = $this->issue(
                    'overlaps_stop',
                    'error',
                    'This visit overlaps another stop already on the plan.',
                    false,
                );

                return;
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $issues
     * @param  array<string, mixed>  $evidence
     * @return array{ok: bool, code: string, message: string, severity: 'error'|'warning'|'info', evidence: array<string, mixed>, acknowledge_required: bool, decision: 'ok'|'warning'|'blocked', issues: list<array<string, mixed>>}
     */
    private function summarise(array $issues, array $evidence): array
    {
        $errors = array_values(array_filter($issues, fn (array $issue) => $issue['severity'] === 'error'));
        $warnings = array_values(array_filter($issues, fn (array $issue) => $issue['severity'] === 'warning'));

        if ($errors !== []) {
            $primary = $errors[0];

            return [
                'ok' => false,
                'code' => $primary['code'],
                'message' => $primary['message'],
                'severity' => 'error',
                'evidence' => $evidence,
                'acknowledge_required' => $warnings !== [],
                'decision' => 'blocked',
                'issues' => $issues,
            ];
        }

        if ($warnings !== []) {
            $primary = $warnings[0];

            return [
                'ok' => false,
                'code' => $primary['code'],
                'message' => $primary['message'],
                'severity' => 'warning',
                'evidence' => $evidence,
                'acknowledge_required' => true,
                'decision' => 'warning',
                'issues' => $issues,
            ];
        }

        return [
            'ok' => true,
            'code' => 'ok',
            'message' => 'This visit fits the opening hours.',
            'severity' => 'info',
            'evidence' => $evidence,
            'acknowledge_required' => false,
            'decision' => 'ok',
            'issues' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function issue(string $code, string $severity, string $message, bool $acknowledgeable, array $extra = []): array
    {
        return array_merge([
            'code' => $code,
            'severity' => $severity,
            'message' => $message,
            'acknowledgeable' => $acknowledgeable,
        ], $extra);
    }
}
