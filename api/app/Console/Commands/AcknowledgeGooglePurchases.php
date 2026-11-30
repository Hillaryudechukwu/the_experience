<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Models\SubscriptionEvent;
use App\Domains\Billing\Services\GooglePlaySubscriptionReader;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Acknowledges Play purchases that were paid but never acknowledged.
 *
 * Play refunds a subscription nobody has acknowledged within three days. The
 * refresh and notification paths now acknowledge going forward; this sweeps
 * the purchases that were already waiting. It covers every token we have
 * seen, linked or not, because an unlinked purchase is refunded just the same.
 *
 * Acknowledging does not grant access. Claiming still happens on restore.
 *
 * Only a purchase made within the last few days can still owe an
 * acknowledgement; anything older has been acknowledged or refunded. So the
 * scheduled run looks back RECENT_DAYS only, and --all is for a backfill.
 */
#[Signature('billing:acknowledge-google
    {--all : Check every Play token we hold, not only recent purchases}
    {--dry-run : Report what would be acknowledged without calling Play}')]
#[Description('Acknowledge paid Google Play subscriptions before Play refunds them')]
class AcknowledgeGooglePurchases extends Command
{
    /** Play refunds after three days; one more covers clock and queue lag. */
    private const RECENT_DAYS = 4;

    public function handle(GooglePlaySubscriptionReader $reader): int
    {
        /* Not a failure: environments without Play (local, staging) run the
           scheduler too, and an hourly red task there would hide real ones. */
        if (! $reader->isConfigured()) {
            $this->info('Play credentials or package name are not configured; nothing was checked.');

            return self::SUCCESS;
        }

        $since = $this->option('all') ? null : CarbonImmutable::now()->subDays(self::RECENT_DAYS);
        $tokens = $this->knownTokens($since);
        $acknowledged = 0;
        $failed = 0;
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

            if (! $reader->isPaidAndUnacknowledged($detail)) {
                continue;
            }

            if ($reader->acknowledgeIfOwed($token, $detail, $productId)) {
                $acknowledged++;

                continue;
            }

            /* Owed and still not acknowledged: Play refunds it if this keeps
               failing, so say which one (hashed; the token is a credential). */
            $failed++;
            Log::warning('Play purchase still unacknowledged after sweep.', [
                'token_hash' => hash('sha256', $token),
                'product_id' => $productId,
            ]);
        }

        $verb = $this->option('dry-run') ? 'would acknowledge' : 'acknowledged';
        $this->info(sprintf(
            'Checked %d Play tokens: %s %d, failed %d, skipped %d the store could not read.',
            count($tokens),
            $verb,
            $acknowledged,
            $failed,
            $skipped,
        ));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Every Play token we hold, mapped to the product it was bought under.
     * With $since, only purchases first seen from then on.
     *
     * @return array<string, string|null>
     */
    private function knownTokens(?CarbonImmutable $since): array
    {
        $tokens = [];

        Subscription::query()
            ->where('store', 'google')
            ->where('state', '!=', 'revoked')
            ->when($since, fn ($query) => $query->where('created_at', '>=', $since))
            ->get(['original_transaction_id', 'product_id'])
            ->each(function (Subscription $subscription) use (&$tokens) {
                $tokens[$subscription->original_transaction_id] ??= $subscription->product_id;
            });

        SubscriptionEvent::query()
            ->where('store', 'google')
            ->when($since, fn ($query) => $query->where('received_at', '>=', $since))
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
