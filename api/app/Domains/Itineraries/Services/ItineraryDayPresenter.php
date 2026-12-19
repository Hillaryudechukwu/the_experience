<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use App\Domains\Trips\Models\ItineraryDay;
use Illuminate\Support\Collection;

/**
 * One read model for a planned day.
 *
 * Generation writes a count sentence onto the day. Later edits change the
 * rows and leave that sentence behind, so Plan can show "4 stops" beside
 * "3 experiences planned". Counts come from the visible items. Known
 * count-only templates are regenerated from those items. Free-day and
 * other narrative text stay as written.
 */
class ItineraryDayPresenter
{
    /**
     * @return array{
     *   summary: string|null,
     *   stop_count: int,
     *   experience_count: int,
     *   anchor_count: int,
     *   count_label: string|null
     * }
     */
    public function present(ItineraryDay $day): array
    {
        $items = $day->items;
        $stopCount = $items->count();
        $experienceCount = $items->where('kind', 'experience')->count();
        $anchorCount = $items->where('kind', 'anchor')->count();

        return [
            'summary' => $this->summary($day->summary, $stopCount, $experienceCount, $anchorCount),
            'stop_count' => $stopCount,
            'experience_count' => $experienceCount,
            'anchor_count' => $anchorCount,
            'count_label' => $this->countLabel($stopCount, $experienceCount),
        ];
    }

    public function countLabel(int $stopCount, int $experienceCount): ?string
    {
        if ($stopCount === 0) {
            return null;
        }

        if ($experienceCount === $stopCount || $experienceCount === 0) {
            return $stopCount === 1 ? '1 stop' : $stopCount.' stops';
        }

        $stops = $stopCount === 1 ? '1 stop' : $stopCount.' stops';
        $experiences = $experienceCount === 1 ? '1 experience' : $experienceCount.' experiences';

        return $stops.' including '.$experiences;
    }

    public function generatedSummary(int $experienceCount, int $anchorCount, array $diagnostics = [], ?int $stopCount = null): string
    {
        $planned = sprintf('%d experience%s planned', $experienceCount, $experienceCount === 1 ? '' : 's');
        $stops = $stopCount ?? ($experienceCount + $anchorCount);

        return match (true) {
            $experienceCount === 0 && $anchorCount > 0 => 'Built around your fixed commitments',
            $experienceCount === 0 && ($diagnostics['pool_size'] ?? 1) === 0 => 'A free day: everything we would suggest is already earlier in your plan',
            $experienceCount === 0 => 'A free day: nothing else fits around your commitments',
            /* Meals add stops without changing the commitment sentence. */
            $anchorCount > 0 => sprintf(
                '%s around %d fixed commitment%s',
                $planned,
                $anchorCount,
                $anchorCount === 1 ? '' : 's',
            ),
            $stops > $experienceCount => sprintf('%s among %d stops', $planned, $stops),
            default => $planned,
        };
    }

    private function summary(?string $persisted, int $stopCount, int $experienceCount, int $anchorCount): ?string
    {
        if ($this->isCountTemplate($persisted)) {
            return $this->generatedSummary($experienceCount, $anchorCount, [], $stopCount);
        }

        /* Meals can sit on a free day. Keep the stored narrative until an
           experience is actually added. */
        if ($this->isFreeDayNarrative($persisted)) {
            return $experienceCount === 0
                ? $persisted
                : $this->generatedSummary($experienceCount, $anchorCount, [], $stopCount);
        }

        if ($persisted === null || $persisted === '') {
            return $stopCount === 0 ? $persisted : $this->generatedSummary($experienceCount, $anchorCount, [], $stopCount);
        }

        return $persisted;
    }

    public function isCountTemplate(?string $summary): bool
    {
        if ($summary === null || $summary === '') {
            return false;
        }

        return (bool) preg_match(
            '/^\d+ experiences? planned(?: around \d+ fixed commitments?| among \d+ stops)?$/',
            $summary,
        );
    }

    public function isFreeDayNarrative(?string $summary): bool
    {
        if ($summary === null || $summary === '') {
            return false;
        }

        return str_starts_with($summary, 'A free day:')
            || $summary === 'Built around your fixed commitments';
    }

    /**
     * @param  Collection<int, mixed>  $items
     */
    public function visibleExperienceCount(Collection $items): int
    {
        return $items->where('kind', 'experience')->count();
    }
}
