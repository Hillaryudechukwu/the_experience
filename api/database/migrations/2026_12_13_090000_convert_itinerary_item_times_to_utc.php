<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Itinerary items used to be saved with the city's clock time in a column
 * that keeps no offset, so they read back as UTC and showed shifted by the
 * city's offset. New saves are converted to UTC first; this moves the rows
 * already saved to match. Items copied from a fixed commitment (journey
 * anchors) were saved from UTC values all along and are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->shift(toUtc: true);
    }

    public function down(): void
    {
        $this->shift(toUtc: false);
    }

    private function shift(bool $toUtc): void
    {
        DB::table('itinerary_items as i')
            ->join('itinerary_days as d', 'd.id', '=', 'i.itinerary_day_id')
            ->join('itineraries as it', 'it.id', '=', 'd.itinerary_id')
            ->join('trips as t', 't.id', '=', 'it.trip_id')
            ->join('journeys as j', 'j.id', '=', 't.journey_id')
            ->join('destinations as ds', 'ds.id', '=', 'j.destination_id')
            ->whereNull('i.journey_anchor_id')
            ->select('i.id', 'i.starts_at', 'i.ends_at', 'ds.timezone')
            ->orderBy('i.id')
            ->chunk(500, function ($rows) use ($toUtc) {
                foreach ($rows as $row) {
                    $timezone = $row->timezone ?: 'UTC';

                    DB::table('itinerary_items')->where('id', $row->id)->update([
                        'starts_at' => $this->convert((string) $row->starts_at, $timezone, $toUtc),
                        'ends_at' => $this->convert((string) $row->ends_at, $timezone, $toUtc),
                    ]);
                }
            });
    }

    /** The clock time as stored, read as the city's time (up), or the reverse (down). */
    private function convert(string $stored, string $timezone, bool $toUtc): CarbonImmutable
    {
        $saved = CarbonImmutable::parse($stored)->utc();

        return $toUtc
            ? CarbonImmutable::parse($saved->format('Y-m-d H:i:s'), $timezone)->utc()
            : CarbonImmutable::parse($saved->setTimezone($timezone)->format('Y-m-d H:i:s'), 'UTC');
    }
};
