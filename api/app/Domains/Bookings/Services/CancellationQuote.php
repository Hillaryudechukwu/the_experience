<?php

declare(strict_types=1);

namespace App\Domains\Bookings\Services;

use App\Domains\Bookings\Models\Booking;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Supplier cancellation terms in integer minor units. The quote is what the
 * traveller confirms; cancel revalidates the same hash.
 */
final readonly class CancellationQuote
{
    /**
     * @return array{
     *   quote_id: string,
     *   quote_hash: string,
     *   cancellable: bool,
     *   fee_minor: int,
     *   refund_minor: int,
     *   paid_minor: int,
     *   currency: string,
     *   cutoff_at: string|null,
     *   expires_at: string,
     *   supplier_reference: string|null,
     *   reason: string|null
     * }
     */
    public function issue(Booking $booking, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $terms = $this->terms($booking, $now);
        $quoteId = (string) Str::uuid();
        $expires = $now->addMinutes(15);
        $hash = $this->hash($booking, $terms, $expires);

        $quote = [
            'quote_id' => $quoteId,
            'quote_hash' => $hash,
            'cancellable' => $terms['cancellable'],
            'fee_minor' => $terms['fee_minor'],
            'refund_minor' => $terms['refund_minor'],
            'paid_minor' => $terms['paid_minor'],
            'currency' => $terms['currency'],
            'cutoff_at' => $terms['cutoff_at'],
            'expires_at' => $expires->toIso8601String(),
            'supplier_reference' => $booking->provider_booking_id,
            'reason' => $terms['reason'],
        ];

        $meta = $booking->meta ?? [];
        $meta['cancellation_quote'] = $quote;
        $booking->update(['meta' => $meta]);

        return $quote;
    }

    /**
     * @return array{ok: bool, code: string|null, message: string|null, terms: array<string, mixed>}
     */
    public function revalidate(Booking $booking, ?string $quoteHash, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $terms = $this->terms($booking, $now);
        $stored = $booking->meta['cancellation_quote'] ?? null;

        if (! $terms['cancellable']) {
            return [
                'ok' => false,
                'code' => 'not_cancellable',
                'message' => $terms['reason'] ?? 'This booking cannot be cancelled here.',
                'terms' => $terms,
            ];
        }

        if ($quoteHash === null || $quoteHash === '') {
            return [
                'ok' => false,
                'code' => 'quote_required',
                'message' => 'Request a cancellation quote and confirm those terms before cancelling.',
                'terms' => $terms,
            ];
        }

        if (! is_array($stored) || ($stored['quote_hash'] ?? null) !== $quoteHash) {
            return [
                'ok' => false,
                'code' => 'quote_changed',
                'message' => 'The cancellation terms changed. Review the new quote before confirming.',
                'terms' => $terms,
            ];
        }

        $expires = isset($stored['expires_at']) ? CarbonImmutable::parse($stored['expires_at']) : null;
        if ($expires !== null && $now->greaterThan($expires)) {
            return [
                'ok' => false,
                'code' => 'quote_expired',
                'message' => 'That cancellation quote has expired. Request a new one.',
                'terms' => $terms,
            ];
        }

        $freshHash = $this->hash($booking, $terms, $expires ?? $now);
        if ($freshHash !== $quoteHash) {
            return [
                'ok' => false,
                'code' => 'quote_changed',
                'message' => 'The cancellation terms changed. Review the new quote before confirming.',
                'terms' => $terms,
            ];
        }

        return ['ok' => true, 'code' => null, 'message' => null, 'terms' => $terms];
    }

    /**
     * @return array{cancellable: bool, fee_minor: int, refund_minor: int, paid_minor: int, currency: string, cutoff_at: string|null, reason: string|null}
     */
    public function terms(Booking $booking, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $booking->loadMissing('items');
        $paid = (int) ($booking->total_minor ?? $booking->items->sum(fn ($item) => (int) $item->unit_price_minor * (int) $item->quantity));
        $currency = (string) ($booking->currency ?? 'GBP');
        $explicit = $booking->meta['cancellation_terms'] ?? null;

        $cancellable = true;
        $fee = 0;
        $cutoff = null;
        $reason = null;

        if (is_array($explicit)) {
            $cancellable = (bool) ($explicit['cancellable'] ?? true);
            $fee = max(0, (int) ($explicit['fee_minor'] ?? 0));
            $cutoff = isset($explicit['cutoff_at']) ? CarbonImmutable::parse($explicit['cutoff_at']) : null;
            $reason = $explicit['reason'] ?? null;
        } else {
            $start = $booking->items->map(fn ($item) => $item->starts_at)->filter()->sort()->first();
            $cutoff = $start ? CarbonImmutable::parse($start) : null;
        }

        if ($cutoff !== null && $now->greaterThan($cutoff)) {
            $cancellable = false;
            $reason = 'The supplier cancellation cutoff has passed.';
        }

        if ($cutoff !== null && $now->equalTo($cutoff) && is_array($explicit) && array_key_exists('cutoff_inclusive', $explicit) && $explicit['cutoff_inclusive'] === false) {
            $cancellable = false;
            $reason = 'The supplier cancellation cutoff has passed.';
        }

        /* Exact cutoff: still allowed at the cutoff instant unless the fixture
           says the boundary itself is closed. */
        if ($cutoff !== null && $now->equalTo($cutoff) && (! is_array($explicit) || ($explicit['cutoff_inclusive'] ?? true))) {
            $cancellable = is_array($explicit) ? (bool) ($explicit['cancellable'] ?? true) : true;
        }

        $refund = $cancellable ? max(0, $paid - $fee) : 0;

        return [
            'cancellable' => $cancellable,
            'fee_minor' => $fee,
            'refund_minor' => $refund,
            'paid_minor' => $paid,
            'currency' => $currency,
            'cutoff_at' => $cutoff?->toIso8601String(),
            'reason' => $cancellable ? null : ($reason ?? 'This booking cannot be cancelled here.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $terms
     */
    private function hash(Booking $booking, array $terms, CarbonImmutable $expires): string
    {
        return hash('sha256', implode('|', [
            $booking->id,
            $terms['cancellable'] ? '1' : '0',
            (string) $terms['fee_minor'],
            (string) $terms['refund_minor'],
            (string) $terms['currency'],
            (string) ($terms['cutoff_at'] ?? ''),
            $expires->toIso8601String(),
        ]));
    }
}
