<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Bookings\Models\IdempotencyKey;
use App\Domains\ExternalSources\Contracts\RoutingProvider;
use App\Domains\ExternalSources\DTO\TravelEstimate;
use App\Domains\ExternalSources\Providers\EstimatorRoutingProvider;
use App\Domains\Identity\Models\GuestSession;
use App\Domains\Journeys\Models\Journey;
use App\Domains\Shared\ValueObjects\Actor;
use App\Domains\Shared\ValueObjects\GeoPoint;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\Trip;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

/**
 * PR99-07 / PR99-08, server side: what an app needs from the API to recover a
 * build after it has been restarted, signed in, or edited meanwhile.
 */
class GenerationRecoveryTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    private GuestSession $guest;

    private Journey $journey;

    private ?\Closure $edit = null;

    private bool $edited = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-03-01 08:00:00', 'UTC'));
        $this->app->instance(RoutingProvider::class, $this->routingThatCanBeInterrupted());
        $city = $this->destination();
        foreach (['Museum', 'Garden', 'Gallery', 'Tower'] as $title) {
            $this->experience($city, ['title' => $title]);
        }
        $this->guest = GuestSession::create(['token' => Str::random(40)]);
        $this->journey = Journey::create([
            'guest_session_id' => $this->guest->id,
            'destination_id' => $city->id,
            'reason' => 'holiday',
            'starts_on' => '2027-03-02',
            'ends_on' => '2027-03-03',
            'adults' => 2,
        ]);
    }

    /** REC10: a build made as a guest is still found, and replayed, after signing in. */
    public function test_an_operation_survives_the_guest_signing_in(): void
    {
        $trip = $this->trip();
        $made = $this->build($trip, 'op-guest')->assertCreated()->json('data.id');

        $token = $this->postJson('/api/auth/register', [
            'name' => 'Test Traveller', 'email' => 'recovery@example.test', 'password' => 'correct-horse-battery',
        ], $this->headers())->assertSuccessful()->json('token');
        $signedIn = ['Authorization' => 'Bearer '.$token];

        $this->getJson("/api/trips/{$trip->id}/generation-operations/op-guest", $signedIn)->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.itinerary_id', $made);

        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", ['operation_id' => 'op-guest'], $signedIn)
            ->assertOk()->assertJsonPath('data.id', $made)->assertJsonPath('meta.replayed', true);
        $this->assertSame(1, Itinerary::where('trip_id', $trip->id)->count());
    }

    /** A build whose process died is reported as such, so the app may send the same id again. */
    public function test_status_says_when_a_running_operation_is_no_longer_alive(): void
    {
        $trip = $this->trip();
        $key = IdempotencyKey::create([
            'scope' => 'generate-itinerary',
            'key' => hash('sha256', (new Actor(guestSessionId: $this->guest->id))->key().'|'.$trip->id.'|op-dead'),
            'request_hash' => hash('sha256', json_encode([], JSON_THROW_ON_ERROR)),
            'status' => 'in_progress',
            'locked_at' => CarbonImmutable::now()->subSeconds(20),
            'response' => ['lease' => 'worker'],
        ]);
        $path = "/api/trips/{$trip->id}/generation-operations/op-dead";
        $this->getJson($path, $this->headers())->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.stale', false);

        $key->update(['locked_at' => CarbonImmutable::now()->subMinutes(10)]);
        $this->getJson($path, $this->headers())->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.stale', true);
    }

    /** REC20: a plan built for the old answers is not published over edited ones. */
    public function test_a_journey_edited_during_the_build_keeps_the_previous_plan(): void
    {
        $trip = $this->trip();
        $previous = $this->build($trip, 'op-1')->assertCreated()->json('data.id');

        $this->whilePlanning(fn () => Journey::whereKey($this->journey->id)->update(['ends_on' => '2027-03-05']));
        $response = $this->build($trip, 'op-2');
        $this->assertTrue($this->edited, 'The edit landed while the plan was being made.');
        $response->assertStatus(409)
            ->assertJsonPath('code', 'journey_changed')->assertJsonPath('retryable', true);

        $this->assertSame($previous, Itinerary::where('trip_id', $trip->id)->where('is_current', true)->value('id'));
        $this->assertSame(1, Itinerary::where('trip_id', $trip->id)->count(), 'Nothing half made is left behind.');
        $this->getJson("/api/trips/{$trip->id}/generation-operations/op-2", $this->headers())->assertJsonPath('data.status', 'failed');

        /* The next build is for the edited dates. */
        $days = $this->build($trip, 'op-3')->assertCreated()->json('data.days');
        $this->assertSame('2027-03-05', end($days)['date']);
    }

    /** A commitment added during the build counts as an edit: the plan was not built around it. */
    public function test_a_commitment_added_during_the_build_keeps_the_previous_plan(): void
    {
        $trip = $this->trip();
        $this->build($trip, 'op-1')->assertCreated();

        $this->whilePlanning(fn () => $this->journey->anchors()->create([
            'type' => 'meeting', 'title' => 'Meeting',
            'starts_at' => '2027-03-02 13:00:00', 'ends_at' => '2027-03-02 14:00:00',
        ]));
        $response = $this->build($trip, 'op-2');
        $this->assertTrue($this->edited, 'The edit landed while the plan was being made.');
        $response->assertStatus(409)->assertJsonPath('code', 'journey_changed');
    }

    /** The app compares this to tell an edited trip from the one a build was asked for. */
    public function test_the_journey_revision_moves_only_when_its_answers_do(): void
    {
        $path = "/api/journeys/{$this->journey->id}";
        $first = $this->getJson($path, $this->headers())->assertOk()->json('data.revision');
        $this->assertIsString($first);
        $this->assertSame($first, $this->getJson($path, $this->headers())->json('data.revision'));

        $this->patchJson($path, ['title' => 'A new name'], $this->headers())->assertOk()->assertJsonPath('data.revision', $first);
        $moved = $this->patchJson($path, ['ends_on' => '2027-03-04'], $this->headers())->assertOk()->json('data.revision');
        $this->assertNotSame($first, $moved);
        $this->assertSame($moved, $this->getJson($path, $this->headers())->json('data.revision'));

        $created = $this->postJson('/api/journeys', ['destination_id' => $this->journey->destination_id, 'reason' => 'holiday'], $this->headers())->assertCreated()->json('data');
        $this->assertSame($created['revision'], $this->getJson("/api/journeys/{$created['id']}", $this->headers())->json('data.revision'));
    }

    /** REC19: asking for the journey's trip again after a lost answer gives the same trip. */
    public function test_a_retried_trip_creation_returns_the_same_trip(): void
    {
        $body = ['journey_id' => $this->journey->id, 'reuse_existing' => true];
        $first = $this->postJson('/api/trips', $body, $this->headers())->assertCreated()->json('data.id');
        $this->postJson('/api/trips', $body, $this->headers())->assertOk()->assertJsonPath('data.id', $first);
        $this->assertSame(1, Trip::where('journey_id', $this->journey->id)->count());

        /* Installed apps that do not send the flag keep today's behaviour. */
        $this->postJson('/api/trips', ['journey_id' => $this->journey->id], $this->headers())->assertCreated();
        $this->assertSame(2, Trip::where('journey_id', $this->journey->id)->count());

        /* Never somebody else's journey. */
        $other = GuestSession::create(['token' => Str::random(40)]);
        $this->postJson('/api/trips', $body, ['X-Guest-Token' => $other->token])->assertNotFound();
    }

    /*
     * PR99-12 / PR99-13: what the app relies on to know which plan is the
     * trip's own. The app shows a plan only after reading the trip, and keeps
     * nothing the server marks as not current.
     */

    /** API-CURRENT-01: the trip carries its current plan, marked so, with the identity the app compares. */
    public function test_the_trip_carries_its_current_plan_and_its_identity(): void
    {
        $trip = $this->trip();
        $made = $this->build($trip, 'op-1')->assertCreated()->json('data');

        $shown = $this->getJson("/api/trips/{$trip->id}", $this->headers())->assertOk()->json('data.itinerary');
        $this->assertSame($made['id'], $shown['id']);
        $this->assertTrue($shown['is_current']);
        $this->assertSame(1, $shown['version']);
        $this->assertSame(0, $shown['edit_revision']);
    }

    /** API-CURRENT-02: a newer build replaces the plan the trip shows, with a higher version, and leaves one current plan. */
    public function test_a_newer_build_replaces_the_plan_the_trip_shows(): void
    {
        $trip = $this->trip();
        $first = $this->build($trip, 'op-1')->json('data.id');
        $second = $this->build($trip, 'op-2')->assertCreated()->json('data');

        $shown = $this->getJson("/api/trips/{$trip->id}", $this->headers())->json('data.itinerary');
        $this->assertSame($second['id'], $shown['id']);
        $this->assertSame(2, $shown['version']);
        $this->assertNotSame($first, $shown['id']);
        $this->assertSame(1, Itinerary::where('trip_id', $trip->id)->where('is_current', true)->count());
    }

    /** API-CURRENT-03: replaying the older operation answers with its plan marked not current, and changes nothing. */
    public function test_replaying_an_older_operation_says_its_plan_is_not_current(): void
    {
        $trip = $this->trip();
        $first = $this->build($trip, 'op-1')->json('data.id');
        $second = $this->build($trip, 'op-2')->json('data.id');

        $this->build($trip, 'op-1')->assertOk()
            ->assertJsonPath('data.id', $first)
            ->assertJsonPath('data.is_current', false)
            ->assertJsonPath('meta.replayed', true);

        $this->getJson("/api/trips/{$trip->id}", $this->headers())->assertJsonPath('data.itinerary.id', $second);
        $this->assertSame(2, Itinerary::where('trip_id', $trip->id)->count());
    }

    /** API-CURRENT-04: the status of a replaced operation names its plan and says it is no longer current. */
    public function test_the_status_of_a_replaced_operation_says_it_is_not_current(): void
    {
        $trip = $this->trip();
        $first = $this->build($trip, 'op-1')->json('data.id');
        $path = "/api/trips/{$trip->id}/generation-operations/op-1";
        $this->getJson($path, $this->headers())->assertJsonPath('data.is_current', true);

        $this->build($trip, 'op-2');

        $this->getJson($path, $this->headers())->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.itinerary_id', $first)
            ->assertJsonPath('data.is_current', false);
    }

    /** API-CURRENT-05: reading the trip and the status, however often, never promotes an older plan. */
    public function test_reading_never_promotes_an_older_plan(): void
    {
        $trip = $this->trip();
        $this->build($trip, 'op-1');
        $second = $this->build($trip, 'op-2')->json('data.id');

        for ($read = 0; $read < 3; $read++) {
            $this->getJson("/api/trips/{$trip->id}/generation-operations/op-1", $this->headers())->assertOk();
            $this->getJson("/api/trips/{$trip->id}", $this->headers())->assertJsonPath('data.itinerary.id', $second);
        }
        $this->assertSame([$second], Itinerary::where('trip_id', $trip->id)->where('is_current', true)->pluck('id')->map(fn ($id) => (string) $id)->all());
    }

    /**
     * API-CURRENT-06: accepting an earlier plan makes a lower version current
     * again, with a higher edit revision. This is why the app does not order
     * plans by version alone, and why it re-reads the trip.
     */
    public function test_accepting_an_earlier_plan_makes_a_lower_version_current(): void
    {
        $trip = $this->trip();
        $first = $this->build($trip, 'op-1')->json('data.id');
        $this->build($trip, 'op-2');

        $this->postJson("/api/trips/{$trip->id}/itineraries/{$first}/accept", [], $this->headers())->assertOk();

        $shown = $this->getJson("/api/trips/{$trip->id}", $this->headers())->json('data.itinerary');
        $this->assertSame($first, $shown['id']);
        $this->assertSame(1, $shown['version']);
        $this->assertTrue($shown['is_current']);
        $this->assertGreaterThan(0, $shown['edit_revision']);
        $this->getJson("/api/trips/{$trip->id}/generation-operations/op-2", $this->headers())->assertJsonPath('data.is_current', false);
    }

    /** API-CURRENT-07: another traveller can read neither the trip nor the operation. */
    public function test_another_traveller_cannot_read_the_plan_or_its_operation(): void
    {
        $trip = $this->trip();
        $this->build($trip, 'op-1');
        $stranger = ['X-Guest-Token' => GuestSession::create(['token' => Str::random(40)])->token];

        $this->getJson("/api/trips/{$trip->id}", $stranger)->assertNotFound();
        $this->getJson("/api/trips/{$trip->id}/generation-operations/op-1", $stranger)->assertNotFound();
    }

    private function trip(): Trip
    {
        return Trip::create(['guest_session_id' => $this->guest->id, 'journey_id' => $this->journey->id, 'title' => 'Testville']);
    }

    private function headers(): array
    {
        return ['X-Guest-Token' => $this->guest->token];
    }

    private function build(Trip $trip, string $operation): TestResponse
    {
        return $this->postJson("/api/trips/{$trip->id}/generate-itinerary", ['operation_id' => $operation], $this->headers());
    }

    /** Runs once, at the first travel estimate: after the build has read the journey, before it is saved. */
    private function whilePlanning(\Closure $edit): void
    {
        $this->edit = $edit;
    }

    /** Installed before the first request, because the router keeps the controller it resolved. */
    private function routingThatCanBeInterrupted(): RoutingProvider
    {
        $interrupt = function (): void {
            $edit = $this->edit;
            $this->edit = null;
            if ($edit !== null) {
                $edit();
                $this->edited = true;
            }
        };

        return new class(app(EstimatorRoutingProvider::class), $interrupt) implements RoutingProvider
        {
            public function __construct(private EstimatorRoutingProvider $inner, private \Closure $interrupt) {}

            public function key(): string
            {
                return $this->inner->key();
            }

            public function attribution(): string
            {
                return $this->inner->attribution();
            }

            public function estimate(GeoPoint $from, GeoPoint $to, string $walkingTolerance = 'medium'): TravelEstimate
            {
                ($this->interrupt)();

                return $this->inner->estimate($from, $to, $walkingTolerance);
            }
        };
    }
}
