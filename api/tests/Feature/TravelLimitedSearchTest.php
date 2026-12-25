<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Destinations\Models\Destination;
use App\Domains\Experiences\Models\Experience;
use App\Domains\ExternalSources\Contracts\RoutingProvider;
use App\Domains\ExternalSources\DTO\TravelEstimate;
use App\Domains\ExternalSources\Providers\EstimatorRoutingProvider;
use App\Domains\Identity\Models\GuestSession;
use App\Domains\Shared\ValueObjects\GeoPoint;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

/**
 * PR99-03: "within N minutes" is applied to the whole candidate pool before
 * ranking and the result limit, from a real origin only.
 *
 * Estimator routing from the Bangkok centre: about 0.011° of latitude is a
 * 20-minute walk, 0.06° is a 30-minute transit ride. Synthetic fixtures.
 */
class TravelLimitedSearchTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    private const LAT = 13.7563;

    private const LNG = 100.5018;

    private Destination $city;

    private GuestSession $guest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 03:49:00', 'UTC'));
        $this->city = $this->destination(['name' => 'Bangkok', 'timezone' => 'Asia/Bangkok', 'lat' => self::LAT, 'lng' => self::LNG, 'currency' => 'THB']);
        $this->guest = GuestSession::create(['token' => Str::random(40)]);
    }

    /** SEARCH01 / SEARCH08: the top twelve are all too far; eight lower-ranked ones are close. */
    public function test_search01_lower_ranked_venues_within_reach_are_returned(): void
    {
        $near = [];
        for ($i = 0; $i < 42; $i++) {
            $this->venue("Famous Site {$i}", 0.06 + $i * 0.0005, ['uniqueness' => 95, 'iconic_weight' => 95, 'value_signal' => 90]);
        }
        for ($i = 0; $i < 8; $i++) {
            $near[] = $this->venue("Local Shrine {$i}", 0.002 + $i * 0.0005, ['uniqueness' => 20, 'iconic_weight' => 15, 'value_signal' => 30])->id;
        }

        $response = $this->search('History within 20 minutes');

        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing($near, $ids, 'All eight reachable venues, none of the famous far ones.');
        $this->assertTrue($response->json('travel_constraint.applied'));
        $this->assertSame(8, $response->json('travel_constraint.eligible'));
        $this->assertSame(42, $response->json('travel_constraint.excluded_over_limit'));
        $this->assertContains($response->json('primary.experience_id'), $ids, 'SEARCH08: the primary is one of the results.');
    }

    /** SEARCH02 / SEARCH03: exactly 20 minutes is in; 22 is out. */
    public function test_search02_03_limit_is_inclusive(): void
    {
        $exact = $this->venue('Exactly Twenty', 0.01097);
        $over = $this->venue('Twenty Two', 0.0117);

        $response = $this->search('History within 20 minutes');
        $minutes = collect($response->json('data'))->pluck('travel.minutes', 'id');

        $this->assertSame(20, $minutes[$exact->id] ?? null);
        $this->assertArrayNotHasKey($over->id, $minutes->all());
    }

    /** SEARCH04: an unknown travel time is never claimed to be within the limit. */
    public function test_search04_unknown_travel_time_is_not_eligible(): void
    {
        $known = $this->venue('Known Route', 0.003);
        $unknown = $this->venue('No Route', 0.004);
        $this->routingFailsFor([0.004]);

        $response = $this->search('History within 20 minutes');

        $this->assertSame([$known->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertSame(1, $response->json('travel_constraint.excluded_unknown_travel'));
        $this->assertNotContains($unknown->id, collect($response->json('data'))->pluck('id')->all());
    }

    /** SEARCH05: no origin, or only the city: not applied, and the reason is given. */
    public function test_search05_missing_origin_is_explained(): void
    {
        $this->venue('Near', 0.003);
        $this->venue('Far', 0.06);

        $response = $this->search('History within 20 minutes', withOrigin: false);

        $this->assertFalse($response->json('travel_constraint.applied'));
        $this->assertSame('origin_unknown', $response->json('travel_constraint.reason'));
        $this->assertSame('city', $response->json('travel_constraint.origin'));
        $this->assertStringContainsString('do not know where you are starting from', $response->json('notice'));
        $this->assertCount(2, $response->json('data'));
    }

    /** SEARCH06: Free + Kids + within 20 minutes: every hard constraint holds together. */
    public function test_search06_all_hard_constraints_hold_together(): void
    {
        $ok = $this->venue('Free Playground', 0.003, ['is_free' => true], ['family']);
        $this->venue('Paid Playground', 0.003, ['is_free' => false, 'price_from_minor' => 20000], ['family']);
        $this->venue('Free Temple', 0.003, ['is_free' => true], ['culture']);
        $this->venue('Far Free Playground', 0.06, ['is_free' => true], ['family']);

        $response = $this->search('Free things for kids within 20 minutes');

        $this->assertSame([$ok->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertTrue($response->json('travel_constraint.applied'));
    }

    /** SEARCH07: nothing in reach: an honest empty answer. */
    public function test_search07_no_valid_results_is_an_honest_empty_state(): void
    {
        $this->venue('Far Away', 0.06);

        $response = $this->search('History within 20 minutes');

        $this->assertSame([], $response->json('data'));
        $this->assertNull($response->json('primary'));
        $this->assertStringContainsString('Nothing matched within 20 minutes', $response->json('notice'));
    }

    /** SEARCH09: a smaller page is a prefix of a larger one, with no duplicates and the same counts. */
    public function test_search09_limits_are_consistent(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->venue("Shrine {$i}", 0.002 + $i * 0.0006, ['uniqueness' => 30 + $i * 5]);
        }
        $this->venue('Too Far', 0.06, ['uniqueness' => 99]);

        $small = $this->search('History within 20 minutes', limit: 3);
        $large = $this->search('History within 20 minutes', limit: 12);
        $smallIds = collect($small->json('data'))->pluck('id')->all();
        $largeIds = collect($large->json('data'))->pluck('id')->all();

        $this->assertCount(3, $smallIds);
        $this->assertCount(10, $largeIds);
        $this->assertSame(array_unique($largeIds), $largeIds);
        $this->assertSame($smallIds, array_slice($largeIds, 0, 3));
        $this->assertSame($small->json('travel_constraint.eligible'), $large->json('travel_constraint.eligible'));
    }

    /** SEARCH10: the routing provider is down: results stay, the limit is honestly not applied. */
    public function test_search10_routing_failure_degrades_transparently(): void
    {
        $this->venue('Near', 0.003);
        $this->venue('Far', 0.06);
        $this->routingFailsFor(null);

        $response = $this->search('History within 20 minutes')->assertOk();

        $this->assertFalse($response->json('travel_constraint.applied'));
        $this->assertSame('routing_unavailable', $response->json('travel_constraint.reason'));
        $this->assertStringContainsString('Travel times are not available', $response->json('notice'));
        $this->assertCount(2, $response->json('data'));
    }

    /** SEARCH11: an explicit category is never relaxed to fill a travel-limited answer. */
    public function test_search11_explicit_category_is_not_relaxed(): void
    {
        $this->venue('Far Museum', 0.06, [], ['culture']);
        $this->venue('Near Park', 0.003, [], ['nature']);

        $response = $this->search('History within 20 minutes');

        $this->assertSame([], $response->json('data'), 'A nearby park is not offered as history.');
        $this->assertNotContains('categories', (array) $response->json('relaxed'));
    }

    /** Travel mode: a walking limit is walking; a driving limit is not answered with walking times. */
    public function test_search_explicit_modes_are_respected(): void
    {
        $walk = $this->venue('Short Walk', 0.003);
        $ride = $this->venue('Quick Ride', 0.025);

        $any = collect($this->search('History within 20 minutes')->json('data'))->pluck('travel.mode', 'id');
        $this->assertSame('transit', $any[$ride->id] ?? null, 'Without a mode, a short transit ride counts.');

        $walking = $this->search('History within 20 minutes walking');
        $this->assertSame([$walk->id], collect($walking->json('data'))->pluck('id')->all());
        $this->assertSame('walk', $walking->json('travel_constraint.mode'));

        $driving = $this->search('History within 15 minutes by car');
        $this->assertFalse($driving->json('travel_constraint.applied'));
        $this->assertSame('mode_unsupported', $driving->json('travel_constraint.reason'));
        $this->assertStringContainsString('walking and public transport', $driving->json('notice'));
    }

    /** PR99-09: the traveller can change or drop the limit without retyping the sentence. */
    public function test_the_travel_limit_can_be_changed_or_removed(): void
    {
        $near = $this->venue('Near', 0.003);
        $far = $this->venue('Far', 0.06);
        $ids = fn (TestResponse $r) => collect($r->json('data'))->pluck('id')->sort()->values()->all();
        $both = collect([$near->id, $far->id])->sort()->values()->all();

        $removed = $this->search('History within 20 minutes', extra: ['max_travel_minutes' => 0]);
        $this->assertSame($both, $ids($removed));
        $this->assertNull($removed->json('travel_constraint'));
        $this->assertNotContains('within 20 minutes', $removed->json('interpreted.understood_as'));

        $wider = $this->search('History within 20 minutes', extra: ['max_travel_minutes' => 60]);
        $this->assertSame($both, $ids($wider));
        $this->assertSame(60, $wider->json('travel_constraint.max_minutes'));
        $this->assertContains('within 60 minutes', $wider->json('interpreted.understood_as'));

        $onFoot = $this->search('History within 15 minutes by car', extra: ['travel_mode' => 'walk']);
        $this->assertTrue($onFoot->json('travel_constraint.applied'));
        $this->assertSame('walk', $onFoot->json('travel_constraint.mode'));
        $this->assertSame([$near->id], $ids($onFoot));

        /* The override adjusts a limit that was asked for; it never invents one. */
        $this->assertNull($this->search('History', extra: ['travel_mode' => 'walk'])->json('travel_constraint'));
        $this->postJson('/api/discovery/search', ['q' => 'History', 'max_travel_minutes' => -5], ['X-Guest-Token' => $this->guest->token])->assertUnprocessable();
    }

    /** PR99-09: the guide honours the limit, and never claims one it could not apply. */
    public function test_the_guide_does_not_claim_a_limit_it_did_not_apply(): void
    {
        $this->venue('Near', 0.003);
        $this->venue('Far', 0.06);
        $ask = fn (array $where) => $this->postJson('/api/assistant/message', ['message' => 'History within 20 minutes', 'destination' => $this->city->slug] + $where, ['X-Guest-Token' => $this->guest->token])->assertOk();

        $applied = $ask(['lat' => self::LAT, 'lng' => self::LNG]);
        $this->assertSame(['Near'], collect($applied->json('data.message.experiences'))->pluck('title')->all());

        $unknown = $ask([]);
        $text = json_encode($unknown->json('data.message'));
        $this->assertStringNotContainsString('For within 20 minutes', $text);
        $this->assertStringContainsString('do not know where you are starting from', $text);
    }

    // ── fixtures ─────────────────────────────────────────────────────────

    private function venue(string $title, float $northOffset, array $attributes = [], array $categories = ['culture']): Experience
    {
        return $this->experience($this->city, array_merge([
            'title' => $title,
            'lat' => self::LAT + $northOffset,
            'lng' => self::LNG,
            'categories' => $categories,
            'interest_affinity' => ['history' => 80, 'culture' => 80],
            'currency' => 'THB',
        ], $attributes));
    }

    private function search(string $query, bool $withOrigin = true, int $limit = 12, array $extra = []): TestResponse
    {
        $body = ['q' => $query, 'destination_id' => $this->city->id, 'limit' => $limit] + $extra;
        if ($withOrigin) {
            $body += ['lat' => self::LAT, 'lng' => self::LNG];
        }

        return $this->postJson('/api/discovery/search', $body, ['X-Guest-Token' => $this->guest->token])->assertOk();
    }

    /** @param list<float>|null $offsets null fails every route */
    private function routingFailsFor(?array $offsets): void
    {
        $estimator = app(EstimatorRoutingProvider::class);
        $this->app->instance(RoutingProvider::class, new class($estimator, $offsets) implements RoutingProvider
        {
            public function __construct(private EstimatorRoutingProvider $inner, private ?array $offsets) {}

            public function key(): string
            {
                return 'failing-test-double';
            }

            public function attribution(): string
            {
                return '';
            }

            public function estimate(GeoPoint $from, GeoPoint $to, string $walkingTolerance = 'medium'): TravelEstimate
            {
                foreach ($this->offsets ?? [null] as $offset) {
                    if ($offset === null || abs($to->lat - (13.7563 + $offset)) < 0.00001) {
                        throw new \RuntimeException('routing unavailable');
                    }
                }

                return $this->inner->estimate($from, $to, $walkingTolerance);
            }
        });
    }
}
