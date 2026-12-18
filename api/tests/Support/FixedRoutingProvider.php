<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domains\ExternalSources\Contracts\RoutingProvider;
use App\Domains\ExternalSources\DTO\TravelEstimate;
use App\Domains\Shared\ValueObjects\GeoPoint;

final class FixedRoutingProvider implements RoutingProvider
{
    public function __construct(
        public int $minutes = 45,
        public ?int $reverseMinutes = null,
        public bool $fail = false,
    ) {}

    public function key(): string
    {
        return 'fixed';
    }

    public function attribution(): string
    {
        return 'test';
    }

    public function estimate(GeoPoint $from, GeoPoint $to, string $walkingTolerance = 'medium'): TravelEstimate
    {
        if ($this->fail) {
            throw new \RuntimeException('router unavailable');
        }

        $minutes = $this->minutes;
        if ($this->reverseMinutes !== null && $from->lat > $to->lat) {
            $minutes = $this->reverseMinutes;
        }

        return new TravelEstimate($minutes, $minutes * 80, 'walk', 'estimate', 'test');
    }
}
