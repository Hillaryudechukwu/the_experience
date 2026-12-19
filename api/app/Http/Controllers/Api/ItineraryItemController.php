<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Analytics\Actions\RecordBehaviouralEvent;
use App\Domains\Bookings\Models\IdempotencyKey;
use App\Domains\Bookings\Services\IdempotencyGuard;
use App\Domains\Experiences\Models\Experience;
use App\Domains\Itineraries\Exceptions\ScheduleRejected;
use App\Domains\Itineraries\Services\ItineraryRevision;
use App\Domains\Itineraries\Services\LocalClock;
use App\Domains\Itineraries\Services\ScheduleEvaluator;
use App\Domains\Journeys\Models\JourneyAnchor;
use App\Domains\Notifications\Services\NotificationEnqueuer;
use App\Domains\Places\Services\OpeningHours;
use App\Domains\Shared\ValueObjects\TimeWindow;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\ItineraryItem;
use App\Domains\Trips\Models\Trip;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ItineraryItemController extends ApiController
{
    public function __construct(
        private readonly RecordBehaviouralEvent $events,
        private readonly NotificationEnqueuer $notifications,
        private readonly ScheduleEvaluator $schedule,
        private readonly IdempotencyGuard $idempotency,
        private readonly LocalClock $clock,
        private readonly ItineraryRevision $revisions,
    ) {}

    public function store(Request $request, string $itinerary): JsonResponse
    {
        $data = $request->validate([
            'experience_id' => ['required', 'uuid', 'exists:experiences,id'],
            'date' => ['required', 'date'],
            'starts_at' => ['required', 'date'],
            'acknowledge_unconfirmed_hours' => ['sometimes', 'boolean'],
            'acknowledgements' => ['sometimes', 'array'],
            'acknowledgements.*' => ['string', 'max:64'],
            'repeat_mode' => ['sometimes', Rule::in(['add_another', 'move_existing'])],
            'move_item_id' => ['sometimes', 'nullable', 'uuid'],
            'operation_id' => ['sometimes', 'string', 'max:120'],
            'expected_revision' => ['sometimes', 'integer', 'min:0'],
            'ambiguous_offset' => ['sometimes', 'nullable', 'string', 'max:8'],
        ]);

        $model = Itinerary::with('trip.journey.destination', 'trip.journey.anchors', 'days.items')->findOrFail($itinerary);
        $this->assertOwned($request, $model);

        $experience = Experience::with('place')->findOrFail($data['experience_id']);
        $starts = $this->localStart($model, $data['starts_at'], $data['date'], $data['ambiguous_offset'] ?? null);

        if ($replay = $this->replayedItem($this->operationKey($request, $data['operation_id'] ?? null), 'itinerary.item.add', [
            'itinerary' => $model->id,
            'experience_id' => $data['experience_id'],
            'date' => $data['date'],
            'starts_at' => $starts->toIso8601String(),
            'repeat_mode' => $data['repeat_mode'] ?? null,
            'move_item_id' => $data['move_item_id'] ?? null,
        ])) {
            return response()->json(['data' => $this->present($replay)], 201);
        }

        $duplicate = $this->existingVisits($model, $experience->id);
        if ($duplicate !== [] && ! isset($data['repeat_mode'])) {
            return response()->json([
                'code' => 'repeat_visit',
                'message' => 'This place is already on your trip.',
                'existing_visits' => $duplicate,
                'options' => [
                    ['action' => 'move_existing', 'label' => 'Move existing visit'],
                    ['action' => 'add_another', 'label' => 'Add another visit'],
                    ['action' => 'cancel', 'label' => 'Cancel'],
                ],
            ], 409);
        }

        $run = function () use ($request, $model, $experience, $data, $starts) {
            if (($data['repeat_mode'] ?? null) === 'move_existing') {
                $existing = ItineraryItem::query()
                    ->whereIn('itinerary_day_id', $model->days()->select('id'))
                    ->where('experience_id', $experience->id)
                    ->when(isset($data['move_item_id']), fn ($q) => $q->where('id', $data['move_item_id']))
                    ->orderBy('starts_at')
                    ->first();

                if ($existing === null) {
                    abort(422, 'Could not find the existing visit to move.');
                }

                return $this->moveItem(
                    $request,
                    $existing->load('day.itinerary.trip.journey.destination', 'day.itinerary.trip.journey.anchors'),
                    $data['date'],
                    $starts,
                    null,
                    $this->acknowledgements($data),
                    $data['expected_revision'] ?? null,
                );
            }

            return $this->add(
                $request,
                $model,
                $experience,
                $data['date'],
                $starts,
                null,
                'You added this',
                $this->acknowledgements($data),
                $data['expected_revision'] ?? null,
                ($data['repeat_mode'] ?? null) === 'add_another',
            );
        };

        $item = $this->once($request, $this->operationKey($request, $data['operation_id'] ?? null), 'itinerary.item.add', [
            'itinerary' => $model->id,
            'experience_id' => $data['experience_id'],
            'date' => $data['date'],
            'starts_at' => $starts->toIso8601String(),
            'repeat_mode' => $data['repeat_mode'] ?? null,
            'move_item_id' => $data['move_item_id'] ?? null,
        ], $run);

        return response()->json(['data' => $this->present($item)], 201);
    }

    /**
     * Add one place to the trip, creating the plan first if there is not one
     * yet. "Add to my day" has to land on the day, not on an empty screen.
     */
    public function storeOnTrip(Request $request, string $trip): JsonResponse
    {
        $data = $request->validate([
            'experience_id' => ['required', 'uuid', 'exists:experiences,id'],
            'date' => ['required', 'date'],
            /* Left out for a sunset place: the server knows when the sun sets. */
            'starts_at' => ['nullable', 'date'],
            'acknowledge_unconfirmed_hours' => ['sometimes', 'boolean'],
            'acknowledgements' => ['sometimes', 'array'],
            'acknowledgements.*' => ['string', 'max:64'],
            'repeat_mode' => ['sometimes', Rule::in(['add_another', 'move_existing'])],
            'move_item_id' => ['sometimes', 'nullable', 'uuid'],
            'operation_id' => ['sometimes', 'string', 'max:120'],
            'expected_revision' => ['sometimes', 'integer', 'min:0'],
            'ambiguous_offset' => ['sometimes', 'nullable', 'string', 'max:8'],
        ]);

        $model = Trip::with('journey.destination', 'journey.anchors')->ownedBy($this->actor($request))->findOrFail($trip);
        $journey = $model->journey;
        $day = CarbonImmutable::parse($data['date'])->toDateString();
        abort_if(
            ($journey->starts_on !== null && $day < $journey->starts_on->toDateString())
                || ($journey->ends_on !== null && $day > $journey->ends_on->toDateString()),
            422,
            'That day is not part of this trip.',
        );
        $experience = Experience::with('place')->findOrFail($data['experience_id']);

        if ($replay = $this->replayedItem($this->operationKey($request, $data['operation_id'] ?? null), 'itinerary.item.add_on_trip', [
            'trip' => $model->id,
            'experience_id' => $data['experience_id'],
            'date' => $day,
            'starts_at' => isset($data['starts_at']) ? $data['starts_at'] : 'auto',
            'repeat_mode' => $data['repeat_mode'] ?? null,
            'move_item_id' => $data['move_item_id'] ?? null,
        ])) {
            return response()->json(['data' => $this->present($replay)], 201);
        }

        $current = $model->currentItinerary();
        if ($current !== null) {
            $current->load('days.items');
            $duplicate = $this->existingVisits($current, $experience->id);
            if ($duplicate !== [] && ! isset($data['repeat_mode'])) {
                return response()->json([
                    'code' => 'repeat_visit',
                    'message' => 'This place is already on your trip.',
                    'existing_visits' => $duplicate,
                    'options' => [
                        ['action' => 'move_existing', 'label' => 'Move existing visit'],
                        ['action' => 'add_another', 'label' => 'Add another visit'],
                        ['action' => 'cancel', 'label' => 'Cancel'],
                    ],
                ], 409);
            }
        }

        $run = function () use ($request, $model, $experience, $data, $day) {
            /* Two taps at once must not each create a "current" plan, so the trip row is locked first. */
            return DB::transaction(function () use ($request, $model, $experience, $data, $day) {
                Trip::query()->whereKey($model->getKey())->lockForUpdate()->first();

                $itinerary = $model->currentItinerary() ?? $model->itineraries()->create([
                    'version' => ((int) $model->itineraries()->max('version')) + 1,
                    'generated_at' => CarbonImmutable::now(),
                    'engine_version' => config('experience.itinerary.engine_version'),
                    'objective_value' => 0,
                    'diagnostics' => ['source' => 'added'],
                    'is_current' => true,
                ]);
                $itinerary->setRelation('trip', $model);
                $itinerary->loadMissing('days.items', 'trip.journey.destination', 'trip.journey.anchors');

                $starts = isset($data['starts_at'])
                    ? $this->localStart($itinerary, $data['starts_at'], $day, $data['ambiguous_offset'] ?? null)
                    : $this->laterStart($itinerary, $experience, $day);

                if (($data['repeat_mode'] ?? null) === 'move_existing') {
                    $existing = ItineraryItem::query()
                        ->whereIn('itinerary_day_id', $itinerary->days()->select('id'))
                        ->where('experience_id', $experience->id)
                        ->when(isset($data['move_item_id']), fn ($q) => $q->where('id', $data['move_item_id']))
                        ->orderBy('starts_at')
                        ->first();

                    if ($existing === null) {
                        abort(422, 'Could not find the existing visit to move.');
                    }

                    return $this->moveItem(
                        $request,
                        $existing->load('day.itinerary.trip.journey.destination', 'day.itinerary.trip.journey.anchors'),
                        $day,
                        $starts,
                        null,
                        $this->acknowledgements($data),
                        $data['expected_revision'] ?? null,
                    );
                }

                return $this->add(
                    $request,
                    $itinerary,
                    $experience,
                    $day,
                    $starts,
                    null,
                    'You added this',
                    $this->acknowledgements($data),
                    $data['expected_revision'] ?? null,
                    ($data['repeat_mode'] ?? null) === 'add_another',
                );
            });
        };

        $startsHint = isset($data['starts_at']) ? $data['starts_at'] : 'auto';
        $item = $this->once($request, $this->operationKey($request, $data['operation_id'] ?? null), 'itinerary.item.add_on_trip', [
            'trip' => $model->id,
            'experience_id' => $data['experience_id'],
            'date' => $day,
            'starts_at' => $startsHint,
            'repeat_mode' => $data['repeat_mode'] ?? null,
            'move_item_id' => $data['move_item_id'] ?? null,
        ], $run);

        return response()->json(['data' => $this->present($item)], 201);
    }

    /**
     * A whole date night in one go: every stop or none, so a clash on the
     * nightcap does not leave half an evening in the trip. Saving it also
     * schedules the reminder on the day.
     */
    public function storeDateNight(Request $request, string $itinerary): JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'stops' => ['required', 'array', 'min:1', 'max:3'],
            'stops.*.role' => ['required', 'distinct', Rule::in(['opener', 'dinner', 'nightcap'])],
            'stops.*.experience_id' => ['required', 'uuid', 'exists:experiences,id'],
            'stops.*.starts_at' => ['required', 'date'],
            'stops.*.ends_at' => ['required', 'date'],
        ]);

        $model = Itinerary::with('trip.journey.anchors', 'trip.journey.destination', 'days')->findOrFail($itinerary);
        $this->assertOwned($request, $model);
        $this->assertStopsFitTheirRoles($data['stops']);

        /* In the order they happen, whatever order they were sent in: the
           reminder and the trip both read the first stop as the start. */
        $requested = collect($data['stops'])
            ->map(fn (array $stop) => $stop + [
                'window' => new TimeWindow(CarbonImmutable::parse($stop['starts_at']), CarbonImmutable::parse($stop['ends_at'])),
            ])
            ->sortBy(fn (array $stop) => $stop['window']->start->getTimestamp())
            ->values();

        $this->assertEveningFits($model, $requested->pluck('window')->all(), $model->trip->journey->destination->timezone ?? 'UTC');

        /** @var array<string, ItineraryItem> $stops */
        $stops = DB::transaction(function () use ($request, $model, $data, $requested) {
            $stops = [];
            foreach ($requested as $stop) {
                $stops[$stop['role']] = $this->add(
                    $request,
                    $model,
                    Experience::findOrFail($stop['experience_id']),
                    $data['date'],
                    $stop['window']->start,
                    $stop['window']->end,
                    'Your date night',
                );
            }

            return $stops;
        });

        $reminder = $this->notifications->dateNightPlanned(
            $this->actor($request),
            $model,
            $stops,
            $model->trip->journey->destination->timezone ?? 'UTC',
        );

        return response()->json(['data' => [
            'items' => array_values(array_map(fn (ItineraryItem $item) => $this->present($item), $stops)),
            'reminder_at' => $reminder?->scheduled_for?->toIso8601String(),
        ]], 201);
    }

    public function update(Request $request, string $item): JsonResponse
    {
        $model = ItineraryItem::with('day.itinerary.trip.journey.anchors', 'day.itinerary.trip.journey.destination', 'experience.place')->findOrFail($item);
        $this->assertOwned($request, $model->day->itinerary);

        $data = $request->validate([
            'date' => ['sometimes', 'date'],
            'starts_at' => ['sometimes', 'date'],
            'ends_at' => ['sometimes', 'date', 'after:starts_at'],
            'locked' => ['sometimes', 'boolean'],
            'acknowledge_unconfirmed_hours' => ['sometimes', 'boolean'],
            'acknowledgements' => ['sometimes', 'array'],
            'acknowledgements.*' => ['string', 'max:64'],
            'operation_id' => ['sometimes', 'string', 'max:120'],
            'expected_revision' => ['sometimes', 'integer', 'min:0'],
            'ambiguous_offset' => ['sometimes', 'nullable', 'string', 'max:8'],
        ]);

        $timesRequested = isset($data['date']) || isset($data['starts_at']) || isset($data['ends_at']);
        if ($model->kind === 'anchor' || ($model->locked && $timesRequested)) {
            return response()->json([
                'message' => $model->kind === 'anchor'
                    ? 'Fixed commitments are edited on the journey, not the itinerary.'
                    : 'Unlock this stop before changing its time.',
            ], 422);
        }

        if ($model->booking_id !== null && (isset($data['date']) || isset($data['starts_at']) || isset($data['ends_at']))) {
            return response()->json([
                'message' => 'This stop is linked to a booking. Change the booking with the supplier, not the plan time.',
            ], 422);
        }

        $run = function () use ($request, $model, $data) {
            $itinerary = $model->day->itinerary;
            $timezone = $itinerary->trip->journey->destination->timezone ?? 'UTC';
            $targetDate = isset($data['date'])
                ? CarbonImmutable::parse($data['date'])->toDateString()
                : $model->day->date->toDateString();

            $journey = $itinerary->trip->journey;
            abort_if(
                ($journey->starts_on !== null && $targetDate < $journey->starts_on->toDateString())
                    || ($journey->ends_on !== null && $targetDate > $journey->ends_on->toDateString()),
                422,
                'That day is not part of this trip.',
            );

            $priorStart = CarbonImmutable::parse($model->starts_at)->setTimezone($timezone);
            $starts = isset($data['starts_at'])
                ? $this->localStart($itinerary, $data['starts_at'], $targetDate, $data['ambiguous_offset'] ?? null)
                : CarbonImmutable::parse($targetDate, $timezone)->setTime(
                    $priorStart->hour,
                    $priorStart->minute,
                    $priorStart->second,
                );

            $duration = (int) CarbonImmutable::parse($model->starts_at)->diffInMinutes(CarbonImmutable::parse($model->ends_at));
            $ends = $starts->addMinutes(max(1, $duration));
            if (isset($data['ends_at'])) {
                /* Only the end's time of day is taken: it follows the start onto
                   the target day, and past midnight when it is earlier than it. */
                $given = CarbonImmutable::parse($data['ends_at'], $timezone)->setTimezone($timezone);
                $ends = $starts->setTime($given->hour, $given->minute, $given->second);
                if ($ends <= $starts) {
                    $ends = $ends->addDay();
                }
            }

            /* Locking or unlocking leaves the stop where it is, so there is
               nothing to check: a stop at a place whose hours are unknown, or
               one the planner placed, must still be lockable. */
            $timesChanged = isset($data['date']) || isset($data['starts_at']) || isset($data['ends_at']);
            if (! $timesChanged) {
                return DB::transaction(function () use ($model, $itinerary, $data) {
                    $this->revisions->lockTrip($itinerary->trip);
                    $plan = $this->revisions->lockCurrentPlan($itinerary);
                    $this->revisions->assertExpected($plan, $data['expected_revision'] ?? null);

                    if (array_key_exists('locked', $data)) {
                        $model->update(['locked' => (bool) $data['locked']]);
                        $this->revisions->bump($plan);
                    }

                    return $model->fresh();
                });
            }

            $this->assertNoAnchorClash($itinerary, new TimeWindow($starts, $ends));

            if ($model->experience_id !== null) {
                $this->assertVisitWindow(
                    $itinerary,
                    $model->experience ?? Experience::with('place')->find($model->experience_id),
                    $starts,
                    (int) $starts->diffInMinutes($ends),
                    $this->acknowledgements($data),
                    $model->id,
                );
            }

            if ($targetDate !== $model->day->date->toDateString()) {
                return $this->moveItem(
                    $request,
                    $model,
                    $targetDate,
                    $starts,
                    $ends,
                    $this->acknowledgements($data),
                    $data['expected_revision'] ?? null,
                );
            }

            return DB::transaction(function () use ($model, $itinerary, $data, $starts, $ends) {
                $this->revisions->lockTrip($itinerary->trip);
                $plan = $this->revisions->lockCurrentPlan($itinerary);
                $this->revisions->assertExpected($plan, $data['expected_revision'] ?? null);
                $plan->load(['days.items.experience.place', 'days.items.anchor', 'trip.journey.destination', 'trip.journey.anchors']);

                $this->assertNoAnchorClash($plan, new TimeWindow($starts, $ends));
                if ($model->experience_id !== null) {
                    $experience = $model->experience ?? Experience::with('place')->find($model->experience_id);
                    if ($experience !== null) {
                        $this->assertVisitWindow(
                            $plan,
                            $experience,
                            $starts,
                            max(1, (int) $starts->diffInMinutes($ends)),
                            $this->acknowledgements($data),
                            $model->id,
                        );
                    }
                }

                $model->update([
                    'starts_at' => $starts->utc(),
                    'ends_at' => $ends->utc(),
                    'times_in_utc' => true,
                    'locked' => array_key_exists('locked', $data) ? (bool) $data['locked'] : $model->locked,
                    'acknowledgements' => $this->storedAcknowledgements($this->acknowledgements($data)),
                ]);
                $this->schedule->recomputeDayTravel($plan->fresh(['days.items.experience.place', 'trip.journey.destination', 'trip.journey.anchors']), $model->day->date->toDateString());
                $this->revisions->bump($plan);

                return $model->fresh();
            });
        };

        $updated = $this->once($request, $this->operationKey($request, $data['operation_id'] ?? null), 'itinerary.item.update', [
            'item' => $model->id,
            'date' => $data['date'] ?? null,
            'starts_at' => $data['starts_at'] ?? null,
            'ends_at' => $data['ends_at'] ?? null,
            'locked' => $data['locked'] ?? null,
        ], $run);

        return response()->json(['data' => $this->present($updated)]);
    }

    public function destroy(Request $request, string $item): JsonResponse
    {
        $model = ItineraryItem::with('day.itinerary.trip')->findOrFail($item);
        $this->assertOwned($request, $model->day->itinerary);

        if ($model->locked) {
            return response()->json(['message' => 'This is a fixed commitment and cannot be removed here.'], 422);
        }

        $snapshot = [
            'id' => $model->id,
            'itinerary_id' => $model->day->itinerary_id,
            'date' => $model->day->date->toDateString(),
            'kind' => $model->kind,
            'experience_id' => $model->experience_id,
            'title' => $model->title,
            'starts_at' => $model->starts_at->toIso8601String(),
            'ends_at' => $model->ends_at->toIso8601String(),
            'reason' => $model->reason,
            'sort' => $model->sort,
            'locked' => $model->locked,
            'plan_version' => $model->day->itinerary->version,
            'booking_id' => $model->booking_id,
            'acknowledgements' => $model->acknowledgements,
        ];

        $this->events->record($this->actor($request), 'remove_from_itinerary', [
            'subject_type' => 'experience',
            'subject_id' => $model->experience_id,
        ]);

        $date = $model->day->date->toDateString();
        $itinerary = $model->day->itinerary;

        DB::transaction(function () use ($request, $model, $itinerary, $date, &$snapshot) {
            $this->revisions->lockTrip($itinerary->trip);
            $plan = $this->revisions->lockCurrentPlan($itinerary);
            $this->revisions->assertExpected($plan, $request->input('expected_revision'));
            $model->delete();
            $this->schedule->recomputeDayTravel($plan->fresh(['days.items.experience.place', 'trip.journey.destination', 'trip.journey.anchors']), $date);
            $plan = $this->revisions->bump($plan);
            $snapshot['edit_revision'] = (int) $plan->edit_revision;
        });
        $this->notifications->withdrawDateNightReminder($model);

        $token = (string) Str::uuid();
        $actor = $this->actor($request);
        Cache::put($this->undoCacheKey($actor->key(), $token), $snapshot, now()->addMinutes(5));

        return response()->json([
            'status' => 'deleted',
            'undo' => [
                'token' => $token,
                'expires_at' => now()->addMinutes(5)->toIso8601String(),
                'item' => $this->present($model),
                'date' => $snapshot['date'],
            ],
        ]);
    }

    /** Restore a recently removed stop when the plan has not moved on. */
    public function restore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
        ]);

        $actor = $this->actor($request);
        $key = $this->undoCacheKey($actor->key(), $data['token']);
        /* Read, not pulled: a refusal below (an anchor now in the way) must
           leave the token usable until it expires. It is forgotten only once
           the stop is back. */
        $snapshot = Cache::get($key);
        $completed = Cache::get($key.':done');

        if (! is_array($snapshot)) {
            if (is_string($completed)) {
                $restored = ItineraryItem::with('day.itinerary.trip')->find($completed);
                if ($restored !== null) {
                    $this->assertOwned($request, $restored->day->itinerary);

                    return response()->json(['data' => $this->present($restored)], 201);
                }
            }

            return response()->json([
                'message' => 'That undo is no longer available. The plan may have changed.',
            ], 409);
        }

        $itinerary = Itinerary::with('trip.journey.destination', 'trip.journey.anchors', 'days')->findOrFail($snapshot['itinerary_id']);
        $this->assertOwned($request, $itinerary);

        /* A replan accepted since the removal makes another itinerary current
           without changing this one's version, so both are checked: undo
           must never write into a plan the traveller no longer sees. */
        if (! $itinerary->is_current || (int) $itinerary->version !== (int) $snapshot['plan_version']) {
            Cache::forget($key);

            return response()->json([
                'message' => 'The plan changed after this removal, so undo would overwrite later edits.',
            ], 409);
        }

        $item = DB::transaction(function () use ($itinerary, $snapshot, $key) {
            $this->revisions->lockTrip($itinerary->trip);
            $plan = $this->revisions->lockCurrentPlan($itinerary->fresh());

            if (isset($snapshot['edit_revision']) && (int) $plan->edit_revision !== (int) $snapshot['edit_revision']) {
                throw new \App\Domains\Itineraries\Exceptions\StalePlan((int) $plan->edit_revision);
            }

            if ($already = ItineraryItem::query()->find($snapshot['id'])) {
                Cache::forget($key);
                Cache::put($key.':done', $already->id, now()->addMinutes(5));

                return $already;
            }

            $timezone = $plan->trip->journey->destination->timezone ?? 'UTC';
            $starts = CarbonImmutable::parse($snapshot['starts_at'])->setTimezone($timezone);
            $ends = CarbonImmutable::parse($snapshot['ends_at'])->setTimezone($timezone);
            $this->assertNoAnchorClash($plan->loadMissing('trip.journey.anchors', 'days.items'), new TimeWindow($starts, $ends));

            if ($snapshot['experience_id'] !== null) {
                $experience = Experience::with('place')->find($snapshot['experience_id']);
                if ($experience !== null) {
                    $this->assertVisitWindow(
                        $plan->loadMissing('days.items.experience.place', 'trip.journey.destination', 'trip.journey.anchors'),
                        $experience,
                        $starts,
                        max(1, (int) $starts->diffInMinutes($ends)),
                        /* Reuse the consent from the original save. A warning
                           that appeared after that save still needs a fresh
                           acknowledgement, which undo cannot collect. */
                        $this->restoreAcknowledgements($snapshot['acknowledgements'] ?? null),
                        null,
                    );
                }
            }

            $day = $plan->days()->firstOrCreate(
                ['date' => $snapshot['date']],
                ['summary' => 'Added by you'],
            );

            $item = $day->items()->create([
                'id' => $snapshot['id'],
                'kind' => $snapshot['kind'],
                'experience_id' => $snapshot['experience_id'],
                'title' => $snapshot['title'],
                'starts_at' => CarbonImmutable::parse($snapshot['starts_at'])->utc(),
                'ends_at' => CarbonImmutable::parse($snapshot['ends_at'])->utc(),
                'reason' => $snapshot['reason'],
                'sort' => $snapshot['sort'],
                'locked' => $snapshot['locked'],
                'booking_id' => $snapshot['booking_id'] ?? null,
                'times_in_utc' => true,
                'acknowledgements' => is_array($snapshot['acknowledgements'] ?? null)
                    ? $this->storedAcknowledgements(array_map('strval', $snapshot['acknowledgements']))
                    : $snapshot['acknowledgements'] ?? null,
            ]);

            $this->schedule->recomputeDayTravel($plan->fresh(['days.items.experience.place', 'trip.journey.destination', 'trip.journey.anchors']), $snapshot['date']);
            $this->revisions->bump($plan);
            Cache::forget($key);
            Cache::put($key.':done', $item->id, now()->addMinutes(5));

            return $item;
        });

        return response()->json(['data' => $this->present($item)], 201);
    }

    /**
     * Preview feasible slots for adding a place without writing the itinerary.
     */
    public function schedulePreview(Request $request, string $trip): JsonResponse
    {
        $data = $request->validate([
            'experience_id' => ['required', 'uuid', 'exists:experiences,id'],
            'date' => ['sometimes', 'date'],
        ]);

        $model = Trip::with('journey.destination', 'journey.anchors', 'itineraries.days.items')
            ->ownedBy($this->actor($request))
            ->findOrFail($trip);
        $experience = Experience::with('place')->findOrFail($data['experience_id']);
        $timezone = $model->journey->destination->timezone ?? 'UTC';
        $journey = $model->journey;

        $dates = [];
        if ($journey->starts_on && $journey->ends_on) {
            $cursor = CarbonImmutable::parse($journey->starts_on->toDateString(), $timezone);
            $end = CarbonImmutable::parse($journey->ends_on->toDateString(), $timezone);
            while ($cursor <= $end) {
                $dates[] = $cursor->toDateString();
                $cursor = $cursor->addDay();
            }
        } elseif (isset($data['date'])) {
            $dates[] = CarbonImmutable::parse($data['date'])->toDateString();
        }

        $hours = new OpeningHours($experience->place?->opening_hours);
        $duration = $this->visitMinutes($experience);
        $existing = [];
        $itinerary = $model->currentItinerary();
        if ($itinerary !== null) {
            $existing = $this->existingVisits($itinerary->loadMissing('days.items'), $experience->id);
        }

        $days = [];
        foreach ($dates as $date) {
            $local = CarbonImmutable::parse($date, $timezone);
            $windows = $hours->isKnown() ? $hours->windowsOn($local) : [];
            $suggestions = [];
            $candidates = $windows !== []
                ? array_map(fn ($window) => $window->start, $windows)
                : [
                    $local->setTime(10, 0),
                    $local->setTime(14, 0),
                    $local->setTime(18, 0),
                ];

            foreach ($candidates as $start) {
                if ($itinerary !== null) {
                    $evaluated = $this->schedule->evaluate($itinerary->loadMissing('days.items.experience.place', 'trip.journey.destination', 'trip.journey.anchors'), $experience, $start, $duration);
                    $result = $evaluated['result'];
                } else {
                    $result = (new \App\Domains\Itineraries\Services\VisitWindowValidator)->validate($hours, $start, $duration);
                }
                $suggestions[] = [
                    'starts_at' => $start->toIso8601String(),
                    'ends_at' => $start->addMinutes($duration)->toIso8601String(),
                    'label' => $start->format('H:i'),
                    'available' => $result['ok'] || $result['decision'] === 'warning',
                    'reason' => $result['ok'] ? null : $result['message'],
                    'code' => $result['code'],
                    'acknowledge_required' => $result['acknowledge_required'],
                    'decision' => $result['decision'],
                    'issues' => $result['issues'],
                ];
            }

            $days[] = [
                'date' => $date,
                'label' => $local->format('l j M'),
                'hours_known' => $hours->isKnown(),
                'open_intervals' => array_map(
                    fn ($window) => ['open' => $window->start->format('H:i'), 'close' => $window->end->format('H:i')],
                    $windows,
                ),
                'suggestions' => $suggestions,
            ];
        }

        return response()->json([
            'data' => [
                'experience_id' => $experience->id,
                'title' => $experience->title,
                'timezone' => $timezone,
                'duration_minutes' => $duration,
                'existing_visits' => $existing,
                'revision' => (int) ($itinerary?->edit_revision ?? 0),
                'days' => $days,
            ],
        ]);
    }

    public function replace(Request $request, string $item): JsonResponse
    {
        $model = ItineraryItem::with('day.itinerary.trip.journey.anchors', 'day.itinerary.trip.journey.destination', 'experience.place')->findOrFail($item);
        $this->assertOwned($request, $model->day->itinerary);

        $data = $request->validate([
            'experience_id' => ['required', 'uuid', 'exists:experiences,id'],
            'starts_at' => ['sometimes', 'date'],
            'date' => ['sometimes', 'date'],
            'acknowledge_unconfirmed_hours' => ['sometimes', 'boolean'],
            'acknowledgements' => ['sometimes', 'array'],
            'expected_revision' => ['sometimes', 'integer', 'min:0'],
            'operation_id' => ['sometimes', 'string', 'max:120'],
        ]);

        if ($model->locked || $model->kind === 'anchor' || $model->booking_id !== null) {
            return response()->json(['message' => 'This stop cannot be replaced.'], 422);
        }

        $experience = Experience::with('place')->findOrFail($data['experience_id']);
        $itinerary = $model->day->itinerary;
        $timezone = $itinerary->trip->journey->destination->timezone ?? 'UTC';
        $date = isset($data['date']) ? CarbonImmutable::parse($data['date'])->toDateString() : $model->day->date->toDateString();
        $starts = isset($data['starts_at'])
            ? $this->localStart($itinerary->loadMissing('trip.journey.destination'), $data['starts_at'], $date)
            : CarbonImmutable::parse($model->starts_at)->setTimezone($timezone);
        $duration = max(1, (int) CarbonImmutable::parse($model->starts_at)->diffInMinutes(CarbonImmutable::parse($model->ends_at)));
        $ends = $starts->addMinutes($duration);
        $this->assertVisitWindow($itinerary->loadMissing('days.items.experience.place', 'trip.journey.anchors'), $experience, $starts, $duration, $this->acknowledgements($data), $model->id);
        $this->assertNoAnchorClash($itinerary, new TimeWindow($starts, $ends));

        $updated = DB::transaction(function () use ($model, $data, $experience, $date, $starts, $ends, $duration) {
            $itinerary = $model->day->itinerary;
            $this->revisions->lockTrip($itinerary->trip);
            $plan = $this->revisions->lockCurrentPlan($itinerary);
            $this->revisions->assertExpected($plan, $data['expected_revision'] ?? null);

            $this->assertVisitWindow($plan->loadMissing('days.items.experience.place', 'trip.journey.anchors'), $experience, $starts, $duration, $this->acknowledgements($data), $model->id);
            $this->assertNoAnchorClash($plan, new TimeWindow($starts, $ends));

            $day = $plan->days()->firstOrCreate(['date' => $date], ['summary' => 'Added by you']);
            $model->update([
                'itinerary_day_id' => $day->id,
                'experience_id' => $experience->id,
                'title' => $experience->title,
                'starts_at' => $starts->utc(),
                'ends_at' => $ends->utc(),
                'times_in_utc' => true,
                'acknowledgements' => $this->storedAcknowledgements($this->acknowledgements($data)),
            ]);
            $this->schedule->recomputeDayTravel($plan->fresh(['days.items.experience.place', 'trip.journey.destination', 'trip.journey.anchors']), $date);
            $this->revisions->bump($plan);

            return $model->fresh();
        });

        return response()->json(['data' => $this->present($updated)]);
    }

    /**
     * A clock time with no offset is the destination's time, not UTC. It has
     * to be on the day the item is filed under, or it shows on the wrong day.
     */
    private function localStart(Itinerary $itinerary, string $startsAt, string $date, ?string $ambiguousOffset = null): CarbonImmutable
    {
        $timezone = $itinerary->trip->journey->destination->timezone ?? 'UTC';
        $starts = $this->clock->parse($startsAt, $timezone, $ambiguousOffset);

        abort_unless(
            $starts->setTimezone($timezone)->toDateString() === CarbonImmutable::parse($date)->toDateString(),
            422,
            'The start time has to be on the day you chose.',
        );

        return $starts;
    }

    /**
     * A place added without a time. A night-only place starts at 21:00; any
     * other evening place 45 minutes before that day's sunset, or 18:00 where
     * the sun does not set, as the planner does.
     */
    private function laterStart(Itinerary $itinerary, Experience $experience, string $day): CarbonImmutable
    {
        $destination = $itinerary->trip->journey->destination;
        $date = CarbonImmutable::parse($day, $destination->timezone ?? 'UTC');

        $best = array_values(array_filter((array) $experience->best_time_of_day, 'is_string'));
        if ($best !== [] && array_diff($best, ['night']) === []) {
            return $date->setTime(21, 0);
        }

        $sunset = $destination->sunsetOn($date);

        return $sunset !== null ? $sunset->subMinutes(45) : $date->setTime(18, 0);
    }

    /** Without an end, the item runs for the experience's usual length. */
    private function add(
        Request $request,
        Itinerary $itinerary,
        Experience $experience,
        string $date,
        CarbonImmutable $starts,
        ?CarbonImmutable $ends,
        string $reason,
        array $acknowledgements = [],
        mixed $expectedRevision = null,
        bool $acknowledgeRepeat = false,
    ): ItineraryItem {
        $ends ??= $starts->addMinutes($this->visitMinutes($experience));
        $duration = max(1, (int) $starts->diffInMinutes($ends));

        $itinerary->loadMissing('days.items.experience.place', 'days.items.anchor', 'trip.journey.destination', 'trip.journey.anchors');
        $this->assertNoAnchorClash($itinerary, new TimeWindow($starts, $ends));
        $this->assertVisitWindow($itinerary, $experience, $starts, $duration, $acknowledgements, null);

        return DB::transaction(function () use ($request, $itinerary, $experience, $date, $starts, $ends, $reason, $acknowledgements, $expectedRevision, $acknowledgeRepeat, $duration) {
            $this->revisions->lockTrip($itinerary->trip);
            $plan = $this->revisions->lockCurrentPlan($itinerary);
            $this->revisions->assertExpected($plan, $expectedRevision);
            $plan->load(['days.items.experience.place', 'days.items.anchor', 'trip.journey.destination', 'trip.journey.anchors']);
            $this->assertNoAnchorClash($plan, new TimeWindow($starts, $ends));
            $this->assertVisitWindow($plan, $experience, $starts, $duration, $acknowledgements, null);

            $day = $plan->days()->firstOrCreate(
                ['date' => CarbonImmutable::parse($date)->toDateString()],
                ['summary' => 'Added by you'],
            );

            /* Saved without an offset, so a local time must be turned into UTC first. */
            $item = $day->items()->create([
                'kind' => 'experience',
                'experience_id' => $experience->id,
                'title' => $experience->title,
                'starts_at' => $starts->utc(),
                'ends_at' => $ends->utc(),
                'reason' => $reason,
                'sort' => $day->items()->count(),
                'times_in_utc' => true,
                'acknowledgements' => $this->storedAcknowledgements($acknowledgements),
            ]);

            $this->schedule->recomputeDayTravel($plan->fresh(['days.items.experience.place', 'trip.journey.destination', 'trip.journey.anchors']), $day->date->toDateString());
            $this->revisions->bump($plan);

            if ($acknowledgeRepeat) {
                $ids = $this->existingVisits($plan->fresh(['days.items', 'trip.journey.destination']), $experience->id);
                $acks = $plan->repeat_acknowledgements ?? [];
                $acks[strtolower($experience->id)] = array_values(array_unique(array_column($ids, 'entry_id')));
                $plan->update(['repeat_acknowledgements' => $acks]);
            }

            $this->events->record($this->actor($request), 'add_to_itinerary', [
                'subject_type' => 'experience',
                'subject_id' => $experience->id,
            ]);

            return $item;
        });
    }

    private function moveItem(
        Request $request,
        ItineraryItem $model,
        string $date,
        CarbonImmutable $starts,
        ?CarbonImmutable $ends,
        array $acknowledgements,
        mixed $expectedRevision = null,
    ): ItineraryItem {
        $itinerary = $model->day->itinerary;
        $ends ??= $starts->addMinutes(max(1, (int) CarbonImmutable::parse($model->starts_at)->diffInMinutes(CarbonImmutable::parse($model->ends_at))));
        $experience = $model->experience_id
            ? ($model->experience ?? Experience::with('place')->find($model->experience_id))
            : null;
        $originalDate = $model->day->date->toDateString();

        $this->assertNoAnchorClash($itinerary, new TimeWindow($starts, $ends));

        if ($experience !== null) {
            $this->assertVisitWindow(
                $itinerary->loadMissing('days.items.experience.place', 'days.items.anchor', 'trip.journey.destination', 'trip.journey.anchors'),
                $experience,
                $starts,
                max(1, (int) $starts->diffInMinutes($ends)),
                $acknowledgements,
                $model->id,
            );
        }

        return DB::transaction(function () use ($model, $itinerary, $date, $starts, $ends, $experience, $acknowledgements, $expectedRevision, $originalDate) {
            $this->revisions->lockTrip($itinerary->trip);
            $plan = $this->revisions->lockCurrentPlan($itinerary);
            $this->revisions->assertExpected($plan, $expectedRevision);
            $plan->load(['days.items.experience.place', 'trip.journey.destination', 'trip.journey.anchors']);

            if ($experience !== null) {
                $this->assertVisitWindow(
                    $plan,
                    $experience,
                    $starts,
                    max(1, (int) $starts->diffInMinutes($ends)),
                    $acknowledgements,
                    $model->id,
                );
            }

            $day = $plan->days()->firstOrCreate(
                ['date' => CarbonImmutable::parse($date)->toDateString()],
                ['summary' => 'Added by you'],
            );

            $model->update([
                'itinerary_day_id' => $day->id,
                'starts_at' => $starts->utc(),
                'ends_at' => $ends->utc(),
                'times_in_utc' => true,
                'sort' => $day->items()->where('id', '!=', $model->id)->count(),
                'acknowledgements' => $this->storedAcknowledgements($acknowledgements),
            ]);

            $fresh = $plan->fresh(['days.items.experience.place', 'trip.journey.destination', 'trip.journey.anchors']);
            $this->schedule->recomputeDayTravel($fresh, $originalDate);
            if ($originalDate !== CarbonImmutable::parse($date)->toDateString()) {
                $this->schedule->recomputeDayTravel($fresh->fresh(['days.items.experience.place']), CarbonImmutable::parse($date)->toDateString());
            }
            $this->revisions->bump($plan);

            return $model->fresh();
        });
    }

    /**
     * @param  list<string>  $acknowledgements
     */
    private function assertVisitWindow(
        Itinerary $itinerary,
        ?Experience $experience,
        CarbonImmutable $starts,
        int $durationMinutes,
        array $acknowledgements,
        ?string $excludeItemId,
    ): void {
        if ($experience === null) {
            return;
        }

        $evaluated = $this->schedule->evaluate($itinerary, $experience, $starts, $durationMinutes, $excludeItemId, $acknowledgements);
        if ($evaluated['result']['ok']) {
            return;
        }

        throw new ScheduleRejected($evaluated['result'], (int) ($itinerary->edit_revision ?? 0));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function acknowledgements(array $data): array
    {
        $acks = array_values(array_filter(array_map('strval', $data['acknowledgements'] ?? [])));
        if (! empty($data['acknowledge_unconfirmed_hours'])) {
            $acks[] = 'hours_unconfirmed';
        }

        return array_values(array_unique($acks));
    }

    /**
     * @param  list<string>  $acknowledgements
     * @return list<string>
     */
    private function storedAcknowledgements(array $acknowledgements): array
    {
        $known = ['hours_unconfirmed', 'travel_unconfirmed', 'travel_unavailable'];

        return array_values(array_unique(array_values(array_filter(
            $acknowledgements,
            fn (string $code) => in_array($code, $known, true),
        ))));
    }

    /**
     * @return list<string>
     */
    private function restoreAcknowledgements(mixed $stored): array
    {
        if (! is_array($stored)) {
            /* Stops saved before consent was recorded kept hours consent on
               undo. Travel still has to be checked again. */
            return ['hours_unconfirmed'];
        }

        return $this->storedAcknowledgements(array_map('strval', $stored));
    }

    /**
     * @return list<array{entry_id: string, date: string, starts_at: string, title: string}>
     */
    private function existingVisits(Itinerary $itinerary, string $experienceId): array
    {
        $timezone = $itinerary->trip->journey->destination->timezone ?? 'UTC';

        return $itinerary->days
            ->flatMap(fn ($day) => $day->items->map(fn (ItineraryItem $item) => [$day, $item]))
            ->filter(fn (array $pair) => $pair[1]->experience_id === $experienceId && $pair[1]->kind === 'experience')
            ->map(function (array $pair) use ($timezone) {
                [$day, $item] = $pair;

                return [
                    'entry_id' => $item->id,
                    'date' => $day->date->toDateString(),
                    'starts_at' => CarbonImmutable::parse($item->starts_at)->setTimezone($timezone)->toIso8601String(),
                    'title' => $item->title,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  callable(): ItineraryItem  $operation
     */
    private function once(Request $request, ?string $operationId, string $scope, array $body, callable $operation): ItineraryItem
    {
        if ($operationId === null || $operationId === '') {
            return $operation();
        }

        try {
            $result = $this->idempotency->run($scope, $operationId, $body, function () use ($operation) {
                $item = $operation();

                return $this->present($item);
            });
        } catch (\Illuminate\Http\Exceptions\HttpResponseException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            abort(409, $e->getMessage());
        }

        if (! empty($result['replayed'])) {
            $id = $result['response']['id'] ?? null;
            if (is_string($id)) {
                return ItineraryItem::findOrFail($id);
            }
        }

        $id = $result['response']['id'] ?? null;

        return is_string($id) ? ItineraryItem::findOrFail($id) : $operation();
    }

    /**
     * How long a visit is planned for. The preview and the add both use this,
     * so a slot shown as fitting is checked for the same length on add.
     */
    private function visitMinutes(Experience $experience): int
    {
        $minutes = (int) $experience->expected_duration_minutes;

        return $minutes > 0 ? $minutes : 60;
    }

    /**
     * The client's operation id, made the caller's own: two travellers who
     * happen to send the same id must never replay each other's stops. Hashed
     * so it fits the key column whatever the id's length.
     */
    private function operationKey(Request $request, ?string $operationId): ?string
    {
        if ($operationId === null || $operationId === '') {
            return null;
        }

        return hash('sha256', $this->actor($request)->key().'|'.$operationId);
    }

    private function undoCacheKey(string $actorKey, string $token): string
    {
        return 'itinerary.undo:'.$actorKey.':'.$token;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function replayedItem(?string $operationId, string $scope, array $body = []): ?ItineraryItem
    {
        if ($operationId === null || $operationId === '') {
            return null;
        }

        $existing = IdempotencyKey::query()
            ->where('scope', $scope)
            ->where('key', $operationId)
            ->where('status', 'completed')
            ->first();

        if ($existing === null) {
            return null;
        }

        $hash = hash('sha256', json_encode($body, JSON_THROW_ON_ERROR));
        if ($body !== [] && $existing->request_hash !== $hash) {
            abort(409, 'That request key was reused with different details.');
        }

        $id = is_array($existing->response) ? ($existing->response['id'] ?? null) : null;

        return is_string($id) ? ItineraryItem::query()->find($id) : null;
    }

    /**
     * The planner never puts an excluded kind of place in a slot, but a plan
     * made before a rule changed, or any client, can still send one: a market
     * saved as dinner. The same config decides both.
     *
     * @param  list<array{role: string, experience_id: string}>  $stops
     */
    private function assertStopsFitTheirRoles(array $stops): void
    {
        $experiences = Experience::query()
            ->with('place:id,kind')
            ->whereIn('id', array_column($stops, 'experience_id'))
            ->get(['id', 'place_id', 'title'])
            ->keyBy(fn (Experience $experience) => strtolower($experience->id));

        $errors = [];
        foreach ($stops as $i => $stop) {
            $excluded = config("experience.date_night.stops.{$stop['role']}.exclude_kinds", []);
            /* The uuid rule takes either case, the column matches either, and the key is lowercase. */
            $experience = $experiences[strtolower($stop['experience_id'])] ?? null;
            if (in_array($experience?->place?->kind, $excluded, true)) {
                $errors["stops.{$i}.experience_id"] = "{$experience->title} can't be this evening's {$stop['role']}. Refresh the plan for a new one.";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * The evening's stops must run one after another, and must not land on
     * anything already in the trip — a second date night on the same evening
     * included. Fixed commitments are checked separately, with their buffers.
     *
     * @param  list<TimeWindow>  $windows  in order
     */
    private function assertEveningFits(Itinerary $itinerary, array $windows, string $timezone): void
    {
        foreach ($windows as $i => $window) {
            abort_unless($window->isPositive(), 422, 'Each stop has to end after it starts.');
            abort_if($i > 0 && $window->overlaps($windows[$i - 1]), 422, 'The stops of an evening cannot overlap.');
        }

        $existing = ItineraryItem::query()
            ->whereIn('itinerary_day_id', $itinerary->days()->select('id'))
            ->where('kind', '!=', 'anchor')
            /* Rows are saved in UTC; a bound local time would be compared as its clock time. */
            ->where('starts_at', '<', end($windows)->end->utc())
            ->where('ends_at', '>', $windows[0]->start->utc())
            ->orderBy('starts_at')
            ->get();

        foreach ($existing as $item) {
            foreach ($windows as $window) {
                if ($window->overlaps($item->window())) {
                    abort(422, sprintf(
                        'That evening overlaps "%s", already in your trip from %s to %s.',
                        $item->title,
                        $item->starts_at->setTimezone($timezone)->format('H:i'),
                        $item->ends_at->setTimezone($timezone)->format('H:i'),
                    ));
                }
            }
        }
    }

    /** Acceptance 56: an itinerary never overlaps a fixed anchor. */
    private function assertNoAnchorClash(Itinerary $itinerary, TimeWindow $window): void
    {
        $anchors = $itinerary->trip->journey->anchors;

        foreach ($anchors as $anchor) {
            /** @var JourneyAnchor $anchor */
            if ($window->overlaps($anchor->blockedWindow())) {
                abort(422, sprintf(
                    'That time clashes with "%s", which runs %s to %s.',
                    $anchor->title,
                    $anchor->starts_at->format('H:i'),
                    $anchor->ends_at->format('H:i'),
                ));
            }
        }
    }

    private function assertOwned(Request $request, Itinerary $itinerary): void
    {
        $actor = $this->actor($request);
        $trip = $itinerary->trip;

        $owned = $actor->userId !== null
            ? $trip->user_id === $actor->userId
            : $trip->user_id === null && $trip->guest_session_id === $actor->guestSessionId;

        abort_unless($owned, 404);
    }

    private function present(ItineraryItem $item): array
    {
        return [
            'id' => $item->id,
            'kind' => $item->kind,
            'title' => $item->title,
            'experience_id' => $item->experience_id,
            'starts_at' => $item->starts_at->toIso8601String(),
            'ends_at' => $item->ends_at->toIso8601String(),
            'locked' => $item->locked,
            'reason' => $item->reason,
        ];
    }
}
