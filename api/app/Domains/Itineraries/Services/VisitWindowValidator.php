<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use App\Domains\Places\Services\OpeningHours;
use App\Domains\Shared\ValueObjects\TimeWindow;
use Carbon\CarbonImmutable;

/**
 * Deterministic check that a planned visit fits a single open interval.
 *
 * Used by manual add/update, plan review and recommendations. Never infers
 * future hours from "open now" — only dated exceptions and weekly intervals.
 */
final readonly class VisitWindowValidator
{
    /**
     * @param  array{last_admission_minutes_before_close?: int|null, travel_before_minutes?: int|null, travel_after_minutes?: int|null, next_commitment_at?: CarbonImmutable|null}  $options
     * @return array{
     *   ok: bool,
     *   code: string,
     *   message: string,
     *   severity: 'error'|'warning'|'info',
     *   evidence: array<string, mixed>,
     *   acknowledge_required: bool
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

        if (! $hours->isKnown()) {
            return $this->result(
                ok: false,
                code: 'hours_unconfirmed',
                message: 'Opening hours unconfirmed for this date. You can still plan tentatively.',
                severity: 'warning',
                evidence: $evidence,
                acknowledgeRequired: true,
            );
        }

        $dayStart = $startsAt->startOfDay();
        /* The previous evening's opening can run past midnight into this
           date (a night market open 18:00–02:00), whether or not this date
           has openings of its own. */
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
            return $this->result(
                ok: false,
                code: 'closed',
                message: 'This place is closed on '.$localDate.'.',
                severity: 'error',
                evidence: $evidence,
            );
        }

        $containing = null;
        foreach ($windows as $window) {
            if ($startsAt >= $window->start && $startsAt < $window->end) {
                $containing = $window;
                break;
            }
        }

        if ($containing === null) {
            return $this->result(
                ok: false,
                code: 'outside_hours',
                message: sprintf(
                    'This place is not open at %s on %s.',
                    $startsAt->format('H:i'),
                    $localDate,
                ),
                severity: 'error',
                evidence: $evidence,
            );
        }

        $lastAdmissionLead = isset($options['last_admission_minutes_before_close'])
            ? max(0, (int) $options['last_admission_minutes_before_close'])
            : 0;
        $lastAdmission = $containing->end->subMinutes($lastAdmissionLead);
        $evidence['closes_at'] = $containing->end->toIso8601String();
        $evidence['last_admission_at'] = $lastAdmission->toIso8601String();

        if ($lastAdmissionLead > 0 && $startsAt >= $lastAdmission) {
            return $this->result(
                ok: false,
                code: 'after_last_admission',
                message: sprintf(
                    'Last admission is %s; a visit starting at %s is too late.',
                    $lastAdmission->format('H:i'),
                    $startsAt->format('H:i'),
                ),
                severity: 'error',
                evidence: $evidence,
            );
        }

        if ($endsAt > $containing->end) {
            return $this->result(
                ok: false,
                code: 'visit_overruns_close',
                message: sprintf(
                    'A %d-minute visit from %s would run past closing at %s.',
                    $durationMinutes,
                    $startsAt->format('H:i'),
                    $containing->end->format('H:i'),
                ),
                severity: 'error',
                evidence: $evidence,
            );
        }

        $travelBefore = max(0, (int) ($options['travel_before_minutes'] ?? 0));
        $travelAfter = max(0, (int) ($options['travel_after_minutes'] ?? 0));
        $nextCommitment = $options['next_commitment_at'] ?? null;

        if ($nextCommitment instanceof CarbonImmutable) {
            $leaveBy = $endsAt->addMinutes($travelAfter);
            $evidence['next_commitment_at'] = $nextCommitment->toIso8601String();
            $evidence['leave_by'] = $leaveBy->toIso8601String();

            if ($leaveBy > $nextCommitment) {
                return $this->result(
                    ok: false,
                    code: 'unreachable_next',
                    message: sprintf(
                        'There is not enough time to finish and reach your next commitment by %s.',
                        $nextCommitment->format('H:i'),
                    ),
                    severity: 'error',
                    evidence: $evidence,
                );
            }
        }

        if ($travelBefore > 0) {
            $evidence['travel_before_minutes'] = $travelBefore;
        }

        /* Full visit fits one open interval. */
        if (! $containing->contains($visit)) {
            return $this->result(
                ok: false,
                code: 'split_interval',
                message: 'The visit must fit inside a single opening period.',
                severity: 'error',
                evidence: $evidence,
            );
        }

        return $this->result(
            ok: true,
            code: 'ok',
            message: 'This visit fits the opening hours.',
            severity: 'info',
            evidence: $evidence,
        );
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @return array{ok: bool, code: string, message: string, severity: 'error'|'warning'|'info', evidence: array<string, mixed>, acknowledge_required: bool}
     */
    private function result(
        bool $ok,
        string $code,
        string $message,
        string $severity,
        array $evidence,
        bool $acknowledgeRequired = false,
    ): array {
        return [
            'ok' => $ok,
            'code' => $code,
            'message' => $message,
            'severity' => $severity,
            'evidence' => $evidence,
            'acknowledge_required' => $acknowledgeRequired,
        ];
    }
}
