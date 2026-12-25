import type { QueryClient, QueryKey } from '@tanstack/react-query';

import type { Itinerary } from '../api/types';

/**
 * PR99-12: whether a plan read from the server may replace the one already
 * on screen for the same trip.
 *
 * Every plan of a trip gets the next `version` when it is made, and
 * `edit_revision` rises with every edit to one plan. So between two current
 * plans, the higher version is the newer; for the same plan, the higher (or
 * equal) edit revision. An answer that is older by either measure was
 * overtaken while it travelled, and is not shown.
 *
 * A plan marked not current is never shown as the trip's plan. A plan without
 * version metadata (an older API) is taken as it is: there is nothing to
 * compare, and the trip endpoint only ever returns the current plan.
 */
export function shouldAdoptItinerary(cached: Itinerary | null | undefined, incoming: Itinerary | null | undefined): boolean {
  if (!incoming) return false;
  if (incoming.is_current === false) return false;
  if (!cached) return true;

  if (cached.id === incoming.id) {
    const had = revision(cached);
    const got = revision(incoming);
    return had === null || got === null || got >= had;
  }

  const had = version(cached);
  const got = version(incoming);
  return had === null || got === null || got > had;
}

const version = (plan: Itinerary): number | null => (Number.isFinite(plan.version) ? plan.version : null);
const revision = (plan: Itinerary): number | null => (Number.isFinite(plan.edit_revision) ? (plan.edit_revision as number) : null);

/**
 * The trip to keep after an authoritative read. `cachedAfterRead` says the
 * cache was written by another read that finished after this one started.
 *
 * Versions alone cannot order two reads: accepting an older rebuild proposal
 * makes a lower version current again. So a cache older than this read is
 * always replaced (this read is the newer truth), and one written meanwhile
 * is replaced only by a plan that is plainly newer than it.
 */
export function adoptTrip<T extends { itinerary: Itinerary | null }>(cached: T | undefined, fresh: T, { cachedAfterRead }: { cachedAfterRead: boolean }): T | undefined {
  if (fresh.itinerary?.is_current === false) return cached;
  if (!cached || !cachedAfterRead) return fresh;

  return shouldAdoptItinerary(cached.itinerary, fresh.itinerary) ? fresh : cached;
}

/**
 * Write a trip just read from the server into the cache under `key`: cancel
 * any read of it still on its way, then keep whichever trip `adoptTrip` says.
 */
export async function adoptReadTrip<T extends { itinerary: Itinerary | null }>(
  client: QueryClient,
  key: QueryKey,
  fresh: T,
  readStartedAt: number,
): Promise<void> {
  await client.cancelQueries({ queryKey: key });
  const cachedAt = client.getQueryState(key)?.dataUpdatedAt ?? 0;
  client.setQueryData<T>(key, (cached) => adoptTrip(cached, fresh, { cachedAfterRead: cachedAt > readStartedAt }));
}
