<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Itineraries\Support\ItineraryTimesToUtc;
use Illuminate\Console\Command;

/**
 * Run once the release that added it is live: converts rows the old release
 * saved during the switchover and corrects queued date-night reminders.
 * Safe to run again; anything already right is left alone.
 */
class ConvertItineraryTimesToUtc extends Command
{
    protected $signature = 'itineraries:times-to-utc';

    protected $description = 'Convert itinerary items saved as city clock time to UTC';

    public function handle(ItineraryTimesToUtc $conversion): int
    {
        $result = $conversion->run();
        $this->info(sprintf('%d items converted, %d reminders corrected.', $result['items'], $result['reminders']));

        return self::SUCCESS;
    }
}
