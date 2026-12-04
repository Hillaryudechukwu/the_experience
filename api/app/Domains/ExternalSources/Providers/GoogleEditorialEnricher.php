<?php

declare(strict_types=1);

namespace App\Domains\ExternalSources\Providers;

use App\Domains\ExternalSources\Contracts\PlaceEnricher;
use App\Domains\ExternalSources\DTO\PlaceCandidate;
use App\Domains\ExternalSources\DTO\PlaceEnrichment;

/**
 * Google's own one-line description of a place.
 *
 * Nothing is fetched here: the summary arrives with the Places search result
 * and rides on the candidate, so this costs no extra call. It is credited to
 * Google Maps and linked to the place there, as Google's terms ask.
 */
class GoogleEditorialEnricher implements PlaceEnricher
{
    public function key(): string
    {
        return 'google';
    }

    public function enrich(PlaceCandidate $candidate): ?PlaceEnrichment
    {
        $summary = $candidate->editorialSummary;

        if ($candidate->provider !== 'google_places' || $summary === null || trim($summary) === '') {
            return null;
        }

        return new PlaceEnrichment(
            summary: trim($summary),
            sourceName: 'Google Maps',
            sourceUrl: 'https://www.google.com/maps/place/?q=place_id:'.rawurlencode($candidate->providerId),
            meta: ['source' => 'google'],
        );
    }
}
