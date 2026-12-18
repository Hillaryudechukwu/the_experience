<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

use App\Domains\Bookings\Models\Booking;
use App\Domains\ExternalSources\Contracts\WeatherProvider;
use App\Domains\Notifications\Services\NotificationEnqueuer;
use App\Domains\Shared\ValueObjects\Actor;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\ItineraryItem;
use App\Domains\Trips\Models\Trip;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Dynamic replanning (spec s8.3).
 *
 * Produces a *proposal*: a new itinerary version that is not made current until
 * the traveller accepts it. Confirmed or paid items are never moved silently
 * (spec s8.2) — if a change would touch one, the proposal says so and stops.
 */
class ItineraryReplanner
{
    public function __construct(
        private readonly ItineraryPlanner $planner,
        private readonly WeatherProvider $weather,
    ) {}

    public function propose(Actor $actor, Trip $trip, array $options = []): array
    {
        $current = $trip->currentItinerary()?->load('days.items.experience');

        if ($current === null) {
            return [
                'proposal' => null,
                'changes' => [],
                'trigger' => null,
                'message' => 'There is no itinerary to replan yet.',
            ];
        }

        $locked = $this->lockedItems($trip, $current);
        $trigger = $options['trigger'] ?? $this->detectTrigger($trip, $current);

        $proposal = $this->planner->generate($actor, $trip, array_merge($options, [
            'make_current' => false,
        ]));

        $changes = $this->diff($current, $proposal);

        $conflicts = array_values(array_filter(
            $changes,
            fn (array $c) => $c['direction'] === 'removed' && in_array($c['item_id'], $locked, true),
        ));

        $proposal->load(['days.items.experience', 'trip.journey.destination']);
        $proposal->update([
            'repeat_acknowledgements' => app(RepeatAcknowledgementMap::class)->remap(
                $current->loadMissing(['days.items', 'trip.journey.destination']),
                $proposal,
            ),
        ]);

        /* Interactive replan (Plan tab) already shows the proposal. Push only
           for proactive weather checks, and only when something actually moved. */
        if (($options['notify'] ?? false) === true && $changes !== []) {
            $key = null;
            if (($trigger['type'] ?? null) === 'weather') {
                $key = 'replan_weather:'.$trip->id.':'.self::localToday($trip)->toDateString();
            }

            rescue(
                fn () => app(NotificationEnqueuer::class)->replanProposed($actor, $trip, $proposal, $key),
                report: false,
            );
        }

        return [
            'proposal' => $proposal,
            'changes' => $changes,
            'trigger' => $trigger,
            'blocked_by_confirmed_bookings' => $conflicts,
            'message' => $this->message($trigger, $changes, $conflicts),
        ];
    }

    /**
     * Server-side weather watch: propose only when outdoor items look poor,
     * and notify the traveller once per day for the trip.
     *
     * @return array<string, mixed>|null
     */
    public function proposeForWeather(Actor $actor, Trip $trip, array $options = []): ?array
    {
        $current = $trip->currentItinerary()?->load('days.items.experience');
        if ($current === null) {
            return null;
        }

        $trigger = $this->detectTrigger($trip, $current);
        if ($trigger === null) {
            return null;
        }

        $result = $this->propose($actor, $trip, array_merge($options, [
            'trigger' => $trigger,
            'notify' => true,
        ]));

        /* Mark it so the hourly watch can tell its own proposals from ones the
           traveller asked for on the Plan tab. */
        $result['proposal']?->forceFill([
            'diagnostics' => array_merge($result['proposal']->diagnostics ?? [], ['trigger' => 'weather']),
        ])->save();

        return $result;
    }

    /**
     * Whether the weather watch already proposed for this trip today, in the
     * destination's own day rather than the server's.
     */
    public function proposedForWeatherToday(Trip $trip): bool
    {
        return $trip->itineraries()
            ->where('is_current', false)
            ->where('diagnostics->trigger', 'weather')
            ->where('created_at', '>=', self::localToday($trip)->startOfDay()->utc())
            ->exists();
    }

    private static function localToday(Trip $trip): CarbonImmutable
    {
        return CarbonImmutable::now($trip->journey?->destination?->timezone ?? config('app.timezone'));
    }

    public function accept(Trip $trip, Itinerary $proposal): Itinerary
    {
        return DB::transaction(function () use ($trip, $proposal) {
            Trip::query()->whereKey($trip->getKey())->lockForUpdate()->firstOrFail();
            $locked = Itinerary::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($locked->trip_id === $trip->id, 404);

            if (! $locked->is_current) {
                $trip->itineraries()->where('is_current', true)->lockForUpdate()->get();
                $trip->itineraries()->where('id', '!=', $locked->id)->update(['is_current' => false]);
                $locked->update(['is_current' => true]);
                /* Accepting a rebuild is a plan identity change. Bumping the
                   edit revision makes stale clients that still hold the
                   previous revision fail closed instead of writing into the
                   newly current rows. */
                $locked->increment('edit_revision');
            }

            return $locked->fresh(['days.items']);
        });
    }

    /** @return list<string> ids of items the planner is not allowed to drop */
    private function lockedItems(Trip $trip, Itinerary $itinerary): array
    {
        $actor = new Actor(userId: $trip->user_id, guestSessionId: $trip->guest_session_id);
        $bookedExperienceIds = Booking::query()
            ->ownedBy($actor)
            ->whereIn('state', ['confirmed', 'partially_confirmed', 'processing'])
            ->with('items')
            ->get()
            ->flatMap(fn (Booking $b) => $b->items->pluck('experience_id'))
            ->filter()
            ->all();

        $locked = [];
        foreach ($itinerary->days as $day) {
            foreach ($day->items as $item) {
                if ($item->locked || $item->booking_id !== null || in_array($item->experience_id, $bookedExperienceIds, true)) {
                    $locked[] = $item->id;
                }
            }
        }

        return $locked;
    }

    private function detectTrigger(Trip $trip, Itinerary $itinerary): ?array
    {
        $destination = $trip->journey->destination;
        $forecast = rescue(
            fn () => $this->weather->forecast($destination->point(), CarbonImmutable::now($destination->timezone), 24),
            null,
            report: false,
        );

        if ($forecast === null) {
            return null;
        }

        foreach ($itinerary->days as $day) {
            foreach ($day->items as $item) {
                if ($item->kind !== 'experience' || $item->experience === null) {
                    continue;
                }
                if (! in_array($item->experience->weather_exposure, ['outdoor', 'weather_sensitive'], true)) {
                    continue;
                }
                if ($forecast->isPoorAt(CarbonImmutable::parse($item->starts_at))) {
                    return [
                        'type' => 'weather',
                        'condition' => $forecast->conditionAt(CarbonImmutable::parse($item->starts_at)),
                        'affects' => $item->title,
                        'at' => CarbonImmutable::parse($item->starts_at)->toIso8601String(),
                        'source' => $forecast->freshness->toArray(),
                    ];
                }
            }
        }

        return null;
    }

    /** @return list<array<string,mixed>> */
    private function diff(Itinerary $current, Itinerary $proposal): array
    {
        $before = $this->index($current);
        $after = $this->index($proposal->load('days.items'));

        $changes = [];

        foreach ($before as $key => $item) {
            if (! isset($after[$key])) {
                $changes[] = [
                    'direction' => 'removed',
                    'item_id' => $item->id,
                    'title' => $item->title,
                    'was' => CarbonImmutable::parse($item->starts_at)->toIso8601String(),
                ];
            } elseif (! CarbonImmutable::parse($after[$key]->starts_at)->equalTo(CarbonImmutable::parse($item->starts_at))) {
                $changes[] = [
                    'direction' => 'moved',
                    'item_id' => $item->id,
                    'title' => $item->title,
                    'was' => CarbonImmutable::parse($item->starts_at)->toIso8601String(),
                    'now' => CarbonImmutable::parse($after[$key]->starts_at)->toIso8601String(),
                ];
            }
        }

        foreach ($after as $key => $item) {
            if (! isset($before[$key])) {
                $changes[] = [
                    'direction' => 'added',
                    'item_id' => $item->id,
                    'title' => $item->title,
                    'now' => CarbonImmutable::parse($item->starts_at)->toIso8601String(),
                ];
            }
        }

        return $changes;
    }

    /** @return array<string, ItineraryItem> */
    private function index(Itinerary $itinerary): array
    {
        $index = [];
        foreach ($itinerary->days as $day) {
            foreach ($day->items as $item) {
                $key = $item->kind.':'.($item->experience_id ?? $item->journey_anchor_id ?? $item->title);
                $index[$key] = $item;
            }
        }

        return $index;
    }

    private function message(?array $trigger, array $changes, array $conflicts): string
    {
        if ($conflicts !== []) {
            return 'This replan would move something you have already booked, so it needs your confirmation first.';
        }

        if ($changes === []) {
            return 'Your plan still looks like the best use of this trip — nothing worth changing.';
        }

        if (($trigger['type'] ?? null) === 'weather') {
            return sprintf(
                '%s is forecast while you would be at %s, so the outdoor part of the day has been moved.',
                ucfirst(str_replace('_', ' ', $trigger['condition'])),
                $trigger['affects'],
            );
        }

        return sprintf('%d change%s would make the day work better.', count($changes), count($changes) === 1 ? '' : 's');
    }
}
