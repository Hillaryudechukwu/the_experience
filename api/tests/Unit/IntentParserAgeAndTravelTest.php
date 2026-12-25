<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domains\AI\Services\IntentParser;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** ISSUE-13 / G20–G21: typed ages and travel limits. */
class IntentParserAgeAndTravelTest extends TestCase
{
    private function parse(string $q): array
    {
        return app(IntentParser::class)->parse($q, CarbonImmutable::parse('2026-12-24 17:49', 'Asia/Bangkok'));
    }

    public function test_g20_child_age_spelling_variants_are_family_intent(): void
    {
        foreach (['A good place for my 6-year-old', 'a good place for my six-year-old', 'something for my 6 year old', 'museum for kids aged 6', 'our son is six years old'] as $q) {
            $parsed = $this->parse($q);
            $this->assertContains('family', $parsed['filters']['categories'] ?? [], $q);
            $this->assertSame([6], $parsed['filters']['child_ages'] ?? null, $q);
            $this->assertArrayNotHasKey('query', $parsed['filters'], $q);
        }
    }

    public function test_g20_children_and_teenagers_are_family_without_inventing_an_age(): void
    {
        $this->assertSame(['family'], $this->parse('children')['filters']['categories']);
        $this->assertArrayNotHasKey('child_ages', $this->parse('children')['filters']);
        $teens = $this->parse('something for teenagers');
        $this->assertContains('family', $teens['filters']['categories']);
        $this->assertContains('for teenagers', $teens['echo']);
    }

    public function test_g20_a_six_year_old_building_is_not_a_child(): void
    {
        $parsed = $this->parse('a six-year-old building');
        $this->assertArrayNotHasKey('child_ages', $parsed['filters']);
        $this->assertNotContains('family', $parsed['filters']['categories'] ?? []);
    }

    public function test_g21_within_minutes_is_a_travel_limit_not_a_visit_window(): void
    {
        $parsed = $this->parse('History within 20 minutes');
        $this->assertSame(20, $parsed['filters']['max_travel_minutes']);
        $this->assertNull($parsed['window_minutes']);
        $this->assertSame(['culture'], $parsed['filters']['categories']);

        $walk = $this->parse('food a 15 minute walk from here');
        $this->assertSame(15, $walk['filters']['max_travel_minutes']);
        $this->assertSame('walk', $walk['filters']['travel_mode']);
    }

    public function test_visit_windows_with_plural_units_are_read(): void
    {
        $this->assertSame(45, $this->parse('I have 45 minutes')['window_minutes']);
        $this->assertSame(180, $this->parse('I have 3 hours')['window_minutes']);
        $this->assertArrayNotHasKey('query', $this->parse('I have 3 hours')['filters']);
    }

    public function test_g22_exact_names_and_romantic_tonight_are_unchanged(): void
    {
        $this->assertSame('museum siam', $this->parse('Museum Siam')['filters']['query']);
        $tonight = $this->parse('Something romantic tonight');
        $this->assertSame(['romantic'], $tonight['filters']['categories']);
        $this->assertTrue($tonight['filters']['tonight']);
    }
}
