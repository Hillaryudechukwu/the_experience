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

    public function test_a_named_museum_is_a_place_not_a_culture_filter(): void
    {
        $intent = app(IntentParser::class)->parse('Museum Siam', CarbonImmutable::parse('2026-12-18 09:00', 'Asia/Bangkok'));

        $this->assertSame('museum siam', $intent['filters']['query']);
        $this->assertArrayNotHasKey('categories', $intent['filters']);
    }

    public function test_a_local_script_query_is_kept_as_a_place_name(): void
    {
        $intent = app(IntentParser::class)->parse('พิพิธภัณฑ์', CarbonImmutable::parse('2026-12-18 09:00', 'Asia/Bangkok'));

        $this->assertSame('พิพิธภัณฑ์', $intent['filters']['query']);
        $this->assertArrayNotHasKey('categories', $intent['filters']);
    }

    public function test_a_short_local_script_query_is_kept_as_a_place_name(): void
    {
        $intent = app(IntentParser::class)->parse('วัด', CarbonImmutable::parse('2026-12-18 09:00', 'Asia/Bangkok'));

        $this->assertSame('วัด', $intent['filters']['query']);
        $this->assertArrayNotHasKey('categories', $intent['filters']);
    }

    public function test_a_hungry_mood_is_not_echoed_as_something_hungry(): void
    {
        $intent = app(IntentParser::class)->parse("I'm hungry", CarbonImmutable::parse('2026-12-13 11:20', 'Europe/Lisbon'));

        $this->assertContains('somewhere to eat', $intent['echo']);
        $this->assertNotContains('something hungry', $intent['echo']);
    }

    public function test_somewhere_to_eat_stays_a_food_request(): void
    {
        $intent = app(IntentParser::class)->parse('somewhere to eat', CarbonImmutable::parse('2026-12-18 09:00', 'Europe/London'));

        $this->assertContains('food_experience', $intent['filters']['categories']);
        $this->assertSame('hungry', $intent['mood']);
        $this->assertArrayNotHasKey('query', $intent['filters']);
    }
}
