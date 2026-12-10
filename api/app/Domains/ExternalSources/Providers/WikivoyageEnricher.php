<?php

declare(strict_types=1);

namespace App\Domains\ExternalSources\Providers;

use App\Domains\ExternalSources\Contracts\PlaceEnricher;
use App\Domains\ExternalSources\DTO\PlaceCandidate;
use App\Domains\ExternalSources\DTO\PlaceEnrichment;
use App\Domains\ExternalSources\Services\OutboundHttp;
use App\Domains\ExternalSources\Support\PlaceNameMatcher;
use App\Domains\ExternalSources\Support\WikivoyageListingParser;
use App\Domains\Shared\ValueObjects\GeoPoint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Place descriptions from Wikivoyage travel guides.
 *
 * Wikipedia only has articles for places notable enough to be encyclopaedic.
 * A travel guide lists the ordinary, visitable ones: a market, a beach, a
 * craft village. In places where Wikipedia is thin that is the difference
 * between a city with grounded content and one with none.
 *
 * Text is CC BY-SA 3.0, so it is credited by name and linked to the article it
 * came from. Each place is matched to a listing by wikidata id or by name, and
 * a name is never trusted without the listing's coordinates agreeing.
 */
class WikivoyageEnricher implements PlaceEnricher
{
    private const API = 'https://en.wikivoyage.org/w/api.php';

    /** How far, and how many articles, to look around a place. Geosearch caps the radius at 10 km. */
    private const SEARCH_RADIUS_METRES = 10000;

    private const SEARCH_LIMIT = 15;

    /** An exact name or a wikidata match tolerates coordinate drift; a partial name does not. */
    private const EXACT_MAX_METRES = 2000;

    private const PARTIAL_MAX_METRES = 500;

    private const MAX_SUMMARY_CHARS = 600;

    /** Listing types whose names are often shared by several branches. */
    private const CHAIN_PRONE_TYPES = ['eat', 'drink', 'buy', 'sleep'];

    public function __construct(
        private readonly OutboundHttp $http,
        private readonly WikivoyageListingParser $parser,
        private readonly PlaceNameMatcher $names,
    ) {}

    public function key(): string
    {
        return 'wikivoyage';
    }

    public function enrich(PlaceCandidate $candidate): ?PlaceEnrichment
    {
        if (trim($candidate->name) === '') {
            return null;
        }

        try {
            $pages = $this->pagesNear($candidate->point);
        } catch (Throwable $e) {
            /* Not cached: a rate limit now is not a verdict on the place. */
            Log::info('enrichment.wikivoyage_unavailable', ['message' => $e->getMessage()]);

            return null;
        }

        $best = null;

        foreach ($pages as $page) {
            foreach ($page['listings'] as $listing) {
                $score = $this->score($candidate, $listing);

                if ($score !== null && ($best === null || $score < $best['score'])) {
                    $best = ['score' => $score, 'listing' => $listing, 'page' => $page];
                }
            }
        }

        if ($best === null) {
            return null;
        }

        return new PlaceEnrichment(
            summary: $this->trim($best['listing']['content']),
            sourceName: 'Wikivoyage (CC BY-SA 3.0)',
            sourceUrl: $best['page']['url'],
            meta: [
                'source' => 'wikivoyage',
                'wikivoyage_page' => $best['page']['title'],
                'wikidata' => $best['listing']['wikidata'],
            ],
        );
    }

    /**
     * Lower is better; null means the listing is not this place.
     *
     * @param  array<string,mixed>  $listing
     */
    private function score(PlaceCandidate $candidate, array $listing): ?float
    {
        $lat = isset($listing['lat']) ? (float) $listing['lat'] : null;
        $lng = isset($listing['lng']) ? (float) $listing['lng'] : null;
        // Volunteer-edited listings carry typos like lon=216914; one bad row must not sink the page.
        $invalidCoordinates = ($lat !== null && abs($lat) > 90) || ($lng !== null && abs($lng) > 180);
        $distance = $lat !== null && $lng !== null && ! $invalidCoordinates
            ? $candidate->point->distanceTo(new GeoPoint($lat, $lng))
            : null;

        $wikidata = $candidate->externalRefs['wikidata'] ?? null;

        if ($wikidata !== null && $wikidata === ($listing['wikidata'] ?? null)) {
            return 0.0;
        }

        /* Broken coordinates are not missing ones: the listing claimed a
           position we cannot check, so its name alone is not enough. */
        if ($invalidCoordinates) {
            return null;
        }

        $match = PlaceNameMatcher::NONE;

        foreach ($this->namesOf($listing) as $name) {
            $match = max($match, $this->names->compare($candidate->name, $name));
        }

        if ($match === PlaceNameMatcher::EXACT) {
            if ($distance === null) {
                /* Without coordinates the listing sits in an article that
                   geosearch placed within 10 km, which is enough for a
                   landmark. Shops, restaurants and hotels are too often
                   chains ("KFC", "Shoprite") for a name to say which branch. */
                return in_array($listing['type'] ?? null, self::CHAIN_PRONE_TYPES, true) ? null : 1.0;
            }

            return $distance <= self::EXACT_MAX_METRES ? 1.0 + $distance / 10000 : null;
        }

        if ($match === PlaceNameMatcher::PARTIAL && $distance !== null && $distance <= self::PARTIAL_MAX_METRES) {
            return 10.0 + $distance / 1000;
        }

        return null;
    }

    /** @param  array<string,mixed>  $listing @return list<string> */
    private function namesOf(array $listing): array
    {
        $alternatives = array_filter(array_map('trim', explode(',', (string) ($listing['alt'] ?? ''))));

        return array_values([$listing['name'], ...$alternatives]);
    }

    /**
     * The listings of every Wikivoyage article near a point.
     *
     * @return list<array{title:string,url:string,listings:list<array<string,mixed>>}>
     */
    private function pagesNear(GeoPoint $point): array
    {
        $ttl = (int) config('experience.enrichment.cache_seconds', 604800);

        /* Two decimals is about a kilometre: every place in a neighbourhood
           shares one lookup, and the 10 km radius covers the difference. */
        $geoKey = sprintf('wikivoyage:v1:geo:%.2f:%.2f', $point->lat, $point->lng);
        $titles = Cache::get($geoKey);

        if (! is_array($titles)) {
            $titles = $this->geosearch($point);
            Cache::put($geoKey, $titles, $ttl);
        }

        $pages = [];
        $missing = [];

        foreach ($titles as $title) {
            $cached = Cache::get($this->pageKey($title));

            if (is_array($cached)) {
                $pages[$title] = $cached;
            } else {
                $missing[] = $title;
            }
        }

        foreach (array_chunk($missing, 10) as $chunk) {
            foreach ($this->fetchPages($chunk) as $title => $page) {
                Cache::put($this->pageKey($title), $page, $ttl);
                $pages[$title] = $page;
            }
        }

        /* Nearest article first, as geosearch ordered them. */
        return array_values(array_filter(array_map(fn (string $t) => $pages[$t] ?? null, $titles)));
    }

    private function pageKey(string $title): string
    {
        return 'wikivoyage:v1:page:'.md5($title);
    }

    /** @return list<string> */
    private function geosearch(GeoPoint $point): array
    {
        $response = $this->http->for($this->key())->get(self::API, [
            'action' => 'query',
            'list' => 'geosearch',
            'gscoord' => $point->lat.'|'.$point->lng,
            'gsradius' => self::SEARCH_RADIUS_METRES,
            'gslimit' => self::SEARCH_LIMIT,
            'format' => 'json',
            'formatversion' => 2,
        ]);

        if ($response->failed()) {
            throw new \RuntimeException("Wikivoyage geosearch returned {$response->status()}.");
        }

        return collect($response->json('query.geosearch') ?? [])
            ->filter(fn ($row) => ($row['ns'] ?? 0) === 0 && is_string($row['title'] ?? null))
            ->pluck('title')
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $titles
     * @return array<string,array{title:string,url:string,listings:list<array<string,mixed>>}>
     */
    private function fetchPages(array $titles): array
    {
        $response = $this->http->for($this->key(), 30)->get(self::API, [
            'action' => 'query',
            'prop' => 'revisions',
            'rvprop' => 'content',
            'rvslots' => 'main',
            'titles' => implode('|', $titles),
            'format' => 'json',
            'formatversion' => 2,
        ]);

        if ($response->failed()) {
            throw new \RuntimeException("Wikivoyage page fetch returned {$response->status()}.");
        }

        $pages = [];

        foreach ($response->json('query.pages') ?? [] as $page) {
            $title = $page['title'] ?? null;

            if (! is_string($title)) {
                continue;
            }

            $wikitext = $page['revisions'][0]['slots']['main']['content'] ?? '';

            $pages[$title] = [
                'title' => $title,
                'url' => 'https://en.wikivoyage.org/wiki/'.str_replace('%2F', '/', rawurlencode(str_replace(' ', '_', $title))),
                'listings' => is_string($wikitext) ? $this->parser->parse($wikitext) : [],
            ];
        }

        return $pages;
    }

    /** Keep a long listing to a sentence boundary rather than cutting a word in half. */
    private function trim(string $text): string
    {
        if (mb_strlen($text) <= self::MAX_SUMMARY_CHARS) {
            return $text;
        }

        $cut = mb_substr($text, 0, self::MAX_SUMMARY_CHARS);
        $sentence = mb_strrpos($cut, '. ');

        if ($sentence !== false && $sentence > 120) {
            return mb_substr($cut, 0, $sentence + 1);
        }

        /* No space at all (a pasted URL, say): cut mid-word rather than to nothing. */
        $word = mb_strrpos($cut, ' ');

        return rtrim($word === false ? $cut : mb_substr($cut, 0, $word), ',;:').'…';
    }
}
