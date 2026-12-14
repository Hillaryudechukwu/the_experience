<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Itinerary items used to be saved with the city's clock time in a column
 * that keeps no offset, so they read back as UTC, shifted by the city's
 * offset. Each item now says whether its times are UTC; rows saved from
 * here on are. This converts the rows already saved and marks them.
 *
 * Left alone, but marked: items copied from a fixed commitment (saved from
 * UTC values all along) and places added by hand (a time without an offset
 * was read as UTC, the instant meant).
 *
 * Self-contained on purpose, so it keeps doing the same thing whatever the
 * app code becomes. After the new release is live, run
 * `php artisan itineraries:times-to-utc`: it converts rows the old release
 * saved during the switchover and corrects queued date-night reminders.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('itinerary_items', function (Blueprint $table) {
            $table->boolean('times_in_utc')->default(false);
        });

        DB::table('itinerary_items as i')
            ->leftJoin('itinerary_days as d', 'd.id', '=', 'i.itinerary_day_id')
            ->leftJoin('itineraries as it', 'it.id', '=', 'd.itinerary_id')
            ->leftJoin('trips as t', 't.id', '=', 'it.trip_id')
            ->leftJoin('journeys as j', 'j.id', '=', 't.journey_id')
            ->leftJoin('destinations as ds', 'ds.id', '=', 'j.destination_id')
            ->where('i.times_in_utc', false)
            ->select('i.id', 'i.starts_at', 'i.ends_at', 'i.journey_anchor_id', 'i.reason', 'ds.timezone')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $changes = ['times_in_utc' => true];

                    if ($row->journey_anchor_id === null && $row->reason !== 'You added this') {
                        $timezone = $row->timezone ?: 'UTC';
                        $changes['starts_at'] = self::fromClockTime((string) $row->starts_at, $timezone);
                        $changes['ends_at'] = self::fromClockTime((string) $row->ends_at, $timezone);
                    }

                    DB::table('itinerary_items')->where('id', $row->id)->update($changes);
                }
            }, 'i.id', 'id');
    }

    /*
     * Only the column goes. Moving times back would also shift every item
     * saved correctly since this ran.
     */
    public function down(): void
    {
        Schema::table('itinerary_items', function (Blueprint $table) {
            $table->dropColumn('times_in_utc');
        });
    }

    /** The stored clock time, read as the city's time, as a UTC instant. */
    private static function fromClockTime(string $stored, string $timezone): CarbonImmutable
    {
        $clock = CarbonImmutable::parse($stored)->utc()->format('Y-m-d H:i:s');

        return CarbonImmutable::parse($clock, $timezone)->utc();
    }
};
