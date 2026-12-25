import { expect, test } from '@playwright/test';

import type { Itinerary, Trip } from '../../src/api/types';
import {
  createLock,
  fingerprint,
  GenerationOperationStore,
  OPERATION_TTL_MS,
  type KeyValueStore,
} from '../../src/lib/generationOperations';
import { GenerationRecoveryService, type Reconciliation } from '../../src/lib/generationRecovery';

/*
 * PR99-07 (REC) and PR99-08 (RECON): the real store and the real recovery
 * service, against an in-memory device and an in-memory server that keeps one
 * plan per operation id, as the API does. A "restart" is a new store and a new
 * service over the same device storage. The screens are covered in
 * generation-recovery-ui.spec.ts; the real API and database in tests/e2e.
 */

const TRIP = 'trip-1';
const PREFIX = 'experience.generation.v1:';

class Device implements KeyValueStore {
  readonly data = new Map<string, string>();
  failReads = false;
  failWrites = false;
  /** Holds every read until released, like a phone still opening its storage. */
  gate: Promise<void> | null = null;

  async getItem(key: string) {
    if (this.gate) await this.gate;
    if (this.failReads) throw new Error('storage unavailable');
    return this.data.get(key) ?? null;
  }
  async setItem(key: string, value: string) {
    if (this.failWrites) throw new Error('QuotaExceededError');
    this.data.set(key, value);
  }
  async removeItem(key: string) {
    if (this.failWrites) throw new Error('storage unavailable');
    this.data.delete(key);
  }
  async getAllKeys() {
    return [...this.data.keys()];
  }
  records(scope = 'user:1', trip = TRIP): Record<string, unknown>[] {
    return JSON.parse(this.data.get(`${PREFIX}${scope}|${trip}`) ?? '[]');
  }
}

const itinerary = (id: string) => ({ id, version: 1, edit_revision: 0, is_current: true, days: [] }) as unknown as Itinerary;
const tripWith = (id: string, plan: Itinerary | null) => ({ id, title: 'T', status: 'draft', journey_id: 'j', itinerary: plan }) as unknown as Trip;
const httpError = (status: number, body: unknown = {}, extra: object = {}) => Object.assign(new Error(`HTTP ${status}`), { status, body, ...extra });
const DROPPED = () => httpError(0);

type Fault = 'ok' | 'commit_then_drop' | 'drop' | (() => Promise<void> | void);

class Server {
  posts: { trip: string; id: string }[] = [];
  statusCalls: string[] = [];
  tripCalls = 0;
  operations = new Map<string, { status: 'completed' | 'in_progress' | 'failed'; plan: string | null; stale?: boolean }>();
  current = new Map<string, Itinerary | null>([[TRIP, null]]);
  made = 0;
  onPost: Fault[] = [];
  statusFault: (() => unknown) | null = null;
  tripFault: (() => unknown) | null = null;
  tripAnswer: ((trip: string) => Trip) | null = null;

  publish(trip: string, id: string): Itinerary {
    const plan = itinerary(`plan-${++this.made}`);
    this.operations.set(id, { status: 'completed', plan: plan.id });
    this.current.set(trip, plan);
    return plan;
  }

  transport = {
    post: async (trip: string, _body: Record<string, unknown>, id: string): Promise<Itinerary> => {
      this.posts.push({ trip, id });
      const fault = this.onPost.shift() ?? 'ok';
      if (fault === 'drop') throw DROPPED();
      if (typeof fault === 'function') await fault();
      const known = this.operations.get(id);
      if (known?.status === 'completed') {
        const now = this.current.get(trip);
        return now?.id === known.plan ? now! : ({ ...itinerary(known.plan!), is_current: false } as Itinerary);
      }
      const plan = this.publish(trip, id);
      if (fault === 'commit_then_drop') throw DROPPED();
      return plan;
    },
    status: async (_trip: string, id: string) => {
      this.statusCalls.push(id);
      const problem = this.statusFault?.();
      if (problem) throw problem;
      const known = this.operations.get(id);
      return { status: known?.status ?? ('unknown' as const), itinerary_id: known?.plan ?? null, stale: known?.stale };
    },
    trip: async (trip: string) => {
      this.tripCalls++;
      const problem = this.tripFault?.();
      if (problem) throw problem;
      if (this.tripAnswer) return this.tripAnswer(trip);
      if (!this.current.has(trip)) throw httpError(404);
      return tripWith(trip, this.current.get(trip)!);
    },
  };
}

class App {
  session = 1;
  scope = 'user:1';
  shown = new Map<string, string | null>();
  store: GenerationOperationStore;
  service: GenerationRecoveryService;

  constructor(
    readonly device: Device,
    readonly server: Server,
    readonly clock = { now: Date.parse('2026-12-01T10:00:00Z') },
    lock = createLock(undefined),
    private readonly ids = { next: 0 },
  ) {
    this.store = new GenerationOperationStore(device, lock, () => `op-${++this.ids.next}`, () => this.clock.now);
    this.service = new GenerationRecoveryService(
      this.store,
      server.transport,
      async (session) => ({ scope: this.scope, isCurrent: () => this.session === session }),
      (trip, found) => {
        this.shown.set(trip, found.trip.itinerary?.id ?? null);
        return { kind: 'adopted', itinerary: found.trip.itinerary! };
      },
      { wait: async () => {}, retryDelayMs: 0 },
    );
  }

  build(over: { tripId?: string; body?: Record<string, unknown>; journeyRevision?: string | null; allowUnsaved?: boolean } = {}) {
    return this.service.build(this.session, { tripId: TRIP, journeyRevision: 'rev-1', ...over });
  }
  reconcile(trip = TRIP): Promise<Reconciliation> {
    return this.service.reconcile(this.session, trip);
  }
  /** Same device, same server, nothing left in memory. */
  restart(): App {
    return new App(this.device, this.server, this.clock, createLock(undefined), this.ids);
  }
}

const fresh = () => new App(new Device(), new Server());

/** A build whose every answer is lost: the state a killed or offline app leaves behind. */
async function interrupted(committed: boolean): Promise<App> {
  const app = fresh();
  app.server.onPost = committed ? ['commit_then_drop', 'drop', 'drop'] : ['drop', 'drop', 'drop'];
  app.server.statusFault = DROPPED;
  /* After a commit the resend would replay, so keep those lost as well. */
  const outcome = await app.build();
  expect(outcome.kind).toBe('recovery_pending');
  app.server.statusFault = null;
  app.server.onPost = [];
  return app;
}

function deferred<T = void>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((done) => (resolve = done));
  return { promise, resolve };
}

test.describe('REC: the operation survives', () => {
  test('REC01 a finished build leaves no record', async () => {
    const app = fresh();
    expect((await app.build()).kind).toBe('completed');
    expect(app.device.data.size).toBe(0);
    expect(app.shown.get(TRIP)).toBe('plan-1');
  });

  test('REC02 the id is saved before the request is sent, and read back after a refresh', async () => {
    const app = fresh();
    let savedAtSend: unknown;
    const held = deferred();
    app.server.onPost = [
      async () => {
        savedAtSend = app.device.records()[0]?.operationId;
        await held.promise;
      },
    ];
    const first = app.build();
    await expect.poll(() => app.server.posts.length).toBe(1);
    const reopened = app.restart();
    expect((await reopened.store.latest('user:1', TRIP))?.operationId).toBe('op-1');
    expect(savedAtSend).toBe('op-1');
    held.resolve();
    await first;
  });

  test('REC03 restart after commit recovers the original plan without sending again', async () => {
    const app = (await interrupted(true)).restart();
    const sent = app.server.posts.length;
    const found = await app.reconcile();
    expect(found).toMatchObject({ kind: 'recovered', itinerary: { id: 'plan-1' } });
    expect(app.server.posts).toHaveLength(sent);
    expect(app.server.made).toBe(1);
    expect(app.device.data.size).toBe(0);
  });

  test('REC04 lost before commit: the next try uses the same id', async () => {
    const app = (await interrupted(false)).restart();
    expect(await app.reconcile()).toMatchObject({ kind: 'recovery_pending', reason: 'not_started' });
    expect((await app.build()).kind).toBe('completed');
    expect(new Set(app.server.posts.map((post) => post.id))).toEqual(new Set(['op-1']));
    expect(app.server.made).toBe(1);
  });

  test('REC05 a double tap while storage is still opening makes one operation', async () => {
    const app = fresh();
    const gate = deferred();
    app.device.gate = gate.promise;
    const taps = [app.build(), app.build(), app.build()];
    gate.resolve();
    const outcomes = await Promise.all(taps);
    expect(outcomes.map((o) => o.kind)).toEqual(['completed', 'completed', 'completed']);
    expect(app.server.posts).toHaveLength(1);
  });

  test('REC06 the same request asked for at once is one build', async () => {
    const app = fresh();
    await Promise.all([app.build({ body: { pace: 'slow' } }), app.build({ body: { pace: 'slow' } })]);
    expect(app.server.posts).toHaveLength(1);
    expect(app.server.made).toBe(1);
  });

  test('REC07 a different request, or changed trip details, gets its own id', async () => {
    const app = await interrupted(false);
    app.server.onPost = ['drop', 'drop', 'drop', 'drop', 'drop', 'drop'];
    await app.build({ body: { pace: 'fast' } });
    await app.build({ journeyRevision: 'rev-2' });
    expect(app.device.records().map((r) => r.operationId)).toEqual(['op-3', 'op-2', 'op-1']);
  });

  test('REC08 the order of the fields does not matter', async () => {
    expect(fingerprint({ a: 1, b: { c: [1, 2], d: null } })).toBe(fingerprint({ b: { d: null, c: [1, 2] }, a: 1 }));
    expect(fingerprint({ a: 1, b: undefined })).toBe(fingerprint({ a: 1 }));
    expect(fingerprint({ a: [1, 2] })).not.toBe(fingerprint({ a: [2, 1] }));
    const app = await interrupted(false);
    app.server.onPost = ['drop', 'drop', 'drop'];
    await app.build({ body: { x: 1, y: 2 } });
    app.server.onPost = [];
    await app.build({ body: { y: 2, x: 1 } });
    expect(app.server.posts.at(-1)?.id).toBe('op-2');
  });

  test('REC09 trips do not share operations', async () => {
    const app = await interrupted(true);
    app.server.current.set('trip-2', null);
    expect(await app.reconcile('trip-2')).toEqual({ kind: 'none' });
    await app.build({ tripId: 'trip-2' });
    expect(app.server.posts.at(-1)).toEqual({ trip: 'trip-2', id: 'op-2' });
    expect(app.device.records()).toHaveLength(1);
  });

  test('REC10 accounts do not share operations', async () => {
    const app = (await interrupted(true)).restart();
    app.scope = 'user:2';
    app.session = 2;
    const asked = app.server.statusCalls.length;
    expect(await app.reconcile()).toEqual({ kind: 'none' });
    expect(app.server.statusCalls).toHaveLength(asked);
    expect(app.device.records('user:1')).toHaveLength(1);
  });

  test('REC10b a guest who signs in keeps their pending build; a stranger does not get it', async () => {
    const app = await interrupted(true);
    await app.store.move('user:1', 'user:9');
    expect(app.device.records('user:1')).toEqual([]);
    app.scope = 'user:9';
    expect((await app.reconcile()).kind).toBe('recovered');
  });

  test('REC11 an expired sign-in neither erases nor settles the operation', async () => {
    const app = (await interrupted(true)).restart();
    for (const problem of [httpError(401), httpError(404, {}, { sessionExpired: true })]) {
      app.server.statusFault = () => problem;
      expect(await app.reconcile()).toMatchObject({ kind: 'recovery_pending', reason: 'signed_out' });
      expect(app.device.records()).toHaveLength(1);
    }
    app.server.statusFault = null;
    expect((await app.reconcile()).kind).toBe('recovered');
  });

  test('REC12 a status check that fails never starts another build', async () => {
    const app = (await interrupted(true)).restart();
    const sent = app.server.posts.length;
    for (const status of [0, 429, 500, 503]) {
      app.server.statusFault = () => httpError(status);
      expect((await app.build()).kind).toBe('recovery_pending');
    }
    expect(app.server.posts).toHaveLength(sent);
    expect(app.device.records().map((r) => r.operationId)).toEqual(['op-1']);
  });

  test('REC13 unreadable, foreign or future records are ignored safely', async () => {
    const good = (await interrupted(false)).device.records()[0];
    const bad = [
      '{not json',
      '"text"',
      'null',
      JSON.stringify([{ ...good, schemaVersion: 2 }]),
      JSON.stringify([{ ...good, actorScope: 'user:2' }]),
      JSON.stringify([{ ...good, tripId: 'other' }]),
      JSON.stringify([{ ...good, expiresAt: 'never' }]),
      JSON.stringify([{ ...good, state: 'dancing' }]),
      JSON.stringify([null, 7]),
    ];
    for (const raw of bad) {
      const app = fresh();
      app.device.data.set(`${PREFIX}user:1|${TRIP}`, raw);
      expect(await app.reconcile()).toEqual({ kind: 'none' });
      expect((await app.build()).kind).toBe('completed');
    }
  });

  test('REC14 when the device cannot save, nothing is sent until the traveller agrees', async () => {
    for (const problem of ['failWrites', 'failReads'] as const) {
      const app = fresh();
      app.device[problem] = true;
      expect(await app.build()).toEqual({ kind: 'not_saved' });
      expect(app.server.posts).toHaveLength(0);

      app.server.onPost = ['commit_then_drop', 'drop', 'drop'];
      app.server.statusFault = DROPPED;
      expect((await app.build({ allowUnsaved: true })).kind).toBe('recovery_pending');
      app.server.statusFault = null;
      /* Held in memory: this session still will not build twice. */
      expect((await app.build({ allowUnsaved: true })).kind).toBe('recovered');
      expect(app.server.made).toBe(1);
    }
  });

  test('REC15 an expired record is checked before anything new is built', async () => {
    const done = (await interrupted(true)).restart();
    done.clock.now += OPERATION_TTL_MS + 1;
    expect((await done.build()).kind).toBe('recovered');
    expect(done.server.made).toBe(1);

    const never = (await interrupted(false)).restart();
    never.clock.now += OPERATION_TTL_MS + 1;
    const asked = never.server.statusCalls.length;
    expect((await never.build()).kind).toBe('completed');
    expect(never.server.statusCalls.length).toBeGreaterThan(asked);
    expect(never.server.posts.at(-1)?.id).toBe('op-2');
  });

  test('REC15b leftovers of other accounts are pruned only once expired', async () => {
    const app = await interrupted(false);
    await app.store.prune('user:2');
    expect(app.device.records()).toHaveLength(1);
    app.clock.now += OPERATION_TTL_MS + 1;
    await app.store.prune('user:1');
    expect(app.device.records()).toHaveLength(1);
    await app.store.prune('user:2');
    expect(app.device.data.size).toBe(0);
  });

  test('REC16 two tabs asking for the same build share one operation', async () => {
    const device = new Device();
    const server = new Server();
    const lock = createLock(undefined); /* stands in for navigator.locks, which both tabs share */
    const ids = { next: 0 };
    const clock = { now: Date.parse('2026-12-01T10:00:00Z') };
    const tabs = [new App(device, server, clock, lock, ids), new App(device, server, clock, lock, ids)];
    const held = deferred();
    server.onPost = [() => held.promise];
    const first = tabs[0].build();
    await expect.poll(() => server.posts.length).toBe(1);
    server.operations.set('op-1', { status: 'in_progress', plan: null });
    expect(await tabs[1].build()).toEqual({ kind: 'in_progress', operationId: 'op-1' });
    held.resolve();
    expect((await first).kind).toBe('completed');
    expect(server.posts).toHaveLength(1);
    expect(server.made).toBe(1);
  });

  test('REC17 coming back to the app picks up a build that finished meanwhile', async () => {
    const app = await interrupted(false);
    app.server.operations.set('op-1', { status: 'in_progress', plan: null });
    expect((await app.reconcile()).kind).toBe('in_progress');
    app.server.publish(TRIP, 'op-1');
    expect(await app.reconcile()).toMatchObject({ kind: 'recovered', itinerary: { id: 'plan-1' } });
    expect(app.shown.get(TRIP)).toBe('plan-1');
  });

  test('REC18 an explicit rebuild afterwards is a new operation', async () => {
    const app = (await interrupted(true)).restart();
    await app.reconcile();
    expect((await app.build()).kind).toBe('completed');
    expect(app.server.posts.at(-1)?.id).toBe('op-2');
    expect(app.server.made).toBe(2);
  });

  test('REC20 a plan refused because the trip changed is an answer, not a lost build', async () => {
    const app = fresh();
    app.server.current.set(TRIP, itinerary('plan-old'));
    app.server.onPost = [
      () => {
        throw httpError(409, { code: 'journey_changed', retryable: true });
      },
    ];
    expect(await app.build()).toMatchObject({ kind: 'failed', retryable: true });
    expect(app.device.data.size).toBe(0);
    expect(app.server.current.get(TRIP)?.id).toBe('plan-old');
    await app.build({ journeyRevision: 'rev-2' });
    expect(app.server.posts.at(-1)?.id).toBe('op-2');
  });

  test('the record holds nothing personal', async () => {
    const app = fresh();
    app.server.onPost = ['drop', 'drop', 'drop'];
    await app.build({ body: { note: 'Ada Lovelace ada@example.test', child_ages: [6], lat: 51.5 } });
    const raw = [...app.device.data.values()].join();
    for (const secret of ['Ada', 'example.test', 'child_ages', '51.5']) expect(raw).not.toContain(secret);
  });
});

test.describe('RECON: only the plan that was asked for counts', () => {
  test('RECON01 the operation’s plan is current: recovered', async () => {
    const app = await interrupted(true);
    expect(await app.reconcile()).toMatchObject({ kind: 'recovered', itinerary: { id: 'plan-1' } });
  });

  test('RECON02, 03, 08, 14 reading the trip back fails: kept, then settled without a build', async () => {
    const app = (await interrupted(true)).restart();
    const sent = app.server.posts.length;
    app.server.tripFault = DROPPED;
    expect(await app.reconcile()).toMatchObject({ kind: 'recovery_pending', operationId: 'op-1', reason: 'not_retrieved' });
    expect(app.device.records()[0]).toMatchObject({ state: 'completed_pending_reconciliation', itineraryId: 'plan-1' });
    expect(app.shown.size).toBe(0);
    app.server.tripFault = () => httpError(500);
    expect((await app.reconcile()).kind).toBe('recovery_pending');

    app.server.tripFault = null;
    expect((await app.restart().reconcile()).kind).toBe('recovered');
    expect(app.server.posts).toHaveLength(sent);
    expect(app.device.data.size).toBe(0);
  });

  test('RECON04, 10 a newer plan is kept and reported as superseded', async () => {
    const app = (await interrupted(true)).restart();
    app.server.current.set(TRIP, itinerary('edited-elsewhere'));
    expect(await app.reconcile()).toEqual({
      kind: 'superseded',
      operationItineraryId: 'plan-1',
      currentItineraryId: 'edited-elsewhere',
    });
    expect(app.shown.get(TRIP)).toBe('edited-elsewhere');
    expect(app.device.data.size).toBe(0);
  });

  test('RECON05 a trip without a plan is never success', async () => {
    const app = await interrupted(true);
    app.server.current.set(TRIP, null);
    expect(await app.reconcile()).toMatchObject({ kind: 'recovery_pending', reason: 'not_retrieved' });
    expect(app.shown.size).toBe(0);
    expect(app.device.records()).toHaveLength(1);
  });

  test('RECON06 a plan from another trip is not adopted', async () => {
    const app = await interrupted(true);
    app.server.tripAnswer = () => tripWith('trip-other', itinerary('plan-1'));
    expect((await app.reconcile()).kind).toBe('recovery_pending');
    expect(app.shown.size).toBe(0);
  });

  test('RECON07 a deleted trip ends it', async () => {
    const app = await interrupted(true);
    app.server.current.delete(TRIP);
    expect(await app.reconcile()).toMatchObject({ kind: 'failed', retryable: false });
    expect(app.device.data.size).toBe(0);
  });

  test('RECON09 an answer that arrives after a newer plan does not replace it', async () => {
    const app = fresh();
    app.server.onPost = ['commit_then_drop'];
    app.server.statusFault = () => {
      /* By the time the app asks, another device has published. */
      app.server.current.set(TRIP, itinerary('newer'));
      return null;
    };
    expect(await app.build()).toMatchObject({ kind: 'superseded', currentItineraryId: 'newer' });
    expect(app.shown.get(TRIP)).toBe('newer');
  });

  test('RECON13 a replayed answer for a replaced plan is not shown as new', async () => {
    const app = fresh();
    app.server.onPost = ['commit_then_drop', 'ok'];
    app.server.statusFault = DROPPED;
    app.server.tripFault = null;
    const publish = app.server.publish.bind(app.server);
    app.server.publish = (trip, id) => {
      const plan = publish(trip, id);
      app.server.current.set(trip, itinerary('newer'));
      return plan;
    };
    expect((await app.build()).kind).toBe('superseded');
    expect(app.shown.get(TRIP)).toBe('newer');
  });

  test('RECON12 switching account mid-check changes nothing for the new account', async () => {
    const app = (await interrupted(true)).restart();
    const held = deferred();
    const answer = app.server.transport.trip;
    app.server.transport.trip = async (trip) => {
      const found = await answer(trip);
      await held.promise;
      return found;
    };
    const check = app.reconcile();
    await expect.poll(() => app.server.tripCalls).toBe(1);
    app.session = 2;
    app.scope = 'user:2';
    held.resolve();
    expect((await check).kind).toBe('account_changed');
    expect(app.shown.size).toBe(0);
    expect(app.device.records('user:1')).toHaveLength(1);
    expect(app.device.records('user:2')).toEqual([]);
  });

  test('RECON12b a build is not resent under a different account', async () => {
    const app = fresh();
    app.server.onPost = [
      () => {
        app.session = 2;
        throw DROPPED();
      },
    ];
    expect((await app.build()).kind).toBe('account_changed');
    expect(app.server.posts).toHaveLength(1);
  });

  test('a build whose worker died is taken over with the same id', async () => {
    const app = await interrupted(false);
    app.server.operations.set('op-1', { status: 'in_progress', plan: null, stale: true });
    expect(await app.reconcile()).toMatchObject({ kind: 'recovery_pending', reason: 'not_started' });
    app.server.operations.delete('op-1');
    expect((await app.build()).kind).toBe('completed');
    expect(app.server.posts.at(-1)?.id).toBe('op-1');
  });

  test('a build the server gave up on says so, once', async () => {
    const app = await interrupted(false);
    app.server.operations.set('op-1', { status: 'failed', plan: null });
    expect(await app.reconcile()).toMatchObject({ kind: 'failed', retryable: true });
    expect(await app.reconcile()).toEqual({ kind: 'none' });
  });

  test('a refusal that is not the API’s own (a proxy or sign-in page) settles nothing', async () => {
    for (const status of [400, 404, 409, 422]) {
      const app = fresh();
      app.server.onPost = [
        () => {
          throw httpError(status, null);
        },
      ];
      expect(await app.build()).toMatchObject({ kind: 'recovery_pending', reason: 'unreachable' });
      app.server.statusFault = () => httpError(404, '<html>');
      app.server.tripFault = () => httpError(404, null);
      expect((await app.reconcile()).kind).toBe('recovery_pending');
      expect(app.device.records()).toHaveLength(1);
    }
  });

  test('a payment or rate refusal keeps the id in case the first send landed', async () => {
    for (const status of [402, 429, 500]) {
      const app = fresh();
      app.server.onPost = [
        () => {
          throw httpError(status);
        },
      ];
      expect((await app.build()).kind).toBe('failed');
      expect(app.device.records()).toHaveLength(1);
      await app.build();
      expect(new Set(app.server.posts.map((p) => p.id)).size).toBe(1);
    }
  });

  test('request costs: a normal build is a send and a trip read, nothing pending is none, a recovery is two reads', async () => {
    const app = fresh();
    await app.build();
    /* PR99-12: the trip read that confirms the plan is current is made here,
       in place of the trip refetch the screen used to make after every build,
       so the app's total for a build is unchanged at two requests. */
    expect([app.server.posts.length, app.server.statusCalls.length, app.server.tripCalls]).toEqual([1, 0, 1]);
    await app.reconcile();
    expect([app.server.posts.length, app.server.statusCalls.length, app.server.tripCalls]).toEqual([1, 0, 1]);

    const lost = (await interrupted(true)).restart();
    const before = [lost.server.posts.length, lost.server.statusCalls.length, lost.server.tripCalls];
    await lost.reconcile();
    expect([lost.server.posts.length - before[0], lost.server.statusCalls.length - before[1], lost.server.tripCalls - before[2]]).toEqual([0, 1, 1]);
  });
});
