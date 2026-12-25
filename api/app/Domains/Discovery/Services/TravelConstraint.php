<?php

declare(strict_types=1);

namespace App\Domains\Discovery\Services;

use App\Domains\Recommendations\DTO\ExperienceCandidate;
use App\Domains\Recommendations\DTO\ScoringContext;

/**
 * "Within 20 minutes" as a hard eligibility rule, applied to the whole
 * candidate pool before anything is ranked or cut to the result limit.
 *
 * Applied only from a real origin (a precise or approximate location the
 * traveller shared). The city centre is not where they are standing, so a
 * city-only or missing origin leaves results unfiltered and says so. Only
 * modes the routing layer actually models (walk, transit) are honoured; a
 * driving limit is reported as not applied rather than quietly answered
 * with walking times. A candidate whose travel time is unknown is never
 * claimed to be within the limit. If no travel time could be worked out for
 * any mapped place, routing is treated as unavailable and the limit is not
 * applied, with that reason, instead of returning a false empty answer.
 */
final readonly class TravelConstraint
{
    private const KNOWN_ORIGINS = ['precise', 'approximate'];

    private const SUPPORTED_MODES = ['walk', 'transit'];

    private function __construct(
        public int $maxMinutes,
        public ?string $mode,
        public string $origin,
    ) {}

    public static function fromInput(array $input, ScoringContext $context): ?self
    {
        $minutes = isset($input['max_travel_minutes']) ? (int) $input['max_travel_minutes'] : 0;
        if ($minutes <= 0) {
            return null;
        }

        $mode = isset($input['travel_mode']) && is_string($input['travel_mode']) ? $input['travel_mode'] : null;

        return new self($minutes, $mode, $context->location === null ? 'none' : $context->locationPrecision);
    }

    /** Why results are not limited, in the traveller's words. */
    public static function notAppliedNotice(string $reason, int $minutes): string
    {
        return match ($reason) {
            'mode_unsupported' => sprintf('We can only estimate walking and public transport times, so these are not limited to a %d-minute drive.', $minutes),
            'routing_unavailable' => sprintf('Travel times are not available right now, so these are not limited to %d minutes away.', $minutes),
            default => sprintf('We do not know where you are starting from, so these are not limited to %d minutes away. Share your location to apply it.', $minutes),
        };
    }

    /**
     * @param  list<ExperienceCandidate>  $candidates
     * @return array{0: list<ExperienceCandidate>, 1: array<string, mixed>}
     */
    public function apply(array $candidates): array
    {
        $report = ['max_minutes' => $this->maxMinutes, 'mode' => $this->mode, 'origin' => $this->origin, 'considered' => count($candidates)];

        if (! in_array($this->origin, self::KNOWN_ORIGINS, true)) {
            return [$candidates, $report + ['applied' => false, 'reason' => 'origin_unknown']];
        }

        if ($this->mode !== null && ! in_array($this->mode, self::SUPPORTED_MODES, true)) {
            return [$candidates, $report + ['applied' => false, 'reason' => 'mode_unsupported']];
        }

        $mapped = array_filter($candidates, fn (ExperienceCandidate $c) => $c->point !== null);
        $timed = array_filter($mapped, fn (ExperienceCandidate $c) => $c->travel !== null);
        if ($mapped !== [] && $timed === []) {
            return [$candidates, $report + ['applied' => false, 'reason' => 'routing_unavailable']];
        }

        $eligible = [];
        $unknown = 0;
        $over = 0;
        foreach ($candidates as $candidate) {
            $travel = $candidate->travel;
            if ($travel === null) {
                $unknown++;

                continue;
            }
            if ($travel->minutes > $this->maxMinutes || ($this->mode === 'walk' && $travel->mode !== 'walk')) {
                $over++;

                continue;
            }
            $eligible[] = $candidate;
        }

        return [$eligible, $report + [
            'applied' => true,
            'estimate' => true,
            'eligible' => count($eligible),
            'excluded_over_limit' => $over,
            'excluded_unknown_travel' => $unknown,
        ]];
    }
}
