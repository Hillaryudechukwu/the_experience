<?php

declare(strict_types=1);

namespace App\Domains\ExternalSources\Providers;

use App\Domains\ExternalSources\Contracts\PlaceEnricher;
use App\Domains\ExternalSources\DTO\PlaceCandidate;
use App\Domains\ExternalSources\DTO\PlaceEnrichment;

/**
 * A plain card for a place nobody has written about, built only from what
 * Google verifies: what kind of place it is, how many people have reviewed
 * it, and where it is.
 *
 * Most of Abuja or Accra has no Wikipedia article, no Wikivoyage listing and
 * no Google editorial line, so without this a well-loved restaurant with
 * thousands of reviews never reaches discovery. Nothing here is adjectival or
 * inferred, so it keeps the rule that a card says only what a source says.
 *
 * The review count is floored to a round number so the sentence stays true as
 * the count grows; the rating itself is left to the card, which shows it live.
 */
class GoogleFactsEnricher implements PlaceEnricher
{
    private const KIND = [
        'museum' => 'A museum',
        'gallery' => 'An art gallery',
        'historic' => 'A historic site',
        'memorial' => 'A memorial',
        'attraction' => 'An attraction',
        'viewpoint' => 'A viewpoint',
        'artwork' => 'A public artwork',
        'park' => 'A park',
        'market' => 'A market',
        'worship' => 'A place of worship',
        'theatre' => 'A theatre',
        'zoo' => 'A zoo',
        'theme_park' => 'An amusement park',
        'nightlife' => 'A bar and nightlife spot',
        'food' => 'A restaurant',
    ];

    public function __construct(private readonly int $minReviews = 50) {}

    public function key(): string
    {
        return 'google_facts';
    }

    public function enrich(PlaceCandidate $candidate): ?PlaceEnrichment
    {
        $reviews = $candidate->ratingCount ?? 0;

        /* Review volume is the only evidence the place is real and visited;
           below it, a card would vouch for something nobody has. */
        if ($candidate->provider !== 'google_places' || $reviews < max(1, $this->minReviews)) {
            return null;
        }

        $summary = (self::KIND[$candidate->kind] ?? 'A place').' with at least '
            .number_format($this->floor($reviews)).' Google reviews.';

        $address = trim((string) $candidate->address);

        if ($address !== '') {
            /* Google writes some Nigerian addresses as "near <landmark>". */
            $near = preg_match('/^near\s+/i', $address) === 1;
            $summary .= ($near ? ' Find it near ' : ' Find it at ')
                .rtrim($near ? (string) preg_replace('/^near\s+/i', '', $address) : $address, '.').'.';
        }

        return new PlaceEnrichment(
            summary: $summary,
            sourceName: 'Google Maps',
            sourceUrl: 'https://www.google.com/maps/place/?q=place_id:'.rawurlencode($candidate->providerId),
            meta: ['source' => 'google_facts'],
        );
    }

    private function floor(int $reviews): int
    {
        $step = match (true) {
            $reviews >= 1000 => 1000,
            $reviews >= 100 => 50,
            default => 10,
        };

        return intdiv($reviews, $step) * $step;
    }
}
