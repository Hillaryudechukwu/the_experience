<?php

declare(strict_types=1);

namespace App\Domains\Bookings\Services;

use App\Domains\Analytics\Actions\RecordBehaviouralEvent;
use App\Domains\Bookings\BookingState;
use App\Domains\Bookings\Models\Booking;
use App\Domains\Bookings\Models\IdempotencyKey;
use App\Domains\ExternalSources\Contracts\ProviderCapability;
use App\Domains\ExternalSources\Contracts\ReportsCancellationStatus;
use App\Domains\ExternalSources\DTO\Availability;
use App\Domains\ExternalSources\DTO\BookingRequest;
use App\Domains\ExternalSources\DTO\BookingResult;
use App\Domains\ExternalSources\DTO\DateRange;
use App\Domains\ExternalSources\Models\ProviderProduct;
use App\Domains\ExternalSources\Services\ProviderRegistry;
use App\Domains\ExternalSources\Services\SandboxAccess;
use App\Domains\Shared\ValueObjects\Actor;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Booking orchestration (spec s9).
 *
 * The booking walks the state machine explicitly and the provider call is
 * wrapped in an idempotency guard, so a retried request never produces a second
 * booking.
 */
class BookingService
{
    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly BookingStateMachine $machine,
        private readonly IdempotencyGuard $idempotency,
        private readonly RecordBehaviouralEvent $events,
        private readonly SandboxAccess $sandbox,
        private readonly CancellationQuote $quotes,
    ) {}

    public function create(Actor $actor, array $input): array
    {
        $product = ProviderProduct::where('provider', $input['provider'])
            ->where('provider_product_id', $input['provider_product_id'])
            ->where('is_active', true)
            ->firstOrFail();

        if ($this->sandbox->isSandboxProvider($product->provider) && ! $this->sandbox->allows($actor)) {
            throw new DomainException('That supplier is not available on this account.');
        }

        $provider = $this->registry->get($product->provider);

        if ($provider === null || ! $provider->isConfigured()) {
            throw new DomainException('That supplier is not available right now.');
        }

        $key = $input['idempotency_key'];
        $quantity = max(1, (int) ($input['quantity'] ?? 1));
        $startsAt = isset($input['starts_at']) ? $this->localStart((string) $input['starts_at'], $product) : null;

        /*
         * Refuse a past slot only when there is nothing to replay.
         *
         * The check used to run before the guard unconditionally, so a timeout
         * retry after the first request had already confirmed returned 422.
         * Skipping it for a completed key keeps replay working. Keeping it
         * outside the callback means a 422 does not burn the key, so the
         * client can still send a later slot under the same key.
         */
        $prior = IdempotencyKey::query()
            ->where('scope', 'booking.create')
            ->where('key', $key)
            ->first();

        if (($prior === null || $prior->status !== 'completed') && $startsAt !== null && $startsAt->isPast()) {
            throw ValidationException::withMessages([
                'starts_at' => 'That time has already started. Pick a later one.',
            ]);
        }

        $result = $this->idempotency->run(
            'booking.create',
            $key,
            [
                'provider' => $product->provider,
                'product' => $product->provider_product_id,
                'quantity' => $quantity,
                'starts_at' => $startsAt?->toIso8601String(),
                'actor' => $actor->key(),
            ],
            function () use ($actor, $product, $provider, $input, $key, $quantity, $startsAt) {
                $booking = Booking::create(array_merge($actor->ownerAttributes(), [
                    'reference' => 'EXP-'.strtoupper(Str::random(8)),
                    'journey_id' => $input['journey_id'] ?? null,
                    'trip_id' => $input['trip_id'] ?? null,
                    'state' => BookingState::Draft,
                    'provider' => $product->provider,
                    'fulfilment' => in_array(ProviderCapability::NATIVE_BOOKING, $provider->capabilities(), true) ? 'native' : 'redirect',
                    'idempotency_key' => $key,
                    'currency' => $product->currency,
                    'meta' => ['experience_id' => $product->experience_id],
                ]));

                $booking->items()->create([
                    'experience_id' => $product->experience_id,
                    'provider_product_id' => $product->id,
                    'title' => $product->title,
                    'quantity' => $quantity,
                    'unit_price_minor' => $product->price_from_minor,
                    'currency' => $product->currency,
                    'starts_at' => $startsAt,
                    'state' => BookingState::Draft->value,
                ]);

                foreach ($input['travellers'] ?? [] as $traveller) {
                    $booking->travellers()->create([
                        'full_name' => $traveller['full_name'],
                        'type' => $traveller['type'] ?? 'adult',
                        'age' => $traveller['age'] ?? null,
                    ]);
                }

                $this->machine->transition($booking, BookingState::Pricing, 'system', 'Confirming price with supplier');

                /* Only claim availability if the supplier can actually tell us. */
                if (in_array(ProviderCapability::LIVE_AVAILABILITY, $provider->capabilities(), true) && $startsAt !== null) {
                    /*
                     * Through the registry, so a supplier that throws becomes an
                     * unknown answer rather than an exception escaping a booking
                     * that has already been written to the database.
                     */
                    $availability = $this->registry->attempt(
                        $product->provider,
                        fn () => $provider->availability($product->provider_product_id, DateRange::singleDay($startsAt)),
                        Availability::unknown(
                            $product->provider,
                            $product->provider_product_id,
                            'Supplier is temporarily unreachable.',
                        ),
                    );

                    /*
                     * "We could not ask" is not "there is nothing left".
                     *
                     * An unknown availability has no slots, so checking only for
                     * an empty list told a traveller their date was sold out
                     * whenever the supplier was down — a statement about the
                     * product, made from a fact about us, which spec s15.1
                     * forbids precisely because the traveller acts on it and
                     * goes elsewhere.
                     *
                     * It still fails the booking rather than proceeding: the
                     * next transition is AvailabilityConfirmed, and that is a
                     * claim we have not earned. Nothing has been charged at this
                     * point, so the honest answer costs the traveller a retry
                     * rather than money.
                     */
                    if (! $availability->isLive) {
                        $this->machine->transition(
                            $booking,
                            BookingState::Failed,
                            'provider',
                            'Could not reach the supplier to confirm availability, so nothing was booked. '
                                .'Nothing has been charged — please try again shortly.',
                        );

                        return $this->payload($booking->fresh(['items']));
                    }

                    if ($availability->slots === []) {
                        $this->machine->transition($booking, BookingState::Failed, 'provider', 'No availability for the requested date.');

                        return $this->payload($booking->fresh(['items']));
                    }
                }

                $this->machine->transition($booking, BookingState::AvailabilityConfirmed, 'provider');
                $this->machine->transition($booking, BookingState::AwaitingPayment, 'system');

                /*
                 * A supplier that throws must not abandon the booking.
                 *
                 * The row is written before the supplier is called and nothing
                 * wraps the two in a transaction, so an escaping exception
                 * left the booking sitting in AwaitingPayment — which is not
                 * terminal, so it stayed in the traveller's list as pending
                 * forever with nothing left that would ever move it. A timeout
                 * or a rate limit was enough to do it.
                 *
                 * The state machine records the failure instead, which is both
                 * true and terminal enough to be retried.
                 */
                try {
                    $providerResult = $provider->createBooking(new BookingRequest(
                        providerProductId: $product->provider_product_id,
                        idempotencyKey: $key,
                        quantity: $quantity,
                        startsAt: $startsAt,
                        travellers: $input['travellers'] ?? [],
                        contact: $input['contact'] ?? [],
                    ));
                } catch (Throwable $e) {
                    Log::warning('booking.provider_unreachable', [
                        'booking' => $booking->id,
                        'provider' => $product->provider,
                        'message' => $e->getMessage(),
                    ]);

                    $providerResult = BookingResult::failed(
                        'We could not reach '.$product->provider.' to complete this booking. '
                            .'Nothing has been charged — please try again.',
                    );
                }

                if (! $providerResult->success) {
                    $this->machine->transition($booking, BookingState::Failed, 'provider', $providerResult->failureReason);

                    return $this->payload($booking->fresh(['items']));
                }

                $booking->update([
                    'provider_booking_id' => $providerResult->providerBookingId,
                    'redirect_url' => $providerResult->redirectUrl,
                    'cancellation_policy' => $providerResult->cancellationPolicy,
                    'total_minor' => $providerResult->total?->minor,
                    'currency' => $providerResult->total?->currency ?? $booking->currency,
                    'fulfilment' => $providerResult->fulfilment,
                ]);

                if ($providerResult->fulfilment === 'native') {
                    $this->machine->transition($booking, BookingState::Processing, 'provider');
                    $this->machine->transition($booking, BookingState::Confirmed, 'provider');
                }

                return $this->payload($booking->fresh(['items']));
            },
            /* A booking that failed took no money and reserved nothing, so the
               same key may be used to try again. If it failed because the date
               is genuinely sold out, the supplier simply refuses a second
               time — which costs a request and tells the traveller the truth,
               where replaying a cached failure tells them nothing new. */
            fn (array $response) => ($response['state'] ?? null) === BookingState::Failed->value,
        );

        if (! $result['replayed']) {
            $this->events->record($actor, 'book', [
                'subject_type' => 'experience',
                'subject_id' => $product->experience_id,
                'properties' => ['provider' => $product->provider, 'state' => $result['response']['state']],
            ]);
        }

        return array_merge($result['response'], ['replayed' => $result['replayed']]);
    }

    public function quoteCancellation(Booking $booking): array
    {
        return $this->quotes->issue($booking->loadMissing('items'));
    }

    public function cancel(Actor $actor, Booking $booking, ?string $reason = null, ?string $quoteHash = null): array
    {
        if ($booking->state === BookingState::Cancelled || $booking->state === BookingState::Refunded) {
            return array_merge($this->payload($booking->fresh(['items'])), [
                'cancellable_here' => true,
                'refund_expected' => true,
            ]);
        }

        if ($booking->state->isTerminal()) {
            throw new DomainException('This booking can no longer be changed.');
        }

        /* A previous attempt is still unresolved: do not send a second remote
           cancellation. Reconcile from the stored pending flag instead. */
        if ($booking->state === BookingState::CancelRequested) {
            return array_merge($this->payload($booking->fresh(['items'])), [
                'cancellable_here' => false,
                'pending' => true,
                'message' => 'Cancellation is still being confirmed with the supplier. We will not send a second request.',
            ]);
        }

        $check = $this->quotes->revalidate($booking->loadMissing('items'), $quoteHash);
        if (! $check['ok']) {
            return array_merge($this->payload($booking->fresh(['items'])), [
                'cancellable_here' => false,
                'code' => $check['code'],
                'message' => $check['message'],
                'quote' => $check['terms'],
            ]);
        }

        $provider = $this->registry->get($booking->provider);

        if ($booking->state === BookingState::Confirmed) {
            $this->machine->transition($booking, BookingState::CancelRequested, 'traveller', $reason);
        }

        if ($provider === null
            || ! in_array(ProviderCapability::CANCELLATION, $provider->capabilities(), true)
            || $booking->provider_booking_id === null) {
            if ($booking->fresh()->state === BookingState::CancelRequested) {
                $this->machine->transition($booking->fresh(), BookingState::Confirmed, 'system', 'Cancel with supplier');
            }

            return array_merge($this->payload($booking->fresh(['items'])), [
                'cancellable_here' => false,
                'message' => 'This booking was paid for on the supplier\'s own site, so it has to be cancelled there.',
            ]);
        }

        try {
            $result = $provider->cancelBooking($booking->provider_booking_id);
        } catch (Throwable $e) {
            Log::warning('booking.cancel_unreachable', [
                'booking' => $booking->id,
                'provider' => $booking->provider,
                'message' => $e->getMessage(),
            ]);

            $meta = $booking->fresh()->meta ?? [];
            $meta['cancellation_pending'] = true;
            $booking->fresh()->update(['meta' => $meta]);

            return array_merge($this->payload($booking->fresh(['items'])), [
                'cancellable_here' => false,
                'pending' => true,
                'message' => 'We could not confirm the cancellation with the supplier. Nothing is marked cancelled yet, and we will not send a second request.',
            ]);
        }

        if (! $result->success) {
            if ($booking->fresh()->state === BookingState::CancelRequested) {
                $this->machine->transition($booking->fresh(), BookingState::Confirmed, 'system', 'Supplier refused cancellation');
            }

            return array_merge($this->payload($booking->fresh(['items'])), [
                'cancellable_here' => false,
                'message' => $result->reason,
            ]);
        }

        $this->machine->transition($booking->fresh(), BookingState::Cancelled, 'provider', $reason);

        return array_merge($this->payload($booking->fresh(['items'])), [
            'cancellable_here' => true,
            'refund_expected' => $result->refundExpected,
            'refund_minor' => $check['terms']['refund_minor'] ?? $result->refundAmountMinor,
            'fee_minor' => $check['terms']['fee_minor'] ?? null,
        ]);
    }

    public function reconcileCancellation(Booking $booking): array
    {
        $booking->refresh();

        if ($booking->state === BookingState::Cancelled) {
            return $this->payload($booking->loadMissing('items'));
        }

        if ($booking->state !== BookingState::CancelRequested) {
            return $this->payload($booking->loadMissing('items'));
        }

        $provider = $this->registry->get($booking->provider);
        $confirmed = null;
        if ($provider instanceof ReportsCancellationStatus && $booking->provider_booking_id !== null) {
            $confirmed = $provider->cancellationConfirmed($booking->provider_booking_id);
        }

        if ($confirmed === true) {
            $this->machine->transition($booking, BookingState::Cancelled, 'provider', 'Supplier confirmed cancellation');
        } elseif ($confirmed === false) {
            return array_merge($this->payload($booking->loadMissing('items')), [
                'pending' => true,
                'message' => 'The supplier has not confirmed this cancellation yet.',
            ]);
        } else {
            return array_merge($this->payload($booking->loadMissing('items')), [
                'pending' => true,
                'message' => 'Cancellation is still being confirmed with the supplier.',
            ]);
        }

        $meta = $booking->fresh()->meta ?? [];
        unset($meta['cancellation_pending']);
        $booking->fresh()->update(['meta' => $meta]);

        return $this->payload($booking->fresh(['items']));
    }

    public function payload(Booking $booking, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $firstStart = $booking->items
            ->map(fn ($item) => $item->starts_at)
            ->filter()
            ->sort()
            ->first();
        $startsAt = $firstStart ? CarbonImmutable::parse($firstStart) : null;
        $terminal = in_array($booking->state->value, ['cancelled', 'refunded', 'partially_refunded', 'failed'], true);
        $undated = $startsAt === null && ! $terminal;
        $upcoming = ! $terminal && ($undated || $startsAt->greaterThanOrEqualTo($now));

        $provider = $this->registry->get($booking->provider);
        $terms = $this->quotes->terms($booking, $now);
        $canCancelHere = ! $booking->state->isTerminal()
            && $booking->state !== BookingState::CancelRequested
            && $provider !== null
            && in_array(ProviderCapability::CANCELLATION, $provider->capabilities(), true)
            && $booking->provider_booking_id !== null
            && $terms['cancellable']
            && ! $undated;

        return [
            'id' => $booking->id,
            'reference' => $booking->reference,
            'state' => $booking->state->value,
            'provider' => $booking->provider,
            'fulfilment' => $booking->fulfilment,
            'redirect_url' => $booking->redirect_url,
            'provider_booking_id' => $booking->provider_booking_id,
            'total' => $booking->total()?->toArray(),
            'cancellation_policy' => $booking->cancellation_policy,
            'failure_reason' => $booking->failure_reason,
            'bucket' => $upcoming ? 'upcoming' : 'history',
            'starts_at' => $startsAt?->toIso8601String(),
            'starts_at_label' => $undated ? 'Date needs verification' : null,
            'pending_cancellation' => $booking->state === BookingState::CancelRequested,
            'cancellation' => [
                'eligible' => $canCancelHere && $upcoming,
                'reason' => match (true) {
                    $terminal => 'This booking is no longer active.',
                    $booking->state === BookingState::CancelRequested => 'Cancellation is still being confirmed with the supplier.',
                    $undated => 'This booking has no confirmed date, so it cannot be cancelled here yet.',
                    ! $upcoming => 'Past bookings cannot be cancelled here.',
                    $provider === null || ! in_array(ProviderCapability::CANCELLATION, $provider->capabilities(), true) => 'Cancel with the supplier directly.',
                    $booking->provider_booking_id === null => 'There is no supplier booking to cancel yet.',
                    ! $terms['cancellable'] => $terms['reason'],
                    default => null,
                },
                'fee_minor' => $terms['fee_minor'],
                'refund_minor' => $terms['refund_minor'],
                'currency' => $terms['currency'],
                'cutoff_at' => $terms['cutoff_at'],
            ],
            'items' => $booking->items->map(fn ($item) => [
                'id' => $item->id,
                'title' => $item->title,
                'experience_id' => $item->experience_id,
                'quantity' => $item->quantity,
                'starts_at' => $item->starts_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * A slot time is the supplier's local time.
     *
     * The app sends "2026-10-28T09:30:00" from a slot list that is already in
     * the destination's time. Reading that as UTC put Rome bookings an hour
     * late and would call a New York evening slot past. An explicit offset is
     * honoured as given.
     */
    private function localStart(string $value, ProviderProduct $product): CarbonImmutable
    {
        /* UTC on the way out: a datetime column keeps the wall-clock time and
           drops the offset, so a local value would be stored an hour adrift. */
        if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/', trim($value)) === 1) {
            return CarbonImmutable::parse($value)->utc();
        }

        $timezone = $product->experience?->destination?->timezone ?? 'UTC';

        return CarbonImmutable::parse($value, $timezone)->utc();
    }
}
