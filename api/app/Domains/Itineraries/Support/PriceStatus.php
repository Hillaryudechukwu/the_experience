<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Support;

/**
 * What is known about what a visit costs the party.
 *
 * Unknown is never zero: a visit without a price is not free, and a budget
 * cannot be said to hold it. Incomparable is a price in another currency,
 * which is never compared without an agreed conversion.
 */
enum PriceStatus: string
{
    case Free = 'free';
    case Known = 'known';
    case Unknown = 'unknown';
    case Incomparable = 'incomparable';
}
