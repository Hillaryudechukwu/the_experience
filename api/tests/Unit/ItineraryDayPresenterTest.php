<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domains\Itineraries\Services\ItineraryDayPresenter;
use PHPUnit\Framework\TestCase;

class ItineraryDayPresenterTest extends TestCase
{
    public function test_count_templates_are_recognised_without_touching_place_names(): void
    {
        $presenter = new ItineraryDayPresenter;

        $this->assertTrue($presenter->isCountTemplate('3 experiences planned'));
        $this->assertTrue($presenter->isCountTemplate('1 experience planned'));
        $this->assertTrue($presenter->isCountTemplate('3 experiences planned around 1 fixed commitment'));
        $this->assertTrue($presenter->isCountTemplate('3 experiences planned among 5 stops'));
        $this->assertFalse($presenter->isCountTemplate('Visit Museum 3 at dusk'));
        $this->assertFalse($presenter->isCountTemplate('Added by you'));
        $this->assertTrue($presenter->isFreeDayNarrative('A free day: nothing else fits around your commitments'));
    }

    public function test_mixed_days_use_explicit_wording(): void
    {
        $presenter = new ItineraryDayPresenter;

        $this->assertSame('4 stops', $presenter->countLabel(4, 4));
        $this->assertSame('1 stop', $presenter->countLabel(1, 1));
        $this->assertSame('4 stops including 3 experiences', $presenter->countLabel(4, 3));
        $this->assertNull($presenter->countLabel(0, 0));
        $this->assertSame(
            '3 experiences planned among 5 stops',
            $presenter->generatedSummary(3, 0, [], 5),
        );
        $this->assertSame('2 stops', $presenter->countLabel(2, 0));
        $this->assertSame(
            '1 experience planned around 1 fixed commitment',
            $presenter->generatedSummary(1, 1, [], 3),
        );
    }
}
