<?php

declare(strict_types=1);

namespace App\Domains\Places\Services;

use App\Domains\Shared\ValueObjects\TimeWindow;
use Carbon\CarbonImmutable;

/**
 * Opening hours as stored on a canonical place.
 *
 *   {"mon":[["09:00","17:30"]], "tue":[], "exceptions":{"2026-12-25":[]}}
 *
 * An empty array means closed that day. A missing key means we do not know, and
 * "do not know" is never rendered as "open" (spec s15.1).
 */
final readonly class OpeningHours
{
    private const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public function __construct(private ?array $schedule) {}

    public function isKnown(): bool
    {
        return $this->schedule !== null && $this->schedule !== [];
    }

    /** @return list<TimeWindow> Opening windows on the given local date. */
    public function windowsOn(CarbonImmutable $date): array
    {
        if (! $this->isKnown()) {
            return [];
        }

        $key = self::DAYS[(int) $date->dayOfWeekIso - 1];
        $ranges = $this->schedule['exceptions'][$date->toDateString()] ?? $this->schedule[$key] ?? null;

        if (! is_array($ranges)) {
            return [];
        }

        $windows = [];
        foreach ($ranges as [$open, $close]) {
            $start = $date->setTimeFromTimeString($open);
            $end = $date->setTimeFromTimeString($close);
            if ($end <= $start) {
                $end = $end->addDay();   // closes after midnight
            }
            $windows[] = new TimeWindow($start, $end);
        }

        return $windows;
    }

    public function isOpenAt(CarbonImmutable $at): ?bool
    {
        if (! $this->isKnown()) {
            return null;
        }

        /* 23:59 stands for midnight here, so the last minute is open too. */
        if ($this->isAlwaysOpenOn($at)) {
            return true;
        }

        foreach ([$at->subDay(), $at] as $date) {
            foreach ($this->windowsOn($date->startOfDay()) as $window) {
                if ($at >= $window->start && $at < $window->end) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Open around the clock, stored as 00:00–23:59 every day.
     * That encoding is not a closing time of 23:59.
     */
    public function isAlwaysOpen(): bool
    {
        if (! $this->isKnown()) {
            return false;
        }

        foreach (self::DAYS as $day) {
            $ranges = $this->schedule[$day] ?? null;
            if (! is_array($ranges) || count($ranges) !== 1 || ! is_array($ranges[0]) || count($ranges[0]) !== 2) {
                return false;
            }
            [$open, $close] = array_values($ranges[0]);
            if ($open !== '00:00' || ! in_array($close, ['23:59', '24:00'], true)) {
                return false;
            }
        }

        return true;
    }

    /** Around the clock on this date, unless a dated exception says otherwise. */
    public function isAlwaysOpenOn(CarbonImmutable $at): bool
    {
        return $this->isAlwaysOpen()
            && ! array_key_exists($at->toDateString(), (array) ($this->schedule['exceptions'] ?? []));
    }

    public function closesAt(CarbonImmutable $at): ?CarbonImmutable
    {
        if ($this->isAlwaysOpenOn($at)) {
            /* No closing time today, unless tomorrow's exception does not
               pick up at midnight: then the day ends at midnight. */
            $midnight = $at->addDay()->startOfDay();
            $tomorrow = $this->schedule['exceptions'][$midnight->toDateString()] ?? null;
            if (is_array($tomorrow) && ! in_array('00:00', array_column($tomorrow, 0), true)) {
                return $midnight;
            }

            return null;
        }

        /* Yesterday's late period can still be open after midnight; its
           closing time is today's (as isOpenAt already allows). */
        foreach ([$at->subDay(), $at] as $date) {
            foreach ($this->windowsOn($date->startOfDay()) as $window) {
                if ($at >= $window->start && $at < $window->end) {
                    return $window->end;
                }
            }
        }

        return null;
    }

    /** Longest usable slice of the requested window during which the place is open. */
    public function usableMinutes(TimeWindow $window): ?int
    {
        if (! $this->isKnown()) {
            return null;
        }

        $best = 0;
        foreach ($this->windowsOn($window->start->startOfDay()) as $opening) {
            $start = $opening->start->max($window->start);
            $end = $opening->end->min($window->end);
            if ($end > $start) {
                $best = max($best, (int) $start->diffInMinutes($end));
            }
        }

        return $best;
    }

    public function toArray(): ?array
    {
        return $this->schedule;
    }
}
