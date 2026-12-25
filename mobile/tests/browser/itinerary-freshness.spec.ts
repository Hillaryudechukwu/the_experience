import { expect, test } from '@playwright/test';
import { QueryClient } from '@tanstack/react-query';

import type { Itinerary, Trip } from '../../src/api/types';
import { adoptReadTrip, shouldAdoptItinerary } from '../../src/lib/itineraryFreshness';

/*
 * PR99-12, the cache side: once the recovery service has read the trip, what
 * the app keeps. The rules run against a real React Query cache, written the
 * way src/api/generation.ts writes it after a build.
 */

type Shape = Partial<Pick<Itinerary, 'version' | 'edit_revision' | 'is_current'>>;
const plan = (id: string, over: Shape = {}) => ({ id, version: 1, edit_revision: 0, is_current: true, days: [], ...over }) as unknown as Itinerary;
const trip = (itinerary: Itinerary | null) => ({ id: 'trip-1', title: 'T', status: 'draft', journey_id: 'j', itinerary }) as unknown as Trip;
const KEY = ['trip', 'trip-1'];

/** Exactly what generation.ts does with a trip it has just read. */
const adopt = (client: QueryClient, fresh: Trip, readStartedAt: number) => adoptReadTrip(client, KEY, fresh, readStartedAt);

test.describe('PR99-12 the cache only moves forward', () => {
  test('STALE06 a newer plan written while this read travelled is kept', async () => {
    const client = new QueryClient();
    const readStartedAt = Date.now() - 1_000;
    client.setQueryData(KEY, trip(plan('plan-3', { version: 3 })));

    await adopt(client, trip(plan('plan-2', { version: 2 })), readStartedAt);

    expect(client.getQueryData<Trip>(KEY)?.itinerary?.id).toBe('plan-3');
  });

  test('STALE06b a cache older than this read is replaced, even by a lower version (an accepted rebuild proposal)', async () => {
    const client = new QueryClient();
    client.setQueryData(KEY, trip(plan('plan-4', { version: 4 })));
    const readStartedAt = Date.now() + 1;

    await adopt(client, trip(plan('plan-3', { version: 3, edit_revision: 1 })), readStartedAt);

    expect(client.getQueryData<Trip>(KEY)?.itinerary?.id).toBe('plan-3');
  });

  test('STALE06c the same plan with a later edit is kept over an earlier copy of it', async () => {
    const client = new QueryClient();
    const readStartedAt = Date.now() - 1_000;
    client.setQueryData(KEY, trip(plan('plan-1', { edit_revision: 4 })));

    await adopt(client, trip(plan('plan-1', { edit_revision: 3 })), readStartedAt);
    expect(client.getQueryData<Trip>(KEY)?.itinerary?.edit_revision).toBe(4);

    await adopt(client, trip(plan('plan-1', { edit_revision: 5 })), readStartedAt);
    expect(client.getQueryData<Trip>(KEY)?.itinerary?.edit_revision).toBe(5);
  });

  test('STALE09 a trip read still on its way is cancelled, and cannot put an older plan back', async () => {
    const client = new QueryClient();
    client.setQueryData(KEY, trip(plan('plan-1', { version: 1 })));
    let answerOld!: (value: Trip) => void;
    const inFlight = client.fetchQuery({ queryKey: KEY, queryFn: () => new Promise<Trip>((done) => (answerOld = done)), staleTime: 0 });
    await expect.poll(() => client.getQueryState(KEY)?.fetchStatus).toBe('fetching');

    await adopt(client, trip(plan('plan-2', { version: 2 })), Date.now() + 1);
    answerOld(trip(plan('plan-1', { version: 1 })));
    await inFlight.catch(() => {});

    expect(client.getQueryData<Trip>(KEY)?.itinerary?.id).toBe('plan-2');
  });

  test('CURRENT09 a plan marked not current is never written to the cache', async () => {
    const client = new QueryClient();
    client.setQueryData(KEY, trip(plan('plan-2', { version: 2 })));

    await adopt(client, trip(plan('plan-9', { version: 9, is_current: false })), Date.now() + 1);

    expect(client.getQueryData<Trip>(KEY)?.itinerary?.id).toBe('plan-2');
    expect(shouldAdoptItinerary(null, plan('x', { is_current: false }))).toBe(false);
  });

  test('plans without version metadata (an older API) are taken as read', () => {
    const bare = { id: 'b', days: [] } as unknown as Itinerary;
    expect(shouldAdoptItinerary(plan('a', { version: 5 }), bare)).toBe(true);
    expect(shouldAdoptItinerary(null, bare)).toBe(true);
    expect(shouldAdoptItinerary(bare, plan('a'))).toBe(true);
  });
});
