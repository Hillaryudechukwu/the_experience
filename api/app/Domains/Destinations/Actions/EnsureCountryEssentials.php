<?php

declare(strict_types=1);

namespace App\Domains\Destinations\Actions;

use App\Domains\Destinations\Data\CountryEssentialsCatalog;
use App\Domains\Destinations\Models\CityEssential;
use App\Domains\Destinations\Models\Destination;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Fills City essentials from the sourced country pack when a destination
 * still has none.
 *
 * Editorial cities (London, Rome, …) already have hand-written rows and are
 * left untouched. Tourism shells and activated cities get the country pack
 * so the essentials screen is never blank for a covered country.
 */
class EnsureCountryEssentials
{
    public function __construct(private readonly CountryEssentialsCatalog $catalog) {}

    /** @return int Number of essentials written (0 when skipped or unsupported). */
    public function handle(Destination $destination): int
    {
        $currency = is_string($destination->currency) && $destination->currency !== ''
            ? $destination->currency
            : 'USD';
        $languages = is_array($destination->languages) ? $destination->languages : [];
        $rows = $this->catalog->forCountry((string) $destination->country_code, $currency, $languages);

        if ($rows === []) {
            return 0;
        }

        /* Activation, the import job, the seeder and the backfill command all
           call this under different locks (or none). Locking the destination
           row serialises the "has none → write pack" check, and the
           transaction means a failed write leaves no partial pack behind that
           would make every later run skip this city. Nests as a savepoint
           when the caller already holds a transaction. */
        return DB::transaction(function () use ($destination, $rows): int {
            Destination::query()->whereKey($destination->getKey())->lockForUpdate()->first();

            if ($destination->essentials()->exists()) {
                return 0;
            }

            $verified = CarbonImmutable::now();

            foreach ($rows as $sort => $row) {
                CityEssential::create([
                    'destination_id' => $destination->id,
                    'category' => $row['category'],
                    'title' => $row['title'],
                    'body' => $row['body'],
                    'source_name' => $row['source_name'],
                    'source_url' => $row['source_url'],
                    'verified_at' => $verified,
                    'sort' => $sort,
                ]);
            }

            return count($rows);
        });
    }
}
