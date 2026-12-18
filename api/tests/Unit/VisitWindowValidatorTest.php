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

    public function test_inbound_travel_blocks_an_early_arrival_and_accepts_the_exact_minute(): void
    {
        $hours = new OpeningHours(['fri' => [['09:00', '18:00']]]);
        $previousEnd = CarbonImmutable::parse('2026-12-25 14:00', 'Asia/Bangkok');

        $early = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-25 14:15', 'Asia/Bangkok'),
            60,
            [
                'previous_end' => $previousEnd,
                'travel_before_minutes' => 45,
                'inbound_buffer_minutes' => 0,
            ],
        );

        $this->assertFalse($early['ok']);
        $this->assertSame('unreachable_previous', $early['code']);
        $this->assertSame(30, $early['issues'][0]['shortfall_minutes']);

        $exact = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-25 14:45', 'Asia/Bangkok'),
            60,
            [
                'previous_end' => $previousEnd,
                'travel_before_minutes' => 45,
                'inbound_buffer_minutes' => 0,
            ],
        );

        $this->assertTrue($exact['ok'], $exact['message']);
    }

    public function test_outbound_buffer_rejects_1529_and_allows_1530(): void
    {
        $hours = new OpeningHours(['fri' => [['09:00', '18:00']]]);
        $options = [
            'travel_after_minutes' => 20,
            'outbound_buffer_minutes' => 10,
            'next_commitment_at' => CarbonImmutable::parse('2026-12-25 15:29', 'Asia/Bangkok'),
        ];

        $tooLate = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-25 14:00', 'Asia/Bangkok'),
            60,
            $options,
        );
        $this->assertFalse($tooLate['ok']);
        $this->assertSame('unreachable_next', $tooLate['code']);

        $options['next_commitment_at'] = CarbonImmutable::parse('2026-12-25 15:30', 'Asia/Bangkok');
        $ok = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-25 14:00', 'Asia/Bangkok'),
            60,
            $options,
        );
        $this->assertTrue($ok['ok'], $ok['message']);
    }

    public function test_unknown_hours_do_not_hide_a_travel_error(): void
    {
        $result = $this->validator->validate(
            new OpeningHours(null),
            CarbonImmutable::parse('2026-12-25 14:15', 'Asia/Bangkok'),
            60,
            [
                'previous_end' => CarbonImmutable::parse('2026-12-25 14:00', 'Asia/Bangkok'),
                'travel_before_minutes' => 45,
            ],
        );

        $codes = array_column($result['issues'], 'code');
        $this->assertContains('hours_unconfirmed', $codes);
        $this->assertContains('unreachable_previous', $codes);
        $this->assertSame('blocked', $result['decision']);
    }

    public function test_unavailable_travel_is_distinct_from_unknown_travel(): void
    {
        $result = $this->validator->validate(
            new OpeningHours(['fri' => [['09:00', '18:00']]]),
            CarbonImmutable::parse('2026-12-25 14:45', 'Asia/Bangkok'),
            60,
            [
                'previous_end' => CarbonImmutable::parse('2026-12-25 14:00', 'Asia/Bangkok'),
                'travel_before_unavailable' => true,
            ],
        );

        $this->assertSame('travel_unavailable', $result['code']);
        $this->assertSame('warning', $result['severity']);
        $this->assertNotSame('travel_unconfirmed', $result['code']);
    }

    public function test_a_sixty_one_minute_visit_overruns_a_one_hour_window(): void
    {
        $hours = new OpeningHours(['fri' => [['08:00', '10:00']]]);

        $ok = $this->validator->validate($hours, CarbonImmutable::parse('2026-12-25 09:00', 'Asia/Bangkok'), 60);
        $over = $this->validator->validate($hours, CarbonImmutable::parse('2026-12-25 09:00', 'Asia/Bangkok'), 61);

        $this->assertTrue($ok['ok']);
        $this->assertFalse($over['ok']);
        $this->assertSame('visit_overruns_close', $over['code']);
    }

    public function test_a_visit_cannot_span_a_lunch_closure(): void
    {
        $hours = new OpeningHours(['fri' => [['08:00', '12:00'], ['13:00', '18:00']]]);

        $result = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-25 11:30', 'Asia/Bangkok'),
            90,
        );

        $this->assertFalse($result['ok']);
        $this->assertContains($result['code'], ['visit_overruns_close', 'split_interval']);
    }

    public function test_inclusive_last_admission_accepts_the_boundary_minute(): void
    {
        $hours = new OpeningHours(['fri' => [['09:00', '17:00']]]);

        $result = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-25 16:00', 'Asia/Bangkok'),
            30,
            [
                'last_admission_minutes_before_close' => 60,
                'last_admission_inclusive' => true,
            ],
        );

        $this->assertTrue($result['ok'], $result['message']);
    }

    public function test_overnight_spillover_accepts_0030_for_sixty_minutes(): void
    {
        $hours = new OpeningHours(['fri' => [['18:00', '02:00']]]);

        $result = $this->validator->validate(
            $hours,
            CarbonImmutable::parse('2026-12-26 00:30', 'Asia/Bangkok'),
            60,
        );

        $this->assertTrue($result['ok'], $result['message']);
    }
}
