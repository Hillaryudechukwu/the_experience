<?php

declare(strict_types=1);

namespace App\Domains\Places\Contracts;

use App\Domains\Places\Models\Place;

/**
 * Live opening-hours lookup. A throw means the supplier could not be reached;
 * a null schedule means the supplier answered without hours.
 */
interface PlaceHoursSource
{
    public function key(): string;

    /**
     * @return array<string, mixed>|null
     */
    public function fetch(Place $place): ?array;
}
