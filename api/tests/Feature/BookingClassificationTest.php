<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Bookings\BookingState;
use App\Domains\Bookings\Models\Booking;
use App\Domains\Bookings\Services\BookingService;
use App\Domains\ExternalSources\Models\ProviderProduct;
use App\Domains\Identity\Models\GuestSession;
use App\Domains\Shared\ValueObjects\Actor;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

class BookingClassificationTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    public function test_payload_separates_upcoming_from_history_by_start_time(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18 12:00:00', 'Europe/London'));

        $this->seed(DatabaseSeeder::class);
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);
        $product = ProviderProduct::query()->where('provider', 'sandbox')->where('is_active', true)->firstOrFail();

        $past = $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-10-15 10:00:00', 'Europe/London'));
        $november = $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-11-07 10:00:00', 'Europe/London'));
        $future = $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-12-20 10:00:00', 'Europe/London'));
        $ongoing = $this->booking($actor, $product, BookingState::Confirmed, CarbonImmutable::parse('2026-12-18 12:00:00', 'Europe/London'));
        $cancelled = $this->booking($actor, $product, BookingState::Cancelled, CarbonImmutable::parse('2026-12-22 10:00:00', 'Europe/London'));
        $refunded = $this->booking($actor, $product, BookingState::Refunded, CarbonImmutable::parse('2026-12-21 10:00:00', 'Europe/London'));

        $service = app(BookingService::class);

        $this->assertSame('history', $service->payload($past->load('items'))['bucket']);
        $this->assertSame('history', $service->payload($november->load('items'))['bucket']);
        $this->assertSame('upcoming', $service->payload($future->load('items'))['bucket']);
        $this->assertSame('upcoming', $service->payload($ongoing->load('items'))['bucket']);
        $this->assertSame('history', $service->payload($cancelled->load('items'))['bucket']);
        $this->assertSame('history', $service->payload($refunded->load('items'))['bucket']);
        $this->assertFalse($service->payload($past->load('items'))['cancellation']['eligible']);
        $this->assertFalse($service->payload($november->load('items'))['cancellation']['eligible']);
        $this->assertTrue($service->payload($future->load('items'))['cancellation']['eligible']);
        $this->assertFalse($service->payload($refunded->load('items'))['cancellation']['eligible']);

        CarbonImmutable::setTestNow();
    }

    private function booking(Actor $actor, ProviderProduct $product, BookingState $state, CarbonImmutable $startsAt): Booking
    {
        $booking = Booking::create(array_merge($actor->ownerAttributes(), [
            'reference' => 'EXP-'.strtoupper(Str::random(8)),
            'state' => $state,
            'provider' => $product->provider,
            'fulfilment' => 'native',
            'provider_booking_id' => 'SBX-'.Str::random(8),
            'idempotency_key' => (string) Str::uuid(),
            'currency' => $product->currency,
            'cancellation_policy' => $product->cancellation_policy,
            'cancelled_at' => $state === BookingState::Cancelled ? CarbonImmutable::now() : null,
        ]));

        $booking->items()->create([
            'experience_id' => $product->experience_id,
            'provider_product_id' => $product->id,
            'title' => $product->title,
            'quantity' => 1,
            'unit_price_minor' => $product->price_from_minor,
            'currency' => $product->currency,
            'starts_at' => $startsAt,
            'state' => $state->value,
        ]);

        return $booking;
    }
}
