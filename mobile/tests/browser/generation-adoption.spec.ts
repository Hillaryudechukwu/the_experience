import { expect, test } from '@playwright/test';
import { QueryClient } from '@tanstack/react-query';

import type { Itinerary, Trip } from '../../src/api/types';
import { createLock, GenerationOperationStore, type KeyValueStore } from '../../src/lib/generationOperations';
import { GenerationRecoveryService } from '../../src/lib/generationRecovery';
import { adoptReadTrip } from '../../src/lib/itineraryFreshness';

/*
 * PR99-14: a build's outcome must be about the plan the app kept, not the one
 * it had just read. The real recovery service, operation store, freshness
 * rules and React Query cache, joined as src/api/generation.ts joins them.
 * Only the network is scripted: each answer is held until the test lets it go.
 */

const TRIP = 'trip-1';
const KEY = ['trip', TRIP];
const PREFIX = 'experience.generation.v1:';

type Shape = Partial<Pick<Itinerary, 'version' | 'edit_revision' | 'is_current'>>;
const plan = (id: string, over: Shape = {}) => ({ id, version: 1, edit_revision: 0, is_current: true, days: [], ...over }) as unknown as Itinerary;
const tripWith = (itinerary: Itinerary | null) => ({ id: TRIP, title: 'T', status: 'draft', journey_id: 'j', itinerary }) as unknown as Trip;
const DROPPED = () => Object.assign(new Error('HTTP 0'), { status: 0, body: {} });

const A = plan('plan-a', { version: 1 });
const B = plan('plan-b', { version: 2 });
const C = plan('plan-c', { version: 3 });

/* Every look at the clock is a millisecond later than the last, so "written
   after the read started" never depends on how fast the machine is. */
const realNow = Date.now;
test.beforeEach(() => {
  let now = realNow();
  Date.now = () => ++now;
});
test.afterEach(() => {
  Date.now = realNow;
});

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (cause: unknown) => void;
  const promise = new Promise<T>((done, failed) => {
    resolve = done;
    reject = failed;
  });
  return { promise, resolve, reject };
}

class Device implements KeyValueStore {
  readonly data = new Map<string, string>();
  onRemove: (() => void) | null = null;
  async getItem(key: string) {
    return this.data.get(key) ?? null;
  }
  async setItem(key: string, value: string) {
    this.data.set(key, value);
  }
  async removeItem(key: string) {
    this.data.delete(key);
    this.onRemove?.();
  }
  async getAllKeys() {
    return [...this.data.keys()];
  }
  records(scope = 'user:1'): { operationId: string; state: string; itineraryId?: string }[] {
    return JSON.parse(this.data.get(`${PREFIX}${scope}|${TRIP}`) ?? '[]');
  }
}

class App {
  readonly client = new QueryClient();
  readonly device = new Device();
  session = 1;
  scope = 'user:1';
  posts: string[] = [];
  statusCalls = 0;
  /** One entry per trip read the service made, answered by the test. */
  reads: ReturnType<typeof deferred<Trip>>[] = [];
  /** What each build answers, in order; the default is plan A. */
  onPost: (() => Promise<Itinerary>)[] = [];
  statusFault: (() => unknown) | null = null;
  private ids = 0;
  readonly service = new GenerationRecoveryService(
    new GenerationOperationStore(this.device, createLock(undefined), () => `op-${++this.ids}`),
    {
      post: async (_trip, _body, id) => {
        this.posts.push(id);
        return (this.onPost.shift() ?? (async () => A))();
      },
      status: async () => {
        this.statusCalls++;
        if (this.statusFault) throw this.statusFault();
        return { status: 'completed', itinerary_id: A.id };
      },
      trip: () => {
        const read = deferred<Trip>();
        this.reads.push(read);
        return read.promise;
      },
    },
    async (session) => ({ scope: this.scope, isCurrent: () => this.session === session }),
    /* As in src/api/generation.ts. */
    (tripId, { trip, readStartedAt, isCurrent }) => adoptReadTrip(this.client, ['trip', tripId], trip, readStartedAt, isCurrent),
    { wait: async () => {}, retryDelayMs: 0 },
  );

  build(body: Record<string, unknown> = {}) {
    return this.service.build(this.session, { tripId: TRIP, journeyRevision: 'rev-1', body });
  }
  reconcile() {
    return this.service.reconcile(this.session, TRIP);
  }
  /** Any other update of the trip's cache: a refetch, another screen, an edit. */
  cache(itinerary: Itinerary) {
    this.client.setQueryData(KEY, tripWith(itinerary));
  }
  cached() {
    return this.client.getQueryData<Trip>(KEY)?.itinerary ?? null;
  }
  /** What the app does on a change of account: a new session and an empty cache. */
  signInAsSomeoneElse() {
    this.session++;
    this.scope = 'user:2';
    this.client.clear();
  }
  async readNumber(n: number) {
    await expect.poll(() => this.reads.length).toBe(n);
    return this.reads[n - 1];
  }
}

/** A build that published plan A, whose answer and status checks were lost. */
async function interrupted(): Promise<App> {
  const app = new App();
  const lost = async () => {
    throw DROPPED();
  };
  app.onPost = [lost, lost, lost];
  app.statusFault = DROPPED;
  expect(await app.build()).toMatchObject({ kind: 'recovery_pending', reason: 'unreachable' });
  app.statusFault = null;
  app.statusCalls = 0;
  app.posts = [];
  return app;
}

test.describe('PR99-14 ADOPT: the outcome is about the plan the app kept', () => {
  test('ADOPT01 a newer plan reached the cache while the confirming read travelled: superseded, never completed', async () => {
    const app = new App();
    const building = app.build();
    const read = await app.readNumber(1);
    app.cache(B);
    read.resolve(tripWith(A));

    const outcome = await building;

    expect(app.cached()?.id).toBe(B.id);
    expect(outcome).toEqual({ kind: 'superseded', operationItineraryId: A.id, currentItineraryId: B.id });
    expect(app.device.records()).toEqual([]);
    expect([app.posts.length, app.statusCalls, app.reads.length]).toEqual([1, 0, 1]);
  });

  test('ADOPT02/15 an ordinary build: completed with the kept plan, one send, one read, no status check', async () => {
    const app = new App();
    const building = app.build();
    (await app.readNumber(1)).resolve(tripWith(A));

    expect(await building).toEqual({ kind: 'completed', itinerary: A });
    expect(app.cached()).toEqual(A);
    expect(app.device.data.size).toBe(0);
    expect([app.posts.length, app.statusCalls, app.reads.length]).toEqual([1, 0, 1]);
  });

  test('ADOPT03 an interrupted build: recovered with the kept plan, nothing sent again', async () => {
    const app = await interrupted();
    const checking = app.reconcile();
    (await app.readNumber(1)).resolve(tripWith(A));

    expect(await checking).toEqual({ kind: 'recovered', itinerary: A });
    expect(app.cached()).toEqual(A);
    expect(app.device.data.size).toBe(0);
    expect([app.posts.length, app.statusCalls, app.reads.length]).toEqual([0, 1, 1]);
  });

  test('ADOPT04 an interrupted build checked while a newer plan reaches the cache: superseded, never recovered', async () => {
    const app = await interrupted();
    const checking = app.reconcile();
    const read = await app.readNumber(1);
    app.cache(B);
    read.resolve(tripWith(A));

    expect(await checking).toEqual({ kind: 'superseded', operationItineraryId: A.id, currentItineraryId: B.id });
    expect(app.cached()?.id).toBe(B.id);
    expect(app.device.records()).toEqual([]);
    expect([app.posts.length, app.statusCalls, app.reads.length]).toEqual([0, 1, 1]);
  });

  test('ADOPT05 replaced twice: the read says B, the cache already holds C: superseded by C', async () => {
    const app = new App();
    const building = app.build();
    const read = await app.readNumber(1);
    app.cache(C);
    read.resolve(tripWith(B));

    expect(await building).toEqual({ kind: 'superseded', operationItineraryId: A.id, currentItineraryId: C.id });
    expect(app.cached()?.id).toBe(C.id);
  });

  test('ADOPT06 the same plan was edited meanwhile: the edit is kept and is what the outcome carries', async () => {
    const app = new App();
    const building = app.build();
    const read = await app.readNumber(1);
    app.cache(plan(A.id, { edit_revision: 2 }));
    read.resolve(tripWith(plan(A.id, { edit_revision: 1 })));

    expect(await building).toMatchObject({ kind: 'completed', itinerary: { id: A.id, edit_revision: 2 } });
    expect(app.cached()?.edit_revision).toBe(2);
    expect(app.device.records()).toEqual([]);
  });

  test('ADOPT07 a read whose plan is marked not current: nothing kept, nothing settled', async () => {
    const app = new App();
    const building = app.build();
    (await app.readNumber(1)).resolve(tripWith(plan(A.id, { is_current: false })));

    expect(await building).toEqual({ kind: 'recovery_pending', operationId: 'op-1', reason: 'not_retrieved' });
    expect(app.cached()).toBeNull();
    expect(app.device.records()).toEqual([expect.objectContaining({ operationId: 'op-1', itineraryId: A.id })]);
  });

  test('ADOPT08/18 the kept plan cannot be confirmed: pending with its id, and a later check settles it without a build', async () => {
    const app = new App();
    const building = app.build();
    const read = await app.readNumber(1);
    app.cache(plan('plan-odd', { version: 9, is_current: false }));
    read.resolve(tripWith(A));

    expect(await building).toEqual({ kind: 'recovery_pending', operationId: 'op-1', reason: 'not_retrieved' });
    expect(app.device.records()).toEqual([
      expect.objectContaining({ operationId: 'op-1', state: 'completed_pending_reconciliation', itineraryId: A.id }),
    ]);

    const checking = app.reconcile();
    (await app.readNumber(2)).resolve(tripWith(A));
    expect(await checking).toEqual({ kind: 'recovered', itinerary: A });
    expect(app.cached()?.id).toBe(A.id);
    expect(app.device.data.size).toBe(0);
    expect([app.posts.length, app.statusCalls]).toEqual([1, 0]);
  });

  test('ADOPT09 the cache write fails: still known to be finished, checked again by reading only', async () => {
    const app = new App();
    const write = app.client.setQueryData.bind(app.client);
    app.cache(plan('plan-before', { version: 1 }));
    app.client.setQueryData = () => {
      throw new Error('cache unavailable');
    };
    const building = app.build();
    (await app.readNumber(1)).resolve(tripWith(B));

    expect(await building).toEqual({ kind: 'recovery_pending', operationId: 'op-1', reason: 'not_retrieved' });
    expect(app.cached()?.id).toBe('plan-before');
    expect(app.device.records()).toEqual([
      expect.objectContaining({ operationId: 'op-1', state: 'completed_pending_reconciliation', itineraryId: A.id }),
    ]);

    app.client.setQueryData = write;
    const checking = app.reconcile();
    (await app.readNumber(2)).resolve(tripWith(plan(A.id, { version: 2 })));
    expect(await checking).toMatchObject({ kind: 'recovered', itinerary: { id: A.id } });
    expect([app.posts.length, app.statusCalls]).toEqual([1, 0]);
  });

  test('ADOPT10 the account changes while an older read is being cancelled: nothing reaches the new account', async () => {
    const app = new App();
    const cancel = app.client.cancelQueries.bind(app.client);
    app.client.cancelQueries = async (filters) => {
      await cancel(filters);
      app.signInAsSomeoneElse();
    };
    const building = app.build();
    (await app.readNumber(1)).resolve(tripWith(A));

    expect(await building).toEqual({ kind: 'account_changed' });
    expect(app.cached()).toBeNull();
    expect(app.device.records('user:1')).toHaveLength(1);
    expect(app.device.records('user:2')).toEqual([]);
  });

  test('ADOPT11 the account changes while the record is being settled: the plan is not reported to the new account', async () => {
    const app = new App();
    const other = JSON.stringify([{ marker: 'someone else’s record' }]);
    app.device.data.set(`${PREFIX}user:2|${TRIP}`, other);
    app.device.onRemove = () => app.signInAsSomeoneElse();
    const building = app.build();
    (await app.readNumber(1)).resolve(tripWith(A));

    expect(await building).toEqual({ kind: 'account_changed' });
    expect(app.cached()).toBeNull();
    expect(app.device.data.get(`${PREFIX}user:2|${TRIP}`)).toBe(other);
  });

  test('ADOPT12 an older build found superseded leaves a newer one, still open, untouched', async () => {
    const app = new App();
    const older = app.build({ day_start: '09:00' });
    const read = await app.readNumber(1);
    const running = deferred<Itinerary>();
    app.onPost = [() => running.promise];
    const newer = app.build({ day_start: '10:00' });
    await expect.poll(() => app.device.records()[0]).toMatchObject({ operationId: 'op-2', state: 'submitted' });
    const pending = app.device.records()[0];

    app.cache(B);
    read.resolve(tripWith(A));
    expect(await older).toEqual({ kind: 'superseded', operationItineraryId: A.id, currentItineraryId: B.id });
    expect(app.device.records()).toEqual([pending]);

    running.resolve(C);
    (await app.readNumber(2)).resolve(tripWith(C));
    expect(await newer).toMatchObject({ kind: 'completed', itinerary: { id: C.id } });
    expect(app.device.data.size).toBe(0);
    expect(app.posts).toEqual(['op-1', 'op-2']);
  });

  test('ADOPT13 a read newer than the cache that restores a lower version is kept and reported', async () => {
    const app = new App();
    app.cache(C);
    const building = app.build();
    (await app.readNumber(1)).resolve(tripWith(A));

    expect(await building).toEqual({ kind: 'completed', itinerary: A });
    expect(app.cached()?.id).toBe(A.id);
  });

  test('ADOPT14 plans without version metadata (an older API) still complete, whatever the cache holds', async () => {
    const app = new App();
    const bare = { id: A.id, days: [] } as unknown as Itinerary;
    app.onPost = [async () => bare];
    const building = app.build();
    const read = await app.readNumber(1);
    app.cache(B);
    read.resolve(tripWith(bare));

    expect(await building).toEqual({ kind: 'completed', itinerary: bare });
    expect(app.cached()?.id).toBe(A.id);
  });

  test('ADOPT16 a refused read does not make the cache look newer or fresher than it is', async () => {
    const app = new App();
    const slowReadAt = Date.now();
    app.cache(B);
    await app.client.invalidateQueries({ queryKey: KEY });
    const written = app.client.getQueryState(KEY)!.dataUpdatedAt;
    /* This read starts after B was written, so it may restore a lower version. */
    const laterReadAt = Date.now();

    await adoptReadTrip(app.client, KEY, tripWith(A), slowReadAt);
    expect(app.cached()?.id).toBe(B.id);
    expect(app.client.getQueryState(KEY)).toMatchObject({ dataUpdatedAt: written, isInvalidated: true });

    await adoptReadTrip(app.client, KEY, tripWith(A), laterReadAt);
    expect(app.cached()?.id).toBe(A.id);
  });
});
