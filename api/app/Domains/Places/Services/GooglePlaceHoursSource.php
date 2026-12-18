<?php

declare(strict_types=1);

namespace App\Domains\Places\Services;

use App\Domains\ExternalSources\Models\ExternalEntity;
use App\Domains\ExternalSources\Providers\GooglePlacesProvider;
use App\Domains\Places\Contracts\PlaceHoursSource;
use App\Domains\Places\Models\Place;
use RuntimeException;

final readonly class GooglePlaceHoursSource implements PlaceHoursSource
{
    public function __construct(private GooglePlacesProvider $google) {}

    public function key(): string
    {
        return $this->google->key();
    }

    public function fetch(Place $place): ?array
    {
        if (! $this->google->isConfigured()) {
            throw new RuntimeException('Opening hours provider is unavailable.');
        }

        $entity = ExternalEntity::query()
            ->where('entity_type', 'place')
            ->where('entity_id', $place->id)
            ->where('provider', $this->google->key())
            ->first();

        if ($entity === null) {
            throw new RuntimeException('Opening hours provider is unavailable.');
        }

        $candidate = $this->google->getPlace((string) $entity->provider_id);
        if ($candidate === null) {
            throw new RuntimeException('Opening hours provider is unavailable.');
        }

        return $candidate->openingHours;
    }
}
