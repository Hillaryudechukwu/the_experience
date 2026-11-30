<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Models\SubscriptionEvent;
use App\Domains\Billing\Services\GooglePlaySubscriptionReader;
use App\Domains\Billing\SubscriptionState;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AcknowledgeGooglePurchasesTest extends TestCase
{
    use RefreshDatabase;

    public function test_sweep_acknowledges_paid_purchases_we_hold_and_skips_unreadable_ones(): void
    {
        Subscription::query()->create([
            'user_id' => User::factory()->create()->id,
            'store' => 'google',
            'product_id' => 'wayoa_monthly',
            'original_transaction_id' => 'token-linked',
            'state' => SubscriptionState::Active,
            'paid_until' => CarbonImmutable::now()->addDays(20),
            'auto_renew' => true,
            'environment' => 'production',
        ]);

        /* Seen only in a notification, never claimed by an account. */
        SubscriptionEvent::query()->create([
            'store' => 'google',
            'type' => 'google.4',
            'payload_hash' => hash('sha256', 'token-unlinked'),
            'payload' => [
                'subscriptionNotification' => [
                    'purchaseToken' => 'token-unlinked',
                    'subscriptionId' => 'wayoa_monthly',
                ],
            ],
            'received_at' => CarbonImmutable::now(),
        ]);

        $paid = [
            'subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE',
            'acknowledgementState' => 'ACKNOWLEDGEMENT_STATE_PENDING',
            'productId' => 'wayoa_monthly',
        ];

        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) use ($paid) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('read')->with('token-linked', 'wayoa_monthly')->once()->andReturn($paid);
            $mock->shouldReceive('read')->with('token-unlinked', 'wayoa_monthly')->once()->andReturn(null);
            $mock->shouldReceive('acknowledgeIfOwed')
                ->once()
                ->with('token-linked', $paid, 'wayoa_monthly')
                ->andReturn(true);
        });

        $this->artisan('billing:acknowledge-google')
            ->expectsOutputToContain('Checked 2 Play tokens: acknowledged 1, skipped 1')
            ->assertSuccessful();
    }

    public function test_sweep_refuses_to_run_without_play_credentials(): void
    {
        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) {
            $mock->shouldReceive('isConfigured')->andReturn(false);
            $mock->shouldNotReceive('read');
        });

        $this->artisan('billing:acknowledge-google')->assertFailed();
    }

    public function test_sweep_runs_hourly_so_failed_acknowledgements_are_retried(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'billing:acknowledge-google'));

        $this->assertNotNull($event, 'billing:acknowledge-google is not scheduled.');
        $this->assertSame('0 * * * *', $event->expression);
    }
}
