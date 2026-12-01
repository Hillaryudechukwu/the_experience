<?php

declare(strict_types=1);

namespace App\Domains\Destinations\Actions;

use App\Domains\Destinations\Data\CountryEssentialsCatalog;
use App\Domains\Destinations\Models\CityEssential;
use App\Domains\Destinations\Models\Destination;
use Carbon\CarbonImmutable;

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
        if ($destination->essentials()->exists()) {
            return 0;
        }

        $currency = is_string($destination->currency) && $destination->currency !== ''
            ? $destination->currency
            : 'USD';
        $languages = is_array($destination->languages) ? $destination->languages : [];
        $rows = $this->catalog->forCountry((string) $destination->country_code, $currency, $languages);

        if ($rows === []) {
            return 0;
        }

        $verified = CarbonImmutable::now();
        $written = 0;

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
            $written++;
        }

        return $written;
    }
}
