<?php

declare(strict_types=1);

namespace Tests\Feature\ExternalSources;

use App\Domains\ExternalSources\DTO\PlaceCandidate;
use App\Domains\ExternalSources\Providers\FoursquareEnricher;
use App\Domains\Shared\ValueObjects\GeoPoint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FoursquareEnricherTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['experience.enrichment.foursquare.api_key' => 'fsq-test']);
    }

    public function test_it_does_nothing_without_a_key(): void
    {
        config(['experience.enrichment.foursquare.api_key' => null]);
        Http::fake();

        $this->assertNull(app(FoursquareEnricher::class)->enrich($this->candidate()));
        Http::assertNothingSent();
    }

    public function test_it_returns_the_matching_venues_description_with_required_attribution(): void
    {
        Http::fake(['places-api.foursquare.com/*' => Http::response(['results' => [
            ['fsq_place_id' => 'abc123', 'name' => 'Freedom Park', 'latitude' => 6.4538, 'longitude' => 3.3987,
                'description' => 'Former colonial prison turned arts and leisure park.'],
        ]])]);

        $result = app(FoursquareEnricher::class)->enrich($this->candidate());

        $this->assertSame('Former colonial prison turned arts and leisure park.', $result->summary);
        $this->assertSame('Powered by Foursquare', $result->sourceName);
        $this->assertSame('https://foursquare.com/v/abc123', $result->sourceUrl);
        $this->assertSame('foursquare', $result->meta['source']);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer fsq-test')
            && $r->hasHeader('X-Places-Api-Version', '2025-06-17')
            && str_contains($r->url(), 'fields=fsq_place_id'));
    }

    public function test_a_venue_with_a_different_name_or_too_far_away_is_ignored(): void
    {
        Http::fake(['places-api.foursquare.com/*' => Http::response(['results' => [
            ['fsq_place_id' => 'a', 'name' => 'Some Other Bar', 'latitude' => 6.4538, 'longitude' => 3.3987, 'description' => 'A bar nearby with lots of seating.'],
            ['fsq_place_id' => 'b', 'name' => 'Freedom Park', 'latitude' => 6.60, 'longitude' => 3.60, 'description' => 'Same name, other side of town.'],
            ['fsq_place_id' => 'c', 'name' => 'Freedom Park', 'latitude' => 6.4538, 'longitude' => 3.3987],
        ]])]);

        $this->assertNull(app(FoursquareEnricher::class)->enrich($this->candidate()));
    }

    public function test_an_answer_including_none_is_cached_so_it_is_not_billed_twice(): void
    {
        Http::fake(['places-api.foursquare.com/*' => Http::response(['results' => []])]);
        $enricher = app(FoursquareEnricher::class);

        $enricher->enrich($this->candidate());
        $enricher->enrich($this->candidate());

        Http::assertSentCount(1);
    }

    public function test_no_description_is_remembered_for_months_but_a_found_one_only_for_a_week(): void
    {
        Http::fake(['places-api.foursquare.com/*' => function ($request) {
            return Http::response(['results' => $request['query'] === 'Freedom Park' ? [
                ['fsq_place_id' => 'abc123', 'name' => 'Freedom Park', 'latitude' => 6.4538, 'longitude' => 3.3987, 'description' => 'Arts park in the old prison.'],
            ] : []]);
        }]);
        $enricher = app(FoursquareEnricher::class);
        $found = $this->candidate();
        $missing = $this->candidate('Nowhere Special', 6.50, 3.40);

        $enricher->enrich($found);
        $enricher->enrich($missing);
        $this->travel(8)->days();
        $enricher->enrich($found);
        $enricher->enrich($missing);

        /* Week one: both billed. A week later the found answer is re-checked,
           but "nothing here" is still known and is not bought again. */
        Http::assertSentCount(3);

        $this->travel(90)->days();
        $enricher->enrich($missing);

        Http::assertSentCount(4);
    }

    public function test_the_daily_limit_stops_spend(): void
    {
        config(['experience.enrichment.foursquare.daily_limit' => 1]);
        Http::fake(['places-api.foursquare.com/*' => Http::response(['results' => []])]);
        $enricher = app(FoursquareEnricher::class);

        $enricher->enrich($this->candidate());
        $enricher->enrich($this->candidate('Another Place', 6.50, 3.40));

        Http::assertSentCount(1);
    }

    public function test_a_refused_call_does_not_eat_into_the_monthly_allowance(): void
    {
        config(['experience.enrichment.foursquare.daily_limit' => 1]);
        Http::fake(['places-api.foursquare.com/*' => Http::response(['results' => []])]);
        $enricher = app(FoursquareEnricher::class);

        $enricher->enrich($this->candidate());
        $enricher->enrich($this->candidate('Another Place', 6.50, 3.40));
        $enricher->enrich($this->candidate('Third Place', 6.51, 3.41));

        $this->assertSame(1, (int) Cache::get('foursquare:calls:'.now()->format('Y-m')));
        $this->assertSame(1, (int) Cache::get('foursquare:calls:'.now()->format('Y-m-d')));
    }

    public function test_a_server_error_is_not_retried_on_one_reservation(): void
    {
        Http::fake(['places-api.foursquare.com/*' => Http::response('unavailable', 503)]);

        $this->assertNull(app(FoursquareEnricher::class)->enrich($this->candidate()));

        Http::assertSentCount(1);
    }

    public function test_an_api_failure_returns_null_and_is_not_cached(): void
    {
        Http::fake(['places-api.foursquare.com/*' => Http::sequence()
            ->push('nope', 401)
            ->push(['results' => [
                ['fsq_place_id' => 'abc123', 'name' => 'Freedom Park', 'latitude' => 6.4538, 'longitude' => 3.3987, 'description' => 'Arts park in the old prison.'],
            ]])]);

        $this->assertNull(app(FoursquareEnricher::class)->enrich($this->candidate()));

        $this->assertNotNull(app(FoursquareEnricher::class)->enrich($this->candidate()));
    }

    private function candidate(string $name = 'Freedom Park', float $lat = 6.4538, float $lng = 3.3987): PlaceCandidate
    {
        return new PlaceCandidate(provider: 'google_places', providerId: 'ChIJ1', name: $name, point: new GeoPoint($lat, $lng));
    }
}
