<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Bookings\Models\Booking;
use App\Domains\ExternalSources\Services\ProviderRegistry;
use Illuminate\Console\Command;

/**
 * Count-only inventory of sandbox and ambiguous booking rows.
 *
 * Legacy rows with an unknown provider are preserved. The report never prints
 * references, traveller names or booking identifiers.
 */
class SandboxLegacyReportCommand extends Command
{
    protected $signature = 'experience:sandbox-legacy-report
                            {--json : Emit machine-readable JSON}';

    protected $description = 'Count sandbox and ambiguous booking rows without printing personal data';

    public function handle(ProviderRegistry $registry): int
    {
        $known = array_keys($registry->status());
        $sandbox = Booking::query()->where('provider', 'sandbox')->count();
        $ambiguous = Booking::query()
            ->where(function ($query) use ($known) {
                $query->whereNull('provider')
                    ->orWhere('provider', '')
                    ->orWhereNotIn('provider', $known === [] ? [''] : $known);
            })
            ->count();
        $total = Booking::query()->count();

        $payload = [
            'sandbox_bookings' => $sandbox,
            'ambiguous_legacy_bookings' => $ambiguous,
            'total_bookings' => $total,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($payload, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info('Sandbox bookings: '.$sandbox);
        $this->info('Ambiguous legacy bookings: '.$ambiguous);
        $this->info('Total bookings: '.$total);

        return self::SUCCESS;
    }
}
