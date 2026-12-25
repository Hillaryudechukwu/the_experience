<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Support;

use App\Domains\Experiences\Models\Experience;
use App\Domains\Journeys\Models\Journey;

/**
 * What is left of the traveller's stated daily budget, for one planned day.
 *
 * Prices are per person (the catalogue's only price basis), so a party cost
 * is the price times the party. Everything is integer minor units in the
 * journey's currency. A day without a stated budget allows everything, as
 * before. With one, a known cost over what is left is never placed; free
 * costs nothing; an unknown or other-currency price is never counted as
 * free, never compared, and is reported as unverified instead.
 *
 * Immutable: spending returns a new budget.
 */
final readonly class DailyBudget
{
    /** @param list<string> $counted keys already spent, so nothing is deducted twice */
    private function __construct(
        public ?int $limitMinor,
        public ?int $remainingMinor,
        public string $currency,
        public int $partySize,
        private array $counted = [],
    ) {}

    public static function forJourney(Journey $journey): self
    {
        $limit = $journey->daily_budget_minor === null ? null : (int) $journey->daily_budget_minor;

        return new self($limit, $limit, strtoupper((string) ($journey->currency ?: 'GBP')), max(1, $journey->partySize()));
    }

    public function isLimited(): bool
    {
        return $this->limitMinor !== null;
    }

    public function costOf(Experience $experience): PartyCost
    {
        if ($experience->is_free) {
            return PartyCost::free($this->currency);
        }

        if ($experience->price_from_minor === null) {
            return PartyCost::unknown();
        }

        return $this->partyCost((int) $experience->price_from_minor, $experience->currency, $this->partySize);
    }

    /** A total already agreed for the party, such as a confirmed booking. */
    public function costOfTotal(?int $minor, ?string $currency): PartyCost
    {
        return $minor === null ? PartyCost::unknown() : $this->partyCost($minor, $currency, 1);
    }

    /** Whether placing this would knowingly go over what is left. */
    public function allows(PartyCost $cost): bool
    {
        if ($this->remainingMinor === null || $cost->status !== PriceStatus::Known) {
            return true;
        }

        return $cost->minor <= $this->remainingMinor;
    }

    /** Spend a cost once, under a stable key. */
    public function spend(PartyCost $cost, string $key): self
    {
        if (in_array($key, $this->counted, true)) {
            return $this;
        }

        $remaining = $this->remainingMinor;
        if ($remaining !== null && $cost->status === PriceStatus::Known) {
            $remaining = max(0, $remaining - (int) $cost->minor);
        }

        return new self($this->limitMinor, $remaining, $this->currency, $this->partySize, [...$this->counted, $key]);
    }

    private function partyCost(int $unitMinor, ?string $currency, int $multiplier): PartyCost
    {
        $currency = $currency === null || $currency === '' ? $this->currency : strtoupper($currency);
        $minor = $unitMinor * $multiplier;

        if ($currency !== $this->currency) {
            return PartyCost::incomparable($minor, $currency);
        }

        return $minor === 0 ? PartyCost::free($currency) : PartyCost::known($minor, $currency);
    }
}
