<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Billing\Exceptions\SubscriptionInUseException;
use App\Domains\Billing\Services\AppleTransactionVerifier;
use App\Domains\Billing\Services\EntitlementService;
use App\Domains\Billing\Services\GooglePlaySubscriptionReader;
use App\Domains\Billing\Services\SubscriptionConfirmationNotifier;
use App\Domains\Billing\Services\SubscriptionWriter;
use App\Domains\Billing\StoreNotification;
use App\Domains\Billing\SubscriptionState;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

use function Illuminate\Support\defer;

class BillingController extends ApiController
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly SubscriptionWriter $writer,
        private readonly SubscriptionConfirmationNotifier $confirmations,
        private readonly AppleTransactionVerifier $appleTransactions,
        private readonly GooglePlaySubscriptionReader $playSubscriptions,
    ) {}

    /**
     * What the paywall reads (Subscription JEM §11 P1).
     *
     * Deliberately outside the product gate. A traveller with no paid month
     * has to be able to ask whether they have one — gating this behind having
     * one is a locked door with the key inside.
     */
    public function entitlement(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->entitlements->present($this->actor($request))]);
    }

    /**
     * Device posts a verified StoreKit 2 transaction after purchase or restore
     * (Subscription JEM §11 P3 / P4).
     */
    public function refreshApple(Request $request): JsonResponse
    {
        $userId = $this->requireSignedInUserId($request);

        $validated = $request->validate([
            'signed_transaction' => ['required', 'string'],
        ]);

        $claims = $this->appleTransactions->verify($validated['signed_transaction']);

        if ($claims === null) {
            return response()->json(['code' => 'unverified'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $expiresMs = $claims['expiresDate'] ?? null;

        if ($expiresMs === null) {
            return response()->json(['code' => 'incomplete_receipt'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        /* A refunded transaction still carries a valid signature. It is
           not a month, and posting it again must not undo the refund. */
        if (isset($claims['revocationDate'])) {
            return response()->json(['code' => 'revoked'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $paidUntil = CarbonImmutable::createFromTimestampMs((int) $expiresMs);

        /* A lapsed transaction says nothing about now. Applying it would
           mark a row Active (or overwrite a renewal's state) for a period
           that has ended. */
        if (! $paidUntil->isFuture()) {
            return response()->json(['code' => 'expired'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $environment = strtolower((string) ($claims['environment'] ?? 'Production')) === 'sandbox'
            ? 'sandbox'
            : 'production';

        if ($environment === 'sandbox' && ! config('experience.billing.apple.accept_sandbox')) {
            Log::warning('Apple sandbox receipt refused in production.');

            return response()->json(['code' => 'sandbox_not_accepted'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $notification = new StoreNotification(
            store: 'apple',
            originalTransactionId: (string) $claims['originalTransactionId'],
            state: SubscriptionState::Active,
            productId: isset($claims['productId']) ? (string) $claims['productId'] : null,
            paidUntil: $paidUntil,
            /* A transaction says nothing about renewal; that lives in signed
               renewal info, which only App Store notifications bring here.
               Left unset, a restore of a cancelled month cannot switch
               renewal back on. */
            autoRenew: null,
            environment: $environment,
            notificationId: isset($claims['transactionId'])
                ? 'refresh:apple:'.(string) $claims['transactionId']
                : null,
            type: 'refresh',
            payload: ['source' => 'refresh', 'transaction' => $claims],
        );

        return $this->claimAndPresent($request, $userId, $notification);
    }

    /**
     * Device posts a Play purchase token after purchase or restore.
     */
    public function refreshGoogle(Request $request): JsonResponse
    {
        $userId = $this->requireSignedInUserId($request);

        $validated = $request->validate([
            'purchase_token' => ['required', 'string'],
            'product_id' => ['sometimes', 'nullable', 'string'],
        ]);

        $productId = $validated['product_id']
            ?? (string) config('experience.billing.products.google');

        $detail = $this->playSubscriptions->read(
            $validated['purchase_token'],
            is_string($productId) ? $productId : null,
        );

        if ($detail === null) {
            return $this->googleReadFailure($this->playSubscriptions->lastFailure());
        }

        if (! isset($detail['expiryTimeMillis'])) {
            return response()->json([
                'code' => 'incomplete_receipt',
                'message' => 'Play has not finished confirming this purchase yet. Try Restore again in a moment.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $period = $this->googlePeriod($detail);

        /* Pending payment or a free trial: nothing paid to open a month on.
           Pending payments settle, so a later Restore can still succeed. */
        if ($period === null) {
            return response()->json([
                'code' => 'incomplete_receipt',
                'message' => 'Play has not marked this purchase as paid yet. Try Restore again once the payment clears.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        [$state, $paid] = $period;
        $expiry = CarbonImmutable::createFromTimestampMs((int) $detail['expiryTimeMillis']);

        /* Same rule as Apple: a paid period that has already ended is a
           stale read, not a month, and must not leave a row claiming one. */
        if ($paid && ! $expiry->isFuture()) {
            return response()->json(['code' => 'expired'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $environment = app()->environment('production') ? 'production' : 'sandbox';

        $notification = new StoreNotification(
            store: 'google',
            originalTransactionId: $validated['purchase_token'],
            state: $state,
            productId: isset($detail['productId']) ? (string) $detail['productId'] : $productId,
            paidUntil: $paid ? $expiry : null,
            autoRenew: isset($detail['autoRenewing']) ? (bool) $detail['autoRenewing'] : $state === SubscriptionState::Active,
            pauseResumesAt: isset($detail['autoResumeTimeMillis'])
                ? CarbonImmutable::createFromTimestampMs((int) $detail['autoResumeTimeMillis'])
                : null,
            environment: $environment,
            notificationId: 'refresh:google:'.hash('sha256', $validated['purchase_token'].':'.(string) $detail['expiryTimeMillis']),
            type: 'refresh',
            payload: ['source' => 'refresh', 'detail' => $detail],
        );

        $response = $this->claimAndPresent($request, $userId, $notification);

        /* Only once the purchase is linked here. A refused claim (another
           account owns it) is not ours to acknowledge. */
        if ($response->isSuccessful()) {
            /* Play's own product for the token, not the one the app sent:
               the acknowledge URL must name what was actually bought.
               Deferred past the response: access is already granted, so
               Restore shouldn't wait on Play. A failure is retried by the
               hourly billing:acknowledge-google sweep. */
            $playSubscriptions = $this->playSubscriptions;
            $token = $validated['purchase_token'];
            $ackProductId = isset($detail['productId']) ? (string) $detail['productId'] : $productId;
            defer(fn () => $playSubscriptions->acknowledgeIfOwed($token, $detail, $ackProductId));
        }

        return $response;
    }

    /**
     * Only a transient Play failure is worth retrying, so only that one
     * gets the "try again" copy. A dead token or our own misconfiguration
     * must not tell the user their charge is still being confirmed.
     */
    private function googleReadFailure(?string $failure): JsonResponse
    {
        return match ($failure) {
            GooglePlaySubscriptionReader::FAILURE_INVALID_TOKEN => response()->json([
                'code' => 'invalid_purchase',
                'message' => 'Play no longer recognises this purchase. It may have been refunded or cancelled.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY),
            GooglePlaySubscriptionReader::FAILURE_UNCONFIGURED => response()->json([
                'code' => 'store_unavailable',
                'message' => 'We cannot confirm Play purchases right now. Please contact support if this continues.',
            ], Response::HTTP_SERVICE_UNAVAILABLE),
            default => response()->json([
                'code' => 'incomplete_receipt',
                'message' => 'Play could not confirm this purchase yet. Try Restore again in a moment.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY),
        };
    }

    /**
     * Play's own state for the token, in the terms GoogleNotificationMapper
     * uses for the same events: only a charge that went through moves
     * `paid_until`. In grace or on hold Play keeps serving an expiry nobody
     * paid for, so that expiry is not a month.
     *
     * @param  array<string, mixed>  $detail
     * @return array{0: SubscriptionState, 1: bool}|null State and whether the expiry was paid for; null to refuse.
     */
    private function googlePeriod(array $detail): ?array
    {
        if (isset($detail['subscriptionState'])) {
            return match ($detail['subscriptionState']) {
                'SUBSCRIPTION_STATE_ACTIVE' => [SubscriptionState::Active, true],
                /* Cancelled but paid to the end: the month keeps working. */
                'SUBSCRIPTION_STATE_CANCELED' => [SubscriptionState::ActiveUntilPeriodEnd, true],
                'SUBSCRIPTION_STATE_IN_GRACE_PERIOD' => [SubscriptionState::ActiveUntilPeriodEnd, false],
                'SUBSCRIPTION_STATE_ON_HOLD', 'SUBSCRIPTION_STATE_EXPIRED' => [SubscriptionState::Expired, false],
                'SUBSCRIPTION_STATE_PAUSED' => [SubscriptionState::Paused, false],
                'SUBSCRIPTION_STATE_PENDING' => [SubscriptionState::Pending, false],
                default => null,
            };
        }

        /* v1 fallback has no state, only whether the period was paid. Only
           1 (payment received) is a month: there is no free trial, so 2 is
           refused alongside 0 pending and 3 deferred. */
        return ($detail['paymentState'] ?? null) === 1
            ? [SubscriptionState::Active, true]
            : null;
    }

    private function claimAndPresent(Request $request, int $userId, StoreNotification $notification): JsonResponse
    {
        try {
            $subscription = $this->writer->claim($userId, $notification);
        } catch (SubscriptionInUseException) {
            return response()->json([
                'code' => 'subscription_in_use',
                'message' => 'This subscription is already linked to another account.',
            ], Response::HTTP_CONFLICT);
        }

        $emailed = $this->confirmations->notifyIfNewlyEntitled($subscription);

        Log::info('Billing refresh applied.', [
            'store' => $notification->store,
            'user_id' => $userId,
            'result' => 'applied',
        ]);

        return response()->json([
            'data' => $this->entitlements->present($this->actor($request)),
            /* So the app only says a receipt is coming when one is. */
            'confirmation_emailed' => $emailed,
        ]);
    }

    private function requireSignedInUserId(Request $request): int
    {
        $userId = $this->actor($request)->userId;

        if ($userId === null) {
            abort(Response::HTTP_UNAUTHORIZED, 'Sign in before refreshing a subscription.');
        }

        return $userId;
    }
}
