<?php

declare(strict_types=1);

namespace Tests\Feature\ExternalSources;

use App\Domains\ExternalSources\DTO\PlaceCandidate;
use App\Domains\ExternalSources\Providers\WikivoyageEnricher;
use App\Domains\Shared\ValueObjects\GeoPoint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WikivoyageEnricherTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_it_describes_a_place_from_its_wikivoyage_listing_with_attribution(): void
    {
        Http::fake($this->wikivoyage());

        $result = app(WikivoyageEnricher::class)->enrich($this->candidate('National Theatre', 6.4764, 3.3694));

        $this->assertNotNull($result);
        $this->assertStringContainsString('principal forum', $result->summary);
        $this->assertSame('Wikivoyage (CC BY-SA 3.0)', $result->sourceName);
        $this->assertSame('https://en.wikivoyage.org/wiki/Lagos_City/Mainland', $result->sourceUrl);
        $this->assertSame('wikivoyage', $result->meta['source']);
    }

    public function test_a_wikidata_match_wins_over_a_different_name(): void
    {
        Http::fake($this->wikivoyage());

        $result = app(WikivoyageEnricher::class)->enrich(
            $this->candidate('Arts Theatre Iganmu', 6.4764, 3.3694, ['wikidata' => 'Q6970499']),
        );

        $this->assertStringContainsString('principal forum', $result->summary);
    }

    public function test_the_same_name_in_another_part_of_the_city_is_not_this_place(): void
    {
        Http::fake($this->wikivoyage());

        /* 15 km from the listed theatre. A name alone is not an identity. */
        $this->assertNull(app(WikivoyageEnricher::class)->enrich($this->candidate('National Theatre', 6.60, 3.50)));
    }

    public function test_a_partial_name_needs_the_coordinates_to_agree_closely(): void
    {
        Http::fake($this->wikivoyage());

        $near = app(WikivoyageEnricher::class)->enrich($this->candidate('National Arts Theatre Lagos', 6.4766, 3.3695));
        $far = app(WikivoyageEnricher::class)->enrich($this->candidate('National Arts Theatre Lagos', 6.4900, 3.3694));

        $this->assertNotNull($near);
        $this->assertNull($far);
    }

    public function test_an_unknown_place_gets_nothing(): void
    {
        Http::fake($this->wikivoyage());

        $this->assertNull(app(WikivoyageEnricher::class)->enrich($this->candidate('Zzyzx Road Cafe', 6.4764, 3.3694)));
    }

    public function test_articles_are_fetched_once_for_a_whole_neighbourhood(): void
    {
        Http::fake($this->wikivoyage());
        $enricher = app(WikivoyageEnricher::class);

        $enricher->enrich($this->candidate('National Theatre', 6.4764, 3.3694));
        $enricher->enrich($this->candidate('Jaekel House', 6.48903, 3.37805));

        /* The two places are in different search cells, so each geosearches,
           but the article itself is fetched once and then served from cache. */
        $pageFetches = Http::recorded(fn ($request) => ($request['prop'] ?? null) === 'revisions');
        $this->assertCount(1, $pageFetches);
    }

    public function test_a_failed_lookup_is_not_cached_and_does_not_throw(): void
    {
        $healthy = $this->wikivoyage()['en.wikivoyage.org/*'];
        $down = true;
        Http::fake(['en.wikivoyage.org/*' => function ($request) use (&$down, $healthy) {
            return $down ? Http::response('rate limited', 429) : $healthy($request);
        }]);

        $this->assertNull(app(WikivoyageEnricher::class)->enrich($this->candidate('National Theatre', 6.4764, 3.3694)));

        $down = false;

        $this->assertNotNull(app(WikivoyageEnricher::class)->enrich($this->candidate('National Theatre', 6.4764, 3.3694)));
    }

    public function test_a_chain_listing_without_coordinates_is_not_trusted_on_name_alone(): void
    {
        Http::fake($this->wikivoyage(
            '* {{eat | name=Chicken Republic | content=Fast-food chain with fried chicken and jollof rice.}}'
            .' * {{see | name=Tafawa Balewa Square | content=Large ceremonial square built for independence parades.}}',
        ));
        $enricher = app(WikivoyageEnricher::class);

        $this->assertNull($enricher->enrich($this->candidate('Chicken Republic', 6.4764, 3.3694)));
        $this->assertNotNull($enricher->enrich($this->candidate('Tafawa Balewa Square', 6.4764, 3.3694)));
    }

    public function test_a_listing_with_impossible_coordinates_does_not_sink_the_page(): void
    {
        Http::fake($this->wikivoyage(
            '* {{eat | name=Broken Grill | lat=9.07 | long=216914 | content=Grill house with a typo in its coordinates.}}'
            .' * {{see | name=Tafawa Balewa Square | content=Large ceremonial square built for independence parades.}}',
        ));

        $this->assertNotNull(app(WikivoyageEnricher::class)->enrich($this->candidate('Tafawa Balewa Square', 6.4764, 3.3694)));
    }

    public function test_a_name_match_with_impossible_coordinates_is_not_trusted_but_wikidata_still_is(): void
    {
        Http::fake($this->wikivoyage(
            '* {{see | name=Tafawa Balewa Square | lat=6.45 | long=339.4 | wikidata=Q7675218'
            .' | content=Large ceremonial square built for independence parades.}}',
        ));
        $enricher = app(WikivoyageEnricher::class);

        /* Missing coordinates fall back to the name; broken ones claim a place we cannot check. */
        $this->assertNull($enricher->enrich($this->candidate('Tafawa Balewa Square', 6.4764, 3.3694)));
        $this->assertNotNull($enricher->enrich(
            $this->candidate('Tafawa Balewa Square', 6.4764, 3.3694, ['wikidata' => 'Q7675218']),
        ));
    }

    public function test_a_long_description_without_spaces_is_cut_rather_than_emptied(): void
    {
        Http::fake($this->wikivoyage('* {{see | name=Long Place | content='.str_repeat('x', 700).'}}'));

        $summary = app(WikivoyageEnricher::class)->enrich($this->candidate('Long Place', 6.4764, 3.3694))->summary;

        $this->assertSame(str_repeat('x', 600).'…', $summary);
    }

    private function candidate(string $name, float $lat, float $lng, array $refs = []): PlaceCandidate
    {
        return new PlaceCandidate(
            provider: 'google_places',
            providerId: 'ChIJtest',
            name: $name,
            point: new GeoPoint($lat, $lng),
            externalRefs: $refs,
        );
    }

    /** @return array<string,mixed> */
    private function wikivoyage(?string $wikitext = null): array
    {
        $wikitext ??= <<<'WIKI'
{{pagebanner|Lagos.jpg}}
* {{see | name=Jaekel House | lat=6.48903 | long=3.37805 | content=Historical house and Nigerian railway museum, open most days.}}
* {{see | name=National Theatre | lat=6.476389 | long=3.369444 | wikidata=Q6970499 | content=Located on the mainland at Iganmu. Built in 1977 as the principal forum for the International Festival of Black Arts and Culture.}}
WIKI;

        return [
            'en.wikivoyage.org/*' => function ($request) use ($wikitext) {
                if (($request['list'] ?? null) === 'geosearch') {
                    return Http::response(['query' => ['geosearch' => [
                        ['ns' => 0, 'title' => 'Lagos City/Mainland', 'lat' => 6.55, 'lon' => 3.38, 'dist' => 3000],
                    ]]]);
                }

                return Http::response(['query' => ['pages' => [[
                    'title' => 'Lagos City/Mainland',
                    'revisions' => [['slots' => ['main' => ['content' => $wikitext]]]],
                ]]]]);
            },
        ];
    }
}
