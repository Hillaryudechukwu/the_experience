<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Models\SubscriptionEvent;
use App\Domains\Billing\Services\GooglePlaySubscriptionReader;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Acknowledges Play purchases that were paid but never acknowledged.
 *
 * Play refunds a subscription nobody has acknowledged within three days. The
 * refresh and notification paths now acknowledge going forward; this sweeps
 * the purchases that were already waiting. It covers every token we have
 * seen, linked or not, because an unlinked purchase is refunded just the same.
 *
 * Acknowledging does not grant access. Claiming still happens on restore.
 */
#[Signature('billing:acknowledge-google {--dry-run : Report what would be acknowledged without calling Play}')]
#[Description('Acknowledge paid Google Play subscriptions before Play refunds them')]
class AcknowledgeGooglePurchases extends Command
{
    public function handle(GooglePlaySubscriptionReader $reader): int
    {
        if (! $reader->isConfigured()) {
            $this->error('Play credentials or package name are not configured; nothing was checked.');

            return self::FAILURE;
        }

        $tokens = $this->knownTokens();
        $acknowledged = 0;
        $skipped = 0;

        foreach ($tokens as $token => $productId) {
            $detail = $reader->read($token, $productId);

            if ($detail === null) {
                $skipped++;

                continue;
            }

            if ($this->option('dry-run')) {
                $acknowledged += $reader->isPaidAndUnacknowledged($detail) ? 1 : 0;

                continue;
            }

            if ($reader->acknowledgeIfOwed($token, $detail, $productId)) {
                $acknowledged++;
            }
        }

        $verb = $this->option('dry-run') ? 'would acknowledge' : 'acknowledged';
        $this->info(sprintf(
            'Checked %d Play tokens: %s %d, skipped %d the store could not read.',
            count($tokens),
            $verb,
            $acknowledged,
            $skipped,
        ));

        return self::SUCCESS;
    }

    /**
     * Every Play token we hold, mapped to the product it was bought under.
     *
     * @return array<string, string|null>
     */
    private function knownTokens(): array
    {
        $tokens = [];

        Subscription::query()
            ->where('store', 'google')
            ->where('state', '!=', 'revoked')
            ->get(['original_transaction_id', 'product_id'])
            ->each(function (Subscription $subscription) use (&$tokens) {
                $tokens[$subscription->original_transaction_id] ??= $subscription->product_id;
            });

        SubscriptionEvent::query()
            ->where('store', 'google')
            ->cursor()
            ->each(function (SubscriptionEvent $event) use (&$tokens) {
                $token = data_get($event->payload, 'subscriptionNotification.purchaseToken');

                if (is_string($token) && $token !== '' && ! array_key_exists($token, $tokens)) {
                    $productId = data_get($event->payload, 'subscriptionNotification.subscriptionId');
                    $tokens[$token] = is_string($productId) ? $productId : null;
                }
            });

        return $tokens;
    }
}
