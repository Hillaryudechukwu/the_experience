<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Billing\Mail\SubscriptionConfirmedMail;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Services\AppleTransactionVerifier;
use App\Domains\Billing\Services\GooglePlaySubscriptionReader;
use App\Domains\Billing\Services\GooglePubSubVerifier;
use App\Domains\Billing\SubscriptionState;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Subscription JEM §11 P3/P4 — device refresh binds a verified receipt to an account.
 */
class BillingRefreshTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['experience.billing.enforced' => true]);
    }

    public function test_apple_refresh_claims_a_verified_transaction_for_the_signed_in_user(): void
    {
        Mail::fake();

        $user = User::factory()->create(['name' => 'Ada']);
        Sanctum::actingAs($user);

        $expires = CarbonImmutable::now()->addMonth();

        $this->mock(AppleTransactionVerifier::class, function ($mock) use ($expires) {
            $mock->shouldReceive('verify')
                ->once()
                ->with('signed.jws.here')
                ->andReturn([
                    'originalTransactionId' => 'apple-txn-1',
                    'transactionId' => 'apple-txn-1-current',
                    'productId' => 'wayoa.monthly',
                    'expiresDate' => $expires->getTimestampMs(),
                    'environment' => 'Sandbox',
                    'bundleId' => 'uk.co.synteric.experience',
                ]);
        });

        $this->postJson('/api/billing/apple/refresh', [
            'signed_transaction' => 'signed.jws.here',
        ])
            ->assertOk()
            ->assertJsonPath('data.can_use', true)
            ->assertJsonPath('data.state', 'active')
            ->assertJsonPath('data.store', 'apple')
            ->assertJsonPath('confirmation_emailed', true);

        $this->assertDatabaseHas('subscriptions', [
            'user_id' => $user->id,
            'store' => 'apple',
            'original_transaction_id' => 'apple-txn-1',
            'state' => SubscriptionState::Active->value,
        ]);

        Mail::assertQueued(SubscriptionConfirmedMail::class, function (SubscriptionConfirmedMail $mail) use ($user) {
            return $mail->hasTo($user->email)
                && $mail->travellerName === 'Ada'
                && $mail->storeLabel === 'App Store';
        });
    }

    public function test_a_second_apple_refresh_of_the_same_period_does_not_email_again(): void
    {
        Mail::fake();

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $expires = CarbonImmutable::now()->addMonth();

        $this->mock(AppleTransactionVerifier::class, function ($mock) use ($expires) {
            $mock->shouldReceive('verify')
                ->twice()
                ->andReturn([
                    'originalTransactionId' => 'apple-txn-once',
                    'transactionId' => 'apple-txn-once-a',
                    'productId' => 'wayoa.monthly',
                    'expiresDate' => $expires->getTimestampMs(),
                    'environment' => 'Sandbox',
                ]);
        });

        $this->postJson('/api/billing/apple/refresh', [
            'signed_transaction' => 'signed.jws.here',
        ])->assertOk()->assertJsonPath('confirmation_emailed', true);

        $this->postJson('/api/billing/apple/refresh', [
            'signed_transaction' => 'signed.jws.here',
        ])->assertOk()->assertJsonPath('confirmation_emailed', false);

        Mail::assertQueued(SubscriptionConfirmedMail::class, 1);
        /* Bookkeeping stays on the subscription, out of the store's log. */
        $this->assertDatabaseMissing('subscription_events', ['type' => 'confirmation_mail']);
    }

    /** A mark with no queued mail behind it would never be retried. */
    public function test_a_confirmation_that_cannot_be_queued_is_tried_again_next_refresh(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $expires = CarbonImmutable::now()->addMonth();

        $this->mock(AppleTransactionVerifier::class, function ($mock) use ($expires) {
            $mock->shouldReceive('verify')->andReturn([
                'originalTransactionId' => 'apple-txn-retry',
                'transactionId' => 'apple-txn-retry-a',
                'productId' => 'wayoa.monthly',
                'expiresDate' => $expires->getTimestampMs(),
                'environment' => 'Sandbox',
            ]);
        });

        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('queue is down'));

        /* The month is claimed either way; a lost receipt is not a failed purchase. */
        $this->postJson('/api/billing/apple/refresh', ['signed_transaction' => 'signed.jws.here'])
            ->assertOk()
            ->assertJsonPath('data.can_use', true)
            ->assertJsonPath('confirmation_emailed', false);

        $this->assertNull(Subscription::query()->firstWhere('original_transaction_id', 'apple-txn-retry')->confirmation_mailed_for);

        /* Back to a working mailer: drop the throwing mock the facade bound. */
        $this->app->forgetInstance('mail.manager');
        Mail::clearResolvedInstance('mail.manager');
        Mail::fake();

        $this->postJson('/api/billing/apple/refresh', ['signed_transaction' => 'signed.jws.here'])
            ->assertOk()
            ->assertJsonPath('confirmation_emailed', true);
    }

    public function test_apple_refresh_returns_409_when_another_live_account_owns_the_transaction(): void
    {
        $owner = User::factory()->create();
        Subscription::query()->create([
            'user_id' => $owner->id,
            'store' => 'apple',
            'product_id' => 'wayoa.monthly',
            'original_transaction_id' => 'apple-txn-shared',
            'state' => SubscriptionState::Active,
            'paid_until' => CarbonImmutable::now()->addDays(5),
            'auto_renew' => true,
            'environment' => 'sandbox',
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->mock(AppleTransactionVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn([
                'originalTransactionId' => 'apple-txn-shared',
                'transactionId' => 'apple-txn-shared-2',
                'productId' => 'wayoa.monthly',
                'expiresDate' => CarbonImmutable::now()->addMonth()->getTimestampMs(),
                'environment' => 'Sandbox',
            ]);
        });

        $this->postJson('/api/billing/apple/refresh', [
            'signed_transaction' => 'signed.jws.here',
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'subscription_in_use');
    }

    /** App Review buys in the sandbox against the production server. */
    public function test_apple_refresh_accepts_a_sandbox_receipt_in_production(): void
    {
        $this->app['env'] = 'production';
        Sanctum::actingAs(User::factory()->create());

        $this->mock(AppleTransactionVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn([
                'originalTransactionId' => 'apple-txn-review',
                'transactionId' => 'apple-txn-review-1',
                'productId' => 'wayoa.monthly',
                'expiresDate' => CarbonImmutable::now()->addMinutes(5)->getTimestampMs(),
                'environment' => 'Sandbox',
            ]);
        });

        $this->postJson('/api/billing/apple/refresh', ['signed_transaction' => 'signed.jws.here'])
            ->assertOk()
            ->assertJsonPath('data.can_use', true);

        $this->assertDatabaseHas('subscriptions', [
            'original_transaction_id' => 'apple-txn-review',
            'environment' => 'sandbox',
        ]);
    }

    public function test_apple_refresh_refuses_sandbox_receipts_when_switched_off(): void
    {
        config(['experience.billing.apple.accept_sandbox' => false]);
        Sanctum::actingAs(User::factory()->create());

        $this->mock(AppleTransactionVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn([
                'originalTransactionId' => 'apple-txn-sandbox',
                'productId' => 'wayoa.monthly',
                'expiresDate' => CarbonImmutable::now()->addMonth()->getTimestampMs(),
                'environment' => 'Sandbox',
            ]);
        });

        $this->postJson('/api/billing/apple/refresh', ['signed_transaction' => 'signed.jws.here'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'sandbox_not_accepted');
    }

    public function test_google_refresh_reads_play_and_opens_the_product(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $expires = CarbonImmutable::now()->addDays(28);

        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) use ($expires) {
            $mock->shouldReceive('read')
                ->once()
                ->with('play-token-1', 'wayoa_monthly')
                ->andReturn([
                    'expiryTimeMillis' => $expires->getTimestampMs(),
                    'productId' => 'wayoa_monthly',
                    'autoRenewing' => true,
                    'subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE',
                ]);
            /* Linked to this account, so the purchase is acknowledged. */
            $mock->shouldReceive('acknowledgeIfOwed')
                ->once()
                ->with('play-token-1', Mockery::type('array'), 'wayoa_monthly')
                ->andReturn(true);
        });

        $this->postJson('/api/billing/google/refresh', [
            'purchase_token' => 'play-token-1',
            'product_id' => 'wayoa_monthly',
        ])
            ->assertOk()
            ->assertJsonPath('data.can_use', true)
            ->assertJsonPath('data.store', 'google');
    }

    public function test_google_refresh_acknowledges_under_the_product_play_reports(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) {
            $mock->shouldReceive('read')->once()->andReturn([
                'expiryTimeMillis' => CarbonImmutable::now()->addDays(28)->getTimestampMs(),
                'productId' => 'wayoa_annual',
                'autoRenewing' => true,
                'subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE',
            ]);
            /* The app sent no product, so the default would be wrong here. */
            $mock->shouldReceive('acknowledgeIfOwed')
                ->once()
                ->with('play-token-annual', Mockery::type('array'), 'wayoa_annual')
                ->andReturn(true);
        });

        $this->postJson('/api/billing/google/refresh', ['purchase_token' => 'play-token-annual'])
            ->assertOk();
    }

    public function test_google_refresh_does_not_acknowledge_a_token_owned_by_another_account(): void
    {
        $owner = User::factory()->create();
        Subscription::query()->create([
            'user_id' => $owner->id,
            'store' => 'google',
            'product_id' => 'wayoa_monthly',
            'original_transaction_id' => 'play-token-owned',
            'state' => SubscriptionState::Active,
            'paid_until' => CarbonImmutable::now()->addDays(7),
            'auto_renew' => true,
            'environment' => 'sandbox',
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) {
            $mock->shouldReceive('read')->once()->andReturn([
                'expiryTimeMillis' => CarbonImmutable::now()->addDays(7)->getTimestampMs(),
                'productId' => 'wayoa_monthly',
                'subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE',
            ]);
            /* Another account owns this purchase, so the claim is refused and
               nothing here is ours to acknowledge. */
            $mock->shouldNotReceive('acknowledgeIfOwed');
        });

        $this->postJson('/api/billing/google/refresh', ['purchase_token' => 'play-token-owned'])
            ->assertStatus(409);
    }

    public function test_google_refresh_fails_closed_when_play_cannot_be_read(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) {
            $mock->shouldReceive('read')->once()->andReturn(null);
            $mock->shouldReceive('lastFailure')->andReturn(GooglePlaySubscriptionReader::FAILURE_TRANSIENT);
        });

        $this->postJson('/api/billing/google/refresh', [
            'purchase_token' => 'unknown-token',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'incomplete_receipt');
    }

    public function test_google_refresh_reports_a_dead_token_as_final(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) {
            $mock->shouldReceive('read')->once()->andReturn(null);
            $mock->shouldReceive('lastFailure')->andReturn(GooglePlaySubscriptionReader::FAILURE_INVALID_TOKEN);
        });

        $this->postJson('/api/billing/google/refresh', ['purchase_token' => 'refunded-token'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_purchase');
    }

    public function test_google_refresh_reports_misconfiguration_as_unavailable(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) {
            $mock->shouldReceive('read')->once()->andReturn(null);
            $mock->shouldReceive('lastFailure')->andReturn(GooglePlaySubscriptionReader::FAILURE_UNCONFIGURED);
        });

        $response = $this->postJson('/api/billing/google/refresh', ['purchase_token' => 'any-token'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'store_unavailable');

        $this->assertStringNotContainsString('charge', (string) $response->json('message'));
    }

    public function test_apple_refresh_refuses_a_refunded_transaction(): void
    {
        $user = User::factory()->create();
        Subscription::query()->create([
            'user_id' => $user->id,
            'store' => 'apple',
            'product_id' => 'wayoa.monthly',
            'original_transaction_id' => 'apple-txn-refunded',
            'state' => SubscriptionState::Revoked,
            'paid_until' => CarbonImmutable::now()->addDays(20),
            'auto_renew' => false,
            'environment' => 'sandbox',
        ]);
        Sanctum::actingAs($user);

        $this->mock(AppleTransactionVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn([
                'originalTransactionId' => 'apple-txn-refunded',
                'transactionId' => 'apple-txn-refunded-1',
                'productId' => 'wayoa.monthly',
                'expiresDate' => CarbonImmutable::now()->addDays(20)->getTimestampMs(),
                'revocationDate' => CarbonImmutable::now()->subDay()->getTimestampMs(),
                'environment' => 'Sandbox',
            ]);
        });

        $this->postJson('/api/billing/apple/refresh', ['signed_transaction' => 'signed.jws.here'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'revoked');

        $this->assertSame(
            SubscriptionState::Revoked,
            Subscription::query()->where('original_transaction_id', 'apple-txn-refunded')->sole()->state,
        );
        $this->getJson('/api/billing/entitlement')->assertJsonPath('data.can_use', false);
    }

    public function test_apple_refresh_refuses_a_lapsed_transaction(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->mock(AppleTransactionVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn([
                'originalTransactionId' => 'apple-txn-old',
                'transactionId' => 'apple-txn-old-1',
                'productId' => 'wayoa.monthly',
                'expiresDate' => CarbonImmutable::now()->subDay()->getTimestampMs(),
                'environment' => 'Sandbox',
            ]);
        });

        $this->postJson('/api/billing/apple/refresh', ['signed_transaction' => 'signed.jws.here'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'expired');

        $this->assertDatabaseMissing('subscriptions', ['original_transaction_id' => 'apple-txn-old']);
    }

    public function test_a_resubscribe_reusing_a_revoked_id_gets_its_own_row(): void
    {
        $previous = User::factory()->create();
        $revoked = Subscription::query()->create([
            'user_id' => $previous->id,
            'store' => 'apple',
            'product_id' => 'wayoa.monthly',
            'original_transaction_id' => 'apple-txn-reused',
            'state' => SubscriptionState::Revoked,
            'paid_until' => CarbonImmutable::now()->subDays(3),
            'auto_renew' => false,
            'environment' => 'sandbox',
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->mock(AppleTransactionVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn([
                'originalTransactionId' => 'apple-txn-reused',
                'transactionId' => 'apple-txn-reused-2',
                'productId' => 'wayoa.monthly',
                'expiresDate' => CarbonImmutable::now()->addMonth()->getTimestampMs(),
                'environment' => 'Sandbox',
            ]);
        });

        $this->postJson('/api/billing/apple/refresh', ['signed_transaction' => 'signed.jws.here'])
            ->assertOk()
            ->assertJsonPath('data.can_use', true);

        $revoked->refresh();
        $this->assertSame($previous->id, $revoked->user_id);
        $this->assertSame(SubscriptionState::Revoked, $revoked->state);
        $this->assertDatabaseHas('subscriptions', [
            'user_id' => $user->id,
            'original_transaction_id' => 'apple-txn-reused',
            'state' => SubscriptionState::Active->value,
        ]);
    }

    public function test_google_refresh_in_grace_does_not_open_the_product(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) {
            $mock->shouldReceive('read')->once()->andReturn([
                'expiryTimeMillis' => CarbonImmutable::now()->addDays(7)->getTimestampMs(),
                'productId' => 'wayoa_monthly',
                'autoRenewing' => true,
                'subscriptionState' => 'SUBSCRIPTION_STATE_IN_GRACE_PERIOD',
            ]);
            /* Linked, so acknowledged; the grace period itself opens nothing. */
            $mock->shouldReceive('acknowledgeIfOwed')->once()->andReturn(false);
        });

        $this->postJson('/api/billing/google/refresh', ['purchase_token' => 'play-token-grace'])
            ->assertOk()
            ->assertJsonPath('data.can_use', false);

        $this->assertNull(
            Subscription::query()->where('original_transaction_id', 'play-token-grace')->sole()->paid_until,
        );
    }

    public function test_google_refresh_keeps_a_cancelled_but_paid_month(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) {
            $mock->shouldReceive('read')->once()->andReturn([
                'expiryTimeMillis' => CarbonImmutable::now()->addDays(10)->getTimestampMs(),
                'productId' => 'wayoa_monthly',
                'subscriptionState' => 'SUBSCRIPTION_STATE_CANCELED',
            ]);
            $mock->shouldReceive('acknowledgeIfOwed')->once()->andReturn(false);
        });

        $this->postJson('/api/billing/google/refresh', ['purchase_token' => 'play-token-cancelled'])
            ->assertOk()
            ->assertJsonPath('data.can_use', true)
            ->assertJsonPath('data.state', SubscriptionState::ActiveUntilPeriodEnd->value)
            ->assertJsonPath('data.auto_renew', false);
    }

    public function test_google_refresh_refuses_an_unpaid_v1_read(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) {
            $mock->shouldReceive('read')->once()->andReturn([
                'expiryTimeMillis' => CarbonImmutable::now()->addDays(7)->getTimestampMs(),
                'productId' => 'wayoa_monthly',
                'paymentState' => 0,
            ]);
        });

        $this->postJson('/api/billing/google/refresh', ['purchase_token' => 'play-token-v1-pending'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'incomplete_receipt');
    }

    public function test_apple_restore_of_a_cancelled_month_does_not_turn_renewal_back_on(): void
    {
        $user = User::factory()->create();
        Subscription::query()->create([
            'user_id' => $user->id,
            'store' => 'apple',
            'product_id' => 'wayoa.monthly',
            'original_transaction_id' => 'apple-txn-cancelled',
            'state' => SubscriptionState::ActiveUntilPeriodEnd,
            'paid_until' => CarbonImmutable::now()->addDays(12),
            'auto_renew' => false,
            'environment' => 'sandbox',
        ]);
        Sanctum::actingAs($user);

        $this->mock(AppleTransactionVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn([
                'originalTransactionId' => 'apple-txn-cancelled',
                'transactionId' => 'apple-txn-cancelled-1',
                'productId' => 'wayoa.monthly',
                'expiresDate' => CarbonImmutable::now()->addDays(12)->getTimestampMs(),
                'environment' => 'Sandbox',
            ]);
        });

        $this->postJson('/api/billing/apple/refresh', ['signed_transaction' => 'signed.jws.here'])
            ->assertOk()
            ->assertJsonPath('data.can_use', true)
            ->assertJsonPath('data.auto_renew', false);
    }

    public function test_google_refresh_refuses_a_v1_free_trial(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) {
            $mock->shouldReceive('read')->once()->andReturn([
                'expiryTimeMillis' => CarbonImmutable::now()->addDays(7)->getTimestampMs(),
                'productId' => 'wayoa_monthly',
                'paymentState' => 2,
            ]);
        });

        $this->postJson('/api/billing/google/refresh', ['purchase_token' => 'play-token-trial'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'incomplete_receipt');

        $this->assertDatabaseMissing('subscriptions', ['original_transaction_id' => 'play-token-trial']);
    }

    public function test_google_refresh_refuses_a_paid_period_that_has_ended(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) {
            $mock->shouldReceive('read')->once()->andReturn([
                'expiryTimeMillis' => CarbonImmutable::now()->subHour()->getTimestampMs(),
                'productId' => 'wayoa_monthly',
                'subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE',
            ]);
        });

        $this->postJson('/api/billing/google/refresh', ['purchase_token' => 'play-token-stale'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'expired');

        $this->assertDatabaseMissing('subscriptions', ['original_transaction_id' => 'play-token-stale']);
    }

    public function test_refresh_requires_a_signed_in_user(): void
    {
        $this->postJson('/api/billing/apple/refresh', [
            'signed_transaction' => 'x',
        ])->assertUnauthorized();
    }

    public function test_google_notification_uses_play_detail_for_paid_until(): void
    {
        config([
            'experience.billing.google.pubsub_audience' => 'https://example.test/push',
            'experience.billing.google.pubsub_service_account' => 'notifier@example.iam.gserviceaccount.com',
        ]);

        $user = User::factory()->create();
        Subscription::query()->create([
            'user_id' => $user->id,
            'store' => 'google',
            'product_id' => 'wayoa_monthly',
            'original_transaction_id' => 'play-token-renew',
            'state' => SubscriptionState::Active,
            'paid_until' => CarbonImmutable::parse('2026-11-01T00:00:00Z'),
            'auto_renew' => true,
            'environment' => 'sandbox',
        ]);

        $newExpiry = CarbonImmutable::parse('2026-12-01T00:00:00Z');

        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) use ($newExpiry) {
            $mock->shouldReceive('read')
                ->once()
                ->with('play-token-renew', 'wayoa_monthly')
                ->andReturn([
                    'expiryTimeMillis' => $newExpiry->getTimestampMs(),
                    'autoRenewing' => true,
                    'productId' => 'wayoa_monthly',
                ]);
            /* A paid renewal is acknowledged as soon as Play reports it. */
            $mock->shouldReceive('acknowledgeIfOwed')
                ->once()
                ->with('play-token-renew', Mockery::type('array'), 'wayoa_monthly')
                ->andReturn(true);
        });

        $this->mock(GooglePubSubVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn(true);
        });

        $payload = [
            'subscriptionNotification' => [
                'notificationType' => 2,
                'purchaseToken' => 'play-token-renew',
                'subscriptionId' => 'wayoa_monthly',
            ],
        ];

        $this->postJson('/api/billing/google/notifications', [
            'message' => [
                'data' => base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)),
            ],
        ])->assertOk()->assertJsonPath('code', 'applied');

        $this->assertTrue(
            Subscription::query()->where('original_transaction_id', 'play-token-renew')->first()
                ->paid_until->equalTo($newExpiry)
        );
    }

    /**
     * @return array<string, array{0: int, 1: array<string, mixed>|null}>
     */
    public static function notificationsThatOweNoAcknowledgement(): array
    {
        return [
            'revoked' => [12, ['subscriptionState' => 'SUBSCRIPTION_STATE_EXPIRED', 'productId' => 'wayoa_monthly']],
            'expired' => [13, ['subscriptionState' => 'SUBSCRIPTION_STATE_EXPIRED', 'productId' => 'wayoa_monthly']],
            'paused' => [10, ['subscriptionState' => 'SUBSCRIPTION_STATE_PAUSED', 'productId' => 'wayoa_monthly']],
            'purchased but Play unreadable' => [4, null],
        ];
    }

    /** @param  array<string, mixed>|null  $detail */
    #[DataProvider('notificationsThatOweNoAcknowledgement')]
    public function test_google_notification_does_not_acknowledge_when_nothing_is_owed(int $type, ?array $detail): void
    {
        $this->mock(GooglePlaySubscriptionReader::class, function ($mock) use ($detail) {
            $mock->shouldReceive('read')->once()->andReturn($detail);
            $mock->shouldNotReceive('acknowledgeIfOwed');
        });

        $this->mock(GooglePubSubVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn(true);
        });

        $payload = [
            'subscriptionNotification' => [
                'notificationType' => $type,
                'purchaseToken' => 'play-token-nothing-owed',
                'subscriptionId' => 'wayoa_monthly',
            ],
        ];

        $this->postJson('/api/billing/google/notifications', [
            'message' => ['data' => base64_encode(json_encode($payload, JSON_THROW_ON_ERROR))],
        ])->assertOk();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
