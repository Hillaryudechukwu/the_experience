<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Discovery\Services\CandidateBuilder;
use App\Domains\Discovery\Services\ContextEngine;
use App\Domains\Identity\Models\GuestSession;
use App\Domains\Shared\ValueObjects\Actor;
use Illuminate\Support\Facades\DB;
use App\Domains\Trips\Models\Itinerary;
use App\Domains\Trips\Models\ItineraryDay;
use App\Domains\Trips\Models\ItineraryItem;
use App\Domains\Trips\Models\Trip;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

class CommercialReadinessTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    public function test_r01_legacy_count_summary_is_repaired_from_visible_items(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok([
            'fri' => [['09:00', '22:00']],
        ]);

        foreach (['10:00', '12:00', '16:00'] as $i => $time) {
            $this->postJson("/api/trips/{$trip->id}/items", [
                'experience_id' => $this->experience($trip->journey->destination, [
                    'opening_hours' => ['fri' => [['09:00', '22:00']]],
                    'lat' => 13.75 + ($i * 0.001),
                    'lng' => 100.50,
                ])->id,
                'date' => $friday->toDateString(),
                'starts_at' => $friday->setTime(...array_map('intval', explode(':', $time)))->format('Y-m-d\TH:i:s'),
                'acknowledgements' => ['travel_unconfirmed'],
                'operation_id' => 'r01-'.$i,
            ], ['X-Guest-Token' => $guest->token])->assertCreated();
        }

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(18, 0)->format('Y-m-d\TH:i:s'),
            'acknowledgements' => ['travel_unconfirmed'],
            'operation_id' => 'r01-manual',
        ], ['X-Guest-Token' => $guest->token])->assertCreated();

        $day = ItineraryDay::query()->where('date', $friday->toDateString())->firstOrFail();
        $day->update(['summary' => '3 experiences planned']);

        $payload = $this->getJson("/api/trips/{$trip->id}", ['X-Guest-Token' => $guest->token])
            ->assertOk()
            ->json('data.itinerary.days.0');

        $this->assertSame(4, $payload['stop_count']);
        $this->assertSame(4, $payload['experience_count']);
        $this->assertSame('4 stops', $payload['count_label']);
        $this->assertSame('4 experiences planned', $payload['summary']);
        $this->assertCount(4, $payload['items']);
        $this->assertSame('3 experiences planned', $day->fresh()->summary);
    }

    public function test_r01_mixed_day_keeps_commitment_wording_and_free_day_narrative(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok([
            'fri' => [['09:00', '22:00']],
        ]);

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(10, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'r01-mixed',
        ], ['X-Guest-Token' => $guest->token])->assertCreated();

        $itinerary = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $day = $itinerary->days()->where('date', $friday->toDateString())->firstOrFail();
        $day->items()->create([
            'kind' => 'anchor',
            'title' => 'Dinner booking',
            'starts_at' => $friday->setTime(19, 0)->utc(),
            'ends_at' => $friday->setTime(20, 30)->utc(),
            'locked' => true,
            'sort' => 9,
        ]);
        $day->update(['summary' => '1 experience planned around 1 fixed commitment']);

        $payload = collect($this->getJson("/api/trips/{$trip->id}", ['X-Guest-Token' => $guest->token])->json('data.itinerary.days'))
            ->firstWhere('date', $friday->toDateString());

        $this->assertSame(2, $payload['stop_count']);
        $this->assertSame(1, $payload['experience_count']);
        $this->assertSame('2 stops including 1 experience', $payload['count_label']);
        $this->assertSame('1 experience planned around 1 fixed commitment', $payload['summary']);

        $empty = ItineraryDay::query()->create([
            'itinerary_id' => $itinerary->id,
            'date' => $friday->addDay()->toDateString(),
            'summary' => 'A free day: nothing else fits around your commitments',
        ]);

        $free = collect($this->getJson("/api/trips/{$trip->id}", ['X-Guest-Token' => $guest->token])->json('data.itinerary.days'))
            ->firstWhere('date', $empty->date->toDateString());
        $this->assertSame('A free day: nothing else fits around your commitments', $free['summary']);
        $this->assertSame(0, $free['stop_count']);

        $day->items()->create([
            'kind' => 'meal',
            'title' => 'Lunch',
            'starts_at' => $friday->setTime(12, 30)->utc(),
            'ends_at' => $friday->setTime(13, 30)->utc(),
            'sort' => 10,
        ]);

        $withMeal = collect($this->getJson("/api/trips/{$trip->id}", ['X-Guest-Token' => $guest->token])->json('data.itinerary.days'))
            ->firstWhere('date', $friday->toDateString());
        $this->assertSame(3, $withMeal['stop_count']);
        $this->assertSame('3 stops including 1 experience', $withMeal['count_label']);
        $this->assertSame('1 experience planned around 1 fixed commitment', $withMeal['summary']);

        $mealOnly = ItineraryDay::query()->create([
            'itinerary_id' => $itinerary->id,
            'date' => $friday->addDays(2)->toDateString(),
            'summary' => 'A free day: everything we would suggest is already earlier in your plan',
        ]);
        $mealOnly->items()->create([
            'kind' => 'meal',
            'title' => 'Dinner',
            'starts_at' => $friday->addDays(2)->setTime(19, 0)->utc(),
            'ends_at' => $friday->addDays(2)->setTime(20, 0)->utc(),
            'sort' => 1,
        ]);

        $kept = collect($this->getJson("/api/trips/{$trip->id}", ['X-Guest-Token' => $guest->token])->json('data.itinerary.days'))
            ->firstWhere('date', $mealOnly->date->toDateString());
        $this->assertSame('A free day: everything we would suggest is already earlier in your plan', $kept['summary']);
        $this->assertSame('1 stop', $kept['count_label']);
    }

    public function test_r01_meal_stops_are_included_in_the_visible_day_total(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok([
            'fri' => [['09:00', '22:00']],
        ]);

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(10, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'r01-meal-experience',
        ], ['X-Guest-Token' => $guest->token])->assertCreated();

        $itinerary = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $day = $itinerary->days()->where('date', $friday->toDateString())->firstOrFail();
        $day->items()->create([
            'kind' => 'meal',
            'title' => 'Lunch',
            'starts_at' => $friday->setTime(12, 30)->utc(),
            'ends_at' => $friday->setTime(13, 30)->utc(),
            'sort' => 9,
        ]);
        $day->update(['summary' => '1 experience planned']);

        $payload = collect($this->getJson("/api/trips/{$trip->id}", ['X-Guest-Token' => $guest->token])->json('data.itinerary.days'))
            ->firstWhere('date', $friday->toDateString());

        $this->assertSame(2, $payload['stop_count']);
        $this->assertSame(1, $payload['experience_count']);
        $this->assertSame('2 stops including 1 experience', $payload['count_label']);
        $this->assertSame('1 experience planned among 2 stops', $payload['summary']);
        $this->assertSame('1 experience planned', $day->fresh()->summary);
    }

    public function test_r01_failed_add_does_not_change_visible_counts(): void
    {
        [$guest, $trip, $experience, $friday] = $this->bangkok([
            'fri' => [['09:00', '12:00']],
        ]);
        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(10, 0)->format('Y-m-d\TH:i:s'),
            'operation_id' => 'r01-ok',
        ], ['X-Guest-Token' => $guest->token])->assertCreated();

        $before = $this->getJson("/api/trips/{$trip->id}", ['X-Guest-Token' => $guest->token])->json('data.itinerary.days.0');

        $this->postJson("/api/trips/{$trip->id}/items", [
            'experience_id' => $experience->id,
            'date' => $friday->toDateString(),
            'starts_at' => $friday->setTime(18, 0)->format('Y-m-d\TH:i:s'),
            'repeat_mode' => 'add_another',
            'operation_id' => 'r01-fail',
        ], ['X-Guest-Token' => $guest->token])->assertStatus(422);

        $after = $this->getJson("/api/trips/{$trip->id}", ['X-Guest-Token' => $guest->token])->json('data.itinerary.days.0');
        $this->assertSame($before['stop_count'], $after['stop_count']);
        $this->assertSame($before['summary'], $after['summary']);
        $this->assertSame($before['count_label'], $after['count_label']);
    }

    public function test_r02_kids_does_not_silently_return_the_unfiltered_city(): void
    {
        $destination = $this->destination(['name' => 'Bangkok', 'timezone' => 'Asia/Bangkok']);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $this->journey($destination, $actor, [
            'starts_on' => '2026-12-25',
            'ends_on' => '2026-12-26',
            'adults' => 1,
        ]);

        /* Default fixture is_free=true would make Free return culture too, because
           the Free chip maps to experiences.is_free rather than the free tag. */
        $culture = $this->experience($destination, ['slug' => 'palace', 'title' => 'Palace', 'is_free' => false, 'price_from_minor' => 800, 'categories' => ['culture']]);
        $free = $this->experience($destination, ['slug' => 'market', 'title' => 'Market', 'is_free' => true, 'categories' => ['free']]);

        $all = collect($this->postJson('/api/discovery/now', [
            'destination_id' => $destination->id,
            'limit' => 40,
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data'))->pluck('id')->all();

        $kids = $this->postJson('/api/discovery/now', [
            'destination_id' => $destination->id,
            'categories' => ['family'],
            'limit' => 40,
        ], ['X-Guest-Token' => $guest->token])->assertOk();

        $freeIds = collect($this->postJson('/api/discovery/now', [
            'destination_id' => $destination->id,
            'categories' => ['free'],
            'limit' => 40,
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$culture->id, $free->id], $all);
        $this->assertSame([], $kids->json('data'));
        $this->assertNotSame($all, $kids->json('data'));
        $this->assertEqualsCanonicalizing([$free->id], $freeIds);
        $this->assertSame('Nothing matched that filter. Clear it to see everything in this city.', $kids->json('notice'));
        $this->assertNotSame(
            'Nothing matched that exactly, so these are the closest fit on everything else you asked for.',
            $kids->json('notice'),
        );
    }

    public function test_r02_family_report_is_read_only(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $before = \App\Domains\Experiences\Models\Experience::query()->count();

        $exit = Artisan::call('experience:catalogue-family-report', ['slug' => 'bangkok', '--json' => true]);
        $this->assertSame(0, $exit);
        $payload = json_decode(Artisan::output(), true);
        $this->assertSame(0, $payload['writes']);
        $this->assertSame($before, \App\Domains\Experiences\Models\Experience::query()->count());
        $this->assertArrayHasKey('family_tagged', $payload);
    }

    public function test_r04_review_is_read_only_and_separates_timing_from_repeats(): void
    {
        [$guest, $trip] = $this->r04Fixture();
        $revision = (int) Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->value('edit_revision');
        $itemCount = ItineraryItem::query()->count();

        $get = $this->getJson("/api/trips/{$trip->id}/review", ['X-Guest-Token' => $guest->token])->assertOk()->json('data');
        $post = $this->postJson("/api/trips/{$trip->id}/review", [], ['X-Guest-Token' => $guest->token])->assertOk()->json('data');

        $this->assertSame(5, $get['timing_issue_count']);
        $this->assertSame(1, $get['repeat_issue_count']);
        $this->assertSame('5 timing conflicts and 1 repeat to review', $get['summary']);
        $this->assertSame($get['summary'], $post['summary']);
        $this->assertSame(0, $get['writes']);
        $this->assertSame($itemCount, ItineraryItem::query()->count());
        $this->assertSame($revision, (int) Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->value('edit_revision'));

        $repeat = collect($get['issues'])->firstWhere('reason', 'repeat_visit');
        $ids = array_column($repeat['evidence']['visits'], 'entry_id');
        $this->postJson("/api/trips/{$trip->id}/review/repeats", [
            'entry_ids' => $ids,
        ], ['X-Guest-Token' => $guest->token])->assertOk();

        $afterRepeat = $this->getJson("/api/trips/{$trip->id}/review", ['X-Guest-Token' => $guest->token])->json('data');
        $this->assertSame(5, $afterRepeat['timing_issue_count']);
        $this->assertSame(0, $afterRepeat['repeat_issue_count']);
        $this->assertSame($itemCount, ItineraryItem::query()->count());

        $temple = collect($this->getJson("/api/trips/{$trip->id}", ['X-Guest-Token' => $guest->token])->json('data.itinerary.days'))
            ->flatMap(fn (array $day) => $day['items'])
            ->firstWhere('title', 'Temple of the Emerald Buddha');
        $this->assertNotNull($temple);

        $this->patchJson("/api/itinerary-items/{$temple['id']}", [
            'date' => '2026-12-25',
            'starts_at' => '2026-12-25T10:00:00',
            'acknowledgements' => ['travel_unconfirmed'],
        ], ['X-Guest-Token' => $guest->token])->assertOk();

        $afterFix = $this->getJson("/api/trips/{$trip->id}/review", ['X-Guest-Token' => $guest->token])->json('data');
        $this->assertSame(4, $afterFix['timing_issue_count']);
        $this->assertSame(0, $afterFix['repeat_issue_count']);
        $this->assertSame($itemCount, ItineraryItem::query()->count());
    }

    public function test_r03_unmapped_published_venues_remain_in_discovery(): void
    {
        $destination = $this->destination(['name' => 'Bangkok', 'timezone' => 'Asia/Bangkok']);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $mapped = $this->experience($destination, ['slug' => 'mapped', 'title' => 'Mapped Hall', 'lat' => $destination->lat, 'lng' => $destination->lng]);
        $unmapped = $this->experience($destination, ['slug' => 'unmapped', 'title' => 'Unmapped Hall']);
        $unmapped->update(['place_id' => null]);

        $ids = collect($this->postJson('/api/discovery/now', [
            'destination_id' => $destination->id,
            'limit' => 40,
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$mapped->id, $unmapped->id], $ids);
        $this->assertNull(collect($this->postJson('/api/discovery/now', [
            'destination_id' => $destination->id,
            'limit' => 40,
        ], ['X-Guest-Token' => $guest->token])->json('data'))->firstWhere('id', $unmapped->id)['location']);
    }

    public function test_slug_only_discovery_does_not_return_another_citys_unmapped_venue(): void
    {
        $bangkok = $this->destination([
            'slug' => 'bangkok-scope',
            'name' => 'Bangkok',
            'timezone' => 'Asia/Bangkok',
            'lat' => 13.7563,
            'lng' => 100.5018,
        ]);
        $london = $this->destination([
            'slug' => 'london-scope',
            'name' => 'London',
            'timezone' => 'Europe/London',
            'lat' => 51.5074,
            'lng' => -0.1278,
        ]);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $mapped = $this->experience($bangkok, [
            'slug' => 'bangkok-mapped',
            'title' => 'Bangkok Mapped',
            'lat' => 13.7563,
            'lng' => 100.5018,
        ]);
        $foreign = $this->experience($london, ['slug' => 'london-unmapped', 'title' => 'London Unmapped']);
        $foreign->update(['place_id' => null]);

        $ids = collect($this->postJson('/api/discovery/now', [
            'destination' => $bangkok->slug,
            'limit' => 40,
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$mapped->id], $ids);
        $this->assertNotContains($foreign->id, $ids);
    }

    public function test_precise_now_does_not_treat_unmapped_venues_as_nearby(): void
    {
        $destination = $this->destination([
            'name' => 'Bangkok',
            'timezone' => 'Asia/Bangkok',
            'lat' => 13.7563,
            'lng' => 100.5018,
        ]);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $mapped = $this->experience($destination, [
            'slug' => 'nearby-mapped',
            'title' => 'Nearby Mapped',
            'lat' => 13.7563,
            'lng' => 100.5018,
        ]);
        $unmapped = $this->experience($destination, ['slug' => 'nearby-unmapped', 'title' => 'Nearby Unmapped']);
        $unmapped->update(['place_id' => null]);

        $nearby = collect($this->postJson('/api/discovery/now', [
            'destination_id' => $destination->id,
            'lat' => 13.7563,
            'lng' => 100.5018,
            'location_precision' => 'precise',
            'limit' => 40,
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$mapped->id], $nearby);

        $map = collect($this->postJson('/api/discovery/now', [
            'destination_id' => $destination->id,
            'lat' => 13.7563,
            'lng' => 100.5018,
            'location_precision' => 'precise',
            'include_unmapped' => true,
            'limit' => 40,
        ], ['X-Guest-Token' => $guest->token])->assertOk()->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$mapped->id, $unmapped->id], $map);
    }

    public function test_postgresql_candidates_keep_the_nearest_venues_before_the_limit(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Nearest-first candidate order is the PostgreSQL earthdistance path.');
        }

        $destination = $this->destination([
            'name' => 'Bangkok',
            'timezone' => 'Asia/Bangkok',
            'lat' => 13.7563,
            'lng' => 100.5018,
        ]);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $near = $this->experience($destination, ['slug' => 'near', 'title' => 'Near Hall', 'lat' => 13.7563, 'lng' => 100.5018]);
        $mid = $this->experience($destination, ['slug' => 'mid', 'title' => 'Mid Hall', 'lat' => 13.7663, 'lng' => 100.5018]);
        $far = $this->experience($destination, ['slug' => 'far', 'title' => 'Far Hall', 'lat' => 13.7963, 'lng' => 100.5018]);
        $unmapped = $this->experience($destination, ['slug' => 'unmapped-near', 'title' => 'Unmapped Hall']);
        $unmapped->update(['place_id' => null]);

        $context = app(ContextEngine::class)->build($actor, [
            'destination_id' => $destination->id,
            'lat' => 13.7563,
            'lng' => 100.5018,
            'location_precision' => 'precise',
            'surface' => 'now',
        ]);

        $ids = collect(app(CandidateBuilder::class)->build($context, [
            'destination_id' => $destination->id,
            'include_unmapped' => true,
            'limit' => 2,
        ]))->map(fn ($candidate) => $candidate->experience->id)->all();

        $this->assertSame([$near->id, $mid->id], $ids);
        $this->assertNotContains($far->id, $ids);
        $this->assertNotContains($unmapped->id, $ids);
    }

    public function test_remembered_assistant_categories_relax_when_nothing_matches(): void
    {
        $destination = $this->destination();
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $gallery = $this->experience($destination, [
            'slug' => 'quiet-gallery',
            'title' => 'Quiet Gallery',
            'categories' => ['culture'],
        ]);

        $this->withHeader('X-Guest-Token', $guest->token)
            ->postJson('/api/assistant/message', [
                'destination_id' => $destination->id,
                'lat' => $destination->lat,
                'lng' => $destination->lng,
                'message' => 'somewhere to eat',
            ])
            ->assertOk();

        $now = $this->postJson('/api/discovery/now', [
            'destination_id' => $destination->id,
            'limit' => 40,
        ], ['X-Guest-Token' => $guest->token])->assertOk();

        $this->assertSame([$gallery->id], collect($now->json('data'))->pluck('id')->all());
        $this->assertSame(
            'Nothing matched that exactly, so these are the closest fit on everything else you asked for.',
            $now->json('notice'),
        );
    }

    public function test_r05_search_echoes_the_submitted_query(): void
    {
        $destination = $this->destination(['name' => 'Bangkok']);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $this->experience($destination, ['slug' => 'museum-siam', 'title' => 'Museum Siam', 'categories' => ['culture']]);

        $named = $this->postJson('/api/discovery/search', [
            'q' => 'Museum Siam',
            'destination_id' => $destination->id,
        ], ['X-Guest-Token' => $guest->token])->assertOk();

        $this->assertSame('Museum Siam', $named->json('interpreted.query'));
        $this->assertSame('Museum Siam', $named->json('data.0.title'));

        $empty = $this->postJson('/api/discovery/search', [
            'q' => 'zzqxnonexistent987',
            'destination_id' => $destination->id,
        ], ['X-Guest-Token' => $guest->token])->assertOk();

        $this->assertSame('zzqxnonexistent987', $empty->json('interpreted.query'));
        $this->assertSame([], $empty->json('data'));
        $this->assertNull($empty->json('notice'));
    }

    /**
     * @return array{0: GuestSession, 1: Trip, 2: mixed, 3: CarbonImmutable}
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
     * @return array{0: GuestSession, 1: Trip}
     */
    private function r04Fixture(): array
    {
        [$guest, $trip, $kPanich, $friday] = $this->bangkok([
            'fri' => [['09:00', '22:00']],
            'sat' => [['09:00', '17:00']],
        ]);
        $saturday = $friday->addDay();
        $destination = $trip->journey->destination;

        $wang = $this->experience($destination, [
            'title' => 'Wang Lang Market',
            'opening_hours' => ['fri' => [['09:00', '22:00']], 'sat' => [['09:00', '22:00']]],
            'lat' => 13.76,
            'lng' => 100.49,
        ]);
        $temple = $this->experience($destination, [
            'title' => 'Temple of the Emerald Buddha',
            'opening_hours' => ['fri' => [['08:30', '15:30']], 'sat' => [['08:30', '15:30']]],
            'lat' => 13.75,
            'lng' => 100.49,
        ]);
        $museum = $this->experience($destination, [
            'title' => 'National Museum Bangkok',
            'opening_hours' => ['fri' => [['09:00', '16:00']], 'sat' => [['09:00', '16:00']]],
            'lat' => 13.757,
            'lng' => 100.492,
        ]);
        $pillar = $this->experience($destination, [
            'title' => 'Bangkok City Pillar Shrine',
            'opening_hours' => ['fri' => [['06:30', '18:30']], 'sat' => [['06:30', '18:30']]],
            'lat' => 13.752,
            'lng' => 100.494,
            'expected_duration_minutes' => 75,
        ]);
        $siam = $this->experience($destination, [
            'title' => 'Museum Siam',
            'opening_hours' => ['fri' => [['10:00', '18:00']], 'sat' => [['10:00', '18:00']]],
            'lat' => 13.744,
            'lng' => 100.494,
            'expected_duration_minutes' => 75,
        ]);
        $kPanich->update(['title' => 'K. Panich', 'expected_duration_minutes' => 75]);

        $add = function ($experience, $day, string $time, string $op) use ($guest, $trip) {
            return $this->postJson("/api/trips/{$trip->id}/items", [
                'experience_id' => $experience->id,
                'date' => $day->toDateString(),
                'starts_at' => $day->setTime(...array_map('intval', explode(':', $time)))->format('Y-m-d\TH:i:s'),
                'acknowledgements' => ['travel_unconfirmed', 'hours_unconfirmed'],
                'acknowledge_unconfirmed_hours' => true,
                'repeat_mode' => 'add_another',
                'operation_id' => $op,
            ], ['X-Guest-Token' => $guest->token]);
        };

        $add($kPanich, $friday, '14:00', 'r04-kp-fri')->assertCreated();
        $add($wang, $friday, '16:15', 'r04-wang')->assertCreated();

        /* Historical bad rows: persist visits the writer would now refuse. */
        $itinerary = Itinerary::query()->where('trip_id', $trip->id)->where('is_current', true)->firstOrFail();
        $fridayDay = $itinerary->days()->firstOrCreate(['date' => $friday->toDateString()], ['summary' => '3 experiences planned']);
        $saturdayDay = $itinerary->days()->firstOrCreate(['date' => $saturday->toDateString()], ['summary' => 'Added by you']);

        $place = function ($day, $experience, string $time, int $minutes) {
            [$hour, $minute] = array_map('intval', explode(':', $time));
            $starts = $day->date instanceof CarbonImmutable
                ? CarbonImmutable::parse($day->date->toDateString().' '.$time, 'Asia/Bangkok')
                : CarbonImmutable::parse($day->date.' '.$time, 'Asia/Bangkok');

            $day->items()->create([
                'kind' => 'experience',
                'experience_id' => $experience->id,
                'title' => $experience->title,
                'starts_at' => $starts->utc(),
                'ends_at' => $starts->addMinutes($minutes)->utc(),
                'travel_minutes_from_previous' => 10,
                'locked' => false,
                'sort' => 10,
            ]);
        };

        $place($fridayDay, $temple, '17:39', 60);
        $place($fridayDay, $museum, '20:46', 60);
        $place($saturdayDay, $kPanich, '16:12', 75);
        $place($saturdayDay, $pillar, '17:46', 75);
        $place($saturdayDay, $siam, '20:45', 75);

        return [$guest, $trip];
    }
}
