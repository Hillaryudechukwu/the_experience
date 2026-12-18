<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

/**
 * Destination-local clock times. A skipped DST hour is refused. A repeated
 * hour needs an explicit offset so the instant is not guessed.
 */
final readonly class LocalClock
{
    public function parse(string $value, string $timezone, ?string $ambiguousOffset = null): CarbonImmutable
    {
        $trimmed = trim($value);

        if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $trimmed) === 1) {
            return CarbonImmutable::parse($trimmed)->setTimezone($timezone);
        }

        if (! preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::(\d{2}))?$/', $trimmed, $parts)) {
            return CarbonImmutable::parse($trimmed, $timezone);
        }

        $date = $parts[1];
        $clock = $parts[2].':'.($parts[3] ?? '00');
        $zone = new DateTimeZone($timezone);
        $candidates = $this->instantsFor($date, $clock, $zone);

        if ($candidates === []) {
            throw ValidationException::withMessages([
                'starts_at' => 'That local time does not exist on this date because the clocks change.',
            ]);
        }

        if (count($candidates) > 1 && $ambiguousOffset === null) {
            throw ValidationException::withMessages([
                'starts_at' => 'That local time happens twice because the clocks change. Choose which occurrence you mean.',
            ]);
        }

        if (count($candidates) > 1 && $ambiguousOffset !== null) {
            foreach ($candidates as $candidate) {
                if ($candidate->format('P') === $ambiguousOffset || $candidate->format('O') === str_replace(':', '', $ambiguousOffset)) {
                    return $candidate;
                }
            }

            throw ValidationException::withMessages([
                'starts_at' => 'That offset does not match either occurrence of this local time.',
            ]);
        }

        return $candidates[0];
    }

    /**
     * @return list<CarbonImmutable>
     */
    private function instantsFor(string $date, string $clock, DateTimeZone $zone): array
    {
        $found = [];

        foreach (['-12:00', '-11:00', '-10:00', '-09:30', '-09:00', '-08:00', '-07:00', '-06:00', '-05:00', '-04:00', '-03:30', '-03:00', '-02:00', '-01:00', '+00:00', '+01:00', '+02:00', '+03:00', '+03:30', '+04:00', '+04:30', '+05:00', '+05:30', '+05:45', '+06:00', '+06:30', '+07:00', '+08:00', '+08:45', '+09:00', '+09:30', '+10:00', '+10:30', '+11:00', '+12:00', '+12:45', '+13:00', '+14:00'] as $offset) {
            try {
                $instant = CarbonImmutable::parse($date.'T'.$clock.$offset)->setTimezone($zone);
            } catch (\Throwable) {
                continue;
            }

            if ($instant->format('Y-m-d') === $date && $instant->format('H:i:s') === $clock) {
                $found[$instant->utc()->toIso8601String()] = $instant;
            }
        }

        return array_values($found);
    }
}
