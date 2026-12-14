<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domains\Places\Services\OpeningHours;
use App\Domains\Shared\ValueObjects\TimeWindow;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class OpeningHoursTest extends TestCase
{
    public function test_unknown_hours_are_never_reported_as_open(): void
    {
        $hours = new OpeningHours(null);

        $this->assertFalse($hours->isKnown());
        $this->assertNull($hours->isOpenAt(CarbonImmutable::parse('2026-09-18 12:00')));
        $this->assertNull($hours->usableMinutes(new TimeWindow(
            CarbonImmutable::parse('2026-09-18 12:00'),
            CarbonImmutable::parse('2026-09-18 14:00'),
        )));
    }

    public function test_a_closed_day_is_respected(): void
    {
        $hours = new OpeningHours(['mon' => [], 'fri' => [['09:00', '17:00']]]);

        $this->assertFalse($hours->isOpenAt(CarbonImmutable::parse('2026-09-21 12:00')));  // Monday
        $this->assertTrue($hours->isOpenAt(CarbonImmutable::parse('2026-09-18 12:00')));   // Friday
    }

    public function test_a_date_exception_overrides_the_weekly_pattern(): void
    {
        $hours = new OpeningHours([
            'fri' => [['09:00', '17:00']],
            'exceptions' => ['2026-09-18' => []],
        ]);

        $this->assertFalse($hours->isOpenAt(CarbonImmutable::parse('2026-09-18 12:00')));
    }

    public function test_usable_minutes_are_the_overlap_with_the_travellers_window(): void
    {
        $hours = new OpeningHours(['fri' => [['09:00', '13:00']]]);

        $usable = $hours->usableMinutes(new TimeWindow(
            CarbonImmutable::parse('2026-09-18 12:00'),
            CarbonImmutable::parse('2026-09-18 16:00'),
        ));

        $this->assertSame(60, $usable);
    }

    public function test_around_the_clock_is_open_without_a_closing_time(): void
    {
        $hours = new OpeningHours(array_fill_keys(
            ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'],
            [['00:00', '23:59']],
        ));

        $at = CarbonImmutable::parse('2026-12-14 11:18', 'Europe/Lisbon');

        $this->assertTrue($hours->isAlwaysOpen());
        $this->assertTrue($hours->isOpenAt($at));
        $this->assertNull($hours->closesAt($at));
    }

    public function test_around_the_clock_is_open_in_the_last_minute_of_the_day(): void
    {
        $hours = new OpeningHours(array_fill_keys(
            ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'],
            [['00:00', '23:59']],
        ));

        $this->assertTrue($hours->isOpenAt(CarbonImmutable::parse('2026-12-14 23:59:30', 'Europe/Lisbon')));
    }

    public function test_a_dated_exception_still_closes_an_around_the_clock_place(): void
    {
        $schedule = array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], [['00:00', '23:59']]);
        $schedule['exceptions'] = ['2026-12-24' => [['00:00', '14:00']]];
        $hours = new OpeningHours($schedule);

        $at = CarbonImmutable::parse('2026-12-24 12:00', 'Europe/Lisbon');

        $this->assertFalse($hours->isAlwaysOpenOn($at));
        $this->assertSame('14:00', $hours->closesAt($at)?->format('H:i'));
        $this->assertFalse($hours->isOpenAt($at->setTime(15, 0)));
    }

    public function test_around_the_clock_closes_at_midnight_before_a_closed_day(): void
    {
        $schedule = array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], [['00:00', '23:59']]);
        $schedule['exceptions'] = ['2026-12-25' => []];
        $hours = new OpeningHours($schedule);

        $closes = $hours->closesAt(CarbonImmutable::parse('2026-12-24 23:00', 'Europe/Lisbon'));

        $this->assertSame('2026-12-25 00:00', $closes?->format('Y-m-d H:i'));
        $this->assertNull($hours->closesAt(CarbonImmutable::parse('2026-12-23 23:00', 'Europe/Lisbon')));
    }

    public function test_malformed_hours_are_not_always_open_and_do_not_throw(): void
    {
        $hours = new OpeningHours(array_fill_keys(
            ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'],
            ['00:00-23:59'],
        ));

        $this->assertFalse($hours->isAlwaysOpen());
    }

    public function test_a_normal_closing_time_is_not_treated_as_always_open(): void
    {
        $hours = new OpeningHours(['mon' => [['09:00', '18:00']]]);

        $this->assertFalse($hours->isAlwaysOpen());
    }

    public function test_hours_that_run_past_midnight_are_handled(): void
    {
        $hours = new OpeningHours(['fri' => [['20:00', '02:00']]]);

        $this->assertTrue($hours->isOpenAt(CarbonImmutable::parse('2026-09-18 23:30')));
        $this->assertTrue($hours->isOpenAt(CarbonImmutable::parse('2026-09-19 01:00')));
        $this->assertFalse($hours->isOpenAt(CarbonImmutable::parse('2026-09-19 03:00')));
    }
}
