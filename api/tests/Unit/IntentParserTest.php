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
        $this->assertSame('evening', $intent['filters']['best_time']);
    }
}
