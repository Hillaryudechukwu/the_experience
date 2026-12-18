<?php

declare(strict_types=1);

namespace App\Domains\Places\Actions;

use App\Domains\Places\Contracts\PlaceHoursSource;
use App\Domains\Places\Models\Place;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Refresh stored opening hours. A failed lookup never rewrites the last
 * verified timestamp, so a stale fact stays labelled with its real age.
 */
final readonly class RefreshPlaceHours
{
    public function __construct(private PlaceHoursSource $source) {}

    /**
     * @return array{
     *   ok: bool,
     *   code: string,
     *   message: string,
     *   known: bool,
     *   schedule: array<string, mixed>|null,
     *   verified_at: string|null
     * }
     */
    public function handle(Place $place): array
    {
        $previousVerified = $place->opening_hours_verified_at?->toIso8601String();
        $previousHours = $place->opening_hours;

        try {
            $hours = $this->source->fetch($place);
        } catch (Throwable) {
            return [
                'ok' => false,
                'code' => 'hours_unavailable',
                'message' => 'Opening hours could not be refreshed. The last checked time is unchanged.',
                'known' => is_array($previousHours) && $previousHours !== [],
                'schedule' => is_array($previousHours) ? $previousHours : null,
                'verified_at' => $previousVerified,
            ];
        }

        if ($hours === null || $hours === []) {
            return [
                'ok' => false,
                'code' => 'hours_unconfirmed',
                'message' => 'The supplier did not return opening hours. The last checked time is unchanged.',
                'known' => is_array($previousHours) && $previousHours !== [],
                'schedule' => is_array($previousHours) ? $previousHours : null,
                'verified_at' => $previousVerified,
            ];
        }

        $now = CarbonImmutable::now();
        $place->update([
            'opening_hours' => $hours,
            'opening_hours_source' => $this->source->key(),
            'opening_hours_verified_at' => $now,
        ]);

        return [
            'ok' => true,
            'code' => 'ok',
            'message' => 'Opening hours were refreshed.',
            'known' => true,
            'schedule' => $hours,
            'verified_at' => $now->toIso8601String(),
        ];
    }
}
