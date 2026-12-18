<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domains\Itineraries\Services\VisitWindowValidator;
use App\Domains\Places\Services\OpeningHours;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class VisitWindowValidatorTest extends TestCase
{
    private VisitWindowValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new VisitWindowValidator;
    }

    public function test_friday_morning_hours_reject_a_1400_visit(): void
    {
        $hours = new OpeningHours([
            'fri' => [['08:00', '10:00']],
            'sat' => [['08:00', '18:00']],
        ]);

        $result = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-25 14:00', 'Asia/Bangkok'),
            60,
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('outside_hours', $result['code']);
    }

    public function test_saturday_schedule_can_accept_the_same_slot(): void
    {
        $hours = new OpeningHours([
            'fri' => [['08:00', '10:00']],
            'sat' => [['08:00', '18:00']],
        ]);

        $result = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-26 14:00', 'Asia/Bangkok'),
            60,
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('ok', $result['code']);
    }

    public function test_a_ninety_minute_visit_fails_even_when_admission_is_open(): void
    {
        $hours = new OpeningHours(['fri' => [['09:00', '10:00']]]);

        $result = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-25 09:00', 'Asia/Bangkok'),
            90,
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('visit_overruns_close', $result['code']);
    }

    public function test_exact_closing_boundary_is_accepted_when_visit_ends_at_close(): void
    {
        $hours = new OpeningHours(['fri' => [['09:00', '11:00']]]);

        $result = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-25 09:00', 'Asia/Bangkok'),
            120,
        );

        $this->assertTrue($result['ok']);
    }

    public function test_last_admission_blocks_a_late_start(): void
    {
        $hours = new OpeningHours(['fri' => [['09:00', '17:00']]]);

        $result = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-25 16:30', 'Asia/Bangkok'),
            30,
            ['last_admission_minutes_before_close' => 60],
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('after_last_admission', $result['code']);
    }

    public function test_holiday_exception_overrides_weekly_hours(): void
    {
        $hours = new OpeningHours([
            'fri' => [['09:00', '17:00']],
            'exceptions' => ['2026-12-25' => []],
        ]);

        $result = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-25 10:00', 'Asia/Bangkok'),
            60,
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('closed', $result['code']);
    }

    public function test_unknown_hours_require_acknowledgement(): void
    {
        $hours = new OpeningHours(null);

        $result = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-25 14:00', 'Asia/Bangkok'),
            60,
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('hours_unconfirmed', $result['code']);
        $this->assertTrue($result['acknowledge_required']);
    }

    public function test_overlapping_travel_to_the_next_commitment_is_refused(): void
    {
        $hours = new OpeningHours(['fri' => [['09:00', '18:00']]]);

        $result = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-25 14:00', 'Asia/Bangkok'),
            60,
            [
                'travel_after_minutes' => 45,
                'next_commitment_at' => CarbonImmutable::parse('2026-12-25 15:30', 'Asia/Bangkok'),
            ],
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('unreachable_next', $result['code']);
    }

    public function test_overnight_hours_accept_a_late_museum_style_entry(): void
    {
        $hours = new OpeningHours(['fri' => [['20:00', '02:00']]]);

        $result = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-25 22:00', 'Asia/Bangkok'),
            90,
        );

        $this->assertTrue($result['ok']);
    }

    public function test_after_midnight_visit_counts_the_previous_evening_even_when_today_opens_too(): void
    {
        $hours = new OpeningHours([
            'fri' => [['18:00', '02:00']],
            'sat' => [['18:00', '02:00']],
        ]);

        $result = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-26 01:00', 'Asia/Bangkok'),
            45,
        );

        $this->assertTrue($result['ok'], $result['message']);
    }

    public function test_a_day_with_no_hours_of_its_own_is_closed_after_the_spill_ends(): void
    {
        $hours = new OpeningHours(['fri' => [['09:00', '17:00']]]);

        $result = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-26 14:00', 'Asia/Bangkok'),
            60,
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('closed', $result['code']);
    }
}
