import { useEffect, useRef } from 'react';
import { Platform } from 'react-native';
import {
  finishTransaction,
  getAvailablePurchases as readStorePurchases,
  initConnection,
} from 'expo-iap';

import { getAuthToken } from '../api/client';
import {
  useEntitlement,
  useRefreshAppleSubscription,
  useRefreshGoogleSubscription,
} from '../api/hooks';
import { APPLE_PRODUCT_ID, GOOGLE_PRODUCT_ID } from '../lib/billing';

/* Each denial is re-read on every foreground; the store is asked at most
   this often so a genuinely lapsed month does not hit StoreKit every time. */
const STORE_SYNC_INTERVAL_MS = 60_000;

/**
 * Hands the store's active subscription to the server when the server says
 * there is none.
 *
 * The server learns about renewals from App Store / Play notifications. When
 * one is late or lost, a traveller who is paying would meet the paywall until
 * they thought to tap Restore. The phone already knows the month is live, so
 * it says so — quietly: anything this cannot claim, Restore on the paywall
 * still explains.
 *
 * Native only, and never ends the store connection: the paywall's useIAP owns
 * that, and closing it here would strand a purchase in progress.
 */
export function StoreEntitlementSync() {
  const { data: entitlement, dataUpdatedAt } = useEntitlement();
  const claimApple = useRefreshAppleSubscription().mutateAsync;
  const claimGoogle = useRefreshGoogleSubscription().mutateAsync;
  const running = useRef(false);
  const lastAttempt = useRef(0);

  useEffect(() => {
    if (!entitlement || entitlement.can_use) return;
    if (running.current || Date.now() - lastAttempt.current < STORE_SYNC_INTERVAL_MS) return;

    running.current = true;
    lastAttempt.current = Date.now();

    const sync = async () => {
      /* The refresh routes bind a receipt to an account; a guest has none. */
      if (!(await getAuthToken())) return;

      await initConnection();
      const purchases = await readStorePurchases();
      const candidates = purchases.filter(
        (purchase) => purchase.productId === APPLE_PRODUCT_ID || purchase.productId === GOOGLE_PRODUCT_ID,
      );

      for (const purchase of candidates) {
        const token = purchase.purchaseToken;
        if (!token) continue;

        try {
          const { entitlement: claimed } =
            Platform.OS === 'ios'
              ? await claimApple(token)
              : await claimGoogle({
                  purchase_token: token,
                  product_id: purchase.productId || GOOGLE_PRODUCT_ID,
                });
          await finishTransaction({ purchase, isConsumable: false }).catch(() => {});
          if (claimed.can_use) return;
        } catch {
          /* Owned by another account, expired, not yet paid: the paywall's
             Restore gives the reason when the traveller asks. */
        }
      }
    };

    sync()
      .catch(() => {
        /* No store on this build (Expo Go) or StoreKit unavailable. */
      })
      .finally(() => {
        running.current = false;
      });
  }, [entitlement, dataUpdatedAt, claimApple, claimGoogle]);

  return null;
}
