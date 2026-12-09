import { useEffect, useRef, useState } from 'react';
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
import { APPLE_PRODUCT_ID, GOOGLE_PRODUCT_ID, storeSyncHeldFor } from '../lib/billing';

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
 * that, and closing it here would strand a purchase in progress. While the
 * paywall is buying or restoring it holds this sync off, so one receipt is
 * never claimed and finished from both places at once.
 */
export function StoreEntitlementSync() {
  const { data: entitlement, dataUpdatedAt } = useEntitlement();
  const claimApple = useRefreshAppleSubscription().mutateAsync;
  const claimGoogle = useRefreshGoogleSubscription().mutateAsync;
  const running = useRef(false);
  /* When the last signed-in sync finished; 0 until one has. */
  const lastSync = useRef(0);
  /* Bumped by a timer to re-run the effect once a wait is over. */
  const [wake, setWake] = useState(0);

  useEffect(() => {
    if (!entitlement || entitlement.can_use || running.current) return;
    /* This denial was read before the last sync ended (that sync's own claims
       write the entitlement): it has been answered already. */
    if (dataUpdatedAt <= lastSync.current) return;

    const wait = Math.max(
      lastSync.current + STORE_SYNC_INTERVAL_MS - Date.now(),
      storeSyncHeldFor(),
    );
    if (wait > 0) {
      const timer = setTimeout(() => setWake((n) => n + 1), wait);
      return () => clearTimeout(timer);
    }

    running.current = true;
    let signedIn = false;

    const sync = async () => {
      /* The refresh routes bind a receipt to an account; a guest has none.
         Not counted as an attempt, so signing in is synced at once. */
      if (!(await getAuthToken())) return;
      signedIn = true;

      await initConnection();
      const purchases = await readStorePurchases();
      const candidates = purchases.filter(
        (purchase) => purchase.productId === APPLE_PRODUCT_ID || purchase.productId === GOOGLE_PRODUCT_ID,
      );

      for (const purchase of candidates) {
        /* The paywall started buying or restoring while the store was read. */
        if (storeSyncHeldFor() > 0) return;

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
        if (signedIn) lastSync.current = Date.now();
        running.current = false;
      });
  }, [entitlement, dataUpdatedAt, claimApple, claimGoogle, wake]);

  return null;
}
