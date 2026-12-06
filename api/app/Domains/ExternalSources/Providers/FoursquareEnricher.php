<?php

declare(strict_types=1);

namespace App\Domains\ExternalSources\Providers;

use App\Domains\ExternalSources\Contracts\PlaceEnricher;
use App\Domains\ExternalSources\DTO\PlaceCandidate;
use App\Domains\ExternalSources\DTO\PlaceEnrichment;
use App\Domains\ExternalSources\Services\OutboundHttp;
use App\Domains\ExternalSources\Support\PlaceNameMatcher;
use App\Domains\Shared\ValueObjects\GeoPoint;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Foursquare's venue description, as a last resort.
 *
 * Wikipedia, Wikivoyage and Google come first because they are free or already
 * paid for. Foursquare's description is a Premium field that is billed per
 * call, so this is only reached for a place nothing else could describe, and
 * it is capped per day and per month so a runaway import cannot run up a bill.
 *
 * Nothing happens without an API key.
 *
 * Foursquare requires "Powered by Foursquare" wherever its data is shown; the
 * source name carries that wording to the "Where this came from" panel.
 */
class FoursquareEnricher implements PlaceEnricher
{
    private const BASE = 'https://places-api.foursquare.com';

    private const API_VERSION = '2025-06-17';

    /** How far from our coordinates the matching venue may sit. */
    private const MAX_METRES = 300;

    /** Exception code for a refusal that paused the source (already logged). */
    private const PAUSED = 1;

    /** The shortest pause: a refused call is refunded, so a pause is the only brake. */
    private const MIN_PAUSE_SECONDS = 60;

    public function __construct(
        private readonly OutboundHttp $http,
        private readonly PlaceNameMatcher $names,
    ) {}

    public function key(): string
    {
        return 'foursquare';
    }

    public function isConfigured(): bool
    {
        return (string) config('experience.enrichment.foursquare.api_key') !== '';
    }

    public function enrich(PlaceCandidate $candidate): ?PlaceEnrichment
    {
        if (! $this->isConfigured() || trim($candidate->name) === '') {
            return null;
        }

        /* Cached either way: "Foursquare has no description for this place" is
           a billed answer, and asking again tomorrow would bill it again. */
        $cacheKey = sprintf(
            'foursquare:v1:%s',
            md5($candidate->normalisedName().sprintf('|%.3f|%.3f', $candidate->point->lat, $candidate->point->lng)),
        );
        $payload = Cache::get($cacheKey);

        if (! is_array($payload)) {
            /* Switched off (a limit of 0) or paused after an account error:
               nothing to report per place, and nothing to spend. */
            if (! $this->canSpend()) {
                return null;
            }

            $reserved = $this->reserveCall();

            if ($reserved === null) {
                /* Once a day, not once per place: a full import would
                   otherwise write one line for every place still waiting. */
                if (Cache::add('foursquare:budget-warned:'.now()->format('Y-m-d'), 1, 86400)) {
                    Log::warning('enrichment.foursquare_budget_exhausted');
                }

                return null;
            }

            try {
                $payload = $this->lookup($candidate, $reserved) ?? ['empty' => true];
            } catch (Throwable $e) {
                /* A warning, not info: production does not keep info, and a
                   source that fails silently looks exactly like one that has
                   nothing to say. A pause has already said so, once. */
                if ($e->getCode() !== self::PAUSED) {
                    Log::warning('enrichment.foursquare_unavailable', ['message' => $e->getMessage()]);
                }

                return null;
            }

            /* "No description" is kept much longer than a found one. The daily
               enrichment retry asks again about every place still waiting for
               content, and those are exactly the places Foursquare had nothing
               for; on a week's cache each would be billed again every week. */
            $ttl = ($payload['empty'] ?? false)
                ? (int) config('experience.enrichment.foursquare.empty_cache_seconds', 7776000)
                : (int) config('experience.enrichment.foursquare.cache_seconds', 604800);

            Cache::put($cacheKey, $payload, $ttl);
        }

        if ($payload['empty'] ?? false) {
            return null;
        }

        return new PlaceEnrichment(
            summary: $payload['description'],
            sourceName: 'Powered by Foursquare',
            sourceUrl: 'https://foursquare.com/v/'.rawurlencode($payload['id']),
            meta: ['source' => 'foursquare', 'foursquare_id' => $payload['id']],
        );
    }

    /**
     * @param  list<string>  $reserved  the counter keys this call was reserved on
     * @return array{id:string,description:string}|null
     */
    private function lookup(PlaceCandidate $candidate, array $reserved): ?array
    {
        $response = $this->http
            ->for($this->key(), 20, 'application/json')
            ->withToken((string) config('experience.enrichment.foursquare.api_key'))
            ->withHeaders(['X-Places-Api-Version' => self::API_VERSION])
            /* One reservation, one attempt. A retry could be billed without
               being counted; a failure is not cached, so the next import
               asks again under a fresh reservation. */
            ->retry(1, 0, throw: false)
            ->get(self::BASE.'/places/search', [
                'query' => $candidate->name,
                'll' => $candidate->point->lat.','.$candidate->point->lng,
                'radius' => self::MAX_METRES,
                'limit' => 5,
                'fields' => 'fsq_place_id,name,latitude,longitude,description',
            ]);

        if ($response->failed()) {
            if ($this->isAccountProblem($response)) {
                /* Every further call would be refused the same way, so stop
                   asking, and give the unbilled reservation back. */
                $this->pause($response);
                $this->refund($reserved);

                throw new \RuntimeException("Foursquare refused the call ({$response->status()}).", self::PAUSED);
            }

            throw new \RuntimeException("Foursquare returned {$response->status()}.");
        }

        $best = null;

        foreach ($response->json('results') ?? [] as $venue) {
            $description = trim((string) ($venue['description'] ?? ''));
            $id = $venue['fsq_place_id'] ?? null;
            $lat = $venue['latitude'] ?? null;
            $lng = $venue['longitude'] ?? null;

            if ($description === '' || ! is_string($id) || $lat === null || $lng === null) {
                continue;
            }

            if ($this->names->compare($candidate->name, (string) ($venue['name'] ?? '')) === PlaceNameMatcher::NONE) {
                continue;
            }

            $distance = $candidate->point->distanceTo(new GeoPoint((float) $lat, (float) $lng));

            if ($distance <= self::MAX_METRES && ($best === null || $distance < $best['distance'])) {
                $best = ['id' => $id, 'description' => $description, 'distance' => $distance];
            }
        }

        return $best === null ? null : ['id' => $best['id'], 'description' => $best['description']];
    }

    /** Whether a call may be attempted at all: switched on, and not paused. */
    private function canSpend(): bool
    {
        return (int) config('experience.enrichment.foursquare.daily_limit', 200) > 0
            && (int) config('experience.enrichment.foursquare.monthly_limit', 3000) > 0
            && ! Cache::has('foursquare:paused');
    }

    /**
     * A refusal that asking again cannot fix: bad or unauthorised key, or an
     * account out of credits (Foursquare answers that with a 429 whose message
     * says so, which is not the same thing as being rate limited).
     */
    private function isAccountProblem(Response $response): bool
    {
        return in_array($response->status(), [401, 402, 403], true)
            || ($response->status() === 429 && stripos($response->body(), 'credit') !== false);
    }

    private function pause(Response $response): void
    {
        $seconds = max(self::MIN_PAUSE_SECONDS, (int) config('experience.enrichment.foursquare.pause_seconds', 3600));

        /* add, not put: parallel workers refused at the same moment must not
           each push the end of the pause later, or each log it again. */
        if (! Cache::add('foursquare:paused', true, $seconds)) {
            return;
        }

        Log::warning('enrichment.foursquare_paused', [
            'status' => $response->status(),
            'message' => mb_substr((string) $response->json('message', ''), 0, 200),
            'pause_seconds' => $seconds,
        ]);
    }

    /** @return array<string,array{0:int,1:int}> counter key => [limit, ttl] */
    private function allowances(): array
    {
        return [
            'foursquare:calls:'.now()->format('Y-m-d') => [(int) config('experience.enrichment.foursquare.daily_limit', 200), 172800],
            'foursquare:calls:'.now()->format('Y-m') => [(int) config('experience.enrichment.foursquare.monthly_limit', 3000), 3024000],
        ];
    }

    /**
     * Hand back a reservation for a call Foursquare refused without billing,
     * on the very keys it was taken from: rebuilding them from the clock would
     * credit tomorrow's allowance for a call that started before midnight.
     *
     * @param  list<string>  $keys
     */
    private function refund(array $keys): void
    {
        foreach ($keys as $key) {
            Cache::decrement($key);
        }
    }

    /**
     * Spend one call from today's and this month's allowance, or refuse.
     *
     * Increment first and check the value that comes back: increment is
     * atomic, so parallel import workers cannot all read "199" and all go
     * ahead. A refused reservation is handed back so it does not eat into
     * the allowance.
     *
     * @return list<string>|null the counter keys taken, or null when refused
     */
    private function reserveCall(): ?array
    {
        $taken = [];

        foreach ($this->allowances() as $key => [$limit, $ttl]) {
            Cache::add($key, 0, $ttl);

            $taken[] = $key;

            if ((int) Cache::increment($key) > $limit) {
                $this->refund($taken);

                return null;
            }
        }

        return $taken;
    }
}
