<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Support;

/** A visit's cost for the whole party, in integer minor units. */
final readonly class PartyCost
{
    private function __construct(
        public PriceStatus $status,
        public ?int $minor,
        public ?string $currency,
    ) {}

    public static function free(string $currency): self
    {
        return new self(PriceStatus::Free, 0, $currency);
    }

    public static function known(int $minor, string $currency): self
    {
        return new self(PriceStatus::Known, $minor, $currency);
    }

    public static function unknown(): self
    {
        return new self(PriceStatus::Unknown, null, null);
    }

    public static function incomparable(int $minor, string $currency): self
    {
        return new self(PriceStatus::Incomparable, $minor, $currency);
    }

    public function isCountable(): bool
    {
        return $this->status === PriceStatus::Free || $this->status === PriceStatus::Known;
    }
}
