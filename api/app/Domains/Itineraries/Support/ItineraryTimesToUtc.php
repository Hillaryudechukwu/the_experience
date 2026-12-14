<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Support;

use App\Domains\Notifications\Models\NotificationOutbox;
use App\Domains\Notifications\Services\NotificationEnqueuer;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\ItineraryItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Finishes the move of itinerary times to UTC once the new release is live.
 * The migration converted the rows that existed when it ran; this converts
 * any the old release saved during the switchover (they are not marked as
 * UTC), and corrects queued date-night reminders worked out from shifted
 * times. Each item is marked once converted, so running it again changes
 * nothing that is already right.
 *
 * Left alone, as in the migration: items copied from a fixed commitment and
 * places added by hand.
 */
final class ItineraryTimesToUtc
{
    public function __construct(private readonly NotificationEnqueuer $notifications) {}

    /** @return array{items: int, reminders: int} */
    public function run(): array
    {
        return ['items' => $this->convertItems(), 'reminders' => $this->correctReminders()];
    }

    private function convertItems(): int
    {
        $converted = 0;

        DB::table('itinerary_items as i')
            ->leftJoin('itinerary_days as d', 'd.id', '=', 'i.itinerary_day_id')
            ->leftJoin('itineraries as it', 'it.id', '=', 'd.itinerary_id')
            ->leftJoin('trips as t', 't.id', '=', 'it.trip_id')
            ->leftJoin('journeys as j', 'j.id', '=', 't.journey_id')
            ->leftJoin('destinations as ds', 'ds.id', '=', 'j.destination_id')
            ->where('i.times_in_utc', false)
            ->select('i.id', 'i.starts_at', 'i.ends_at', 'i.journey_anchor_id', 'i.reason', 'ds.timezone')
            ->chunkById(500, function ($rows) use (&$converted) {
                foreach ($rows as $row) {
                    $changes = ['times_in_utc' => true];

                    if ($row->journey_anchor_id === null && $row->reason !== 'You added this') {
                        $timezone = $row->timezone ?: 'UTC';
                        $changes['starts_at'] = $this->fromClockTime((string) $row->starts_at, $timezone);
                        $changes['ends_at'] = $this->fromClockTime((string) $row->ends_at, $timezone);
                        $converted++;
                    }

                    DB::table('itinerary_items')->where('id', $row->id)->update($changes);
                }
            }, 'i.id', 'id');

        return $converted;
    }

    /** A queued reminder is stale when the evening it quotes no longer starts when its stops do. */
    private function correctReminders(): int
    {
        $corrected = 0;

        NotificationOutbox::query()
            ->where('kind', 'date_night_reminder')
            ->where('status', 'scheduled')
            ->each(function (NotificationOutbox $row) use (&$corrected) {
                $first = ItineraryItem::query()->whereIn('id', $row->payload['item_ids'] ?? [])->orderBy('starts_at')->first();
                $quoted = $row->payload['starts_at'] ?? null;
                if ($first === null || ($quoted !== null && CarbonImmutable::parse($quoted)->equalTo($first->starts_at))) {
                    return;
                }

                $itinerary = Itinerary::with('trip.journey.destination')->find($row->payload['itinerary_id'] ?? null);
                $timezone = $itinerary?->trip?->journey?->destination?->timezone ?: 'UTC';

                $this->notifications->rescheduleDateNightReminder($row, $timezone);
                $corrected++;
            });

        return $corrected;
    }

    /** The stored clock time, read as the city's time, as a UTC instant. */
    private function fromClockTime(string $stored, string $timezone): CarbonImmutable
    {
        $clock = CarbonImmutable::parse($stored)->utc()->format('Y-m-d H:i:s');

        return CarbonImmutable::parse($clock, $timezone)->utc();
    }
}
