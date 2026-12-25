<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Bookings\Models\IdempotencyKey;
use App\Domains\Bookings\Services\IdempotencyGuard;
use App\Domains\Bookings\Services\IdempotencyLease;
use App\Domains\Bookings\Services\LeaseLost;
use App\Domains\Identity\Models\GuestSession;
use App\Domains\Itineraries\Services\ItineraryDayPresenter;
use App\Domains\Itineraries\Services\ItineraryPlanner;
use App\Domains\Itineraries\Services\ItineraryReplanner;
use App\Domains\Itineraries\Services\PlanReviewService;
use App\Domains\Itineraries\Services\RepeatAcknowledgementMap;
use App\Domains\Journeys\Models\Journey;
use App\Domains\Places\Support\ImageUrl;
use App\Domains\Shared\ValueObjects\Actor;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\ItineraryDay;
use App\Domains\Trips\Models\Trip;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TripController extends ApiController
{
    private const GENERATION_STALE_AFTER_SECONDS = 300;

    public function __construct(
        private readonly ItineraryPlanner $planner,
        private readonly ItineraryReplanner $replanner,
        private readonly PlanReviewService $planReview,
        private readonly RepeatAcknowledgementMap $repeatAcks,
        private readonly ItineraryDayPresenter $days,
        private readonly IdempotencyGuard $idempotency,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'journey_id' => ['required', 'uuid', 'exists:journeys,id'],
            'title' => ['sometimes', 'string', 'max:160'],
            'reuse_existing' => ['sometimes', 'boolean'],
        ]);

        $actor = $this->actor($request);
        $journey = Journey::with('destination')->ownedBy($actor)->findOrFail($data['journey_id']);

        $create = fn (): Trip => Trip::create(array_merge($actor->ownerAttributes(), [
            'journey_id' => $journey->id,
            'title' => $data['title'] ?? $journey->destination->name,
        ]));

        if (! ($data['reuse_existing'] ?? false)) {
            return response()->json(['data' => $this->present($create())], 201);
        }

        /* The app wants the journey's trip, whether or not an earlier answer
           was lost. The journey row serialises simultaneous requests. */
        [$trip, $created] = DB::transaction(function () use ($actor, $journey, $create): array {
            Journey::query()->whereKey($journey->getKey())->lockForUpdate()->first();
            $existing = Trip::query()->ownedBy($actor)->where('journey_id', $journey->id)->latest('updated_at')->latest('id')->lockForUpdate()->first();

            return $existing === null ? [$create(), true] : [$existing, false];
        });

        return response()->json(['data' => $this->present($trip)], $created ? 201 : 200);
    }

    public function show(Request $request, string $trip): JsonResponse
    {
        return response()->json(['data' => $this->present($this->find($request, $trip))]);
    }

    public function generateItinerary(Request $request, string $trip): JsonResponse
    {
        $model = $this->find($request, $trip);

        $options = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'day_start' => ['sometimes', 'date_format:H:i'],
            'day_end' => ['sometimes', 'date_format:H:i'],
            'lat' => ['sometimes', 'numeric'],
            'lng' => ['sometimes', 'numeric'],
            'operation_id' => ['sometimes', 'string', 'max:100'],
        ]);
        $operationId = $options['operation_id'] ?? null;
        unset($options['operation_id']);

        if (isset($options['from'], $options['to'])) {
            $this->assertPlannableSpan($options['from'], $options['to'], 'to');
        }

        $generate = function (?IdempotencyLease $lease = null) use ($request, $model, $options): Itinerary {
            $previous = $model->currentItinerary()?->load(['days.items', 'trip.journey.destination']);
            /* Fenced: the result is recorded as this operation's in the same
               transaction that publishes it, and only if this worker still
               owns the operation. A worker taken over as stale rolls back. */
            $itinerary = $this->planner->generate(
                $this->actor($request),
                $model,
                $options,
                $lease === null ? null : fn (Itinerary $plan) => $lease->completeWithin(['itinerary_id' => (string) $plan->id]),
            );
            $mapped = $this->repeatAcks->remap($previous, $itinerary->load(['days.items', 'trip.journey.destination']));
            if ($mapped !== []) {
                $itinerary->update(['repeat_acknowledgements' => $mapped]);
            }

            return $itinerary;
        };

        /* A retry after a lost response names the same operation: it gets the
           plan the first attempt made, never a second one. */
        if ($operationId === null || $operationId === '') {
            $itinerary = $generate();
            $replayed = false;
        } else {
            try {
                $result = $this->idempotency->run(
                    'generate-itinerary',
                    $this->operationKey($this->actor($request), $model, $operationId),
                    $options,
                    fn (IdempotencyLease $lease) => ['itinerary_id' => (string) $generate($lease)->id],
                    null,
                    /* A build is bounded well under this; a key still in
                       progress after it belongs to a process that died. */
                    self::GENERATION_STALE_AFTER_SECONDS,
                    leased: true,
                );
            } catch (LeaseLost) {
                Log::info('itinerary.generation', ['outcome' => 'lease_lost']);

                return response()->json([
                    'code' => 'generation_superseded',
                    'message' => 'A newer attempt took over this plan. Check your trip for the result.',
                    'retryable' => true,
                ], 409);
            } catch (HttpResponseException|\PDOException $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                if (! str_starts_with($e->getMessage(), 'Idempotency key')) {
                    throw $e;
                }

                Log::info('itinerary.generation', ['outcome' => 'duplicate_refused']);

                return response()->json([
                    'code' => str_contains($e->getMessage(), 'different request') ? 'operation_reused' : 'generation_in_progress',
                    'message' => str_contains($e->getMessage(), 'different request')
                        ? 'This request id was already used for different trip dates.'
                        : 'This plan is still being made. Check your trip before trying again.',
                    'retryable' => ! str_contains($e->getMessage(), 'different request'),
                ], 409);
            }
            $itinerary = Itinerary::where('trip_id', $model->id)->findOrFail($result['response']['itinerary_id']);
            $replayed = (bool) $result['replayed'];
        }
        Log::info('itinerary.generation', ['outcome' => $replayed ? 'replayed' : 'completed']);

        return response()->json([
            'data' => $this->presentItinerary($itinerary->fresh(['days.items'])),
            'meta' => ['replayed' => $replayed],
        ], $replayed ? 200 : 201);
    }

    /**
     * Where one generation request stands, for a client that lost the
     * response. Scoped to the caller and the trip by the same key the
     * request used, so another traveller's operation id finds nothing.
     */
    public function generationOperation(Request $request, string $trip, string $operation): JsonResponse
    {
        $model = $this->find($request, $trip);
        $key = IdempotencyKey::query()
            ->where('scope', 'generate-itinerary')
            ->where('key', $this->operationKey($this->actor($request), $model, $operation))
            ->first();

        Log::info('itinerary.generation_status', ['status' => $key->status ?? 'unknown']);

        if ($key === null) {
            return response()->json(['data' => ['operation_id' => $operation, 'status' => 'unknown', 'itinerary_id' => null]]);
        }

        if ($key->status === 'in_progress') {
            /* Stale: its worker died, so sending the same id again takes it over. */
            return response()->json(['data' => [
                'operation_id' => $operation,
                'status' => 'in_progress',
                'itinerary_id' => null,
                'is_current' => false,
                'stale' => $key->locked_at !== null && $key->locked_at->copy()->addSeconds(self::GENERATION_STALE_AFTER_SECONDS)->isPast(),
            ]]);
        }

        $itineraryId = $key->status === 'completed' ? ($key->response['itinerary_id'] ?? null) : null;

        return response()->json(['data' => [
            'operation_id' => $operation,
            'status' => $key->status,
            'itinerary_id' => $itineraryId,
            'is_current' => $itineraryId !== null && Itinerary::whereKey($itineraryId)->where('trip_id', $model->id)->where('is_current', true)->exists(),
        ]]);
    }

    /**
     * An operation belongs to whoever sent it. A guest who has since signed
     * in is the same traveller (AdoptGuestSession moved the trip), so the
     * operation they started as a guest is still theirs: without this it
     * would look unknown, and be built a second time.
     */
    private function operationKey(Actor $actor, Trip $trip, string $operation): string
    {
        $key = fn (Actor $owner): string => hash('sha256', $owner->key().'|'.$trip->id.'|'.$operation);
        $own = $key($actor);
        if ($actor->userId === null) {
            return $own;
        }

        $asGuest = GuestSession::query()->where('promoted_user_id', $actor->userId)->pluck('id')
            ->map(fn ($id) => $key(new Actor(guestSessionId: (string) $id)))->all();
        if ($asGuest === []) {
            return $own;
        }

        return IdempotencyKey::query()->where('scope', 'generate-itinerary')->whereIn('key', $asGuest)->value('key') ?? $own;
    }

    /** Spec s8.3 — propose changes, never apply them silently. */
    public function replan(Request $request, string $trip): JsonResponse
    {
        $model = $this->find($request, $trip);
        $result = $this->replanner->propose($this->actor($request), $model, $request->all());

        return response()->json([
            'data' => [
                'message' => $result['message'],
                'trigger' => $result['trigger'],
                'changes' => $result['changes'],
                'blocked_by_confirmed_bookings' => $result['blocked_by_confirmed_bookings'] ?? [],
                'proposal' => $result['proposal'] === null ? null : $this->presentItinerary($result['proposal']),
            ],
        ]);
    }

    public function acceptReplan(Request $request, string $trip, string $itinerary): JsonResponse
    {
        $model = $this->find($request, $trip);
        $proposal = Itinerary::where('trip_id', $model->id)->findOrFail($itinerary);

        return response()->json(['data' => $this->presentItinerary($this->replanner->accept($model, $proposal))]);
    }

    /**
     * Deterministic advice over the latest saved plan. Never reports all-clear
     * when the check did not complete successfully.
     *
     * The answer always names the plan it describes (trip_id, itinerary_id,
     * revision) and carries an explicit `status`: complete, partial, failed or
     * no_plan. A client may send the identity it is displaying as optional
     * `itinerary_id` and `revision`; when the saved plan has moved on, the
     * answer is the same 409 stale_revision that edits already use, so advice
     * for one schedule is never shown against another. The identity is only
     * compared, never used to select a plan: the plan is always the caller's
     * own trip's current itinerary.
     */
    public function review(Request $request, string $trip): JsonResponse
    {
        $expected = $this->expectedIdentity($request);
        $model = $this->find($request, $trip);
        $itinerary = $model->currentItinerary();

        if ($itinerary === null) {
            return response()->json([
                'data' => [
                    'status' => 'no_plan',
                    'checked_at' => now()->toIso8601String(),
                    'coverage' => 'complete',
                    'issues' => [],
                    'summary' => 'There is no saved plan to review yet.',
                    'all_clear' => false,
                    'entries_checked' => 0,
                    'writes' => 0,
                    'timing_issue_count' => 0,
                    'repeat_issue_count' => 0,
                    'hard_conflict_count' => 0,
                    'warning_count' => 0,
                    'trip_id' => $model->id,
                    'itinerary_id' => null,
                    'revision' => null,
                    'retryable' => false,
                ],
            ]);
        }

        if ($stale = $this->staleAgainst($itinerary, $expected)) {
            return $stale;
        }

        return $this->assess($model, $itinerary);
    }

    public function acknowledgeRepeats(Request $request, string $trip): JsonResponse
    {
        $data = $request->validate([
            'entry_ids' => ['required', 'array', 'min:1'],
            'entry_ids.*' => ['uuid'],
        ]);
        $expected = $this->expectedIdentity($request);

        $model = $this->find($request, $trip);
        $itinerary = $model->currentItinerary();
        abort_if($itinerary === null, 422, 'There is no saved plan to review yet.');

        /* Acknowledging repeats from advice about another schedule would
           approve visits the traveller has not seen. */
        if ($stale = $this->staleAgainst($itinerary, $expected)) {
            return $stale;
        }

        $this->planReview->acknowledgeRepeats($itinerary, $data['entry_ids']);

        $fresh = $itinerary->fresh(['days.items', 'trip.journey.destination', 'trip.journey.anchors']);

        return $this->assess($model, $fresh ?? $itinerary);
    }

    /**
     * @return array{itinerary_id: ?string, revision: ?int}
     */
    private function expectedIdentity(Request $request): array
    {
        $data = $request->validate([
            'itinerary_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'revision' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        return [
            'itinerary_id' => isset($data['itinerary_id']) ? (string) $data['itinerary_id'] : null,
            'revision' => isset($data['revision']) ? (int) $data['revision'] : null,
        ];
    }

    /**
     * @param  array{itinerary_id: ?string, revision: ?int}  $expected
     */
    private function staleAgainst(Itinerary $itinerary, array $expected): ?JsonResponse
    {
        $revision = (int) ($itinerary->edit_revision ?? 0);
        $mismatch = ($expected['itinerary_id'] !== null && strtolower($expected['itinerary_id']) !== strtolower((string) $itinerary->id))
            || ($expected['revision'] !== null && $expected['revision'] !== $revision);

        return $mismatch ? $this->staleResponse($itinerary->id, $revision) : null;
    }

    private function staleResponse(?string $itineraryId, int $revision): JsonResponse
    {
        return response()->json([
            'code' => 'stale_revision',
            'message' => 'The plan changed. Refresh and try again.',
            'revision' => $revision,
            'itinerary_id' => $itineraryId,
        ], 409);
    }

    /**
     * Run the read-only check and confirm the plan did not change underneath
     * it. The itinerary row is re-read after evaluation: if another save moved
     * the revision or replaced the current plan while entries were being read,
     * the advice could mix two schedules, so it is refused as stale instead.
     */
    private function assess(Trip $trip, Itinerary $itinerary): JsonResponse
    {
        $revision = (int) ($itinerary->edit_revision ?? 0);

        try {
            $review = $this->planReview->review($itinerary);
        } catch (\Throwable $e) {
            $errorId = (string) Str::uuid();

            /* Once, with an opaque reference and the failure's type and
               location. Not the message: it can carry SQL bindings, venue
               names or times from the traveller's plan. */
            Log::error('plan_review_failed', [
                'error_id' => $errorId,
                'exception' => $e::class,
                'at' => basename($e->getFile()).':'.$e->getLine(),
                'trip_id' => $trip->id,
            ]);

            return response()->json([
                'data' => [
                    'status' => 'failed',
                    'checked_at' => now()->toIso8601String(),
                    /* Kept for clients that predate `status`: partial with no
                       issues and all_clear false already reads as "not checked". */
                    'coverage' => 'partial',
                    'issues' => [],
                    'unverified' => [],
                    'summary' => 'The plan check did not finish. Nothing was marked as clear.',
                    'all_clear' => false,
                    'entries_checked' => 0,
                    'writes' => 0,
                    'timing_issue_count' => 0,
                    'repeat_issue_count' => 0,
                    'hard_conflict_count' => 0,
                    'warning_count' => 0,
                    'trip_id' => $trip->id,
                    'itinerary_id' => $itinerary->id,
                    'revision' => $revision,
                    'retryable' => true,
                    'error_id' => $errorId,
                ],
            ]);
        }

        $after = Itinerary::query()->whereKey($itinerary->id)->first(['id', 'trip_id', 'is_current', 'edit_revision']);
        if ($after === null || ! $after->is_current || (int) ($after->edit_revision ?? 0) !== $revision) {
            $current = $trip->currentItinerary();

            return $this->staleResponse($current?->id, (int) ($current?->edit_revision ?? 0));
        }

        return response()->json(['data' => array_merge($review, [
            'status' => $review['coverage'] === 'complete' ? 'complete' : 'partial',
            'trip_id' => $trip->id,
            'itinerary_id' => $itinerary->id,
            'revision' => $revision,
            'retryable' => false,
        ])]);
    }

    private function find(Request $request, string $id): Trip
    {
        return Trip::with('journey.destination')->ownedBy($this->actor($request))->findOrFail($id);
    }

    private function present(Trip $trip): array
    {
        $itinerary = $trip->currentItinerary()?->load('days.items.experience.place');

        return [
            'id' => $trip->id,
            'title' => $trip->title,
            'status' => $trip->status,
            'journey_id' => $trip->journey_id,
            'itinerary' => $itinerary === null ? null : $this->presentItinerary($itinerary),
        ];
    }

    private function presentItinerary(Itinerary $itinerary): array
    {
        $itinerary->loadMissing('days.items.experience.place');

        return [
            'id' => $itinerary->id,
            'version' => $itinerary->version,
            'edit_revision' => (int) ($itinerary->edit_revision ?? 0),
            'is_current' => $itinerary->is_current,
            'generated_at' => $itinerary->generated_at->toIso8601String(),
            'engine_version' => $itinerary->engine_version,
            'objective_value' => $itinerary->objective_value,
            'days' => $itinerary->days->map(function (ItineraryDay $day) {
                $presented = $this->days->present($day);

                return [
                    'id' => $day->id,
                    'date' => $day->date->toDateString(),
                    'summary' => $presented['summary'],
                    /* Same population the timeline renders — never a cached summary. */
                    'stop_count' => $presented['stop_count'],
                    'experience_count' => $presented['experience_count'],
                    'anchor_count' => $presented['anchor_count'],
                    'count_label' => $presented['count_label'],
                    'items' => $day->items->map(fn ($item) => [
                        'id' => $item->id,
                        'kind' => $item->kind,
                        'title' => $item->title,
                        'starts_at' => $item->starts_at->toIso8601String(),
                        'ends_at' => $item->ends_at->toIso8601String(),
                        'travel_minutes_from_previous' => $item->travel_minutes_from_previous,
                        'travel_mode' => $item->travel_mode,
                        'locked' => $item->locked,
                        'score' => $item->score,
                        'reason' => $item->reason,
                        'experience' => $item->experience === null ? null : [
                            'id' => $item->experience->id,
                            'title' => $item->experience->title,
                            'image_url' => ImageUrl::forClient($item->experience->image_url),
                            'lat' => $item->experience->place?->lat,
                            'lng' => $item->experience->place?->lng,
                        ],
                    ])->all(),
                ];
            })->all(),
        ];
    }
}
