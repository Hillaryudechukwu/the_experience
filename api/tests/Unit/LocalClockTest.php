<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domains\Itineraries\Services\LocalClock;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LocalClockTest extends TestCase
{
    public function test_a_london_spring_gap_is_refused(): void
    {
        $this->expectException(ValidationException::class);

        (new LocalClock)->parse('2026-03-29T01:30:00', 'Europe/London');
    }

    public function test_a_london_repeated_hour_needs_an_explicit_offset(): void
    {
        $clock = new LocalClock;

        try {
            $clock->parse('2026-10-25T01:30:00', 'Europe/London');
            $this->fail('The repeated hour should not be guessed.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('starts_at', $e->errors());
        }

        $bst = $clock->parse('2026-10-25T01:30:00', 'Europe/London', '+01:00');
        $gmt = $clock->parse('2026-10-25T01:30:00', 'Europe/London', '+00:00');

        $this->assertSame('+01:00', $bst->format('P'));
        $this->assertSame('+00:00', $gmt->format('P'));
        $this->assertNotSame($bst->utc()->toIso8601String(), $gmt->utc()->toIso8601String());
    }
}
