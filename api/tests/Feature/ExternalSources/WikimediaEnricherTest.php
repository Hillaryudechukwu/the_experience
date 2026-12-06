<?php

declare(strict_types=1);

namespace Tests\Feature\ExternalSources;

use App\Domains\ExternalSources\DTO\PlaceCandidate;
use App\Domains\ExternalSources\Providers\WikimediaEnricher;
use App\Domains\Shared\ValueObjects\GeoPoint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Licensed imagery is only usable if the licence travels with it. */
class WikimediaEnricherTest extends TestCase
{
    public function test_it_returns_a_description_and_an_attributed_image(): void
    {
        Http::fake($this->happyPath());

        $result = app(WikimediaEnricher::class)->enrich($this->candidate());

        $this->assertNotNull($result);
        $this->assertStringContainsString('historic citadel', $result->summary);
        $this->assertSame('Wikipedia', $result->sourceName);
        $this->assertTrue($result->hasImage());
        $this->assertSame('CC BY-SA 3.0', $result->imageAttribution()['licence']);
        $this->assertSame('Bob Collowân', $result->imageAttribution()['creator']);
    }

    public function test_an_image_without_a_licence_is_not_used(): void
    {
        Http::fake(array_merge($this->happyPath(), [
            'commons.wikimedia.org/*' => Http::response([
                'query' => ['pages' => [['imageinfo' => [['thumburl' => 'https://example.test/x.jpg', 'extmetadata' => []]]]]],
            ]),
        ]));

        $result = app(WikimediaEnricher::class)->enrich($this->candidate());

        $this->assertNotNull($result->summary);
        $this->assertNull($result->imageLicence);
        $this->assertFalse($result->hasImage(), 'An image we cannot attribute is one we must not publish.');
    }

    public function test_a_name_matched_article_about_a_place_in_another_country_is_rejected(): void
    {
        /* Abuja has a "Central Park", and Wikipedia's "Central Park" is in
           Manhattan. The article is geotagged ~12,000 km away, so it must not
           describe the Abuja place, whatever its name. */
        Http::fake(['en.wikipedia.org/*' => Http::response([
            'extract' => 'Central Park is an urban park in Manhattan, New York City.',
            'content_urls' => ['desktop' => ['page' => 'https://en.wikipedia.org/wiki/Central_Park']],
            'coordinates' => ['lat' => 40.7829, 'lon' => -73.9654],
        ])]);

        $result = app(WikimediaEnricher::class)->enrich(new PlaceCandidate(
            provider: 'google_places',
            providerId: 'ChIJabuja',
            name: 'Central Park',
            point: new GeoPoint(9.0636796, 7.4909814),
        ));

        $this->assertNull($result, 'A New York park must never describe an Abuja place.');
    }

    public function test_a_name_matched_article_with_no_coordinates_is_rejected(): void
    {
        Http::fake(['en.wikipedia.org/*' => Http::response([
            'extract' => 'Magic Land is a series of children\'s books by a Soviet writer.',
            'content_urls' => ['desktop' => ['page' => 'https://en.wikipedia.org/wiki/Magic_Land']],
        ])]);

        $this->assertNull(app(WikimediaEnricher::class)->enrich(new PlaceCandidate(
            provider: 'google_places',
            providerId: 'ChIJmagic',
            name: 'Magic Land',
            point: new GeoPoint(9.0415110, 7.4508263),
        )));
    }

    public function test_a_place_with_no_external_references_falls_back_to_its_name(): void
    {
        Http::fake($this->happyPath());

        $result = app(WikimediaEnricher::class)->enrich(new PlaceCandidate(
            provider: 'google_places',
            providerId: 'ChIJtest',
            name: 'Tower of London',
            point: new GeoPoint(51.5081, -0.0759),
        ));

        $this->assertNotNull($result);
        $this->assertStringContainsString('historic citadel', $result->summary);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'en.wikipedia.org'));
    }

    /**
     * "Millennium Park" is a Wikipedia article about Chicago. A Google place of
     * the same name in Abuja must not be given Chicago's text and photograph.
     */
    public function test_a_name_fallback_article_in_another_city_is_not_used(): void
    {
        Http::fake($this->happyPath(['coordinates' => ['lat' => 41.8827, 'lon' => -87.6226]]));

        $result = app(WikimediaEnricher::class)->enrich(new PlaceCandidate(
            provider: 'google_places',
            providerId: 'ChIJabuja',
            name: 'Tower of London',
            point: new GeoPoint(9.0707, 7.4997),
        ));

        $this->assertNull($result);
    }

    /** An article that cannot be placed on a map cannot be checked, so it is not used. */
    public function test_a_name_fallback_article_without_coordinates_is_not_used(): void
    {
        Http::fake($this->happyPath(['coordinates' => null]));

        $this->assertNull(app(WikimediaEnricher::class)->enrich(new PlaceCandidate(
            provider: 'google_places',
            providerId: 'ChIJnocoords',
            name: 'Tower of London',
            point: new GeoPoint(51.5081, -0.0759),
        )));
    }

    /** A tagged article is the operator's own claim about the place, so it is not second-guessed. */
    public function test_a_tagged_article_is_trusted_without_a_geotag_check(): void
    {
        Http::fake($this->happyPath(['coordinates' => null]));

        $result = app(WikimediaEnricher::class)->enrich($this->candidate());

        $this->assertNotNull($result);
    }

    /** A summary cached before coordinates were stored must not block a correct name match. */
    public function test_a_summary_cached_without_coordinates_is_refetched(): void
    {
        Cache::put('wikimedia:v1:name:tower-of-london', [
            'summary' => ['extract' => 'Old.', 'url' => 'https://en.wikipedia.org/wiki/Tower_of_London', 'thumbnail' => null, 'wikidata' => null],
            'image' => null, 'wikidata' => null, 'wikipedia' => 'Tower of London',
        ], 3600);
        Http::fake($this->happyPath());

        $this->assertNotNull(app(WikimediaEnricher::class)->enrich(new PlaceCandidate(
            provider: 'google_places',
            providerId: 'ChIJtower',
            name: 'Tower of London',
            point: new GeoPoint(51.5081, -0.0759),
        )));
    }

    public function test_a_name_fallback_miss_is_cached_as_empty(): void
    {
        Http::fake(['*' => Http::response([], 404)]);

        $candidate = new PlaceCandidate(
            provider: 'google_places',
            providerId: 'ChIJbench',
            name: 'Unremarkable Bench',
            point: new GeoPoint(51.5, -0.12),
        );

        $this->assertNull(app(WikimediaEnricher::class)->enrich($candidate));
        $this->assertTrue(Cache::has('wikimedia:v2:name:unremarkable-bench'));
    }

    public function test_it_finds_the_article_through_wikidata_when_osm_did_not_tag_one(): void
    {
        Http::fake($this->happyPath());

        $result = app(WikimediaEnricher::class)->enrich(new PlaceCandidate(
            provider: 'osm',
            providerId: 'way/2',
            name: 'Tower of London',
            point: new GeoPoint(51.5081, -0.0759),
            externalRefs: ['wikidata' => 'Q62378'],     // no wikipedia tag
        ));

        $this->assertNotNull($result?->summary);
    }

    public function test_a_definitive_empty_answer_is_cached(): void
    {
        Http::fake([
            'wikidata.org/*' => Http::response(['entities' => ['Q1' => ['sitelinks' => []]]]),
            '*' => Http::response([], 404),
        ]);

        $candidate = new PlaceCandidate(
            provider: 'osm', providerId: 'node/3', name: 'Nothing Here',
            point: new GeoPoint(51.5, -0.12), externalRefs: ['wikidata' => 'Q1'],
        );

        $this->assertNull(app(WikimediaEnricher::class)->enrich($candidate));
        $this->assertTrue(Cache::has('wikimedia:v2:Q1'));
    }

    public function test_a_transient_failure_is_not_cached_as_an_absence(): void
    {
        /* Caching "we were rate limited" would blank out this place's
           description for a week. Only definitive answers are remembered. */
        Http::fake(fn () => throw new \RuntimeException('Rate limit reached'));

        $candidate = new PlaceCandidate(
            provider: 'osm', providerId: 'node/4', name: 'Temporarily Unreachable',
            point: new GeoPoint(51.5, -0.12), externalRefs: ['wikidata' => 'Q2'],
        );

        $this->assertNull(app(WikimediaEnricher::class)->enrich($candidate));
        $this->assertFalse(Cache::has('wikimedia:v2:Q2'));
    }

    private function candidate(): PlaceCandidate
    {
        return new PlaceCandidate(
            provider: 'osm',
            providerId: 'way/123456',
            name: 'Tower of London',
            point: new GeoPoint(51.5081, -0.0759),
            externalRefs: ['wikidata' => 'Q62378', 'wikipedia' => 'en:Tower of London'],
        );
    }

    /** @param array<string, mixed> $summary overrides for the Wikipedia summary */
    private function happyPath(array $summary = []): array
    {
        return [
            'en.wikipedia.org/*' => Http::response(array_merge([
                'extract' => 'The Tower of London is a historic citadel on the north bank of the River Thames.',
                'coordinates' => ['lat' => 51.5081, 'lon' => -0.0759],
                'content_urls' => ['desktop' => ['page' => 'https://en.wikipedia.org/wiki/Tower_of_London']],
            ], $summary)),
            'www.wikidata.org/*' => Http::response([
                'claims' => ['P18' => [['mainsnak' => ['datavalue' => ['value' => 'Tower of London.jpg']]]]],
                'entities' => ['Q62378' => ['sitelinks' => ['enwiki' => ['title' => 'Tower of London']]]],
            ]),
            'commons.wikimedia.org/*' => Http::response([
                'query' => ['pages' => [[
                    'imageinfo' => [[
                        'thumburl' => 'https://upload.wikimedia.org/tower.jpg',
                        'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:Tower.jpg',
                        'extmetadata' => [
                            'LicenseShortName' => ['value' => 'CC BY-SA 3.0'],
                            'LicenseUrl' => ['value' => 'https://creativecommons.org/licenses/by-sa/3.0'],
                            'Artist' => ['value' => '<a href="//commons.wikimedia.org/wiki/User:Bob">Bob Collowân</a>'],
                        ],
                    ]],
                ]]],
            ]),
        ];
    }
}
