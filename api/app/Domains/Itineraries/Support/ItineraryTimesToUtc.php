<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Support;

use App\Domains\Notifications\Models\NotificationOutbox;
use App\Domains\Notifications\Services\NotificationEnqueuer;
use App\Domains\Trips\Models\Itinerary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Itinerary items used to be saved with the city's clock time in a column
 * that keeps no offset, so they read back as UTC, shifted by the city's
 * offset. Itineraries saved since the fix carry a marker; this converts
 * every itinerary without one and then marks it, so running it again (after
 * a deploy, to catch plans the old code saved meanwhile) changes nothing twice.
 *
 * Left alone: items copied from a fixed commitment (saved from UTC values all
 * along) and places added by hand (a time sent without an offset was read as
 * UTC, which was the intended instant).
 */
final class ItineraryTimesToUtc
{
    public const MARKER = 'times_in_utc';

    public function __construct(private readonly NotificationEnqueuer $notifications) {}

    /** @return int itineraries converted */
    public function run(): int
    {
        $converted = 0;

        Itinerary::query()
            ->whereNull('diagnostics->'.self::MARKER)
            ->with('trip.journey.destination')
            ->chunkById(200, function ($itineraries) use (&$converted) {
                foreach ($itineraries as $itinerary) {
                    $this->convert($itinerary);
                    $converted++;
                }
            });

        return $converted;
    }

    private function convert(Itinerary $itinerary): void
    {
        $timezone = $itinerary->trip?->journey?->destination?->timezone ?: 'UTC';

        DB::transaction(function () use ($itinerary, $timezone) {
            $items = DB::table('itinerary_items')
                ->whereIn('itinerary_day_id', $itinerary->days()->select('id'))
                ->whereNull('journey_anchor_id')
                ->where(fn ($q) => $q->whereNull('reason')->orWhere('reason', '!=', 'You added this'))
                ->get(['id', 'starts_at', 'ends_at']);

            foreach ($items as $item) {
                DB::table('itinerary_items')->where('id', $item->id)->update([
                    'starts_at' => $this->fromClockTime((string) $item->starts_at, $timezone),
                    'ends_at' => $this->fromClockTime((string) $item->ends_at, $timezone),
                ]);
            }

            $itinerary->update(['diagnostics' => array_merge($itinerary->diagnostics ?? [], [self::MARKER => true])]);

            NotificationOutbox::query()
                ->where('kind', 'date_night_reminder')
                ->where('status', 'scheduled')
                ->where('payload->itinerary_id', $itinerary->id)
                ->get()
                ->each(fn (NotificationOutbox $row) => $this->notifications->rescheduleDateNightReminder($row, $timezone));
        });
    }

    /** The stored clock time, read as the city's time, as a UTC instant. */
    private function fromClockTime(string $stored, string $timezone): CarbonImmutable
    {
        $clock = CarbonImmutable::parse($stored)->utc()->format('Y-m-d H:i:s');

        return CarbonImmutable::parse($clock, $timezone)->utc();
    }
}
