<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Itineraries\Support\ItineraryTimesToUtc;
use Illuminate\Console\Command;

/** Safe to run again: only itineraries not yet in UTC are touched. Run once after the deploy that added it. */
class ConvertItineraryTimesToUtc extends Command
{
    protected $signature = 'itineraries:times-to-utc';

    protected $description = 'Convert itinerary items saved as city clock time to UTC';

    public function handle(ItineraryTimesToUtc $conversion): int
    {
        $this->info(sprintf('%d itineraries converted.', $conversion->run()));

        return self::SUCCESS;
    }
}
