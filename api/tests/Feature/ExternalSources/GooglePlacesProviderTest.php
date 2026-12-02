<?php

declare(strict_types=1);

namespace Tests\Feature\ExternalSources;

use App\Domains\ExternalSources\Contracts\PlaceDataProvider;
use App\Domains\ExternalSources\Providers\GooglePlacesProvider;
use App\Domains\ExternalSources\Providers\OverpassPlaceProvider;
use App\Domains\Shared\ValueObjects\GeoPoint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Contract test for the Google Places adapter. It is inert without a key, so
 * this exercises the response mapping against a recorded fixture — the part
 * that breaks when the upstream shape changes.
 */
class GooglePlacesProviderTest extends TestCase
{
    public function test_it_is_inert_without_a_key_and_osm_stays_the_default(): void
    {
        config(['experience.place_data.google.api_key' => null]);

        $this->assertFalse(app(GooglePlacesProvider::class)->isConfigured());
        $this->assertInstanceOf(OverpassPlaceProvider::class, app()->make(PlaceDataProvider::class));
    }

    public function test_configuring_a_key_promotes_it_to_the_place_data_source(): void
    {
        config(['experience.place_data.google.api_key' => 'test-key']);
        app()->forgetInstance(PlaceDataProvider::class);

        $this->assertInstanceOf(GooglePlacesProvider::class, app()->make(PlaceDataProvider::class));
    }

    public function test_it_maps_a_place_including_ratings_that_osm_cannot_provide(): void
    {
        config(['experience.place_data.google.api_key' => 'test-key']);
        Http::fake(['*' => Http::response($this->fixture())]);

        $candidate = app(GooglePlacesProvider::class)
            ->searchNearby(new GeoPoint(51.5081, -0.0759), 2000, ['historic'], 10)
            ->first();

        $this->assertSame('Tower of London', $candidate->name);
        $this->assertSame(4.6, $candidate->rating);
        $this->assertSame(84000, $candidate->ratingCount);
        $this->assertSame('historic', $candidate->kind);
        $this->assertTrue($candidate->accessibility['wheelchair_accessible']);
        $this->assertFalse($candidate->accessibility['accessible_toilets']);
    }

    public function test_it_translates_google_weekday_periods_into_our_schedule(): void
    {
        config(['experience.place_data.google.api_key' => 'test-key']);
        Http::fake(['*' => Http::response($this->fixture())]);

        $candidate = app(GooglePlacesProvider::class)
            ->searchNearby(new GeoPoint(51.5081, -0.0759), 2000, ['historic'], 10)
            ->first();

        /* Google numbers days from Sunday; ours are named. */
        $this->assertSame([['09:00', '17:30']], $candidate->openingHours['mon']);
        $this->assertSame([['10:00', '17:30']], $candidate->openingHours['sun']);
    }

    public function test_the_api_key_is_sent_as_a_header_not_a_query_parameter(): void
    {
        config(['experience.place_data.google.api_key' => 'test-key']);
        Http::fake(['*' => Http::response($this->fixture())]);

        app(GooglePlacesProvider::class)->searchNearby(new GeoPoint(51.5081, -0.0759), 2000, ['historic'], 10);

        Http::assertSent(function ($request) {
            return $request->hasHeader('X-Goog-Api-Key', 'test-key')
                && ! str_contains($request->url(), 'test-key');
        });
    }

    public function test_nearby_cache_keys_fit_mysql_varchar_with_the_full_type_list(): void
    {
        config([
            'experience.place_data.google.api_key' => 'test-key',
            'cache.prefix' => 'interlude-cache-',
        ]);
        Http::fake(['*' => Http::response($this->fixture())]);

        $seenKey = null;
        Cache::shouldReceive('remember')
            ->once()
            ->withArgs(function (string $key, $ttl, $callback) use (&$seenKey) {
                $seenKey = $key;

                return str_starts_with($key, 'google:nearby:');
            })
            ->andReturnUsing(fn (string $key, $ttl, callable $callback) => $callback());

        app(GooglePlacesProvider::class)->searchNearby(new GeoPoint(64.146, -21.942), 10000, [], 20);

        $this->assertNotNull($seenKey);
        $this->assertLessThanOrEqual(
            191,
            strlen((string) config('cache.prefix').$seenKey),
            "prefixed cache key is too long for MySQL cache.key: {$seenKey}",
        );
        $this->assertStringNotContainsString('museum,art_gallery', (string) $seenKey);
    }

    public function test_it_asks_for_and_carries_the_editorial_summary(): void
    {
        config([
            'experience.place_data.google.api_key' => 'test-key',
            'experience.enrichment.driver' => 'layered',
        ]);
        $fixture = $this->fixture();
        $fixture['places'][0]['editorialSummary'] = ['text' => '  Historic castle on the Thames.  ', 'languageCode' => 'en'];
        Http::fake(['*' => Http::response($fixture)]);

        $candidate = app(GooglePlacesProvider::class)
            ->searchNearby(new GeoPoint(51.5081, -0.0759), 2000, ['historic'], 10)
            ->first();

        $this->assertSame('Historic castle on the Thames.', $candidate->editorialSummary);
        $this->assertSame('Historic castle on the Thames.', $candidate->toArray()['editorial_summary']);
        Http::assertSent(fn ($request) => str_contains($request->header('X-Goog-FieldMask')[0] ?? '', 'places.editorialSummary'));
    }

    public function test_the_editorial_summary_can_be_switched_off_to_stay_in_the_cheaper_tier(): void
    {
        config([
            'experience.place_data.google.api_key' => 'test-key',
            'experience.enrichment.driver' => 'layered',
            'experience.place_data.google.editorial_summary' => false,
        ]);
        Http::fake(['*' => Http::response($this->fixture())]);

        app(GooglePlacesProvider::class)->searchNearby(new GeoPoint(51.5081, -0.0759), 2000, ['historic'], 10);

        Http::assertSent(fn ($request) => ! str_contains($request->header('X-Goog-FieldMask')[0] ?? '', 'editorialSummary'));
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function enrichmentThatNeverReadsTheSummary(): array
    {
        return [
            'Wikipedia-only driver' => [['experience.enrichment.driver' => 'wikimedia']],
            'layered without google' => [[
                'experience.enrichment.driver' => 'layered',
                'experience.enrichment.sources' => ['wikimedia', 'wikivoyage'],
            ]],
        ];
    }

    /** @param array<string, mixed> $enrichment */
    #[\PHPUnit\Framework\Attributes\DataProvider('enrichmentThatNeverReadsTheSummary')]
    public function test_the_summary_is_not_bought_when_nothing_will_read_it(array $enrichment): void
    {
        config([
            'experience.place_data.google.api_key' => 'test-key',
            'experience.place_data.google.editorial_summary' => true,
            ...$enrichment,
        ]);
        Http::fake(['*' => Http::response($this->fixture())]);

        app(GooglePlacesProvider::class)->searchNearby(new GeoPoint(51.5081, -0.0759), 2000, ['historic'], 10);
        app(GooglePlacesProvider::class)->getPlace('ChIJ_test');

        Http::assertSent(fn ($request) => $request->hasHeader('X-Goog-FieldMask')
            && ! str_contains($request->header('X-Goog-FieldMask')[0], 'editorialSummary'));
        Http::assertNotSent(fn ($request) => str_contains($request->header('X-Goog-FieldMask')[0] ?? '', 'editorialSummary'));
    }

    private function fixture(): array
    {
        return [
            'places' => [[
                'id' => 'ChIJ8ZnYQ4MFdkgRxbFBGKMQ2Bw',
                'displayName' => ['text' => 'Tower of London'],
                'formattedAddress' => 'London EC3N 4AB, United Kingdom',
                'location' => ['latitude' => 51.5081, 'longitude' => -0.0759],
                'types' => ['historical_landmark', 'tourist_attraction'],
                'rating' => 4.6,
                'userRatingCount' => 84000,
                'websiteUri' => 'https://www.hrp.org.uk/tower-of-london/',
                'accessibilityOptions' => [
                    'wheelchairAccessibleEntrance' => true,
                    'wheelchairAccessibleRestroom' => false,
                ],
                'regularOpeningHours' => [
                    'periods' => [
                        ['open' => ['day' => 1, 'hour' => 9, 'minute' => 0], 'close' => ['day' => 1, 'hour' => 17, 'minute' => 30]],
                        ['open' => ['day' => 0, 'hour' => 10, 'minute' => 0], 'close' => ['day' => 0, 'hour' => 17, 'minute' => 30]],
                    ],
                ],
            ]],
        ];
    }
}
