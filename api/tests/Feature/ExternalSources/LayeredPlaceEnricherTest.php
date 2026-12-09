<?php

declare(strict_types=1);

namespace Tests\Feature\ExternalSources;

use App\Domains\ExternalSources\Contracts\PlaceEnricher;
use App\Domains\ExternalSources\DTO\PlaceCandidate;
use App\Domains\ExternalSources\DTO\PlaceEnrichment;
use App\Domains\ExternalSources\Providers\GoogleEditorialEnricher;
use App\Domains\ExternalSources\Providers\GoogleFactsEnricher;
use App\Domains\ExternalSources\Providers\LayeredPlaceEnricher;
use App\Domains\ExternalSources\Providers\WikimediaEnricher;
use App\Domains\Shared\ValueObjects\GeoPoint;
use RuntimeException;
use Tests\TestCase;

class LayeredPlaceEnricherTest extends TestCase
{
    private const LONG = 'A long enough description that comfortably clears the minimum useful length threshold.';

    public function test_the_first_useful_description_wins_and_later_sources_are_not_called(): void
    {
        /* A flag, not $this->fail(): the enricher catches Throwable, so a
           failure thrown from inside a source would be swallowed. */
        $thirdCalled = false;
        $second = $this->source('second', fn () => new PlaceEnrichment(summary: self::LONG, sourceName: 'Second'));
        $third = $this->source('third', function () use (&$thirdCalled) {
            $thirdCalled = true;

            return null;
        });

        $result = (new LayeredPlaceEnricher([
            $this->source('first', fn () => null),
            $second,
            $third,
        ]))->enrich($this->candidate());

        $this->assertSame('Second', $result->sourceName);
        $this->assertSame(self::LONG, $result->summary);
        $this->assertFalse($thirdCalled, 'A source after a useful one must not be called.');
    }

    public function test_a_missing_image_does_not_send_the_search_on_to_the_metered_source(): void
    {
        $meteredCalled = false;

        $result = (new LayeredPlaceEnricher([
            $this->source('wikimedia', fn () => null),
            $this->source('wikivoyage', fn () => new PlaceEnrichment(summary: self::LONG, sourceName: 'Wikivoyage')),
            $this->source('foursquare', function () use (&$meteredCalled) {
                $meteredCalled = true;

                return null;
            }),
        ]))->enrich($this->candidate());

        $this->assertSame('Wikivoyage', $result->sourceName);
        $this->assertFalse($result->hasImage());
        $this->assertFalse($meteredCalled);
    }

    public function test_a_too_short_description_falls_through_to_the_next_source(): void
    {
        $result = (new LayeredPlaceEnricher([
            $this->source('a', fn () => new PlaceEnrichment(summary: 'A village.', sourceName: 'Wikipedia')),
            $this->source('b', fn () => new PlaceEnrichment(summary: self::LONG, sourceName: 'Wikivoyage')),
        ]))->enrich($this->candidate());

        $this->assertSame('Wikivoyage', $result->sourceName);
    }

    public function test_a_short_description_is_kept_when_nothing_better_exists(): void
    {
        $result = (new LayeredPlaceEnricher([
            $this->source('a', fn () => new PlaceEnrichment(summary: 'A village.', sourceName: 'Wikipedia')),
            $this->source('b', fn () => null),
        ]))->enrich($this->candidate());

        $this->assertSame('A village.', $result->summary);
        $this->assertSame('Wikipedia', $result->sourceName);
    }

    public function test_a_source_that_throws_is_skipped(): void
    {
        $result = (new LayeredPlaceEnricher([
            $this->source('broken', fn () => throw new RuntimeException('boom')),
            $this->source('ok', fn () => new PlaceEnrichment(summary: self::LONG, sourceName: 'Ok')),
        ]))->enrich($this->candidate());

        $this->assertSame('Ok', $result->sourceName);
    }

    public function test_the_image_and_the_words_can_come_from_different_sources(): void
    {
        $withImage = new PlaceEnrichment(
            summary: 'Stub.', sourceName: 'Wikipedia', sourceUrl: 'https://w.test/x',
            imageUrl: 'https://img.test/x.jpg', imageLicence: 'CC BY-SA 4.0', imageCreator: 'Ada',
        );

        $result = (new LayeredPlaceEnricher([
            $this->source('wiki', fn () => $withImage),
            $this->source('voyage', fn () => new PlaceEnrichment(summary: self::LONG, sourceName: 'Wikivoyage', meta: ['source' => 'wikivoyage'])),
        ]))->enrich($this->candidate());

        $this->assertSame('Wikivoyage', $result->sourceName);
        $this->assertSame('wikivoyage', $result->meta['source']);
        $this->assertTrue($result->hasImage());
        $this->assertSame('Ada', $result->imageAttribution()['creator']);
    }

    public function test_nothing_found_anywhere_is_null(): void
    {
        $this->assertNull((new LayeredPlaceEnricher([$this->source('a', fn () => null)]))->enrich($this->candidate()));
    }

    public function test_googles_summary_is_used_when_it_rides_on_the_candidate(): void
    {
        $candidate = new PlaceCandidate(
            provider: 'google_places', providerId: 'ChIJabc', name: 'Lekki Conservation Centre',
            point: new GeoPoint(6.44, 3.53), editorialSummary: self::LONG,
        );

        $result = (new LayeredPlaceEnricher([new GoogleEditorialEnricher]))->enrich($candidate);

        $this->assertSame(self::LONG, $result->summary);
        $this->assertSame('Google Maps', $result->sourceName);
        $this->assertStringContainsString('place_id:ChIJabc', $result->sourceUrl);
    }

    public function test_a_well_reviewed_place_nobody_has_written_about_gets_a_factual_card(): void
    {
        $candidate = new PlaceCandidate(
            provider: 'google_places', providerId: 'ChIJwuye', name: 'Wuye Ultra Modern Market',
            point: new GeoPoint(9.05, 7.44), address: 'Wuye, Abuja, Federal Capital Territory, Nigeria',
            kind: 'market', rating: 4.1, ratingCount: 2281,
        );

        $result = (new LayeredPlaceEnricher(
            [$this->source('wikipedia', fn () => null)],
            fallback: new GoogleFactsEnricher(50),
        ))->enrich($candidate);

        $this->assertSame(
            'A market with at least 2,000 Google reviews. Find it at Wuye, Abuja, Federal Capital Territory, Nigeria.',
            $result->summary,
        );
        $this->assertSame('Google Maps', $result->sourceName);
        $this->assertStringContainsString('place_id:ChIJwuye', $result->sourceUrl);
    }

    public function test_the_factual_card_never_displaces_a_written_description_however_short(): void
    {
        $candidate = new PlaceCandidate(
            provider: 'google_places', providerId: 'x', name: 'Somewhere',
            point: new GeoPoint(6.5, 3.4), kind: 'park', ratingCount: 5000,
        );

        $result = (new LayeredPlaceEnricher(
            [$this->source('a', fn () => new PlaceEnrichment(summary: 'A village.', sourceName: 'Wikipedia'))],
            fallback: new GoogleFactsEnricher(50),
        ))->enrich($candidate);

        $this->assertSame('A village.', $result->summary);
    }

    public function test_a_place_with_too_few_reviews_or_not_from_google_gets_no_card(): void
    {
        $enricher = new GoogleFactsEnricher(50);

        $this->assertNull($enricher->enrich(new PlaceCandidate(
            provider: 'google_places', providerId: 'x', name: 'Quiet', point: new GeoPoint(6.5, 3.4), ratingCount: 49,
        )));
        $this->assertNull($enricher->enrich(new PlaceCandidate(
            provider: 'osm', providerId: 'x', name: 'Mapped', point: new GeoPoint(6.5, 3.4), ratingCount: 900,
        )));
        $this->assertSame(
            'A restaurant with at least 1,000 Google reviews. Find it near Wuse 2, Abuja.',
            $enricher->enrich(new PlaceCandidate(
                provider: 'google_places', providerId: 'x', name: 'Farm City', point: new GeoPoint(9.0, 7.4),
                address: 'near Wuse 2, Abuja', kind: 'food', ratingCount: 1390,
            ))->summary,
        );
        $this->assertSame(
            'A restaurant with at least 600 Google reviews.',
            $enricher->enrich(new PlaceCandidate(
                provider: 'google_places', providerId: 'x', name: 'Otega', point: new GeoPoint(9.0, 7.4), kind: 'food', ratingCount: 607,
            ))->summary,
        );
    }

    public function test_the_driver_setting_chooses_the_chain_and_the_old_single_source_still_works(): void
    {
        config(['experience.enrichment.driver' => 'layered', 'experience.enrichment.sources' => ['wikimedia', 'wikivoyage', 'google', 'foursquare']]);
        app()->forgetInstance(PlaceEnricher::class);
        $this->assertSame(['wikimedia', 'wikivoyage', 'google', 'foursquare'], app(PlaceEnricher::class)->sourceKeys());

        config(['experience.enrichment.driver' => 'wikimedia']);
        app()->forgetInstance(PlaceEnricher::class);
        $this->assertInstanceOf(WikimediaEnricher::class, app(PlaceEnricher::class));
    }

    private function source(string $key, callable $result): PlaceEnricher
    {
        return new class($key, $result) implements PlaceEnricher
        {
            public function __construct(private string $key, private $result) {}

            public function key(): string
            {
                return $this->key;
            }

            public function enrich(PlaceCandidate $candidate): ?PlaceEnrichment
            {
                return ($this->result)();
            }
        };
    }

    private function candidate(): PlaceCandidate
    {
        return new PlaceCandidate(provider: 'google_places', providerId: 'x', name: 'Somewhere', point: new GeoPoint(6.5, 3.4));
    }
}
