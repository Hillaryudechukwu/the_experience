<?php

declare(strict_types=1);

namespace App\Domains\ExternalSources\Contracts;

/**
 * Optional supplier lookup used after an uncertain cancellation. A missing
 * implementation leaves the booking pending rather than guessing.
 */
interface ReportsCancellationStatus
{
    public function cancellationConfirmed(string $providerBookingId): ?bool;
}
