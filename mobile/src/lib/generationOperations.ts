/**
 * The builds this device is still waiting to hear about, kept across restarts.
 *
 * A build's operation id is what lets the server hand back the plan it already
 * made instead of making another. Held only in memory, it was lost with the
 * tab or the app, and the next tap built a second plan. So the id is written
 * down before the request is sent and kept until the outcome is settled.
 *
 * What is stored is opaque: ids, a fingerprint of the request, and times.
 * Never tokens, names, ages, places or the plan itself. Records are filed by
 * account and trip, and are only ever a hint: the server decides what an
 * operation did and who may ask about it.
 */

export type KeyValueStore = {
  getItem(key: string): Promise<string | null>;
  setItem(key: string, value: string): Promise<void>;
  removeItem(key: string): Promise<void>;
  getAllKeys(): Promise<readonly string[]>;
};

export type OperationState =
  | 'prepared'
  | 'submitted'
  | 'in_progress'
  | 'recovery_pending'
  | 'completed_pending_reconciliation';

export type PendingGenerationOperation = {
  schemaVersion: 1;
  operationId: string;
  actorScope: string;
  tripId: string;
  /** Which request this is, whatever order its fields were written in. */
  requestFingerprint: string;
  /** The trip details the build was asked for; null when they were not known. */
  journeyRevision: string | null;
  state: OperationState;
  createdAt: string;
  updatedAt: string;
  expiresAt: string;
  /** Set once the server has confirmed what this operation made. */
  itineraryId?: string;
};

const SCHEMA_VERSION = 1;
const PREFIX = 'experience.generation.v1:';

/**
 * The server keeps operation ids indefinitely, so this never outlives it. An
 * expired record is still checked with the server before anything new is built.
 */
export const OPERATION_TTL_MS = 7 * 24 * 60 * 60 * 1000;

const STATES: readonly OperationState[] = [
  'prepared',
  'submitted',
  'in_progress',
  'recovery_pending',
  'completed_pending_reconciliation',
];

/** The device refused to save the record, so a restart would forget the build. */
export class OperationNotSaved extends Error {
  constructor() {
    super('The pending build could not be saved on this device.');
  }
}

function canonical(value: unknown): unknown {
  if (Array.isArray(value)) return value.map(canonical);
  if (value === null || typeof value !== 'object') return value;

  return Object.fromEntries(
    Object.entries(value as Record<string, unknown>)
      .filter(([, entry]) => entry !== undefined)
      .sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0))
      .map(([key, entry]) => [key, canonical(entry)]),
  );
}

/** cyrb53: short and stable. It tells records apart; it protects nothing. */
function hash(text: string, seed: number): string {
  let a = 0xdeadbeef ^ seed;
  let b = 0x41c6ce57 ^ seed;
  for (let i = 0; i < text.length; i++) {
    const code = text.charCodeAt(i);
    a = Math.imul(a ^ code, 2654435761);
    b = Math.imul(b ^ code, 1597334677);
  }
  a = Math.imul(a ^ (a >>> 16), 2246822507) ^ Math.imul(b ^ (b >>> 13), 3266489909);
  b = Math.imul(b ^ (b >>> 16), 2246822507) ^ Math.imul(a ^ (a >>> 13), 3266489909);

  return (4294967296 * (2097151 & b) + (a >>> 0)).toString(16).padStart(14, '0');
}

/** The same for equal values, whatever order their keys were written in. */
export function fingerprint(value: unknown): string {
  const text = JSON.stringify(canonical(value)) ?? 'undefined';

  return hash(text, 0) + hash(text, 1);
}

function isRecord(value: unknown, actorScope: string, tripId: string): value is PendingGenerationOperation {
  if (value === null || typeof value !== 'object') return false;
  const r = value as Partial<Record<keyof PendingGenerationOperation, unknown>>;
  const isTime = (time: unknown) => typeof time === 'string' && !Number.isNaN(Date.parse(time));

  return (
    r.schemaVersion === SCHEMA_VERSION &&
    typeof r.operationId === 'string' &&
    r.operationId.length > 0 &&
    r.operationId.length <= 100 &&
    r.actorScope === actorScope &&
    r.tripId === tripId &&
    typeof r.requestFingerprint === 'string' &&
    (r.journeyRevision === null || typeof r.journeyRevision === 'string') &&
    STATES.includes(r.state as OperationState) &&
    isTime(r.createdAt) &&
    isTime(r.updatedAt) &&
    isTime(r.expiresAt) &&
    (r.itineraryId === undefined || typeof r.itineraryId === 'string')
  );
}

/** Runs one task at a time per name, in this runtime and across browser tabs. */
export type Lock = <T>(name: string, task: () => Promise<T>) => Promise<T>;

type WebLocks = { request<T>(name: string, task: () => Promise<T>): Promise<T> };

export function createLock(webLocks: WebLocks | undefined): Lock {
  const tails = new Map<string, Promise<unknown>>();

  return <T>(name: string, task: () => Promise<T>): Promise<T> => {
    const guarded = () => (webLocks ? webLocks.request(name, task) : task());
    const run = (tails.get(name) ?? Promise.resolve()).then(guarded, guarded);
    const tail = run.catch(() => undefined);
    tails.set(name, tail);
    void tail.then(() => {
      if (tails.get(name) === tail) tails.delete(name);
    });

    return run;
  };
}

export type ClaimRequest = {
  actorScope: string;
  tripId: string;
  requestFingerprint: string;
  journeyRevision: string | null;
  /** The traveller chose to build although the device cannot save the record. */
  allowUnsaved?: boolean;
};

export class GenerationOperationStore {
  /** Records the device would not save: they still protect this session. */
  private readonly unsaved = new Map<string, PendingGenerationOperation[]>();
  /** Keys that could not be read last time, so a save there cannot be relied on. */
  private readonly unreadable = new Set<string>();

  constructor(
    private readonly storage: KeyValueStore,
    private readonly lock: Lock,
    private readonly newId: () => string,
    private readonly now: () => number = Date.now,
  ) {}

  /**
   * The unresolved operation for this request, or a new one, saved.
   *
   * Reading and writing happen under one lock, so two taps, or two tabs,
   * asking for the same build are given the same id.
   */
  async claim(request: ClaimRequest): Promise<{ record: PendingGenerationOperation; existing: boolean }> {
    const { actorScope, tripId, requestFingerprint, journeyRevision } = request;

    return this.exclusive(actorScope, tripId, async () => {
      const records = await this.read(actorScope, tripId, request.allowUnsaved === true);
      const match = records.find(
        (record) =>
          record.requestFingerprint === requestFingerprint &&
          (record.journeyRevision === null || journeyRevision === null || record.journeyRevision === journeyRevision),
      );
      if (match) return { record: match, existing: true };

      const at = this.now();
      const record: PendingGenerationOperation = {
        schemaVersion: SCHEMA_VERSION,
        operationId: this.newId(),
        actorScope,
        tripId,
        requestFingerprint,
        journeyRevision,
        state: 'prepared',
        createdAt: new Date(at).toISOString(),
        updatedAt: new Date(at).toISOString(),
        expiresAt: new Date(at + OPERATION_TTL_MS).toISOString(),
      };

      await this.write(actorScope, tripId, [record, ...records], request.allowUnsaved === true);

      return { record, existing: false };
    });
  }

  /** The most recent build still waiting for an outcome. */
  async latest(actorScope: string, tripId: string): Promise<PendingGenerationOperation | null> {
    return (await this.read(actorScope, tripId, true))[0] ?? null;
  }

  /** Notes progress. Losing a note is harmless: the id is what matters. */
  async update(
    record: PendingGenerationOperation,
    change: Partial<Pick<PendingGenerationOperation, 'state' | 'itineraryId'>>,
  ): Promise<void> {
    await this.exclusive(record.actorScope, record.tripId, async () => {
      const records = await this.read(record.actorScope, record.tripId, true);
      if (!records.some((entry) => entry.operationId === record.operationId)) return;
      const updatedAt = new Date(this.now()).toISOString();
      await this.write(
        record.actorScope,
        record.tripId,
        records.map((entry) => (entry.operationId === record.operationId ? { ...entry, ...change, updatedAt } : entry)),
        true,
      );
    });
  }

  /** Forgets one operation whose outcome is settled. */
  async settle(record: PendingGenerationOperation): Promise<void> {
    await this.exclusive(record.actorScope, record.tripId, async () => {
      const records = await this.read(record.actorScope, record.tripId, true);
      await this.write(
        record.actorScope,
        record.tripId,
        records.filter((entry) => entry.operationId !== record.operationId),
        true,
      );
    });
  }

  /**
   * Forgets this operation and the ones asked for before it. Once a later
   * build is the trip's plan, the server refuses to publish an earlier one.
   */
  async settleThrough(record: PendingGenerationOperation): Promise<void> {
    await this.exclusive(record.actorScope, record.tripId, async () => {
      const records = await this.read(record.actorScope, record.tripId, true);
      const index = records.findIndex((entry) => entry.operationId === record.operationId);
      if (index >= 0) await this.write(record.actorScope, record.tripId, records.slice(0, index), true);
    });
  }

  isExpired(record: PendingGenerationOperation): boolean {
    return Date.parse(record.expiresAt) <= this.now();
  }

  /** A guest who signs in keeps their trips, so their pending builds move too. */
  async move(from: string, to: string): Promise<void> {
    if (from === to) return;
    for (const tripId of await this.trips(from)) {
      const records = await this.read(from, tripId, true);
      await this.exclusive(to, tripId, async () => {
        const held = await this.read(to, tripId, true);
        await this.write(to, tripId, [...held, ...records.map((record) => ({ ...record, actorScope: to }))], true);
      });
      await this.exclusive(from, tripId, () => this.write(from, tripId, [], true));
    }
  }

  /** Drops expired records left by other accounts on this device. */
  async prune(currentScope: string): Promise<void> {
    const keys = await this.storage.getAllKeys().catch(() => []);
    for (const key of keys) {
      if (!key.startsWith(PREFIX) || key.startsWith(this.key(currentScope, ''))) continue;
      const split = key.lastIndexOf('|');
      const scope = key.slice(PREFIX.length, split);
      const tripId = key.slice(split + 1);
      await this.exclusive(scope, tripId, async () => {
        const records = await this.read(scope, tripId, true);
        const live = records.filter((record) => !this.isExpired(record));
        if (live.length === 0 || live.length !== records.length) await this.write(scope, tripId, live, true);
      });
    }
  }

  /** Forgets everything held for one account or guest. */
  async forget(actorScope: string): Promise<void> {
    for (const tripId of await this.trips(actorScope)) {
      await this.exclusive(actorScope, tripId, () => this.write(actorScope, tripId, [], true));
    }
  }

  private async trips(actorScope: string): Promise<string[]> {
    const start = this.key(actorScope, '');
    const saved = await this.storage.getAllKeys().catch(() => []);
    const keys = new Set([...saved, ...this.unsaved.keys()].filter((key) => key.startsWith(start)));

    return [...keys].map((key) => key.slice(start.length));
  }

  private key(actorScope: string, tripId: string): string {
    return `${PREFIX}${actorScope}|${tripId}`;
  }

  private exclusive<T>(actorScope: string, tripId: string, task: () => Promise<T>): Promise<T> {
    return this.lock(this.key(actorScope, tripId), task);
  }

  /** Newest first. Anything unreadable, foreign or from another format is dropped. */
  private async read(actorScope: string, tripId: string, tolerant: boolean): Promise<PendingGenerationOperation[]> {
    const key = this.key(actorScope, tripId);
    const unsaved = this.unsaved.get(key) ?? [];

    let raw: string | null;
    try {
      raw = await this.storage.getItem(key);
      this.unreadable.delete(key);
    } catch {
      this.unreadable.add(key);
      /* Not knowing whether a build is pending is not the same as none. */
      if (!tolerant && unsaved.length === 0) throw new OperationNotSaved();
      return unsaved;
    }

    let saved: PendingGenerationOperation[] = [];
    try {
      const parsed: unknown = raw === null ? [] : JSON.parse(raw);
      if (Array.isArray(parsed)) saved = parsed.filter((entry) => isRecord(entry, actorScope, tripId));
    } catch {
      /* corrupt: the server still refuses to build one operation twice */
    }

    const known = new Set(unsaved.map((entry) => entry.operationId));

    return [...unsaved, ...saved.filter((entry) => !known.has(entry.operationId))];
  }

  private async write(
    actorScope: string,
    tripId: string,
    records: PendingGenerationOperation[],
    tolerant: boolean,
  ): Promise<void> {
    const key = this.key(actorScope, tripId);
    try {
      if (records.length === 0) await this.storage.removeItem(key);
      else await this.storage.setItem(key, JSON.stringify(records));
      if (records.length > 0 && this.unreadable.has(key)) this.unsaved.set(key, records);
      else this.unsaved.delete(key);
    } catch {
      if (!tolerant) throw new OperationNotSaved();
      if (records.length === 0) this.unsaved.delete(key);
      else this.unsaved.set(key, records);
    }
  }
}
