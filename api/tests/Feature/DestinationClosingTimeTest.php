<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Places\Services\OpeningHours;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

/**
 * ISSUE-12: a venue's closing time is its own wall clock, whatever zone the
 * device or the server is in, and "fits before close" is never guessed.
 * Synthetic: 2026-12-24T11:00Z is 18:00 in Bangkok.
 */
class DestinationClosingTimeTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    /** G10 — London device, UTC server, Bangkok venue: closes 18:00 Bangkok (11:00Z). */
    public function test_g10_detail_reports_the_venue_local_close(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00:00', 'UTC'));   // 17:00 Bangkok
        $bangkok = $this->destination(['name' => 'Bangkok', 'timezone' => 'Asia/Bangkok', 'lat' => 13.7563, 'lng' => 100.5018]);
        $venue = $this->experience($bangkok, ['title' => 'Temple', 'lat' => 13.7563, 'lng' => 100.5018, 'opening_hours' => $this->openAllWeek('08:00', '18:00')]);

        $hours = $this->getJson("/api/experiences/{$venue->id}")->assertOk()->json('data.dynamic.opening_hours');

        $this->assertTrue($hours['open_now']);
        $this->assertSame('Asia/Bangkok', $hours['timezone']);
        $this->assertSame('2026-12-24T18:00:00+07:00', $hours['closes_at']);
        $this->assertSame(CarbonImmutable::parse('2026-12-24 11:00:00', 'UTC')->getTimestamp(), CarbonImmutable::parse($hours['closes_at'])->getTimestamp());
    }

    /** G10 — the same venue reads the same while a London journey is active. */
    public function test_g10_active_journey_in_another_city_does_not_change_the_venue_clock(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-24 10:49:00', 'UTC'));   // 17:49 Bangkok, 10:49 London
        $bangkok = $this->destination(['name' => 'Bangkok', 'timezone' => 'Asia/Bangkok', 'lat' => 13.7563, 'lng' => 100.5018]);
        $venue = $this->experience($bangkok, ['title' => 'Temple', 'opening_hours' => $this->openAllWeek('08:00', '18:00')]);
        $london = $this->destination(['name' => 'London', 'timezone' => 'Europe/London']);

        $hours = $this->getJson("/api/experiences/{$venue->id}?destination_id={$london->id}")->assertOk()->json('data.dynamic.opening_hours');
        $this->assertTrue($hours['open_now']);
        $this->assertSame('2026-12-24T18:00:00+07:00', $hours['closes_at']);
    }

    /** G11 — 17:49 local, 16 min away, 75 min visit, closes 18:00: no feasible promise. */
    public function test_g11_open_but_not_enough_time_is_not_offered_as_feasible(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-24 10:49:00', 'UTC'));
        $bangkok = $this->destination(['name' => 'Bangkok', 'timezone' => 'Asia/Bangkok', 'lat' => 13.7563, 'lng' => 100.5018]);
        /* About 1 km away: the estimator answers ~16 minutes on foot. */
        $venue = $this->experience($bangkok, [
            'title' => 'Thonburi canal long-tail',
            'lat' => 13.7563 + 0.0082,
            'lng' => 100.5018,
            'expected_duration_minutes' => 75,
            'opening_hours' => $this->openAllWeek('08:00', '18:00'),
        ]);

        $data = $this->getJson("/api/experiences/{$venue->id}?lat=13.7563&lng=100.5018&destination_id={$bangkok->id}")->assertOk()->json('data');
        $this->assertTrue($data['dynamic']['opening_hours']['open_now']);
        $this->assertFalse($data['dynamic']['opening_hours']['fits_before_close']);
    }

    /** G12 — overnight close: still open after midnight, closing on the next local day. */
    public function test_g12_overnight_close_is_reported_on_the_next_day(): void
    {
        $hours = new OpeningHours($this->openAllWeek('18:00', '02:00'));
        $at = CarbonImmutable::parse('2026-12-25 01:00', 'Asia/Bangkok');

        $this->assertTrue($hours->isOpenAt($at));
        $this->assertSame('2026-12-25T02:00:00+07:00', $hours->closesAt($at)?->toIso8601String());
        $this->assertSame('2026-12-26T02:00:00+07:00', $hours->closesAt(CarbonImmutable::parse('2026-12-25 23:00', 'Asia/Bangkok'))?->toIso8601String());
    }

    /** G12 — no usable zone: no closing time is invented. */
    public function test_g12_unknown_zone_gives_no_closing_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00:00', 'UTC'));
        $nowhere = $this->destination(['name' => 'Nowhere', 'timezone' => 'Not/AZone']);
        $venue = $this->experience($nowhere, ['title' => 'Hall', 'opening_hours' => $this->openAllWeek('08:00', '18:00')]);
        $venue->place->update(['timezone' => '']);

        $hours = $this->getJson("/api/experiences/{$venue->id}")->assertOk()->json('data.dynamic.opening_hours');
        $this->assertNull($hours['timezone']);
        $this->assertNull($hours['closes_at']);
        $this->assertNull($hours['fits_before_close']);
    }
}
