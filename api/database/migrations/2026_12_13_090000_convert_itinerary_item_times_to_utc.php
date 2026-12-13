<?php

declare(strict_types=1);

use App\Domains\Itineraries\Support\ItineraryTimesToUtc;
use Illuminate\Database\Migrations\Migration;

/*
 * Moves itinerary times saved as the city's clock time to UTC. See
 * ItineraryTimesToUtc. Plans the old code saves while the deploy switches
 * over are caught by running `php artisan itineraries:times-to-utc` once the
 * new release is live; it skips anything already converted.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(ItineraryTimesToUtc::class)->run();
    }

    /*
     * Deliberately nothing: undoing the conversion would also shift every
     * item the new code has saved correctly since it ran.
     */
    public function down(): void {}
};
