import type { Itinerary, Trip } from '../api/types';
import {
  generateWithRecovery,
  isDroppedResponse,
  isStillRunning,
  type ErrorLike,
  type OperationStatus,
} from './generationRequest';
import type { ItineraryAdoption } from './itineraryFreshness';
import {
  fingerprint,
  OperationNotSaved,
  type GenerationOperationStore,
  type PendingGenerationOperation,
} from './generationOperations';

/**
 * What became of a build. Only `completed` and `recovered` are a plan the
 * traveller asked for and can see; nothing here resolves to an empty success.
 */
export type GenerationOutcome =
  | { kind: 'completed'; itinerary: Itinerary }
  /** Finished earlier, but its answer was lost; this is that same plan. */
  | { kind: 'recovered'; itinerary: Itinerary }
  /** Finished, but the trip has moved on to a different plan since. */
  | { kind: 'superseded'; operationItineraryId: string; currentItineraryId: string | null }
  | { kind: 'in_progress'; operationId: string }
  | { kind: 'recovery_pending'; operationId: string; reason: PendingReason }
  /** Nothing was sent: the device could not note the build down first. */
  | { kind: 'not_saved' }
  | { kind: 'failed'; error: unknown; retryable: boolean }
  /** The account changed meanwhile. The answer belongs to somebody else now. */
  | { kind: 'account_changed' };

export type PendingReason =
  /** Nobody answered, or the server could not say. */
  | 'unreachable'
  /** The plan exists, but reading it back failed. */
  | 'not_retrieved'
  /** The sign-in has expired, so the server will not say. */
  | 'signed_out'
  /** The server has nothing running for it: sending the same id again is safe. */
  | 'not_started';

export type Reconciliation = GenerationOutcome | { kind: 'none' };

export type Actor = {
  scope: string;
  /** False once this device is signed in as somebody else. */
  isCurrent: () => boolean;
};

export type GenerationTransport = {
  post: (tripId: string, body: Record<string, unknown>, operationId: string) => Promise<Itinerary>;
  status: (tripId: string, operationId: string) => Promise<OperationStatus>;
  trip: (tripId: string) => Promise<Trip>;
};

/** A trip the server just reported, when it was asked for, and for whom. */
export type ReadTrip = { trip: Trip; readStartedAt: number; isCurrent: () => boolean };

export type BuildRequest = {
  tripId: string;
  body?: Record<string, unknown>;
  journeyRevision: string | null;
  allowUnsaved?: boolean;
};

class AccountChanged extends Error {}

/** Thrown for a build whose trip is no longer there. */
export class TripGone extends Error {
  constructor() {
    super('This trip is no longer available.');
  }
}

/** Thrown for a build the server says it could not finish. */
export class GenerationNotFinished extends Error {
  constructor() {
    super('That plan could not be finished. Nothing was changed, so you can try again.');
  }
}

const statusOf = (error: unknown) => (error as ErrorLike | null)?.status;
const isSignedOut = (error: unknown) =>
  statusOf(error) === 401 || (error as { sessionExpired?: boolean } | null)?.sessionExpired === true;

/** Said by the API itself, rather than by something in between with a page of its own. */
function isFromApi(error: unknown): boolean {
  const body = (error as ErrorLike | null)?.body;

  return typeof body === 'object' && body !== null;
}

/**
 * Whether an error settles the build. A refusal about this request does; one
 * about the caller, the rate or the server says nothing about an earlier send.
 */
function isDefinitive(error: unknown): boolean {
  const status = statusOf(error);

  return !isSignedOut(error) && isFromApi(error) && (status === 404 || status === 409 || status === 410 || status === 422 || status === 400);
}

function isItinerary(value: unknown): value is Itinerary {
  const plan = value as Partial<Itinerary> | null | undefined;

  return typeof plan?.id === 'string' && Array.isArray(plan.days);
}

export class GenerationRecoveryService {
  private readonly running = new Map<string, Promise<GenerationOutcome>>();

  constructor(
    private readonly store: GenerationOperationStore,
    private readonly transport: GenerationTransport,
    /** Who is signed in now, for a call made during `session`. */
    private readonly currentActor: (session: number) => Promise<Actor>,
    /**
     * Put the trip as the server just reported it on screen, unless something
     * newer is there already, and say which plan is there now. Runs before the
     * record is dropped, and only with a trip whose plan is current. Writes
     * nothing once `isCurrent` says no.
     */
    private readonly adopt: (tripId: string, found: ReadTrip) => ItineraryAdoption | Promise<ItineraryAdoption>,
    private readonly timing: { wait?: (ms: number) => Promise<void>; retryDelayMs?: number } = {},
  ) {}

  /**
   * Build a plan, or pick up the one already being built for this request.
   *
   * `session` names the signed-in session. It and the request identify the
   * build before anything is awaited, so a second tap joins the first even
   * while storage is still being read.
   */
  build(session: number, request: BuildRequest): Promise<GenerationOutcome> {
    const requestFingerprint = fingerprint(request.body ?? {});
    const intent = `${session}|${request.tripId}|${requestFingerprint}|${request.journeyRevision ?? ''}`;
    const joined = this.running.get(intent);
    if (joined) return joined;

    const attempt = this.start(session, request, requestFingerprint).finally(() => {
      if (this.running.get(intent) === attempt) this.running.delete(intent);
    });
    this.running.set(intent, attempt);

    return attempt;
  }

  /**
   * Settle whatever an earlier run of the app left open for this trip. Asks,
   * and reads back; it never starts a build. With nothing open it costs one
   * storage read and no request.
   */
  async reconcile(session: number, tripId: string): Promise<Reconciliation> {
    const actor = await this.currentActor(session);
    if (!actor.isCurrent()) return { kind: 'none' };
    const record = await this.store.latest(actor.scope, tripId);
    if (!record) return { kind: 'none' };

    /* This runtime is already on it; asking as well would only race it. */
    const mine = `${session}|${tripId}|`;
    if ([...this.running.keys()].some((intent) => intent.startsWith(mine))) {
      return { kind: 'in_progress', operationId: record.operationId };
    }

    const found = await this.lookUp(actor, record);
    if (found === 'not_finished') {
      await this.store.settle(record);
      return { kind: 'failed', error: new GenerationNotFinished(), retryable: true };
    }
    if (found !== 'resend') return found;

    /* The server has nothing for it. Old enough, and it is simply over. */
    if (this.store.isExpired(record)) {
      await this.store.settle(record);
      return { kind: 'none' };
    }
    await this.store.update(record, { state: 'recovery_pending' });

    return { kind: 'recovery_pending', operationId: record.operationId, reason: 'not_started' };
  }

  private async start(session: number, request: BuildRequest, requestFingerprint: string): Promise<GenerationOutcome> {
    const actor = await this.currentActor(session);
    if (!actor.isCurrent()) return { kind: 'account_changed' };
    const claim = () =>
      this.store.claim({
        actorScope: actor.scope,
        tripId: request.tripId,
        requestFingerprint,
        journeyRevision: request.journeyRevision,
        allowUnsaved: request.allowUnsaved,
      });

    try {
      let { record, existing } = await claim();

      if (existing) {
        /* It may have finished, or still be running: ask before sending. */
        const found = await this.lookUp(actor, record);
        if (found !== 'resend' && found !== 'not_finished') return found;

        if (this.store.isExpired(record)) {
          await this.store.settle(record);
          ({ record } = await claim());
        }
      }

      return await this.send(actor, record, request.body ?? {});
    } catch (error) {
      if (error instanceof OperationNotSaved) return { kind: 'not_saved' };
      throw error;
    }
  }

  private async send(actor: Actor, record: PendingGenerationOperation, body: Record<string, unknown>): Promise<GenerationOutcome> {
    const { tripId, operationId } = record;
    /* A retry would go out signed as whoever is signed in by then. */
    const asSameActor = <T>(call: () => Promise<T>): Promise<T> =>
      actor.isCurrent() ? call() : Promise.reject(new AccountChanged());

    if (!actor.isCurrent()) return { kind: 'account_changed' };
    await this.store.update(record, { state: 'submitted' });

    try {
      const sent = await generateWithRecovery<Itinerary>({
        operationId,
        post: (id) => asSameActor(() => this.transport.post(tripId, body, id)),
        operationStatus: (id) => asSameActor(() => this.transport.status(tripId, id)),
        wait: this.timing.wait,
        retryDelayMs: this.timing.retryDelayMs,
      });
      if (!actor.isCurrent()) return { kind: 'account_changed' };
      if (sent.kind === 'recovered') return await this.reconcilePublishedItinerary(actor, record, sent.itineraryId, 'recovery');

      const plan = sent.result;
      if (!isItinerary(plan)) return await this.pending(record, 'unreachable');

      /* PR99-12: an answer says which plan this build made, not what the trip
         holds now. It can arrive after another device has published, still
         saying is_current: true. The trip is read before anything is shown. */
      return await this.reconcilePublishedItinerary(actor, record, plan.id, 'direct');
    } catch (error) {
      if (error instanceof AccountChanged || !actor.isCurrent()) return { kind: 'account_changed' };
      if (isStillRunning(error)) {
        await this.store.update(record, { state: 'in_progress' });
        return { kind: 'in_progress', operationId };
      }
      if (isDroppedResponse(error)) return this.pending(record, 'unreachable');
      if (isSignedOut(error)) return this.pending(record, 'signed_out');
      /* A refusal nobody can read says nothing about the build. */
      if (!isFromApi(error)) return this.pending(record, 'unreachable');
      if (isDefinitive(error)) {
        await this.store.settle(record);
        return { kind: 'failed', error, retryable: statusOf(error) !== 404 };
      }

      /* Refused for another reason (payment, rate, a server fault). Keep the
         id: an earlier send may have landed, and it is safe to reuse. */
      await this.store.update(record, { state: 'recovery_pending' });

      return { kind: 'failed', error, retryable: true };
    }
  }

  /**
   * What the server knows about a build from before. 'resend' means it has
   * nothing for this id and 'not_finished' that the attempt failed: in both
   * cases sending the same id again is safe.
   */
  private async lookUp(
    actor: Actor,
    record: PendingGenerationOperation,
  ): Promise<GenerationOutcome | 'resend' | 'not_finished'> {
    if (record.state === 'completed_pending_reconciliation' && record.itineraryId) {
      return this.reconcilePublishedItinerary(actor, record, record.itineraryId, 'recovery');
    }

    let status: OperationStatus;
    try {
      status = await this.transport.status(record.tripId, record.operationId);
    } catch (error) {
      if (!actor.isCurrent()) return { kind: 'account_changed' };
      if (isSignedOut(error)) return this.pending(record, 'signed_out');
      if (statusOf(error) !== 404 || !isFromApi(error)) return this.pending(record, 'unreachable');

      /* No such trip, or a server without this endpoint. The trip tells which. */
      try {
        await this.transport.trip(record.tripId);
      } catch (cause) {
        if (!actor.isCurrent()) return { kind: 'account_changed' };
        if (isSignedOut(cause)) return this.pending(record, 'signed_out');
        if (statusOf(cause) !== 404 || !isFromApi(cause)) return this.pending(record, 'unreachable');
        await this.store.settle(record);
        return { kind: 'failed', error: new TripGone(), retryable: false };
      }

      return 'resend';
    }

    if (!actor.isCurrent()) return { kind: 'account_changed' };

    switch (status.status) {
      case 'completed':
        return status.itinerary_id
          ? this.reconcilePublishedItinerary(actor, record, status.itinerary_id, 'recovery')
          : this.pending(record, 'unreachable');
      case 'in_progress':
        if (status.stale) return 'resend';
        await this.store.update(record, { state: 'in_progress' });
        return { kind: 'in_progress', operationId: record.operationId };
      case 'failed':
        return 'not_finished';
      case 'unknown':
        return 'resend';
      default:
        /* A status from a newer server is not permission to build again. */
        return this.pending(record, 'unreachable');
    }
  }

  /**
   * The one place a finished build becomes something on screen. The operation
   * made `expectedItineraryId`; the trip, read now, says which plan is
   * current. Only that current plan is ever shown, and the record goes only
   * once it has been.
   *
   * The outcome is about the plan the app holds afterwards, not the one just
   * read: something newer may have arrived while the read travelled (PR99-14).
   *
   * `source` says whether the build's own answer arrived
   * (`completed`) or this is a check after it was lost (`recovered`).
   *
   * The id is written down first, so a restart, a lost connection or an
   * unreadable answer resumes here without sending the build again.
   */
  private async reconcilePublishedItinerary(
    actor: Actor,
    record: PendingGenerationOperation,
    expectedItineraryId: string,
    source: 'direct' | 'recovery',
  ): Promise<GenerationOutcome> {
    const itineraryId = expectedItineraryId;
    await this.store.update(record, { state: 'completed_pending_reconciliation', itineraryId });

    let trip: Trip;
    const readStartedAt = Date.now();
    try {
      trip = await this.transport.trip(record.tripId);
    } catch (error) {
      if (!actor.isCurrent()) return { kind: 'account_changed' };
      if (isSignedOut(error)) return this.keep(record, 'signed_out');
      if (statusOf(error) === 404 && isFromApi(error)) {
        await this.store.settle(record);
        return { kind: 'failed', error: new TripGone(), retryable: false };
      }

      return this.keep(record, 'not_retrieved');
    }

    if (!actor.isCurrent()) return { kind: 'account_changed' };
    /* An answer about some other trip, or without a plan, settles nothing.
       Nor does one whose plan says it is not current (PR99-13): the trip
       endpoint returns only the current plan, so that answer is inconsistent
       and is checked again later rather than shown. A plan without the flag
       (an older API) is the current one. */
    if (trip?.id !== record.tripId || !isItinerary(trip.itinerary) || trip.itinerary.is_current === false) {
      return this.keep(record, 'not_retrieved');
    }

    let adoption: ItineraryAdoption;
    try {
      adoption = await this.adopt(record.tripId, { trip, readStartedAt, isCurrent: actor.isCurrent });
    } catch {
      /* The build is done; only showing it failed. The next check reads again. */
      adoption = { kind: 'unverified' };
    }
    if (!actor.isCurrent()) return { kind: 'account_changed' };
    if (adoption.kind === 'unverified' || !isItinerary(adoption.itinerary)) return this.keep(record, 'not_retrieved');

    const { itinerary } = adoption;
    await this.store.settleThrough(record);
    if (!actor.isCurrent()) return { kind: 'account_changed' };

    if (itinerary.id !== itineraryId) {
      return { kind: 'superseded', operationItineraryId: itineraryId, currentItineraryId: itinerary.id };
    }

    return source === 'direct' ? { kind: 'completed', itinerary } : { kind: 'recovered', itinerary };
  }

  private async pending(record: PendingGenerationOperation, reason: PendingReason): Promise<GenerationOutcome> {
    await this.store.update(record, { state: 'recovery_pending' });

    return this.keep(record, reason);
  }

  private keep(record: PendingGenerationOperation, reason: PendingReason): GenerationOutcome {
    return { kind: 'recovery_pending', operationId: record.operationId, reason };
  }
}
