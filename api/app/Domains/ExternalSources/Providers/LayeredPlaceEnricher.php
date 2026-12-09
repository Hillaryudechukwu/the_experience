<?php

declare(strict_types=1);

namespace App\Domains\ExternalSources\Providers;

use App\Domains\ExternalSources\Contracts\PlaceEnricher;
use App\Domains\ExternalSources\DTO\PlaceCandidate;
use App\Domains\ExternalSources\DTO\PlaceEnrichment;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Several grounded sources, tried in order of cost and trust.
 *
 * One source covers one kind of place well: Wikipedia the notable, Wikivoyage
 * the visitable, Google the commercial. No single one covers Lagos or Onitsha,
 * so a place is offered to each in turn and takes the first description that
 * is long enough to be useful. Cheaper sources come first, which is also what
 * keeps the metered one (Foursquare) a true last resort.
 *
 * A description under the threshold does not stop the search, but it is kept:
 * if nothing better turns up, a short grounded sentence still beats an empty
 * card. Images are taken from the first source consulted that has a licensed
 * one, independently of where the words came from; the search stops at the
 * first usable description, so image sources belong at the front.
 *
 * A source that throws is skipped, not fatal. Enrichment is an improvement to
 * a place, never a reason to fail the import of one.
 *
 * The fallback is consulted only when no source had any words at all, so a
 * short written description is never displaced by a factual card.
 */
class LayeredPlaceEnricher implements PlaceEnricher
{
    /**
     * @param  list<PlaceEnricher>  $sources  in the order they are tried
     */
    public function __construct(
        private readonly array $sources,
        private readonly int $minSummaryChars = 60,
        private readonly ?PlaceEnricher $fallback = null,
    ) {}

    public function key(): string
    {
        return 'layered';
    }

    /** @return list<string> */
    public function sourceKeys(): array
    {
        return array_map(fn (PlaceEnricher $s) => $s->key(), $this->sources);
    }

    public function enrich(PlaceCandidate $candidate): ?PlaceEnrichment
    {
        $text = null;      // first description long enough to use
        $shortest = null;  // best short one, if nothing reaches the threshold
        $image = null;     // first source with a licensed image
        $meta = [];

        foreach ($this->sources as $source) {
            /* Usable words end the search. Do not keep going in the hope of an
               image: only the first source (Wikimedia) supplies one, and the
               sources after it include the metered one, which would then be
               billed for nearly every place that has no Commons photo. */
            if ($text !== null) {
                break;
            }

            try {
                $result = $source->enrich($candidate);
            } catch (Throwable $e) {
                Log::warning('enrichment.source_failed', [
                    'source' => $source->key(),
                    'error_type' => $e::class,
                    'message' => $e->getMessage(),
                ]);

                continue;
            }

            if ($result === null) {
                continue;
            }

            $meta = array_merge($result->meta, $meta);

            if ($image === null && $result->hasImage()) {
                $image = $result;
            }

            if ($text === null && $result->summary !== null && trim($result->summary) !== '') {
                if (mb_strlen(trim($result->summary)) >= $this->minSummaryChars) {
                    $text = $result;
                } elseif ($shortest === null || mb_strlen($result->summary) > mb_strlen((string) $shortest->summary)) {
                    $shortest = $result;
                }
            }
        }

        $words = $text ?? $shortest;

        if ($words === null && $this->fallback !== null) {
            try {
                $words = $this->fallback->enrich($candidate);
            } catch (Throwable $e) {
                Log::warning('enrichment.source_failed', [
                    'source' => $this->fallback->key(),
                    'error_type' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }

            if ($words?->summary === null || trim($words->summary) === '') {
                $words = null;
            }
        }

        if ($words === null && $image === null) {
            return null;
        }

        return new PlaceEnrichment(
            summary: $words?->summary,
            sourceName: $words?->sourceName,
            sourceUrl: $words?->sourceUrl,
            imageUrl: $image?->imageUrl,
            imageLicence: $image?->imageLicence,
            imageLicenceUrl: $image?->imageLicenceUrl,
            imageCreator: $image?->imageCreator,
            imageSourceUrl: $image?->imageSourceUrl,
            meta: array_merge($meta, [
                'source' => $words?->meta['source'] ?? $image?->meta['source'] ?? 'wikimedia',
            ]),
        );
    }
}
