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
 * Whether a trip read from the server replaces the cached one. `cachedAfterRead`
 * says the cache was written by another read that finished after this one started.
 *
 * Versions alone cannot order two reads: accepting an older rebuild proposal
 * makes a lower version current again. So a cache older than this read is
 * always replaced (this read is the newer truth), and one written meanwhile
 * is replaced only by a plan that is plainly newer than it.
 */
function shouldAdoptTrip(cached: HasPlan | undefined, fresh: HasPlan, { cachedAfterRead }: { cachedAfterRead: boolean }): boolean {
  if (fresh.itinerary?.is_current === false) return false;
  if (!cached || !cachedAfterRead) return true;

  return shouldAdoptItinerary(cached.itinerary, fresh.itinerary);
}

type HasPlan = { itinerary: Itinerary | null };

/** The plan the app holds after a trip was read, which is not always the one read. */
export type ItineraryAdoption =
  | { kind: 'adopted'; itinerary: Itinerary }
  /** The cache already held a newer plan, or a later edit of the same one. */
  | { kind: 'newer_preserved'; itinerary: Itinerary }
  /** The app holds no plan that is known to be current. */
  | { kind: 'unverified' };

/**
 * Write a trip just read from the server into the cache under `key`, unless
 * the cache holds something newer, and say which plan the app now holds.
 * Whatever is reported about the read must be about that plan (PR99-14).
 *
 * Any read of the trip still on its way is cancelled first. That takes a
 * moment, so `isCurrent` is asked again before anything is written: the cache
 * may belong to another account by then.
 */
export async function adoptReadTrip<T extends HasPlan>(
  client: QueryClient,
  key: QueryKey,
  fresh: T,
  readStartedAt: number,
  isCurrent: () => boolean = () => true,
): Promise<ItineraryAdoption> {
  await client.cancelQueries({ queryKey: key });
  if (!isCurrent()) return { kind: 'unverified' };

  const cachedAt = client.getQueryState(key)?.dataUpdatedAt ?? 0;
  /* Returning undefined writes nothing. Returning the cached trip would stamp
     it as just updated, and the next read would then be compared with that. */
  const written = client.setQueryData<T>(key, (cached) =>
    shouldAdoptTrip(cached, fresh, { cachedAfterRead: cachedAt > readStartedAt }) ? fresh : undefined,
  );
  const itinerary = (written ?? client.getQueryData<T>(key))?.itinerary;
  if (!itinerary || itinerary.is_current === false) return { kind: 'unverified' };

  return { kind: written ? 'adopted' : 'newer_preserved', itinerary };
}
