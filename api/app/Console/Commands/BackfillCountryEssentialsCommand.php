<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Destinations\Actions\EnsureCountryEssentials;
use App\Domains\Destinations\Data\CountryEssentialsCatalog;
use App\Domains\Destinations\Models\Destination;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Writes sourced country essentials onto destinations that still have none.
 *
 * Safe to re-run: destinations that already have any essentials (editorial or
 * previously filled) are skipped.
 */
#[Signature('destinations:backfill-country-essentials
    {--dry-run : Report what would be written without changing the database}')]
#[Description('Fill City essentials from the sourced country pack where missing')]
class BackfillCountryEssentialsCommand extends Command
{
    public function handle(EnsureCountryEssentials $ensure, CountryEssentialsCatalog $catalog): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $filled = 0;
        $skipped = 0;
        $unsupported = 0;

        Destination::query()
            ->orderBy('name')
            ->withCount('essentials')
            ->each(function (Destination $destination) use ($ensure, $catalog, $dryRun, &$filled, &$skipped, &$unsupported): void {
                if ($destination->essentials_count > 0) {
                    $skipped++;

                    return;
                }

                if (! $catalog->supports((string) $destination->country_code)) {
                    $unsupported++;
                    $this->line("unsupported  {$destination->slug} ({$destination->country_code})");

                    return;
                }

                if ($dryRun) {
                    $filled++;
                    $this->line("would fill  {$destination->slug} ({$destination->country_code})");

                    return;
                }

                $written = $ensure->handle($destination);
                if ($written > 0) {
                    $filled++;
                    $this->line("filled {$written}  {$destination->slug}");
                } else {
                    $skipped++;
                }
            });

        $this->info(($dryRun ? 'Dry run: ' : '')."{$filled} filled, {$skipped} skipped, {$unsupported} unsupported.");

        return self::SUCCESS;
    }
}
