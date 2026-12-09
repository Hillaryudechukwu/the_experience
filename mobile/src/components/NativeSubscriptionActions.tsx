import React, { useCallback, useEffect, useState } from 'react';
import { Platform } from 'react-native';
import {
  ErrorCode,
  getAvailablePurchases as readStorePurchases,
  useIAP,
  type ProductSubscription,
  type Purchase,
} from 'expo-iap';

import { ApiError } from '../api/client';
import { useRefreshAppleSubscription, useRefreshGoogleSubscription } from '../api/hooks';
import { Button } from './primitives';
import { showAlert } from '../lib/alert';
import {
  APPLE_PRODUCT_ID,
  GOOGLE_PRODUCT_ID,
  holdStoreSync,
  releaseStoreSync,
  storeProductId,
} from '../lib/billing';

type Props = {
  priceLabel: string;
  pending: boolean;
  isRefetching: boolean;
  /** `confirmationEmailed`: whether the API queued a receipt for this month. */
  onEntitled: (confirmationEmailed: boolean) => void;
  /** The store's localized price, once products load. */
  onStorePrice?: (label: string) => void;
};

/**
 * StoreKit / Play purchase + restore (Subscription JEM §11 P4).
 *
 * The phone starts the purchase; Laravel decides access after refresh.
 * Web must not mount this — there is no merchant of record in the browser.
 */
export function NativeSubscriptionActions({ priceLabel, pending, isRefetching, onEntitled, onStorePrice }: Props) {
  const refreshApple = useRefreshAppleSubscription();
  const refreshGoogle = useRefreshGoogleSubscription();
  const [busy, setBusy] = useState(false);
  const productId = storeProductId();

  /**
   * `claimed` means Laravel accepted and recorded the receipt, even if the
   * month is not open yet (grace, pending). The store transaction is
   * finished on either `claimed` or `entitled` — Play refunds a purchase
   * nobody acknowledges within three days, and StoreKit replays an
   * unfinished one on every launch. Only a refusal leaves it open to retry.
   */
  const verifyOnServer = useCallback(
    async (purchase: Purchase): Promise<'entitled' | 'claimed' | 'refused'> => {
      const token = purchase.purchaseToken;
      if (!token) {
        showAlert('Purchase incomplete', 'The store did not return a receipt to verify.');
        return 'refused';
      }

      try {
        const { entitlement, confirmationEmailed } =
          Platform.OS === 'ios'
            ? await refreshApple.mutateAsync(token)
            : await refreshGoogle.mutateAsync({
                purchase_token: token,
                product_id: purchase.productId || GOOGLE_PRODUCT_ID,
              });
        if (entitlement.can_use) {
          onEntitled(confirmationEmailed);
          return 'entitled';
        }
        showAlert('Still confirming', 'The charge is recorded; open the app again in a moment.');
        return 'claimed';
      } catch (error) {
        if (error instanceof ApiError && error.status === 409) {
          showAlert(
            'Already linked',
            'This subscription belongs to another WAYOA account. Sign in there, or use a different store account.',
          );
          return 'refused';
        }
        /* 422 incomplete_receipt from Play: our server could not read the
           period yet (Play lag or a pending payment). Keep the store purchase
           open so Restore can retry without sounding like an account mismatch.
           Other 422 codes (expired, revoked, invalid_purchase, Apple's codes)
           are final and fall through to the generic alert with the server's
           message. */
        if (
          Platform.OS === 'android'
          && error instanceof ApiError
          && error.status === 422
          && (error.body as { code?: unknown } | null)?.code === 'incomplete_receipt'
        ) {
          showAlert(
            'Still confirming with Play',
            error.message || 'Play has not confirmed this purchase yet; tap Restore a subscription in a moment.',
          );
          return 'refused';
        }
        showAlert(
          'Could not confirm',
          error instanceof Error ? error.message : 'The store charge could not be verified yet.',
        );
        return 'refused';
      }
    },
    [onEntitled, refreshApple, refreshGoogle],
  );

  const { connected, subscriptions, fetchProducts, requestPurchase, finishTransaction } = useIAP({
    onPurchaseSuccess: async (purchase) => {
      setBusy(true);
      try {
        if ((await verifyOnServer(purchase)) !== 'refused') {
          await finishTransaction({ purchase, isConsumable: false });
        }
      } finally {
        releaseStoreSync();
        setBusy(false);
      }
    },
    onPurchaseError: (error) => {
      releaseStoreSync();
      setBusy(false);
      if (error.code === ErrorCode.UserCancelled) return;
      showAlert('Purchase failed', error.message || 'The store could not complete the purchase.');
    },
  });

  useEffect(() => {
    if (!connected) return;
    fetchProducts({
      skus: Platform.OS === 'ios' ? [APPLE_PRODUCT_ID] : [GOOGLE_PRODUCT_ID],
      type: 'subs',
    }).catch(() => {
      /* Surface on Subscribe tap if products never arrive. */
    });
  }, [connected, fetchProducts]);

  const subscription = subscriptions.find((item) => item.id === productId);
  const storePrice = subscription?.displayPrice || null;

  useEffect(() => {
    if (storePrice) onStorePrice?.(storePrice);
  }, [storePrice, onStorePrice]);

  const subscribe = async () => {
    if (!connected) {
      showAlert(
        'Store not ready',
        'In-app purchase needs a development or store build with Play Billing / StoreKit. Expo Go cannot complete a purchase.',
      );
      return;
    }

    if (!subscription) {
      showAlert(
        'Product unavailable',
        `The store has not returned ${productId} yet. Confirm the product exists in App Store Connect or Play Console.`,
      );
      return;
    }

    setBusy(true);
    /* Released by onPurchaseSuccess / onPurchaseError, which arrive after
       requestPurchase resolves; the catch below covers a purchase that never
       started. */
    holdStoreSync();
    try {
      if (Platform.OS === 'android') {
        const offers = androidOffers(subscription);
        if (offers.length === 0) {
          releaseStoreSync();
          showAlert('Product unavailable', 'Play did not return a subscription offer for this plan.');
          return;
        }
        await requestPurchase({
          request: {
            google: {
              skus: [GOOGLE_PRODUCT_ID],
              subscriptionOffers: offers,
            },
          },
          type: 'subs',
        });
      } else {
        await requestPurchase({
          request: {
            apple: { sku: APPLE_PRODUCT_ID },
          },
          type: 'subs',
        });
      }
    } catch (error) {
      releaseStoreSync();
      showAlert('Purchase failed', error instanceof Error ? error.message : 'Could not start the purchase.');
    } finally {
      setBusy(false);
    }
  };

  const restore = async () => {
    if (!connected) {
      showAlert('Store not ready', 'Restore needs a store build with an active Play or App Store account.');
      return;
    }

    setBusy(true);
    holdStoreSync();
    try {
      const purchases = await readStorePurchases();
      const candidates = purchases.filter(
        (purchase) =>
          purchase.productId === productId
          || purchase.productId === APPLE_PRODUCT_ID
          || purchase.productId === GOOGLE_PRODUCT_ID,
      );

      if (candidates.length === 0) {
        showAlert('Nothing to restore', 'No active WAYOA subscription was found on this store account.');
        return;
      }

      let linked = false;
      let sawRefusal = false;
      for (const purchase of candidates) {
        const result = await verifyOnServer(purchase);
        if (result === 'refused') {
          sawRefusal = true;
          continue;
        }
        await finishTransaction({ purchase, isConsumable: false });
        linked = true;
        if (result === 'entitled') break;
      }

      /* verifyOnServer already explained a refusal (409 / 422 / network).
         Only show the generic mismatch copy when nothing was even attempted. */
      if (!linked && !sawRefusal) {
        showAlert('Could not restore', 'A store purchase was found but could not be linked to this account.');
      }
    } catch (error) {
      showAlert('Could not restore', error instanceof Error ? error.message : 'Restore failed.');
    } finally {
      releaseStoreSync();
      setBusy(false);
    }
  };

  const disabled = pending || busy || isRefetching;

  return (
    <>
      <Button
        label={pending || busy ? 'Waiting for the store…' : `Subscribe — ${storePrice ?? priceLabel} a month`}
        size="large"
        disabled={disabled}
        onPress={subscribe}
        haptic="medium"
      />
      <Button
        label={busy || isRefetching ? 'Checking…' : 'Restore a subscription'}
        tone="secondary"
        disabled={disabled}
        onPress={restore}
      />
    </>
  );
}

function androidOffers(subscription: ProductSubscription): { sku: string; offerToken: string }[] {
  const offers = 'subscriptionOffers' in subscription ? subscription.subscriptionOffers : null;
  if (!Array.isArray(offers)) return [];

  return offers
    .map((offer) => {
      const token = offer?.offerTokenAndroid;
      if (typeof token !== 'string' || token === '') return null;
      return { sku: GOOGLE_PRODUCT_ID, offerToken: token };
    })
    .filter((offer): offer is { sku: string; offerToken: string } => offer !== null);
}
