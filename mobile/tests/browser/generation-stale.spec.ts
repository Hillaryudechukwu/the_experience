import { expect, test } from '@playwright/test';

import type { Itinerary, Trip } from '../../src/api/types';
import { createLock, GenerationOperationStore, type KeyValueStore } from '../../src/lib/generationOperations';
import { GenerationRecoveryService, type Reconciliation } from '../../src/lib/generationRecovery';

/*
 * PR99-12 (STALE) and PR99-13 (CURRENT): the real recovery service and the
 * real operation store, against an in-memory server that publishes plans the
 * way the API does (one current plan per trip, a rising version, one plan per
 * operation id).
 *
 * PR99-12 is not a lost answer (that is RECON09/E2E05): the build's answer
 * arrives intact, but late, after another device has published. PR99-13 is a
 * read-back that names the operation's plan but says it is not current.
 *
 * What the service hands to the app to show is recorded in `adopted`. The
 * cache rules that decide what the app then keeps are in
 * itinerary-freshness.spec.ts.
 */

const TRIP = 'trip-1';
const TRIP_TWO = 'trip-2';
const PREFIX = 'experience.generation.v1:';

class Device implements KeyValueStore {
  readonly data = new Map<string, string>();
  async getItem(key: string) {
    return this.data.get(key) ?? null;
  }
  async setItem(key: string, value: string) {
    this.data.set(key, value);
  }
  async removeItem(key: string) {
    this.data.delete(key);
  }
  async getAllKeys() {
    return [...this.data.keys()];
  }
  records(scope = 'user:1', trip = TRIP): { operationId: string; state: string; itineraryId?: string }[] {
    return JSON.parse(this.data.get(`${PREFIX}${scope}|${trip}`) ?? '[]');
  }
}

type PlanShape = Partial<Pick<Itinerary, 'version' | 'edit_revision' | 'is_current'>>;
const plan = (id: string, over: PlanShape = {}) =>
  ({ id, version: 1, edit_revision: 0, is_current: true, days: [], ...over }) as unknown as Itinerary;
const tripWith = (id: string, itinerary: unknown) => ({ id, title: 'T', status: 'draft', journey_id: 'j', itinerary }) as unknown as Trip;
const httpError = (status: number, body: unknown = {}) => Object.assign(new Error(`HTTP ${status}`), { status, body });
const DROPPED = () => httpError(0);

function deferred<T = void>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((done) => (resolve = done));
  return { promise, resolve };
}

type Fault = 'ok' | 'commit_then_drop' | 'drop' | (() => Promise<void> | void);

class Server {
  posts: { trip: string; id: string }[] = [];
  statusCalls: string[] = [];
  tripCalls = 0;
  operations = new Map<string, { status: 'completed'; plan: string }>();
  current = new Map<string, Itinerary | null>([
    [TRIP, null],
    [TRIP_TWO, null],
  ]);
  versions = new Map<string, number>();
  made = 0;
  onPost: Fault[] = [];
  /** Runs after the build is published and before its answer leaves: the answer is "in transit". */
  beforeAnswer: (() => Promise<void> | void) | null = null;
  statusFault: (() => unknown) | null = null;
  tripFault: (() => unknown) | null = null;
  tripAnswer: ((trip: string) => Trip) | null = null;
  tripGate: Promise<void> | null = null;

  publish(trip: string, operation: string): Itinerary {
    const version = (this.versions.get(trip) ?? 0) + 1;
    this.versions.set(trip, version);
    const made = plan(`plan-${++this.made}`, { version });
    this.operations.set(operation, { status: 'completed', plan: made.id });
    this.current.set(trip, made);
    return made;
  }

  transport = {
    post: async (trip: string, _body: Record<string, unknown>, id: string): Promise<Itinerary> => {
      this.posts.push({ trip, id });
      const fault = this.onPost.shift() ?? 'ok';
      if (fault === 'drop') throw DROPPED();
      if (typeof fault === 'function') await fault();
      const known = this.operations.get(id);
      if (known) {
        const now = this.current.get(trip);
        return now?.id === known.plan ? now! : plan(known.plan, { is_current: false });
      }
      /* The answer is written when the plan is published, as the API does. */
      const answer = { ...this.publish(trip, id) };
      if (fault === 'commit_then_drop') throw DROPPED();
      if (this.beforeAnswer) await this.beforeAnswer();
      return answer;
    },
    status: async (_trip: string, id: string) => {
      this.statusCalls.push(id);
      const problem = this.statusFault?.();
      if (problem) throw problem;
      const known = this.operations.get(id);
      return { status: known?.status ?? ('unknown' as const), itinerary_id: known?.plan ?? null };
    },
    trip: async (trip: string) => {
      this.tripCalls++;
      if (this.tripGate) await this.tripGate;
      const problem = this.tripFault?.();
      if (problem) throw problem;
      if (this.tripAnswer) return this.tripAnswer(trip);
      return tripWith(trip, this.current.get(trip) ?? null);
    },
  };
}

/** Any shape the service has used to hand a plan over: a trip, `{ trip }` or `{ itinerary }`. */
function handedOver(found: unknown): Itinerary | null {
  const given = found as { trip?: Trip; itinerary?: Itinerary | null; id?: string };
  if (given.trip) return given.trip.itinerary;
  return given.itinerary ?? null;
}

class App {
  session = 1;
  scope = 'user:1';
  /** Every plan the service asked the app to show, per trip, in order. */
  adopted = new Map<string, string[]>();
  store: GenerationOperationStore;
  service: GenerationRecoveryService;

  constructor(
    readonly device: Device,
    readonly server: Server,
    private readonly ids = { next: 0 },
  ) {
    this.store = new GenerationOperationStore(device, createLock(undefined), () => `op-${++this.ids.next}`, () => Date.parse('2026-12-01T10:00:00Z'));
    this.service = new GenerationRecoveryService(
      this.store,
      server.transport,
      async (session) => ({ scope: this.scope, isCurrent: () => this.session === session }),
      ((trip: string, found: unknown) => {
        const shown = handedOver(found);
        this.adopted.set(trip, [...(this.adopted.get(trip) ?? []), shown?.id ?? 'none']);
        return { kind: 'adopted', itinerary: shown };
      }) as never,
      { wait: async () => {}, retryDelayMs: 0 },
    );
  }

  adoptedFor(trip = TRIP) {
    return this.adopted.get(trip) ?? [];
  }
  build(over: { tripId?: string; body?: Record<string, unknown> } = {}) {
    return this.service.build(this.session, { tripId: TRIP, journeyRevision: 'rev-1', ...over });
  }
  reconcile(trip = TRIP): Promise<Reconciliation> {
    return this.service.reconcile(this.session, trip);
  }
  restart(): App {
    return new App(this.device, this.server, this.ids);
  }
}

const fresh = (server = new Server()) => new App(new Device(), server);

/** A build that published, whose answer and every status check were lost. */
async function lostAfterCommit(): Promise<App> {
  const app = fresh();
  app.server.onPost = ['commit_then_drop', 'drop', 'drop'];
  app.server.statusFault = DROPPED;
  expect((await app.build()).kind).toBe('recovery_pending');
  app.server.statusFault = null;
  app.server.onPost = [];
  return app;
}

test.describe('PR99-12 STALE: a late answer is checked against the trip before it is shown', () => {
  test('STALE01 the answer arrives after another device published: superseded, never shown', async () => {
    const app = fresh();
    /* Plan A is published and its answer (is_current: true) is held in transit
       while another device publishes plan B. */
    app.server.beforeAnswer = () => {
      app.server.publish(TRIP, 'other-device');
    };

    const outcome = await app.build();

    expect(outcome).toEqual({ kind: 'superseded', operationItineraryId: 'plan-1', currentItineraryId: 'plan-2' });
    expect(app.adoptedFor()).not.toContain('plan-1');
    expect(app.adoptedFor()).toEqual(['plan-2']);
    expect(app.server.posts).toHaveLength(1);
    expect(app.device.records()).toEqual([]);
  });

  test('STALE02 an ordinary build is confirmed by one trip read, shown once, and settled', async () => {
    const app = fresh();

    expect(await app.build()).toMatchObject({ kind: 'completed', itinerary: { id: 'plan-1' } });
    expect(app.adoptedFor()).toEqual(['plan-1']);
    expect([app.server.posts.length, app.server.statusCalls.length, app.server.tripCalls]).toEqual([1, 0, 1]);
    expect(app.device.data.size).toBe(0);
  });

  test('STALE03 the trip cannot be read after the build: kept pending with its ids, nothing shown', async () => {
    const app = fresh();
    app.server.tripFault = DROPPED;

    expect(await app.build()).toEqual({ kind: 'recovery_pending', operationId: 'op-1', reason: 'not_retrieved' });
    expect(app.device.records()).toEqual([expect.objectContaining({ operationId: 'op-1', state: 'completed_pending_reconciliation', itineraryId: 'plan-1' })]);
    expect(app.adoptedFor()).toEqual([]);
    expect(app.server.posts).toHaveLength(1);
  });

  test('STALE04 checking again after STALE03 reads the trip and settles, without building', async () => {
    const app = fresh();
    app.server.tripFault = DROPPED;
    await app.build();
    app.server.tripFault = null;

    expect(await app.reconcile()).toMatchObject({ kind: 'recovered', itinerary: { id: 'plan-1' } });
    expect(app.server.posts).toHaveLength(1);
    expect(app.server.statusCalls).toEqual([]);
    expect(app.adoptedFor()).toEqual(['plan-1']);
    expect(app.device.data.size).toBe(0);
  });

  test('STALE05 a late answer for version 2 when version 3 is the trip’s plan: version 3 stays', async () => {
    const app = fresh();
    app.server.publish(TRIP, 'earlier');
    app.server.beforeAnswer = () => {
      app.server.publish(TRIP, 'newest');
    };

    const outcome = await app.build();

    expect(app.server.current.get(TRIP)).toMatchObject({ id: 'plan-3', version: 3 });
    expect(outcome).toEqual({ kind: 'superseded', operationItineraryId: 'plan-2', currentItineraryId: 'plan-3' });
    expect(app.adoptedFor()).toEqual(['plan-3']);
  });

  test('STALE07 a change of account while the trip is read: nothing shown, nothing settled', async () => {
    const app = fresh();
    const held = deferred();
    app.server.tripGate = held.promise;
    const building = app.build();
    await expect.poll(() => app.server.tripCalls).toBe(1);
    app.session = 2;
    app.scope = 'user:2';
    held.resolve();

    expect(await building).toEqual({ kind: 'account_changed' });
    expect(app.adoptedFor()).toEqual([]);
    expect(app.device.records('user:1')).toHaveLength(1);
    expect(app.device.records('user:2')).toEqual([]);
  });

  test('STALE08 two trips building at once never show each other’s plan', async () => {
    const app = fresh();
    const held = deferred();
    app.server.tripGate = held.promise;
    const first = app.build();
    const second = app.build({ tripId: TRIP_TWO });
    await expect.poll(() => app.server.tripCalls).toBe(2);
    held.resolve();

    const [one, two] = await Promise.all([first, second]);
    expect(one).toMatchObject({ kind: 'completed', itinerary: { id: 'plan-1' } });
    expect(two).toMatchObject({ kind: 'completed', itinerary: { id: 'plan-2' } });
    expect(app.adoptedFor(TRIP)).toEqual(['plan-1']);
    expect(app.adoptedFor(TRIP_TWO)).toEqual(['plan-2']);
  });

  test('STALE10 an older build finishing does not forget a newer one still open', async () => {
    const app = fresh();
    const running = deferred();
    app.server.onPost = [() => running.promise, 'drop', 'drop', 'drop'];
    const older = app.build({ body: { day_start: '09:00' } });
    await expect.poll(() => app.server.posts.length).toBe(1);

    app.server.statusFault = DROPPED;
    expect((await app.build({ body: { day_start: '10:00' } })).kind).toBe('recovery_pending');
    app.server.statusFault = null;
    running.resolve();
    await older;

    expect(app.device.records().map((record) => record.operationId)).toEqual(['op-2']);
  });

  test('STALE11 two devices whose answers arrive in reverse order both end on the newest plan', async () => {
    const server = new Server();
    const first = fresh(server);
    /* Another device: its own storage and its own operation ids. */
    const second = new App(new Device(), server, { next: 100 });
    const inTransit = deferred();
    server.beforeAnswer = async () => {
      server.beforeAnswer = null;
      await inTransit.promise;
    };
    const late = first.build();
    await expect.poll(() => server.posts.length).toBe(1);

    expect(await second.build()).toMatchObject({ kind: 'completed', itinerary: { id: 'plan-2' } });
    inTransit.resolve();

    expect(await late).toEqual({ kind: 'superseded', operationItineraryId: 'plan-1', currentItineraryId: 'plan-2' });
    expect(first.adoptedFor()).toEqual(['plan-2']);
    expect(second.adoptedFor()).toEqual(['plan-2']);
    expect(server.made).toBe(2);
    expect(server.posts).toHaveLength(2);
  });

  test('STALE12 an answer and a trip without version metadata (older API) still complete', async () => {
    const app = fresh();
    const bare = { id: 'plan-legacy', days: [] } as unknown as Itinerary;
    app.server.onPost = [
      () => {
        app.server.operations.set('op-1', { status: 'completed', plan: 'plan-legacy' });
        app.server.current.set(TRIP, bare);
      },
    ];

    expect(await app.build()).toMatchObject({ kind: 'completed', itinerary: { id: 'plan-legacy' } });
    expect(app.adoptedFor()).toEqual(['plan-legacy']);
    expect(app.device.data.size).toBe(0);
  });

  test('STALE13 confirmed, then offline before the trip is read: recovered on reconnect, no second build', async () => {
    const app = fresh();
    app.server.tripFault = DROPPED;
    expect((await app.build()).kind).toBe('recovery_pending');
    expect((await app.reconcile()).kind).toBe('recovery_pending');

    app.server.tripFault = null;
    expect(await app.reconcile()).toMatchObject({ kind: 'recovered', itinerary: { id: 'plan-1' } });
    expect(app.server.posts).toHaveLength(1);
  });

  test('STALE14 a restart while the plan is waiting to be confirmed resumes from the saved record', async () => {
    const app = fresh();
    app.server.tripFault = DROPPED;
    expect((await app.build()).kind).toBe('recovery_pending');

    app.server.tripFault = null;
    const restarted = app.restart();
    expect(await restarted.reconcile()).toMatchObject({ kind: 'recovered', itinerary: { id: 'plan-1' } });
    expect(app.server.posts).toHaveLength(1);
    expect(app.server.statusCalls).toEqual([]);
    expect(app.device.data.size).toBe(0);
  });

  test('STALE15 a rebuild asked for after the last one settled is a new operation', async () => {
    const app = fresh();
    expect((await app.build()).kind).toBe('completed');
    expect((await app.build()).kind).toBe('completed');

    expect(app.server.posts.map((sent) => sent.id)).toEqual(['op-1', 'op-2']);
    expect(app.server.made).toBe(2);
  });
});

test.describe('PR99-13 CURRENT: a plan the server says is not current is never shown as the plan', () => {
  test('CURRENT01 the operation’s plan, marked not current: not adopted, not recovered, kept', async () => {
    const app = await lostAfterCommit();
    app.server.tripAnswer = (trip) => tripWith(trip, plan('plan-1', { is_current: false }));

    expect(await app.reconcile()).toEqual({ kind: 'recovery_pending', operationId: 'op-1', reason: 'not_retrieved' });
    expect(app.adoptedFor()).toEqual([]);
    expect(app.device.records()).toHaveLength(1);
  });

  test('CURRENT02 another plan, marked not current: not adopted and not reported as superseded', async () => {
    const app = await lostAfterCommit();
    app.server.tripAnswer = (trip) => tripWith(trip, plan('plan-old', { is_current: false }));

    expect(await app.reconcile()).toMatchObject({ kind: 'recovery_pending', reason: 'not_retrieved' });
    expect(app.adoptedFor()).toEqual([]);
    expect(app.device.records()).toHaveLength(1);
  });

  test('CURRENT03 the operation’s plan, current: recovered', async () => {
    const app = await lostAfterCommit();

    expect(await app.reconcile()).toMatchObject({ kind: 'recovered', itinerary: { id: 'plan-1' } });
    expect(app.adoptedFor()).toEqual(['plan-1']);
  });

  test('CURRENT04 another plan, current: superseded, and that plan is shown', async () => {
    const app = await lostAfterCommit();
    app.server.publish(TRIP, 'other-device');

    expect(await app.reconcile()).toEqual({ kind: 'superseded', operationItineraryId: 'plan-1', currentItineraryId: 'plan-2' });
    expect(app.adoptedFor()).toEqual(['plan-2']);
  });

  test('CURRENT05 a trip without a plan: still pending, nothing written', async () => {
    const app = await lostAfterCommit();
    app.server.current.set(TRIP, null);

    expect(await app.reconcile()).toMatchObject({ kind: 'recovery_pending', reason: 'not_retrieved' });
    expect(app.adoptedFor()).toEqual([]);
  });

  test('CURRENT06 an answer about another trip: still pending', async () => {
    const app = await lostAfterCommit();
    app.server.tripAnswer = () => tripWith('trip-other', plan('plan-1'));

    expect(await app.reconcile()).toMatchObject({ kind: 'recovery_pending', reason: 'not_retrieved' });
    expect(app.adoptedFor()).toEqual([]);
  });

  test('CURRENT07 a malformed plan: no crash, still pending', async () => {
    const app = await lostAfterCommit();
    app.server.tripAnswer = (trip) => tripWith(trip, { id: 7, days: 'none' });

    expect(await app.reconcile()).toMatchObject({ kind: 'recovery_pending', reason: 'not_retrieved' });
    expect(app.adoptedFor()).toEqual([]);
    expect(app.device.records()).toHaveLength(1);
  });

  test('CURRENT08 an older API that leaves out is_current: the trip endpoint only returns the current plan', async () => {
    const app = await lostAfterCommit();
    app.server.tripAnswer = (trip) => tripWith(trip, { id: 'plan-1', days: [] });

    expect(await app.reconcile()).toMatchObject({ kind: 'recovered', itinerary: { id: 'plan-1' } });
  });

  test('CURRENT10 a valid answer after an invalid one settles it, with no build', async () => {
    const app = await lostAfterCommit();
    const sent = app.server.posts.length;
    app.server.tripAnswer = (trip) => tripWith(trip, plan('plan-1', { is_current: false }));
    expect((await app.reconcile()).kind).toBe('recovery_pending');

    app.server.tripAnswer = null;
    expect(await app.reconcile()).toMatchObject({ kind: 'recovered', itinerary: { id: 'plan-1' } });
    expect(app.server.posts).toHaveLength(sent);
    expect(app.device.data.size).toBe(0);
  });

  test('CURRENT11 the same non-current answer again and again: one read per check, no build, record kept', async () => {
    const app = await lostAfterCommit();
    const sent = app.server.posts.length;
    app.server.tripAnswer = (trip) => tripWith(trip, plan('plan-1', { is_current: false }));
    const before = app.server.tripCalls;

    for (let check = 0; check < 5; check++) {
      expect((await app.reconcile()).kind).toBe('recovery_pending');
    }

    expect(app.server.tripCalls - before).toBe(5);
    expect(app.server.posts).toHaveLength(sent);
    expect(app.adoptedFor()).toEqual([]);
    expect(app.device.records()).toHaveLength(1);
  });

  test('CURRENT12 the operation status names a plan that was since replaced: the current one is shown', async () => {
    const app = await lostAfterCommit();
    app.server.publish(TRIP, 'other-device');

    expect(await app.reconcile()).toMatchObject({ kind: 'superseded', operationItineraryId: 'plan-1', currentItineraryId: 'plan-2' });
    expect(app.adoptedFor()).not.toContain('plan-1');
  });
});
