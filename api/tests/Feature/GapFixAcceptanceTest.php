<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Bookings\BookingState;
use App\Domains\Bookings\Models\Booking;
use App\Domains\Bookings\Services\BookingService;
use App\Domains\Experiences\Models\Experience;
use App\Domains\ExternalSources\Contracts\RoutingProvider;
use App\Domains\Itineraries\Services\PlanReviewService;
use App\Domains\ExternalSources\Models\ProviderProduct;
use App\Domains\Identity\Models\GuestSession;
use App\Domains\Journeys\Models\JourneyAnchor;
use App\Domains\Shared\ValueObjects\Actor;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\ItineraryItem;
use App\Domains\Trips\Models\Trip;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsTravelScenarios;
use Tests\Support\FixedRoutingProvider;
use Tests\TestCase;

class GapFixAcceptanceTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    public function test_a01_inbound_travel_blocks_1415_and_accepts_1445(): void
    {
        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(45));
        [$guest, $trip, $first, $second, $friday] = $this->twoStops();

        $this->add($guest, $trip, $first, $friday, '13:00', 'prev')->assertCreated();

        $early = $this->add($guest, $trip, $second, $friday, '14:15', 'early');
        $early->assertStatus(422);
        $this->assertSame('unreachable_previous', $early->json('code'));
        $this->assertSame(30, $early->json('issues.0.shortfall_minutes') ?? $early->json('issues.1.shortfall_minutes'));

        $this->add($guest, $trip, $second, $friday, '14:45', 'exact')->assertCreated();
        $this->assertSame(2, ItineraryItem::query()->where('kind', 'experience')->count());
    }

    public function test_a03_acknowledging_unknown_hours_does_not_clear_travel_or_create_a_row(): void
    {
        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(45));
        [$guest, $trip, $first, $second, $friday] = $this->twoStops(null);

        $this->add($guest, $trip, $first, $friday, '13:00', 'prev-unknown', true)->assertCreated();

        $response = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $second->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(14, 15)->format('Y-m-d\TH:i:s'),
            'acknowledge_unconfirmed_hours' => true,
            'operation_id' => 'ack-travel',
        ], ['X-Guest-Token' => $guest->token]);

        $response->assertStatus(422);
        $codes = array_column($response->json('issues') ?? [], 'code');
        $this->assertContains('unreachable_previous', $codes);
        $this->assertSame(1, ItineraryItem::query()->count());
    }

    public function test_a04_unknown_hours_need_consent_and_review_is_not_all_clear(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok([
            'fri' => [['09:00', '18:00']],
        ]);
        $experience->place->update(['opening_hours' => null]);

        $this->add($guest, $trip, $experience, $friday, '14:00', 'no-ack')->assertStatus(422);
        $this->assertSame(0, ItineraryItem::query()->count());

        $this->add($guest, $trip, $experience, $friday, '14:00', 'acked', true)->assertCreated();

        $review = $this->postJson("/api/trips/{$trip->id}/review", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data');

        $this->assertFalse($review['all_clear']);
        $this->assertSame('partial', $review['coverage']);
        $this->assertNotEmpty($review['unverified']);
    }

    public function test_a06_london_dst_gap_is_refused(): void
    {
        $destination = $this->destination(['timezone' => 'Europe/London', 'name' => 'London']);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $journey = $this->journey($destination, $actor, [
            'starts_on' => '2026-03-29',
            'ends_on' => '2026-03-29',
            'adults' => 1,
        ]);
        $experience = $this->experience($destination, [
            'opening_hours' => ['sun' => [['00:00', '23:59']]],
            'expected_duration_minutes' => 30,
        ]);
        $trip = Trip::create(array_merge($actor->ownerAttributes(), [
            'journey_id' => $journey->id,
            'title' => 'London',
        ]));

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => '2026-03-29',
            'starts_at' => '2026-03-29T01:30:00',
            'operation_id' => 'dst-gap',
        ], ['X-Guest-Token' => $guest->token])->assertStatus(422);

        $this->assertSame(0, ItineraryItem::query()->count());
    }

    public function test_a08_travel_to_a_fixed_event_is_refused_and_the_anchor_stays(): void
    {
        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(20));
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);

        JourneyAnchor::create([
            'journey_id' => $trip->journey_id,
            'type' => 'meeting',
            'title' => 'Fixed meeting',
            'starts_at' => $friday->setTime(15, 0)->utc(),
            'ends_at' => $friday->setTime(16, 0)->utc(),
            'lat' => 13.76,
            'lng' => 100.51,
            'is_fixed' => true,
            'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 0,
        ]);

        $this->add($guest, $trip, $experience, $friday, '13:50', 'before-anchor')->assertStatus(422);
        $this->assertSame(0, ItineraryItem::query()->where('kind', 'experience')->count());
        $this->assertSame(1, JourneyAnchor::query()->count());
    }

    public function test_b01_undo_does_not_overwrite_a_later_stop_in_the_same_slot(): void
    {
        [$guest, $trip, $first, $second, $friday] = $this->twoStops();

        $created = $this->add($guest, $trip, $first, $friday, '14:00', 'x')->assertCreated()->json('data');
        $token = $this->deleteJson("/api/itinerary-items/{$created['id']}", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('undo.token');

        $this->add($guest, $trip, $second, $friday, '14:00', 'y')->assertCreated();
        $revision = Itinerary::query()->where('trip_id', $trip->id)->value('edit_revision');

        $this->postJson('/api/itinerary-items/restore', ['token' => $token], ['X-Guest-Token' => $guest->token])
            ->assertStatus(409);

        $this->assertSame(1, ItineraryItem::query()->count());
        $this->assertSame($second->id, ItineraryItem::query()->first()->experience_id);
        $this->assertSame((int) $revision, (int) Itinerary::query()->where('trip_id', $trip->id)->value('edit_revision'));
    }

    public function test_b03_stale_revision_is_rejected(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);
        $created = $this->add($guest, $trip, $experience, $friday, '14:00', 'b03')->assertCreated()->json('data');
        $revision = (int) Itinerary::query()->where('trip_id', $trip->id)->value('edit_revision');

        $this->patchJson("/api/itinerary-items/{$created['id']}", [
            'starts_at' => $friday->setTime(15, 0)->format('Y-m-d\TH:i:s'),
            'expected_revision' => $revision,
        ], ['X-Guest-Token' => $guest->token])->assertOk();

        $this->patchJson("/api/itinerary-items/{$created['id']}", [
            'starts_at' => $friday->setTime(16, 0)->format('Y-m-d\TH:i:s'),
            'expected_revision' => $revision,
        ], ['X-Guest-Token' => $guest->token])->assertStatus(409);

        $item = ItineraryItem::query()->findOrFail($created['id']);
        $this->assertTrue($item->starts_at->equalTo($friday->setTime(15, 0)));
    }

    public function test_b03_a_stale_edit_is_rejected_after_a_rebuild_is_accepted(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);
        $created = $this->add($guest, $trip, $experience, $friday, '14:00', 'b03-rebuild')->assertCreated()->json('data');
        $original = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $revision = (int) $original->edit_revision;

        $proposal = $this->postJson("/api/trips/{$trip->id}/replan", [
            'from' => $friday->toDateString(),
            'to' => $friday->toDateString(),
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data.proposal.id');
        $proposalRevision = (int) Itinerary::query()->findOrFail($proposal)->edit_revision;

        $this->postJson("/api/trips/{$trip->id}/itineraries/{$proposal}/accept", [], ['X-Guest-Token' => $guest->token])
            ->assertOk();

        $this->patchJson("/api/itinerary-items/{$created['id']}", [
            'starts_at' => $friday->setTime(16, 0)->format('Y-m-d\TH:i:s'),
            'expected_revision' => $revision,
        ], ['X-Guest-Token' => $guest->token])->assertStatus(409);

        $current = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $this->assertSame($proposal, $current->id);
        $this->assertTrue(
            ItineraryItem::query()->findOrFail($created['id'])->starts_at->equalTo($friday->setTime(14, 0)),
        );
        $this->assertFalse(
            ItineraryItem::query()
                ->whereKey($created['id'])
                ->whereHas('day', fn ($query) => $query->where('itinerary_id', $current->id))
                ->exists(),
        );
        $this->assertSame($proposalRevision + 1, (int) $current->edit_revision);
    }

    public function test_b04_another_account_cannot_use_someone_elses_undo_token(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);
        $created = $this->add($guest, $trip, $experience, $friday, '14:00', 'b04')->assertCreated()->json('data');
        $token = $this->deleteJson("/api/itinerary-items/{$created['id']}", [], ['X-Guest-Token' => $guest->token])
            ->json('undo.token');

        $other = GuestSession::create(['token' => Str::random(40)]);
        $this->postJson('/api/itinerary-items/restore', ['token' => $token], ['X-Guest-Token' => $other->token])
            ->assertStatus(409);
        $this->assertSame(0, ItineraryItem::query()->count());
    }

    public function test_b04_another_account_cannot_edit_or_read_the_wrong_trip(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);
        $created = $this->add($guest, $trip, $experience, $friday, '14:00', 'b04-trip')->assertCreated()->json('data');
        $other = GuestSession::create(['token' => Str::random(40)]);

        $this->getJson("/api/trips/{$trip->id}", ['X-Guest-Token' => $other->token])->assertNotFound();
        $this->patchJson("/api/itinerary-items/{$created['id']}", [
            'starts_at' => $friday->setTime(16, 0)->format('Y-m-d\TH:i:s'),
        ], ['X-Guest-Token' => $other->token])->assertNotFound();
        $this->assertTrue(
            ItineraryItem::query()->findOrFail($created['id'])->starts_at->equalTo($friday->setTime(14, 0)),
        );
    }

    public function test_b04_undo_is_rejected_after_the_plan_is_rebuilt(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);
        $created = $this->add($guest, $trip, $experience, $friday, '14:00', 'b04-obsolete')->assertCreated()->json('data');
        $token = $this->deleteJson("/api/itinerary-items/{$created['id']}", [], ['X-Guest-Token' => $guest->token])
            ->json('undo.token');

        $proposal = $this->postJson("/api/trips/{$trip->id}/replan", [
            'from' => $friday->toDateString(),
            'to' => $friday->toDateString(),
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data.proposal.id');
        $this->postJson("/api/trips/{$trip->id}/itineraries/{$proposal}/accept", [], ['X-Guest-Token' => $guest->token])
            ->assertOk();

        $this->postJson('/api/itinerary-items/restore', ['token' => $token], ['X-Guest-Token' => $guest->token])
            ->assertStatus(409);
        $this->assertFalse(
            ItineraryItem::query()
                ->whereKey($created['id'])
                ->whereHas('day.itinerary', fn ($query) => $query->where('is_current', true))
                ->exists(),
        );
    }

    public function test_b06_replace_is_atomic_and_removing_a_link_does_not_cancel_a_booking(): void
    {
        [$guest, $trip, $first, $second, $friday] = $this->twoStops();
        $created = $this->add($guest, $trip, $first, $friday, '14:00', 'replace-me')->assertCreated()->json('data');

        $this->postJson("/api/itinerary-items/{$created['id']}/replace", [
            'experience_id' => $second->id,
        ], ['X-Guest-Token' => $guest->token])->assertOk();

        $this->assertSame($second->id, ItineraryItem::query()->find($created['id'])->experience_id);
        $this->assertSame(1, ItineraryItem::query()->count());

        $item = ItineraryItem::query()->findOrFail($created['id']);
        $booking = Booking::create([
            'guest_session_id' => $guest->id,
            'reference' => 'EXP-TESTLINK',
            'state' => BookingState::Confirmed,
            'provider' => 'sandbox',
            'fulfilment' => 'native',
            'idempotency_key' => (string) Str::uuid(),
            'currency' => 'GBP',
        ]);
        $item->update(['booking_id' => $booking->id, 'locked' => false]);

        $this->deleteJson("/api/itinerary-items/{$item->id}", [], ['X-Guest-Token' => $guest->token])->assertOk();
        $this->assertSame(BookingState::Confirmed, $booking->fresh()->state);
    }

    public function test_c02_acknowledged_repeats_survive_review(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok([
            'fri' => [['09:00', '18:00']],
            'sat' => [['09:00', '18:00']],
        ]);
        $saturday = $friday->addDay();

        $first = $this->add($guest, $trip, $experience, $friday, '14:00', 'c2-a')->assertCreated()->json('data');
        $second = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $saturday->toDateString(),
            'starts_at' => $saturday->setTime(15, 0)->format('Y-m-d\TH:i:s'),
            'repeat_mode' => 'add_another',
            'operation_id' => 'c2-b',
        ], ['X-Guest-Token' => $guest->token])->assertCreated()->json('data');

        $review = $this->postJson("/api/trips/{$trip->id}/review", [], ['X-Guest-Token' => $guest->token])->json('data');
        $this->assertFalse(collect($review['issues'])->contains(fn ($issue) => $issue['reason'] === 'repeat_visit'));

        $this->postJson("/api/trips/{$trip->id}/review/repeats", [
            'entry_ids' => [$first['id'], $second['id']],
        ], ['X-Guest-Token' => $guest->token])->assertOk();

        $again = $this->postJson("/api/trips/{$trip->id}/review", [], ['X-Guest-Token' => $guest->token])->json('data');
        $this->assertFalse(collect($again['issues'])->contains(fn ($issue) => $issue['reason'] === 'repeat_visit'));
        $this->assertSame(2, ItineraryItem::query()->count());
    }

    public function test_d01_undated_bookings_are_labelled_and_history_is_not_upcoming(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18 12:00:00', 'Europe/London'));
        $this->seed(DatabaseSeeder::class);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $product = ProviderProduct::query()->where('provider', 'sandbox')->where('is_active', true)->firstOrFail();
        $service = app(BookingService::class);

        $undated = $this->booking($actor, $product, BookingState::Confirmed, null);
        $past = $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-10-15 10:00:00', 'Europe/London'));

        $this->assertSame('Date needs verification', $service->payload($undated->load('items'))['starts_at_label']);
        $this->assertFalse($service->payload($undated->load('items'))['cancellation']['eligible']);
        $this->assertSame('history', $service->payload($past->load('items'))['bucket']);
        CarbonImmutable::setTestNow();
    }

    public function test_d02_quote_uses_the_cutoff_and_the_fee(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC'));
        $this->seed(DatabaseSeeder::class);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $product = ProviderProduct::query()->where('provider', 'sandbox')->firstOrFail();
        $booking = $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));
        $booking->update([
            'total_minor' => 2600,
            'currency' => 'GBP',
            'meta' => [
                'cancellation_terms' => [
                    'cancellable' => true,
                    'fee_minor' => 500,
                    'cutoff_at' => '2026-12-18T12:00:00+00:00',
                    'cutoff_inclusive' => true,
                ],
            ],
        ]);

        $quote = $this->postJson("/api/bookings/{$booking->id}/cancellation-quote", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data');

        $this->assertSame(500, $quote['fee_minor']);
        $this->assertSame(2100, $quote['refund_minor']);
        $this->assertTrue($quote['cancellable']);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18 12:00:01', 'UTC'));
        $late = $this->postJson("/api/bookings/{$booking->id}/cancellation-quote", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data');
        $this->assertFalse($late['cancellable']);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC'));
        $exact = $this->postJson("/api/bookings/{$booking->id}/cancellation-quote", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data');
        $this->assertTrue($exact['cancellable']);
        $this->assertSame(2100, $exact['refund_minor']);
        CarbonImmutable::setTestNow();
    }

    public function test_d04_ordinary_production_accounts_do_not_see_sandbox_bookings(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->app['env'] = 'production';
        config(['experience.providers.sandbox.expose_in_production' => false]);

        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $product = ProviderProduct::query()->where('provider', 'sandbox')->firstOrFail();
        $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));

        $this->getJson('/api/bookings', ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_f01_kids_and_free_return_the_expected_ids(): void
    {
        $destination = $this->destination();
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $this->journey($destination, $actor, [
            'starts_on' => '2026-12-25',
            'ends_on' => '2026-12-26',
            'adults' => 1,
        ]);

        $k1 = $this->experience($destination, ['slug' => 'k1', 'title' => 'K1', 'is_free' => true, 'categories' => ['family']]);
        $k2 = $this->experience($destination, ['slug' => 'k2', 'title' => 'K2', 'is_free' => false, 'price_from_minor' => 1200, 'categories' => ['family', 'food_experience']]);
        $c1 = $this->experience($destination, ['slug' => 'c1', 'title' => 'C1', 'is_free' => true, 'categories' => ['culture']]);
        $this->experience($destination, ['slug' => 'control', 'title' => 'Control', 'is_free' => false, 'price_from_minor' => 900, 'categories' => ['culture']]);

        $kids = collect($this->postJson('/api/discovery/now', [
            'destination_id' => $destination->id,
            'categories' => ['family'],
            'limit' => 40,
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data'))->pluck('id')->all();

        $free = collect($this->postJson('/api/discovery/now', [
            'destination_id' => $destination->id,
            'categories' => ['free'],
            'limit' => 40,
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$k1->id, $k2->id], $kids);
        $this->assertEqualsCanonicalizing([$k1->id, $c1->id], $free);
    }

    public function test_a02_onward_travel_and_buffer_reject_1529_and_allow_1530(): void
    {
        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(20, 45));
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);

        JourneyAnchor::create([
            'journey_id' => $trip->journey_id,
            'type' => 'meeting',
            'title' => 'Next commitment',
            'starts_at' => $friday->setTime(15, 29)->utc(),
            'ends_at' => $friday->setTime(16, 30)->utc(),
            'lat' => 13.80,
            'lng' => 100.55,
            'is_fixed' => true,
            'buffer_before_minutes' => 10,
            'buffer_after_minutes' => 0,
        ]);

        $this->add($guest, $trip, $experience, $friday, '14:00', 'a02-late')->assertStatus(422);

        JourneyAnchor::query()->update([
            'starts_at' => $friday->setTime(15, 30)->utc(),
        ]);

        $this->add($guest, $trip, $experience, $friday, '14:00', 'a02-ok')->assertCreated();
    }

    public function test_a03_acknowledging_hours_does_not_clear_outbound_or_overlap(): void
    {
        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(20));
        [$guest, $trip, $first, $second, $friday] = $this->twoStops(null);

        JourneyAnchor::create([
            'journey_id' => $trip->journey_id,
            'type' => 'meeting',
            'title' => 'Next commitment',
            'starts_at' => $friday->setTime(15, 19)->utc(),
            'ends_at' => $friday->setTime(16, 0)->utc(),
            'lat' => 13.80,
            'lng' => 100.55,
            'is_fixed' => true,
            'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 0,
        ]);

        $outbound = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $second->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(14, 0)->format('Y-m-d\TH:i:s'),
            'acknowledge_unconfirmed_hours' => true,
            'operation_id' => 'a03-out',
        ], ['X-Guest-Token' => $guest->token]);
        $outbound->assertStatus(422);
        $this->assertContains('unreachable_next', array_column($outbound->json('issues') ?? [], 'code'));
        $this->assertSame(0, ItineraryItem::query()->count());

        JourneyAnchor::query()->delete();
        $this->add($guest, $trip, $first, $friday, '14:00', 'a03-first', true)->assertCreated();
        $overlap = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $second->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(14, 30)->format('Y-m-d\TH:i:s'),
            'acknowledge_unconfirmed_hours' => true,
            'acknowledgements' => ['travel_unconfirmed'],
            'operation_id' => 'a03-overlap',
        ], ['X-Guest-Token' => $guest->token]);
        $overlap->assertStatus(422);
        $this->assertContains('overlaps_stop', array_column($overlap->json('issues') ?? [], 'code'));
        $this->assertSame(1, ItineraryItem::query()->count());
    }

    public function test_a07_preview_and_add_share_the_closed_reason(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['08:00', '10:00']]]);

        $preview = $this->getJson("/api/trips/{$trip->id}/schedule-preview?experience_id={$experience->id}", ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data.days.0.suggestions');

        $add = $this->add($guest, $trip, $experience, $friday, '14:00', 'a07');
        $add->assertStatus(422);
        $this->assertSame('outside_hours', $add->json('code'));
        $this->assertFalse(collect($preview)->contains(fn ($slot) => ($slot['label'] ?? '') === '14:00' && ($slot['available'] ?? false)));
        $this->assertSame(0, ItineraryItem::query()->count());
    }

    public function test_a10_unknown_closed_and_failed_review_stay_distinct(): void
    {
        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(fail: true));
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);
        $verified = $experience->place->opening_hours_verified_at;

        $experience->place->update(['opening_hours' => ['fri' => []]]);
        $closed = $this->add($guest, $trip, $experience, $friday, '14:00', 'a10-closed');
        $closed->assertStatus(422);
        $this->assertSame('closed', $closed->json('code'));

        $experience->place->update(['opening_hours' => null, 'opening_hours_verified_at' => $verified]);
        $unknown = $this->add($guest, $trip, $experience, $friday, '14:00', 'a10-unknown');
        $unknown->assertStatus(422);
        $this->assertSame('hours_unconfirmed', $unknown->json('code'));

        $this->add($guest, $trip, $experience, $friday, '13:00', 'a10-prev', true)->assertCreated();
        $second = $this->experience($trip->journey->destination, [
            'lat' => 13.80,
            'lng' => 100.55,
            'opening_hours' => null,
            'expected_duration_minutes' => 60,
        ]);
        $travel = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $second->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(15, 0)->format('Y-m-d\TH:i:s'),
            'acknowledge_unconfirmed_hours' => true,
            'operation_id' => 'a10-travel',
        ], ['X-Guest-Token' => $guest->token]);
        $travel->assertStatus(422);
        $this->assertSame('travel_unavailable', $travel->json('code'));

        $this->assertTrue($verified->equalTo($experience->place->fresh()->opening_hours_verified_at));
    }

    public function test_a10_failed_hours_refresh_keeps_the_previous_timestamp(): void
    {
        [$guest, $trip, $experience] = $this->bangkok(['fri' => [['09:00', '18:00']]]);
        $verified = $experience->place->opening_hours_verified_at;
        $hours = $experience->place->opening_hours;

        $this->app->instance(\App\Domains\Places\Contracts\PlaceHoursSource::class, new class implements \App\Domains\Places\Contracts\PlaceHoursSource
        {
            public function key(): string
            {
                return 'test_hours';
            }

            public function fetch(\App\Domains\Places\Models\Place $place): ?array
            {
                throw new \RuntimeException('hours provider down');
            }
        });

        $refresh = $this->postJson("/api/experiences/{$experience->id}/refresh-hours", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data');

        $this->assertFalse($refresh['ok']);
        $this->assertSame('hours_unavailable', $refresh['code']);
        $this->assertSame($hours, $experience->place->fresh()->opening_hours);
        $this->assertTrue($verified->equalTo($experience->place->fresh()->opening_hours_verified_at));
    }

    public function test_a10_stale_hours_keep_review_from_claiming_all_clear(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);
        $this->add($guest, $trip, $experience, $friday, '14:00', 'a10-stale')->assertCreated();
        $experience->place->update(['opening_hours_verified_at' => CarbonImmutable::now()->subDays(3)]);

        $review = $this->postJson("/api/trips/{$trip->id}/review", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data');

        $this->assertFalse($review['all_clear']);
        $this->assertSame('partial', $review['coverage']);
        $this->assertTrue(collect($review['unverified'])->contains(fn ($row) => ($row['reason'] ?? '') === 'hours_stale'));
    }

    public function test_a07_generation_and_rebuild_do_not_place_a_closed_visit(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok([
            'fri' => [],
            'sat' => [],
        ]);

        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [
            'from' => $friday->toDateString(),
            'to' => $friday->addDay()->toDateString(),
        ], ['X-Guest-Token' => $guest->token]);

        $this->assertSame(0, ItineraryItem::query()->where('experience_id', $experience->id)->count());

        $this->postJson("/api/trips/{$trip->id}/replan", [
            'from' => $friday->toDateString(),
            'to' => $friday->addDay()->toDateString(),
        ], ['X-Guest-Token' => $guest->token]);

        $this->assertSame(
            0,
            ItineraryItem::query()
                ->where('experience_id', $experience->id)
                ->whereHas('day.itinerary', fn ($query) => $query->where('is_current', true))
                ->count(),
        );
    }

    public function test_b04_expired_undo_and_altered_operation_do_not_write(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);
        $created = $this->add($guest, $trip, $experience, $friday, '14:00', 'b04-exp')->assertCreated()->json('data');
        $token = $this->deleteJson("/api/itinerary-items/{$created['id']}", [], ['X-Guest-Token' => $guest->token])->json('undo.token');

        Cache::flush();
        $this->postJson('/api/itinerary-items/restore', ['token' => $token], ['X-Guest-Token' => $guest->token])->assertStatus(409);
        $this->assertSame(0, ItineraryItem::query()->count());

        $this->add($guest, $trip, $experience, $friday, '14:00', 'same-op')->assertCreated();
        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(16, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'same-op',
            'repeat_mode' => 'add_another',
        ], ['X-Guest-Token' => $guest->token])->assertStatus(409);
        $this->assertSame(1, ItineraryItem::query()->count());
    }

    public function test_b05_day_counts_follow_add_remove_undo_and_move(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok([
            'fri' => [['09:00', '22:00']],
            'sat' => [['09:00', '22:00']],
        ]);
        $saturday = $friday->addDay();
        $ids = [];
        foreach (['10:00', '12:00', '16:00'] as $i => $time) {
            $ids[] = $this->postJson("/api/trips/{$trip->id}/items", [
                'experience_id' => $this->experience($trip->journey->destination, [
                    'opening_hours' => ['fri' => [['09:00', '22:00']], 'sat' => [['09:00', '22:00']]],
                    'lat' => 13.75 + ($i * 0.001),
                    'lng' => 100.50,
                ])->id,
                'date' => $friday->toDateString(),
                'starts_at' => $friday->setTime(...array_map('intval', explode(':', $time)))->format('Y-m-d\TH:i:s'),
                'acknowledgements' => ['travel_unconfirmed'],
                'operation_id' => 'b05-'.$i,
            ], ['X-Guest-Token' => $guest->token])->assertCreated()->json('data.id');
        }

        $this->assertSame(3, $this->dayCount($guest, $trip, $friday));
        $added = $this->add($guest, $trip, $experience, $friday, '18:00', 'b05-add')->assertCreated()->json('data');
        $this->assertSame(4, $this->dayCount($guest, $trip, $friday));
        $token = $this->deleteJson("/api/itinerary-items/{$added['id']}", [], ['X-Guest-Token' => $guest->token])->json('undo.token');
        $this->assertSame(3, $this->dayCount($guest, $trip, $friday));
        $this->postJson('/api/itinerary-items/restore', ['token' => $token], ['X-Guest-Token' => $guest->token])->assertCreated();
        $this->assertSame(4, $this->dayCount($guest, $trip, $friday));
        $this->patchJson("/api/itinerary-items/{$added['id']}", [
            'date' => $saturday->toDateString(),
            'starts_at' => $saturday->setTime(11, 0)->format('Y-m-d\TH:i:s'),
        ], ['X-Guest-Token' => $guest->token])->assertOk();
        $this->assertSame(3, $this->dayCount($guest, $trip, $friday));
        $this->assertSame(1, $this->dayCount($guest, $trip, $saturday));

        $second = $this->getJson("/api/trips/{$trip->id}", ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data.itinerary.days');
        $fridayDay = collect($second)->firstWhere('date', $friday->toDateString());
        $saturdayDay = collect($second)->firstWhere('date', $saturday->toDateString());
        $this->assertSame(3, (int) $fridayDay['stop_count']);
        $this->assertSame(count($fridayDay['items']), (int) $fridayDay['stop_count']);
        $this->assertSame($fridayDay['count_label'] ?? null, '3 stops');
        $this->assertDoesNotMatchRegularExpression('/\b4 experiences planned\b/', (string) ($fridayDay['summary'] ?? ''));
        $this->assertSame(1, (int) $saturdayDay['stop_count']);
        $this->assertSame($added['id'], $saturdayDay['items'][0]['id']);
        $this->assertNotNull($saturdayDay['items'][0]['experience']['lat']);
        $this->assertNotNull($saturdayDay['items'][0]['experience']['lng']);
    }

    public function test_b06_locked_and_booked_stops_cannot_be_moved_or_replaced(): void
    {
        [$guest, $trip, $first, $second, $friday] = $this->twoStops();
        $created = $this->add($guest, $trip, $first, $friday, '14:00', 'b06')->assertCreated()->json('data');
        $this->patchJson("/api/itinerary-items/{$created['id']}", ['locked' => true], ['X-Guest-Token' => $guest->token])->assertOk();
        $this->patchJson("/api/itinerary-items/{$created['id']}", [
            'starts_at' => $friday->setTime(15, 0)->format('Y-m-d\TH:i:s'),
        ], ['X-Guest-Token' => $guest->token])->assertStatus(422);
        $this->postJson("/api/itinerary-items/{$created['id']}/replace", [
            'experience_id' => $second->id,
        ], ['X-Guest-Token' => $guest->token])->assertStatus(422);
        $this->assertSame($first->id, ItineraryItem::query()->find($created['id'])->experience_id);
    }

    public function test_c01_cancel_writes_nothing_and_move_keeps_one_visit(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok([
            'fri' => [['09:00', '18:00']],
            'sat' => [['09:00', '18:00']],
        ]);
        $saturday = $friday->addDay();
        $existing = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $saturday->toDateString(),
            'starts_at' => $saturday->setTime(16, 12)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'c01-sat',
        ], ['X-Guest-Token' => $guest->token])->assertCreated()->json('data');

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(14, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'c01-prompt',
        ], ['X-Guest-Token' => $guest->token])->assertStatus(409);
        $this->assertSame(1, ItineraryItem::query()->count());

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(14, 0)->format('Y-m-d\TH:i:s'),
            'repeat_mode' => 'move_existing',
            'move_item_id' => $existing['id'],
            'operation_id' => 'c01-move',
        ], ['X-Guest-Token' => $guest->token])->assertCreated();
        $this->assertSame(1, ItineraryItem::query()->count());
        $this->assertSame($friday->toDateString(), ItineraryItem::query()->first()->day->date->toDateString());
    }

    public function test_c02_rebuild_keeps_acknowledged_repeats_and_a_third_visit_prompts(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok([
            'fri' => [['09:00', '18:00']],
            'sat' => [['09:00', '18:00']],
        ]);
        $saturday = $friday->addDay();
        $this->add($guest, $trip, $experience, $friday, '14:00', 'c2r-a')->assertCreated();
        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $saturday->toDateString(),
            'starts_at' => $saturday->setTime(15, 0)->format('Y-m-d\TH:i:s'),
            'repeat_mode' => 'add_another',
            'operation_id' => 'c2r-b',
        ], ['X-Guest-Token' => $guest->token])->assertCreated();

        $this->postJson("/api/trips/{$trip->id}/generate-itinerary", [
            'from' => $friday->toDateString(),
            'to' => $saturday->toDateString(),
        ], ['X-Guest-Token' => $guest->token])->assertCreated();

        $this->assertSame(2, ItineraryItem::query()->where('experience_id', $experience->id)->whereHas('day.itinerary', fn ($q) => $q->where('is_current', true))->count());
        $review = $this->postJson("/api/trips/{$trip->id}/review", [], ['X-Guest-Token' => $guest->token])->json('data');
        $this->assertFalse(collect($review['issues'])->contains(fn ($issue) => $issue['reason'] === 'repeat_visit'));

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(16, 30)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'c2r-third',
        ], ['X-Guest-Token' => $guest->token])->assertStatus(409);
    }

    public function test_c03_accepting_repeats_leaves_a_timing_issue(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);
        $first = $this->add($guest, $trip, $experience, $friday, '10:00', 'c03-a')->assertCreated()->json('data');
        $second = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(16, 0)->format('Y-m-d\TH:i:s'),
            'repeat_mode' => 'add_another',
            'acknowledgements' => ['travel_unconfirmed'],
            'operation_id' => 'c03-b',
        ], ['X-Guest-Token' => $guest->token])->assertCreated()->json('data');

        $late = $this->experience($trip->journey->destination, [
            'opening_hours' => ['fri' => [['09:00', '12:00']]],
            'lat' => 13.81,
            'lng' => 100.56,
        ]);
        ItineraryItem::query()->whereKey($second['id'])->update([
            'experience_id' => $late->id,
            'title' => $late->title,
        ]);

        $this->postJson("/api/trips/{$trip->id}/review/repeats", [
            'entry_ids' => [$first['id'], $second['id']],
        ], ['X-Guest-Token' => $guest->token])->assertOk();

        $review = $this->postJson("/api/trips/{$trip->id}/review", [], ['X-Guest-Token' => $guest->token])->json('data');
        $this->assertTrue(collect($review['issues'])->contains(fn ($issue) => in_array($issue['reason'], ['outside_hours', 'visit_overruns_close', 'closed'], true)));
    }

    public function test_c04_cancelling_a_replan_leaves_the_plan_and_revision(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);
        $this->add($guest, $trip, $experience, $friday, '14:00', 'c04')->assertCreated();
        $before = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();

        $this->postJson("/api/trips/{$trip->id}/replan", [
            'from' => $friday->toDateString(),
            'to' => $friday->toDateString(),
        ], ['X-Guest-Token' => $guest->token])->assertOk();

        $after = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $this->assertSame($before->id, $after->id);
        $this->assertSame((int) $before->edit_revision, (int) $after->edit_revision);
        $this->assertSame(1, ItineraryItem::query()->where('itinerary_day_id', $before->days()->first()->id)->count());
    }

    public function test_c04_rebuild_keeps_locked_booked_and_fixed_entries_until_accepted(): void
    {
        [$guest, $trip, $lockedExperience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);
        $bookedExperience = $this->experience($trip->journey->destination, [
            'opening_hours' => ['fri' => [['09:00', '18:00']]],
            'lat' => 13.76,
            'lng' => 100.51,
        ]);
        $locked = $this->add($guest, $trip, $lockedExperience, $friday, '10:00', 'c04-lock')->assertCreated()->json('data');
        $this->patchJson("/api/itinerary-items/{$locked['id']}", ['locked' => true], ['X-Guest-Token' => $guest->token])
            ->assertOk();
        $booked = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $bookedExperience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(12, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'c04-booked',
        ], ['X-Guest-Token' => $guest->token])->assertCreated()->json('data');

        $booking = Booking::create([
            'guest_session_id' => $guest->id,
            'reference' => 'EXP-C04KEEP',
            'state' => BookingState::Confirmed,
            'provider' => 'sandbox',
            'fulfilment' => 'native',
            'idempotency_key' => (string) Str::uuid(),
            'currency' => 'GBP',
        ]);
        $booking->items()->create([
            'experience_id' => $bookedExperience->id,
            'title' => $bookedExperience->title,
            'quantity' => 1,
            'unit_price_minor' => 2600,
            'currency' => 'GBP',
            'starts_at' => $friday->setTime(12, 0)->utc(),
            'state' => BookingState::Confirmed->value,
        ]);
        ItineraryItem::query()->whereKey($booked['id'])->update(['booking_id' => $booking->id, 'locked' => true]);

        JourneyAnchor::create([
            'journey_id' => $trip->journey_id,
            'type' => 'meeting',
            'title' => 'Fixed meeting',
            'starts_at' => $friday->setTime(15, 0)->utc(),
            'ends_at' => $friday->setTime(16, 0)->utc(),
            'lat' => 13.76,
            'lng' => 100.51,
            'is_fixed' => true,
            'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 0,
        ]);

        $before = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $proposal = $this->postJson("/api/trips/{$trip->id}/replan", [
            'from' => $friday->toDateString(),
            'to' => $friday->toDateString(),
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data');

        $this->assertNotNull($proposal['proposal']['id']);
        $unchanged = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $this->assertSame($before->id, $unchanged->id);
        $this->assertSame((int) $before->edit_revision, (int) $unchanged->edit_revision);

        $this->postJson("/api/trips/{$trip->id}/itineraries/{$proposal['proposal']['id']}/accept", [], ['X-Guest-Token' => $guest->token])
            ->assertOk();

        $currentItems = ItineraryItem::query()
            ->whereHas('day.itinerary', fn ($query) => $query->where('is_current', true))
            ->get();
        $this->assertTrue($currentItems->contains(fn (ItineraryItem $item) => $item->experience_id === $lockedExperience->id && $item->locked));
        $this->assertTrue($currentItems->contains(fn (ItineraryItem $item) => $item->experience_id === $bookedExperience->id && $item->booking_id === $booking->id));
        $this->assertTrue($currentItems->contains(fn (ItineraryItem $item) => $item->kind === 'anchor'));
        $this->assertSame(BookingState::Confirmed, $booking->fresh()->state);
    }

    public function test_d02_one_second_before_the_cutoff_is_still_cancellable(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18 11:59:59', 'UTC'));
        $this->seed(DatabaseSeeder::class);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $product = ProviderProduct::query()->where('provider', 'sandbox')->firstOrFail();
        $booking = $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));
        $booking->update([
            'total_minor' => 2600,
            'meta' => [
                'cancellation_terms' => [
                    'cancellable' => true,
                    'fee_minor' => 500,
                    'cutoff_at' => '2026-12-18T12:00:00+00:00',
                    'cutoff_inclusive' => true,
                ],
            ],
        ]);

        $quote = $this->postJson("/api/bookings/{$booking->id}/cancellation-quote", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data');
        $this->assertTrue($quote['cancellable']);
        $this->assertSame(2100, $quote['refund_minor']);
        CarbonImmutable::setTestNow();
    }

    public function test_d03_a_changed_quote_is_rejected_and_timeout_stays_pending(): void
    {
        $this->seed(DatabaseSeeder::class);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $product = ProviderProduct::query()->where('provider', 'sandbox')->firstOrFail();
        $booking = $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));
        $booking->update([
            'total_minor' => 2600,
            'meta' => ['cancellation_terms' => ['cancellable' => true, 'fee_minor' => 0]],
        ]);

        $quote = $this->postJson("/api/bookings/{$booking->id}/cancellation-quote", [], ['X-Guest-Token' => $guest->token])->json('data');
        $booking->update(['meta' => ['cancellation_terms' => ['cancellable' => true, 'fee_minor' => 500], 'cancellation_quote' => $booking->fresh()->meta['cancellation_quote'] ?? $quote]]);

        $changed = $this->postJson("/api/bookings/{$booking->id}/cancel", [
            'quote_hash' => $quote['quote_hash'],
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data');
        $this->assertSame('quote_changed', $changed['code'] ?? null);
        $this->assertSame(BookingState::Confirmed, $booking->fresh()->state);

        $booking->update(['meta' => ['cancellation_terms' => ['cancellable' => false, 'reason' => 'Non-refundable']]]);
        $blocked = $this->postJson("/api/bookings/{$booking->id}/cancel", [], ['X-Guest-Token' => $guest->token])->json('data');
        $this->assertFalse((bool) ($blocked['cancellable_here'] ?? true));
        $this->assertSame(BookingState::Confirmed, $booking->fresh()->state);
    }

    public function test_d03_a_refund_change_with_the_same_fee_is_rejected(): void
    {
        $this->seed(DatabaseSeeder::class);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $product = ProviderProduct::query()->where('provider', 'sandbox')->firstOrFail();
        $booking = $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));
        $booking->update([
            'total_minor' => 2600,
            'meta' => ['cancellation_terms' => ['cancellable' => true, 'fee_minor' => 0]],
        ]);

        $quote = $this->postJson("/api/bookings/{$booking->id}/cancellation-quote", [], ['X-Guest-Token' => $guest->token])->json('data');
        $this->assertSame(2600, $quote['refund_minor']);

        $booking->update([
            'total_minor' => 2000,
            'meta' => [
                'cancellation_terms' => ['cancellable' => true, 'fee_minor' => 0],
                'cancellation_quote' => $booking->fresh()->meta['cancellation_quote'] ?? $quote,
            ],
        ]);

        $changed = $this->postJson("/api/bookings/{$booking->id}/cancel", [
            'quote_hash' => $quote['quote_hash'],
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data');

        $this->assertSame('quote_changed', $changed['code'] ?? null);
        $this->assertSame(BookingState::Confirmed, $booking->fresh()->state);
    }

    public function test_d03_cancel_without_a_quote_hash_is_refused(): void
    {
        $this->seed(DatabaseSeeder::class);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $product = ProviderProduct::query()->where('provider', 'sandbox')->firstOrFail();
        $booking = $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));
        $booking->update([
            'meta' => ['cancellation_terms' => ['cancellable' => true, 'fee_minor' => 0]],
        ]);

        $refused = $this->postJson("/api/bookings/{$booking->id}/cancel", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data');

        $this->assertSame('quote_required', $refused['code'] ?? null);
        $this->assertSame(BookingState::Confirmed, $booking->fresh()->state);
    }

    public function test_d03_timeout_stays_pending_and_late_confirmation_cancels_once(): void
    {
        $this->seed(DatabaseSeeder::class);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $product = ProviderProduct::query()->where('provider', 'sandbox')->firstOrFail();
        $booking = $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));
        $booking->update([
            'meta' => ['cancellation_terms' => ['cancellable' => true, 'fee_minor' => 0]],
        ]);

        $confirmed = false;
        $cancels = 0;
        app(\App\Domains\ExternalSources\Services\ProviderRegistry::class)->register(new class($confirmed, $cancels) implements \App\Domains\ExternalSources\Contracts\ExperienceProvider, \App\Domains\ExternalSources\Contracts\ReportsCancellationStatus
        {
            public function __construct(private bool &$confirmed, private int &$cancels) {}

            public function key(): string
            {
                return 'sandbox';
            }

            public function capabilities(): array
            {
                return [\App\Domains\ExternalSources\Contracts\ProviderCapability::NATIVE_BOOKING, \App\Domains\ExternalSources\Contracts\ProviderCapability::CANCELLATION];
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function search(\App\Domains\ExternalSources\DTO\SearchCriteria $criteria): \Illuminate\Support\Collection
            {
                return collect();
            }

            public function getProduct(string $providerId): ?\App\Domains\ExternalSources\DTO\ExperienceProduct
            {
                return null;
            }

            public function availability(string $providerId, \App\Domains\ExternalSources\DTO\DateRange $dates): \App\Domains\ExternalSources\DTO\Availability
            {
                return new \App\Domains\ExternalSources\DTO\Availability('sandbox', $providerId, [], \App\Domains\Shared\ValueObjects\Freshness::live('sandbox'), true);
            }

            public function createBooking(\App\Domains\ExternalSources\DTO\BookingRequest $request): \App\Domains\ExternalSources\DTO\BookingResult
            {
                throw new \RuntimeException('unused');
            }

            public function cancelBooking(string $providerBookingId): \App\Domains\ExternalSources\DTO\CancellationResult
            {
                $this->cancels++;
                throw new \RuntimeException('supplier timeout');
            }

            public function cancellationConfirmed(string $providerBookingId): ?bool
            {
                return $this->confirmed ? true : null;
            }
        });

        $quote = $this->postJson("/api/bookings/{$booking->id}/cancellation-quote", [], ['X-Guest-Token' => $guest->token])->json('data');
        $pending = $this->postJson("/api/bookings/{$booking->id}/cancel", [
            'quote_hash' => $quote['quote_hash'],
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data');

        $this->assertTrue((bool) ($pending['pending'] ?? false));
        $this->assertSame(BookingState::CancelRequested, $booking->fresh()->state);

        $retry = $this->postJson("/api/bookings/{$booking->id}/cancel", [
            'quote_hash' => $quote['quote_hash'],
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data');
        $this->assertTrue((bool) ($retry['pending'] ?? false));
        $this->assertSame(1, $cancels);

        $stillPending = $this->postJson("/api/bookings/{$booking->id}/cancellation-reconcile", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data');
        $this->assertTrue((bool) ($stillPending['pending'] ?? false));
        $this->assertSame(BookingState::CancelRequested, $booking->fresh()->state);

        $confirmed = true;
        $done = $this->postJson("/api/bookings/{$booking->id}/cancellation-reconcile", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data');
        $this->assertSame('cancelled', $done['state']);
        $this->assertSame(BookingState::Cancelled, $booking->fresh()->state);

        $this->postJson("/api/bookings/{$booking->id}/cancellation-reconcile", [], ['X-Guest-Token' => $guest->token])->assertOk();
        $this->assertSame(BookingState::Cancelled, $booking->fresh()->state);
        $this->assertSame(1, $cancels);
    }

    public function test_a03_review_keeps_partial_coverage_when_hours_and_travel_conflict(): void
    {
        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(45));
        [$guest, $trip, $first, $second, $friday] = $this->twoStops(null);

        $this->add($guest, $trip, $first, $friday, '13:00', 'a03-review-prev', true)->assertCreated();
        $created = $this->add($guest, $trip, $second, $friday, '14:45', 'a03-review-ok', true)->assertCreated()->json('data');
        ItineraryItem::query()->whereKey($created['id'])->update([
            'starts_at' => $friday->setTime(14, 15)->utc(),
            'ends_at' => $friday->setTime(15, 15)->utc(),
        ]);

        $review = $this->postJson("/api/trips/{$trip->id}/review", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data');

        $this->assertFalse($review['all_clear']);
        $this->assertSame('partial', $review['coverage']);
        $this->assertNotEmpty($review['unverified']);
        $this->assertTrue(collect($review['issues'])->contains(fn ($issue) => $issue['reason'] === 'unreachable_previous'));
    }

    public function test_a07_closed_slot_is_refused_on_move_restore_and_review(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['08:00', '18:00']]]);
        $created = $this->add($guest, $trip, $experience, $friday, '14:00', 'a07-move')->assertCreated()->json('data');

        $experience->place->update(['opening_hours' => ['fri' => [['08:00', '10:00']]]]);

        $this->patchJson("/api/itinerary-items/{$created['id']}", [
            'starts_at' => $friday->setTime(14, 0)->format('Y-m-d\TH:i:s'),
        ], ['X-Guest-Token' => $guest->token])->assertStatus(422);

        $review = $this->postJson("/api/trips/{$trip->id}/review", [], ['X-Guest-Token' => $guest->token])->json('data');
        $this->assertTrue(collect($review['issues'])->contains(fn ($issue) => in_array($issue['reason'], ['outside_hours', 'closed'], true)));
        $this->assertFalse($review['all_clear']);

        $token = $this->deleteJson("/api/itinerary-items/{$created['id']}", [], ['X-Guest-Token' => $guest->token])->json('undo.token');
        $this->postJson('/api/itinerary-items/restore', ['token' => $token], ['X-Guest-Token' => $guest->token])
            ->assertStatus(422);
        $this->assertSame(0, ItineraryItem::query()->count());
    }

    public function test_a08_overlap_and_missing_route_are_refused(): void
    {
        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(fail: true));
        [$guest, $trip, $first, $second, $friday] = $this->twoStops();
        $this->add($guest, $trip, $first, $friday, '14:00', 'a08-first')->assertCreated();

        $overlap = $this->add($guest, $trip, $second, $friday, '14:30', 'a08-overlap');
        $overlap->assertStatus(422);
        $this->assertContains('overlaps_stop', array_column($overlap->json('issues') ?? [], 'code'));
        $this->assertSame(1, ItineraryItem::query()->count());

        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(fail: true));
        $missing = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $second->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(16, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'a08-missing-route',
        ], ['X-Guest-Token' => $guest->token]);
        $missing->assertStatus(422);
        $this->assertSame('travel_unavailable', $missing->json('code'));
        $this->assertSame(1, ItineraryItem::query()->count());
    }

    public function test_a08_hours_acknowledgement_does_not_clear_unavailable_travel(): void
    {
        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(fail: true));
        [$guest, $trip, $first, $second, $friday] = $this->twoStops();
        $this->add($guest, $trip, $first, $friday, '14:00', 'a08-unknown-first')->assertCreated();

        $hoursOnly = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $second->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(16, 0)->format('Y-m-d\TH:i:s'),
            'acknowledge_unconfirmed_hours' => true,
            'operation_id' => 'a08-unknown-hours-only',
        ], ['X-Guest-Token' => $guest->token]);

        $hoursOnly->assertStatus(422);
        $this->assertSame('travel_unavailable', $hoursOnly->json('code'));
        $this->assertTrue((bool) $hoursOnly->json('acknowledge_required'));
        $this->assertSame(1, ItineraryItem::query()->count());
    }

    public function test_a08_unavailable_travel_is_accepted_when_acknowledged(): void
    {
        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(fail: true));
        [$guest, $trip, $first, $second, $friday] = $this->twoStops();
        $this->add($guest, $trip, $first, $friday, '14:00', 'a08-ack-first')->assertCreated();

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $second->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(16, 0)->format('Y-m-d\TH:i:s'),
            'acknowledgements' => ['travel_unavailable'],
            'operation_id' => 'a08-ack-travel',
        ], ['X-Guest-Token' => $guest->token])->assertCreated();

        $this->assertSame(2, ItineraryItem::query()->count());
    }

    public function test_restore_keeps_a_stop_saved_with_unavailable_travel(): void
    {
        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(fail: true));
        [$guest, $trip, $first, $second, $friday] = $this->twoStops();
        $this->add($guest, $trip, $first, $friday, '14:00', 'restore-travel-first')->assertCreated();
        $added = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $second->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(16, 0)->format('Y-m-d\TH:i:s'),
            'acknowledgements' => ['travel_unavailable'],
            'operation_id' => 'restore-travel-second',
        ], ['X-Guest-Token' => $guest->token])->assertCreated()->json('data');

        $token = $this->deleteJson("/api/itinerary-items/{$added['id']}", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('undo.token');

        $this->postJson('/api/itinerary-items/restore', ['token' => $token], ['X-Guest-Token' => $guest->token])
            ->assertCreated();
        $this->assertSame(2, ItineraryItem::query()->count());
        $this->assertSame(
            ['travel_unavailable'],
            ItineraryItem::query()->findOrFail($added['id'])->acknowledgements,
        );
    }

    public function test_restore_refuses_travel_that_became_unavailable_after_a_verified_save(): void
    {
        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(15));
        [$guest, $trip, $first, $second, $friday] = $this->twoStops();
        $this->add($guest, $trip, $first, $friday, '14:00', 'restore-verified-first')->assertCreated();
        $added = $this->add($guest, $trip, $second, $friday, '16:00', 'restore-verified-second')->assertCreated()->json('data');

        $this->assertSame([], ItineraryItem::query()->findOrFail($added['id'])->acknowledgements);

        $token = $this->deleteJson("/api/itinerary-items/{$added['id']}", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('undo.token');

        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(fail: true));

        $restore = $this->postJson('/api/itinerary-items/restore', ['token' => $token], ['X-Guest-Token' => $guest->token]);

        $restore->assertStatus(422);
        $this->assertSame('travel_unavailable', $restore->json('code'));
        $this->assertTrue((bool) $restore->json('acknowledge_required'));
        $this->assertSame(1, ItineraryItem::query()->count());
        $this->assertTrue(ItineraryItem::query()->where('experience_id', $first->id)->exists());
    }

    public function test_restore_keeps_a_stop_saved_with_unconfirmed_hours(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);
        $experience->place->update(['opening_hours' => null]);
        $created = $this->add($guest, $trip, $experience, $friday, '14:00', 'restore-hours', true)->assertCreated()->json('data');

        $this->assertSame(
            ['hours_unconfirmed'],
            ItineraryItem::query()->findOrFail($created['id'])->acknowledgements,
        );

        $token = $this->deleteJson("/api/itinerary-items/{$created['id']}", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('undo.token');

        $this->postJson('/api/itinerary-items/restore', ['token' => $token], ['X-Guest-Token' => $guest->token])
            ->assertCreated();
        $this->assertSame(1, ItineraryItem::query()->count());
        $this->assertSame(
            ['hours_unconfirmed'],
            ItineraryItem::query()->findOrFail($created['id'])->acknowledgements,
        );
    }

    public function test_same_day_time_change_refuses_an_overlap_and_keeps_the_original_time(): void
    {
        $this->app->instance(RoutingProvider::class, new FixedRoutingProvider(15));
        [$guest, $trip, $first, $second, $friday] = $this->twoStops();
        $kept = $this->add($guest, $trip, $first, $friday, '14:00', 'overlap-kept')->assertCreated()->json('data');
        $moving = $this->add($guest, $trip, $second, $friday, '16:00', 'overlap-moving')->assertCreated()->json('data');
        $revision = (int) Itinerary::query()->where('trip_id', $trip->id)->value('edit_revision');

        $this->patchJson("/api/itinerary-items/{$moving['id']}", [
            'starts_at' => $friday->setTime(14, 30)->format('Y-m-d\TH:i:s'),
            'expected_revision' => $revision,
            'operation_id' => 'overlap-move',
        ], ['X-Guest-Token' => $guest->token])->assertStatus(422);

        $this->assertTrue(
            ItineraryItem::query()->findOrFail($moving['id'])->starts_at->equalTo($friday->setTime(16, 0)),
        );
        $this->assertSame($revision, (int) Itinerary::query()->where('trip_id', $trip->id)->value('edit_revision'));
        $this->assertSame($kept['id'], ItineraryItem::query()->findOrFail($kept['id'])->id);
    }

    public function test_a10_failed_review_is_never_all_clear(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok(['fri' => [['09:00', '18:00']]]);
        $this->add($guest, $trip, $experience, $friday, '14:00', 'a10-review')->assertCreated();

        $this->app->instance(PlanReviewService::class, new class extends PlanReviewService
        {
            public function __construct() {}

            public function review(\App\Domains\Trips\Models\Itinerary $itinerary): array
            {
                throw new \RuntimeException('review unavailable');
            }
        });

        $review = $this->postJson("/api/trips/{$trip->id}/review", [], ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data');

        $this->assertFalse($review['all_clear']);
        $this->assertSame('partial', $review['coverage']);
        $this->assertSame([], $review['issues']);
    }

    public function test_b07_stale_preview_revision_does_not_write(): void
    {
        [$guest, $trip, $first, $second, $friday] = $this->twoStops();
        $this->add($guest, $trip, $first, $friday, '11:00', 'b07-first')->assertCreated();
        $stale = (int) Itinerary::query()->where('trip_id', $trip->id)->value('edit_revision');

        $this->getJson("/api/trips/{$trip->id}/schedule-preview?experience_id={$second->id}", ['X-Guest-Token' => $guest->token])
            ->assertOk();

        $this->add($guest, $trip, $second, $friday, '16:00', 'b07-other')->assertCreated();

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $first->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(14, 0)->format('Y-m-d\TH:i:s'),
            'repeat_mode' => 'add_another',
            'expected_revision' => $stale,
            'operation_id' => 'b07-stale',
        ], ['X-Guest-Token' => $guest->token])->assertStatus(409);

        $this->assertSame(2, ItineraryItem::query()->count());
    }

    public function test_c01_failed_move_leaves_the_saturday_visit(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok([
            'fri' => [['08:00', '10:00']],
            'sat' => [['09:00', '18:00']],
        ]);
        $saturday = $friday->addDay();
        $existing = $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $saturday->toDateString(),
            'starts_at' => $saturday->setTime(16, 12)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'c01-keep',
        ], ['X-Guest-Token' => $guest->token])->assertCreated()->json('data');

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(14, 0)->format('Y-m-d\TH:i:s'),
            'repeat_mode' => 'move_existing',
            'move_item_id' => $existing['id'],
            'operation_id' => 'c01-fail-move',
        ], ['X-Guest-Token' => $guest->token])->assertStatus(422);

        $item = ItineraryItem::query()->findOrFail($existing['id']);
        $this->assertSame($saturday->toDateString(), $item->day->date->toDateString());
        $this->assertSame(1, ItineraryItem::query()->count());
    }

    public function test_d04_ordinary_production_accounts_see_no_sandbox_offers_or_export_bookings(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->app['env'] = 'production';
        config(['experience.providers.sandbox.expose_in_production' => false]);

        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $product = ProviderProduct::query()->where('provider', 'sandbox')->firstOrFail();
        $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));

        $offers = $this->getJson("/api/experiences/{$product->experience_id}/offers", ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data');
        $this->assertFalse(collect($offers)->contains(fn ($offer) => ($offer['provider'] ?? null) === 'sandbox'));

        $export = $this->getJson('/api/privacy/export', ['X-Guest-Token' => $guest->token])->assertOk()->json('data');
        $this->assertArrayNotHasKey('bookings', $export);
    }

    public function test_d04_ordinary_production_accounts_cannot_open_sandbox_bookings(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->app['env'] = 'production';
        config(['experience.providers.sandbox.expose_in_production' => false]);
        config(['experience.billing.tester_emails' => ['qa@example.com']]);

        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $product = ProviderProduct::query()->where('provider', 'sandbox')->firstOrFail();
        $booking = $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));

        $this->getJson("/api/bookings/{$booking->id}", ['X-Guest-Token' => $guest->token])->assertNotFound();

        $tester = User::factory()->create(['email' => 'qa@example.com']);
        $owned = $this->booking(new Actor(userId: $tester->id), $product, BookingState::Confirmed, CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));
        Sanctum::actingAs($tester);
        $this->getJson("/api/bookings/{$owned->id}")->assertOk();
        $this->getJson('/api/bookings')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_d04_production_flag_reveals_sandbox_and_legacy_rows_are_counted_only(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->app['env'] = 'production';
        config(['experience.providers.sandbox.expose_in_production' => true]);

        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $product = ProviderProduct::query()->where('provider', 'sandbox')->firstOrFail();
        $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));
        $legacy = Booking::create([
            'guest_session_id' => $guest->id,
            'reference' => 'EXP-LEGACY1',
            'state' => BookingState::Confirmed,
            'provider' => 'legacy-unknown',
            'fulfilment' => 'native',
            'idempotency_key' => (string) Str::uuid(),
            'currency' => 'GBP',
        ]);

        $this->getJson('/api/bookings', ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->assertJsonCount(2, 'data');

        Artisan::call('experience:sandbox-legacy-report', ['--json' => true]);
        $report = Artisan::output();
        $payload = json_decode($report, true);
        $this->assertSame(1, $payload['sandbox_bookings'] ?? null, $report);
        $this->assertSame(1, $payload['ambiguous_legacy_bookings'] ?? null, $report);
        $this->assertStringNotContainsString('EXP-LEGACY1', $report);
        $this->assertStringNotContainsString($legacy->id, $report);

        $this->assertSame('legacy-unknown', $legacy->fresh()->provider);
        $bookingUris = collect(Route::getRoutes())
            ->map(fn ($route) => $route->uri())
            ->filter(fn (string $uri) => str_contains($uri, 'booking'));
        $this->assertFalse($bookingUris->contains(fn (string $uri) => str_contains($uri, 'callback') || str_contains($uri, 'webhook')));
    }

    /**
     * @return array{0: GuestSession, 1: Trip, 2: Experience, 3: CarbonImmutable}
     */
    private function bangkok(array $hours): array
    {
        $destination = $this->destination([
            'name' => 'Bangkok',
            'timezone' => 'Asia/Bangkok',
            'lat' => 13.7563,
            'lng' => 100.5018,
        ]);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $friday = CarbonImmutable::parse('2026-12-25', 'Asia/Bangkok');
        $journey = $this->journey($destination, $actor, [
            'starts_on' => $friday->toDateString(),
            'ends_on' => $friday->addDay()->toDateString(),
            'adults' => 1,
        ]);
        $experience = $this->experience($destination, [
            'slug' => 'one-'.Str::random(5),
            'title' => 'First stop',
            'lat' => 13.7500,
            'lng' => 100.5000,
            'expected_duration_minutes' => 60,
            'opening_hours' => $hours,
        ]);
        $trip = Trip::create(array_merge($actor->ownerAttributes(), [
            'journey_id' => $journey->id,
            'title' => 'Bangkok',
        ]));

        return [$guest, $trip, $experience, $friday];
    }

    /**
     * @param  array<string, mixed>|null  $hours
     * @return array{0: GuestSession, 1: Trip, 2: Experience, 3: Experience, 4: CarbonImmutable}
     */
    private function twoStops(?array $hours = ['fri' => [['09:00', '18:00']]]): array
    {
        [$guest, $trip, $first, $friday] = $this->bangkok($hours ?? ['fri' => [['09:00', '18:00']]]);
        if ($hours === null) {
            $first->place->update(['opening_hours' => null]);
        }
        $second = $this->experience($trip->journey->destination, [
            'slug' => 'two-'.Str::random(5),
            'title' => 'Second stop',
            'lat' => 13.8000,
            'lng' => 100.5500,
            'expected_duration_minutes' => 60,
            'opening_hours' => $hours,
        ]);

        return [$guest, $trip, $first, $second, $friday];
    }

    private function add(GuestSession $guest, Trip $trip, Experience $experience, CarbonImmutable $day, string $time, string $op, bool $ack = false)
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $day->toDateString(),
            'starts_at' => $day->setTime($hour, $minute)->format('Y-m-d\TH:i:s'),
            'acknowledge_unconfirmed_hours' => $ack,
            'operation_id' => $op,
        ], ['X-Guest-Token' => $guest->token]);
    }

    private function booking(Actor $actor, ProviderProduct $product, BookingState $state, ?CarbonImmutable $startsAt): Booking
    {
        $booking = Booking::create(array_merge($actor->ownerAttributes(), [
            'reference' => 'EXP-'.strtoupper(Str::random(8)),
            'state' => $state,
            'provider' => $product->provider,
            'fulfilment' => 'native',
            'provider_booking_id' => 'SBX-'.Str::random(8),
            'idempotency_key' => (string) Str::uuid(),
            'currency' => $product->currency,
            'total_minor' => 2600,
            'cancellation_policy' => $product->cancellation_policy,
        ]));

        $booking->items()->create([
            'experience_id' => $product->experience_id,
            'provider_product_id' => $product->id,
            'title' => $product->title,
            'quantity' => 1,
            'unit_price_minor' => 2600,
            'currency' => $product->currency,
            'starts_at' => $startsAt,
            'state' => $state->value,
        ]);

        return $booking;
    }

    private function dayCount(GuestSession $guest, Trip $trip, CarbonImmutable $day): int
    {
        $payload = $this->getJson("/api/trips/{$trip->id}", ['X-Guest-Token' => $guest->token])->assertOk()->json('data.itinerary.days');

        return (int) collect($payload)->firstWhere('date', $day->toDateString())['stop_count'];
    }
}
