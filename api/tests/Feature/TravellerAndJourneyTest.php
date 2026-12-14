<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Identity\Models\GuestSession;
use App\Domains\Journeys\Models\Journey;
use App\Domains\Shared\ValueObjects\Actor;
use App\Domains\TravellerProfile\Models\TravellerProfile;
use App\Domains\TravellerProfile\Services\TravellerProfileService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Acceptance 52: a traveller can create a profile with interests, budget and pace.
 * Acceptance 53: a journey can store reason, companions, mission and anchors.
 */
class TravellerAndJourneyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_a_traveller_profile_stores_interests_budget_and_pace(): void
    {
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');

        $response = $this->patchJson('/api/traveller/profile', [
            'interests' => ['history' => 91, 'food' => 86, 'architecture' => 78, 'nightlife' => 31],
            'travel_pace' => 'moderate',
            'walking_tolerance' => 'medium',
            'budget_level' => 'moderate',
            'daily_experience_budget_minor' => 3500,
        ], ['X-Guest-Token' => $token]);

        $response->assertOk();
        $this->assertSame('moderate', $response->json('data.travel_pace'));
        $this->assertSame('medium', $response->json('data.walking_tolerance'));
        $this->assertSame(3500, $response->json('data.daily_experience_budget.minor'));
        $this->assertSame('history', $response->json('data.interests.0.interest'));
    }

    public function test_a_new_profile_does_not_present_preferences_nobody_chose(): void
    {
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');

        $profile = $this->getJson('/api/traveller/profile', ['X-Guest-Token' => $token]);

        $profile->assertOk();
        $profile->assertJsonPath('data.walking_tolerance', null);
        $profile->assertJsonPath('data.currency', null);
        $profile->assertJsonPath('data.food_adventurousness', null);
    }

    public function test_experience_dna_summarises_the_profile_in_plain_language(): void
    {
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');

        $this->patchJson('/api/traveller/profile', [
            'interests' => ['history' => 91, 'food' => 86, 'architecture' => 78],
            'travel_pace' => 'moderate',
            'daily_experience_budget_minor' => 3500,
        ], ['X-Guest-Token' => $token]);

        $dna = $this->getJson('/api/traveller/experience-dna', ['X-Guest-Token' => $token]);

        $dna->assertOk();
        $this->assertSame('Curious Explorer', $dna->json('data.travel_style'));
        $this->assertSame('3 major experiences a day', $dna->json('data.preferred_pace'));
        $this->assertSame(91, $dna->json('data.interests.0.percent'));
        $this->assertTrue($dna->json('data.is_complete'));
    }

    public function test_a_journey_stores_reason_companions_mission_and_anchors(): void
    {
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');
        $destinationId = $this->getJson('/api/destinations?q=rome')->json('data.0.id');

        $journey = $this->postJson('/api/journeys', [
            'destination_id' => $destinationId,
            'reason' => 'anniversary',
            'adults' => 2,
            'children' => 0,
            'familiarity' => 'once',
            'budget_total_minor' => 80000,
            'mission_text' => 'A romantic few days. We want one really memorable dinner and to avoid very crowded tours.',
            'must_do' => ['Pantheon'],
            'avoid' => ['nightclubs'],
        ], ['X-Guest-Token' => $token]);

        $journey->assertCreated();
        $this->assertSame('anniversary', $journey->json('data.reason'));
        $this->assertSame('Anniversary', $journey->json('data.reason_label'));
        $this->assertContains('romantic', array_column($journey->json('data.mission_goals'), 'goal'));
        $this->assertContains('memorable_dining', array_column($journey->json('data.mission_goals'), 'goal'));

        $journeyId = $journey->json('data.id');

        $anchor = $this->postJson("/api/journeys/{$journeyId}/anchors", [
            'type' => 'restaurant',
            'title' => 'Anniversary dinner',
            'starts_at' => '2026-10-10T20:00:00+02:00',
            'ends_at' => '2026-10-10T22:30:00+02:00',
            'buffer_before_minutes' => 30,
        ], ['X-Guest-Token' => $token]);

        $anchor->assertCreated();

        /* The anchor's protected window starts before the booking itself:
           30 minutes of the traveller's own buffer plus the engine's safety margin. */
        $this->assertTrue(
            strtotime($anchor->json('data.protected_from')) < strtotime($anchor->json('data.starts_at')),
        );

        /* Local time is preserved: 20:00 in Rome is 18:00 UTC. */
        $this->assertSame('18:00', date('H:i', strtotime($anchor->json('data.starts_at'))));
    }

    public function test_an_anchor_time_without_an_offset_is_read_in_the_destinations_timezone(): void
    {
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');
        $destinationId = $this->getJson('/api/destinations?q=tokyo')->json('data.0.id');

        $journeyId = $this->postJson('/api/journeys', [
            'destination_id' => $destinationId,
            'reason' => 'business',
        ], ['X-Guest-Token' => $token])->json('data.id');

        /* "09:00" means 09:00 in Tokyo, whatever timezone the phone is in.
           Tokyo is UTC+9, so that is 00:00 UTC. */
        $anchor = $this->postJson("/api/journeys/{$journeyId}/anchors", [
            'type' => 'meeting',
            'title' => 'Client meeting',
            'starts_at' => '2026-10-12T09:00:00',
            'ends_at' => '2026-10-12T11:00:00',
        ], ['X-Guest-Token' => $token]);

        $anchor->assertCreated();
        $this->assertSame('2026-10-12T00:00:00+00:00', $anchor->json('data.starts_at'));
    }

    public function test_a_mission_can_be_added_later_and_is_reinterpreted(): void
    {
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');
        $destinationId = $this->getJson('/api/destinations?q=london')->json('data.0.id');

        $journeyId = $this->postJson('/api/journeys', [
            'destination_id' => $destinationId,
            'reason' => 'family',
            'adults' => 2,
            'children' => 1,
            'child_ages' => [6],
        ], ['X-Guest-Token' => $token])->json('data.id');

        $mission = $this->postJson("/api/journeys/{$journeyId}/mission", [
            'mission_text' => 'I want my child to really experience London.',
        ], ['X-Guest-Token' => $token]);

        $mission->assertOk();
        $this->assertContains('interactive', array_column($mission->json('data.goals'), 'goal'));
        $this->assertStringContainsString('never override', $mission->json('data.note'));
    }

    /**
     * The trip screen shows what we understood, and the app now lets a
     * traveller change the answers behind it. That is only honest if the
     * reading is re-derived rather than left as it was first inferred.
     */
    public function test_changing_the_answers_reinterprets_what_we_understood(): void
    {
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');
        $destinationId = $this->getJson('/api/destinations?q=london')->json('data.0.id');

        $journeyId = $this->postJson('/api/journeys', [
            'destination_id' => $destinationId,
            'reason' => 'business',
            'mission_text' => 'Get through the week without losing my mind.',
        ], ['X-Guest-Token' => $token])->json('data.id');

        $before = $this->getJson("/api/journeys/{$journeyId}", ['X-Guest-Token' => $token])
            ->json('data.mission_goals');

        $updated = $this->patchJson("/api/journeys/{$journeyId}", [
            'reason' => 'family',
            'mission_text' => 'I want my child to really experience London.',
            'familiarity' => 'well',
        ], ['X-Guest-Token' => $token]);

        $updated->assertOk();
        $this->assertSame('family', $updated->json('data.reason'));
        $this->assertSame('well', $updated->json('data.familiarity'));

        $after = $updated->json('data.mission_goals');
        $this->assertNotEquals($before, $after, 'The reading must follow the answers.');
        $this->assertContains('interactive', array_column($after, 'goal'));
    }

    /** Emptying the sentence is a deliberate retraction, not a blank one. */
    public function test_clearing_the_mission_text_is_accepted(): void
    {
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');
        $destinationId = $this->getJson('/api/destinations?q=london')->json('data.0.id');

        $journeyId = $this->postJson('/api/journeys', [
            'destination_id' => $destinationId,
            'reason' => 'holiday',
            'mission_text' => 'Eat somewhere I could not find at home.',
        ], ['X-Guest-Token' => $token])->json('data.id');

        $cleared = $this->patchJson("/api/journeys/{$journeyId}", [
            'mission_text' => null,
        ], ['X-Guest-Token' => $token]);

        $cleared->assertOk();
        $this->assertNull($cleared->json('data.mission_text'));
    }

    /**
     * The app now lets a traveller say when they are going, and change it
     * later. That is only worth anything if the planner builds the days they
     * asked for — without dates it quietly plans three days from today, which
     * is the behaviour this replaces.
     */
    public function test_changing_the_dates_moves_the_days_that_get_planned(): void
    {
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');
        $destinationId = $this->getJson('/api/destinations?q=london')->json('data.0.id');

        $journeyId = $this->postJson('/api/journeys', [
            'destination_id' => $destinationId,
            'reason' => 'holiday',
            'starts_on' => '2026-11-02',
            'ends_on' => '2026-11-04',
        ], ['X-Guest-Token' => $token])->json('data.id');

        $tripId = $this->postJson('/api/trips', [
            'journey_id' => $journeyId,
        ], ['X-Guest-Token' => $token])->json('data.id');

        $moved = $this->patchJson("/api/journeys/{$journeyId}", [
            'starts_on' => '2026-12-10',
            'ends_on' => '2026-12-14',
        ], ['X-Guest-Token' => $token]);

        $moved->assertOk();
        $this->assertSame('2026-12-10', $moved->json('data.starts_on'));
        $this->assertSame('2026-12-14', $moved->json('data.ends_on'));

        $itinerary = $this->postJson("/api/trips/{$tripId}/generate-itinerary", [], [
            'X-Guest-Token' => $token,
        ]);

        $itinerary->assertCreated();
        $dates = array_column($itinerary->json('data.days'), 'date');

        $this->assertSame(
            ['2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14'],
            $dates,
            'The plan must cover the days the traveller asked for.',
        );
    }

    /** A normal long holiday must not lose its final week to an internal cap. */
    public function test_a_three_week_trip_is_planned_through_its_departure_day(): void
    {
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');
        $destinationId = $this->getJson('/api/destinations?q=london')->json('data.0.id');

        $journeyId = $this->postJson('/api/journeys', [
            'destination_id' => $destinationId,
            'reason' => 'holiday',
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-21',
        ], ['X-Guest-Token' => $token])->assertCreated()->json('data.id');

        $tripId = $this->postJson('/api/trips', [
            'journey_id' => $journeyId,
        ], ['X-Guest-Token' => $token])->assertCreated()->json('data.id');

        $itinerary = $this->postJson("/api/trips/{$tripId}/generate-itinerary", [], [
            'X-Guest-Token' => $token,
        ])->assertCreated();

        $dates = array_column($itinerary->json('data.days'), 'date');

        $this->assertCount(21, $dates);
        $this->assertSame('2026-11-01', $dates[0]);
        $this->assertSame('2026-11-21', $dates[20]);
    }

    /** Planning runs in the request, so the span it accepts is bounded. */
    public function test_journeys_longer_than_the_planning_limit_are_rejected(): void
    {
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');
        $destinationId = $this->getJson('/api/destinations?q=london')->json('data.0.id');

        $this->postJson('/api/journeys', [
            'destination_id' => $destinationId,
            'reason' => 'holiday',
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-12-02',
        ], ['X-Guest-Token' => $token])->assertUnprocessable()->assertJsonValidationErrors('ends_on');

        $journeyId = $this->postJson('/api/journeys', [
            'destination_id' => $destinationId,
            'reason' => 'holiday',
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-12-01',
        ], ['X-Guest-Token' => $token])->assertCreated()->json('data.id');

        $this->patchJson("/api/journeys/{$journeyId}", [
            'ends_on' => '2027-11-01',
        ], ['X-Guest-Token' => $token])->assertUnprocessable()->assertJsonValidationErrors('ends_on');

        $tripId = $this->postJson('/api/trips', [
            'journey_id' => $journeyId,
        ], ['X-Guest-Token' => $token])->assertCreated()->json('data.id');

        $this->postJson("/api/trips/{$tripId}/generate-itinerary", [
            'from' => '2026-01-01',
            'to' => '9999-12-31',
        ], ['X-Guest-Token' => $token])->assertUnprocessable()->assertJsonValidationErrors('to');

        $this->postJson("/api/trips/{$tripId}/generate-itinerary", [
            'from' => '2026-11-10',
            'to' => '2026-11-01',
        ], ['X-Guest-Token' => $token])->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    /** A journey stored before the limit existed still plans a bounded range. */
    public function test_a_stored_journey_beyond_the_limit_plans_only_the_limit(): void
    {
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');
        $destinationId = $this->getJson('/api/destinations?q=london')->json('data.0.id');

        $journeyId = $this->postJson('/api/journeys', [
            'destination_id' => $destinationId,
            'reason' => 'holiday',
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-03',
        ], ['X-Guest-Token' => $token])->assertCreated()->json('data.id');

        Journey::query()->whereKey($journeyId)->update(['ends_on' => '2028-11-01']);

        $tripId = $this->postJson('/api/trips', [
            'journey_id' => $journeyId,
        ], ['X-Guest-Token' => $token])->assertCreated()->json('data.id');

        $dates = array_column($this->postJson("/api/trips/{$tripId}/generate-itinerary", [], [
            'X-Guest-Token' => $token,
        ])->assertCreated()->json('data.days'), 'date');

        $this->assertCount(31, $dates);
        $this->assertSame('2026-12-01', end($dates));
    }

    /** The app fires several requests at once after sign-in; the one that loses the race reuses the winner's profile. */
    public function test_a_profile_created_by_a_concurrent_request_is_reused_not_duplicated(): void
    {
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $winnerId = (string) Str::uuid();
        $raced = false;

        /* Lands right after forActor's lookup misses, before its insert, as a parallel request would. */
        DB::listen(function ($query) use ($guest, $winnerId, &$raced) {
            if ($raced || ! str_starts_with($query->sql, 'select') || ! preg_match('/from [`"]?traveller_profiles[`"]?\s/i', $query->sql)) {
                return;
            }
            $raced = true;
            DB::table('traveller_profiles')->insert([
                'id' => $winnerId,
                'guest_session_id' => $guest->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $profile = app(TravellerProfileService::class)->forActor(new Actor(guestSessionId: $guest->id));

        $this->assertTrue($raced);
        $this->assertSame($winnerId, $profile->id);
        $this->assertSame(1, TravellerProfile::where('guest_session_id', $guest->id)->count());
    }

    /** The profile and avatar say who is signed in; a guest is nobody yet. */
    public function test_the_profile_names_the_signed_in_account(): void
    {
        $guestToken = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');

        $this->getJson('/api/traveller/profile', ['X-Guest-Token' => $guestToken])
            ->assertOk()
            ->assertJsonPath('data.account', null);

        $token = $this->postJson('/api/auth/register', [
            'name' => 'Ada Lovelace',
            'email' => 'ada@example.com',
            'password' => 'correct-horse',
        ], ['X-Guest-Token' => $guestToken])->assertCreated()->json('token');

        $this->getJson('/api/traveller/profile', ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('data.account.name', 'Ada Lovelace')
            ->assertJsonPath('data.account.email', 'ada@example.com')
            ->assertJsonPath('data.account.initials', 'AL');
    }

    public function test_initials_come_from_the_first_and_last_names(): void
    {
        $this->assertSame('AL', TravellerProfileService::initials('Ada  King Lovelace'));
        $this->assertSame('C', TravellerProfileService::initials('cher'));
        $this->assertSame('S', TravellerProfileService::initials('sam@example.com'));
        $this->assertSame('ÉZ', TravellerProfileService::initials('élodie zola'));
        $this->assertNull(TravellerProfileService::initials('   '));
    }

    public function test_current_journey_is_only_visible_to_its_owner(): void
    {
        $owner = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');
        $destinationId = $this->getJson('/api/destinations?q=rome', ['X-Guest-Token' => $owner])->json('data.0.id');

        $created = $this->postJson('/api/journeys', [
            'destination_id' => $destinationId,
            'reason' => 'holiday',
        ], ['X-Guest-Token' => $owner])->assertCreated();

        $journeyId = $created->json('data.id');
        $tripId = $this->postJson('/api/trips', [
            'journey_id' => $journeyId,
        ], ['X-Guest-Token' => $owner])->assertCreated()->json('data.id');

        $this->getJson('/api/journeys/current', ['X-Guest-Token' => $owner])
            ->assertOk()
            ->assertJsonPath('data.id', $journeyId)
            ->assertJsonPath('trip_id', $tripId);

        $stranger = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');

        $this->getJson("/api/journeys/{$journeyId}", ['X-Guest-Token' => $stranger])->assertNotFound();
        $this->getJson('/api/journeys/current', ['X-Guest-Token' => $stranger])
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('trip_id', null);
    }

    public function test_a_journey_stores_stay_dates(): void
    {
        $token = $this->getJson('/api/destinations')->headers->get('X-Guest-Token');
        $destinationId = $this->getJson('/api/destinations?q=rome')->json('data.0.id');

        $journey = $this->postJson('/api/journeys', [
            'destination_id' => $destinationId,
            'reason' => 'holiday',
            'starts_on' => '2026-10-09',
            'ends_on' => '2026-10-15',
        ], ['X-Guest-Token' => $token]);

        $journey->assertCreated();
        $this->assertSame('2026-10-09', $journey->json('data.starts_on'));
        $this->assertSame('2026-10-15', $journey->json('data.ends_on'));
    }
}
