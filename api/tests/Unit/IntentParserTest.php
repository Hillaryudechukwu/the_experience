<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domains\AI\Services\IntentParser;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class IntentParserTest extends TestCase
{
    public function test_something_romantic_tonight_is_tonight_and_not_right_now(): void
    {
        $intent = app(IntentParser::class)->parse(
            'Something romantic tonight',
            CarbonImmutable::parse('2026-12-13 11:20', 'Europe/Lisbon'),
        );

        $this->assertSame('romantic', $intent['mood']);
        $this->assertContains('something romantic', $intent['echo']);
        $this->assertContains('tonight', $intent['echo']);
        $this->assertTrue($intent['filters']['tonight']);
        $this->assertArrayNotHasKey('best_time', $intent['filters']);
    }

    public function test_tonight_does_not_drop_what_they_asked_for(): void
    {
        $intent = app(IntentParser::class)->parse('fado tonight', CarbonImmutable::parse('2026-12-13 11:20', 'Europe/Lisbon'));

        $this->assertSame('fado', $intent['filters']['query']);
        $this->assertTrue($intent['filters']['tonight']);
    }

    public function test_a_hungry_mood_is_not_echoed_as_something_hungry(): void
    {
        $intent = app(IntentParser::class)->parse("I'm hungry", CarbonImmutable::parse('2026-12-13 11:20', 'Europe/Lisbon'));

        $this->assertContains('somewhere to eat', $intent['echo']);
        $this->assertNotContains('something hungry', $intent['echo']);
    }
}
