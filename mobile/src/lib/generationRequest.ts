/**
 * Building a plan without building it twice.
 *
 * A build can take long enough for the connection to drop before the answer
 * arrives, even though the server finished. Tapping again would then start a
 * second build. So every intended build carries one operation id, and after a
 * dropped answer the app asks the server about that operation id, and only
 * that one, before sending anything again:
 *
 * - completed → the server names the itinerary this operation made: use it;
 * - in progress → wait and ask again; never send a second build meanwhile;
 * - failed or unknown → send the same operation id again. The server replays
 *   a finished build for that id, or says it is still running, so the retry
 *   cannot create a second plan.
 *
 * A change in the trip's current itinerary is never taken as proof: another
 * device, a manual edit or another build could have caused it.
 *
 * Errors that are answers (validation, payment, a stale plan, a plan that
 * failed its own checks, an id reused for a different request) are thrown as
 * they are: retrying them blindly would hide a real reason from the traveller.
 */

export type ErrorLike = { status?: number; body?: unknown };

export type OperationStatus = {
  status: 'completed' | 'in_progress' | 'failed' | 'unknown';
  itinerary_id: string | null;
  /** In progress, but its worker died: sending the same id again takes it over. */
  stale?: boolean;
};

export type GenerationDeps<T> = {
  /** Sends the build with this operation id. */
  post: (operationId: string) => Promise<T>;
  /** Asks the server where this operation id stands (scoped to traveller and trip). */
  operationStatus: (operationId: string) => Promise<OperationStatus>;
  operationId: string;
  wait?: (ms: number) => Promise<void>;
  /** Extra sends or status checks after the first send. */
  maxRetries?: number;
  retryDelayMs?: number;
};

export type SendOutcome<T> =
  | { kind: 'built'; result: T }
  | { kind: 'recovered'; itineraryId: string };

/** A response that never arrived, so the build may or may not have happened. */
export function isDroppedResponse(error: unknown): boolean {
  const status = (error as ErrorLike | null)?.status;

  return status === 0 || status === 408 || status === 502 || status === 503 || status === 504;
}

/** The server is still working on this same operation id (or a newer attempt took it over). */
export function isStillRunning(error: unknown): boolean {
  const e = error as ErrorLike | null;
  const code = (e?.body as { code?: string } | null | undefined)?.code;

  return e?.status === 409 && (code === 'generation_in_progress' || code === 'generation_superseded');
}

const sleep = (ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms));

/** What the server says this operation made, or null when it has not finished. */
async function confirmed(
  operationStatus: (operationId: string) => Promise<OperationStatus>,
  operationId: string,
): Promise<{ done: string | null; running: boolean }> {
  try {
    const status = await operationStatus(operationId);
    if (status.status === 'completed' && status.itinerary_id) return { done: status.itinerary_id, running: false };

    return { done: null, running: status.status === 'in_progress' };
  } catch {
    /* Unknown: resending the same id is still safe. */
    return { done: null, running: false };
  }
}

export async function generateWithRecovery<T>(deps: GenerationDeps<T>): Promise<SendOutcome<T>> {
  const wait = deps.wait ?? sleep;
  const maxRetries = deps.maxRetries ?? 2;
  const delay = deps.retryDelayMs ?? 3000;

  let lastError: unknown = null;
  let running = false;

  for (let attempt = 0; attempt <= maxRetries; attempt++) {
    if (attempt > 0) {
      /* The first re-check is immediate; later ones give the network time. */
      if (running || isStillRunning(lastError) || attempt > 1) await wait(delay);

      /* Ask before resending: the dropped build may have finished. */
      const status = await confirmed(deps.operationStatus, deps.operationId);
      if (status.done !== null) return { kind: 'recovered', itineraryId: status.done };
      running = status.running;
      if (running) continue;
    }

    try {
      return { kind: 'built', result: await deps.post(deps.operationId) };
    } catch (error) {
      if (!isDroppedResponse(error) && !isStillRunning(error)) throw error;
      lastError = error;
    }
  }

  /* One last question, so a build that finished during the final wait still counts. */
  const status = await confirmed(deps.operationStatus, deps.operationId);
  if (status.done !== null) return { kind: 'recovered', itineraryId: status.done };

  throw lastError ?? { status: 409, body: { code: 'generation_in_progress' } };
}

/** Shown only after a build has run this long, so quick builds stay quiet. */
export const SLOW_BUILD_AFTER_MS = 8000;

export const SLOW_BUILD_MESSAGE =
  'Still building. Each stop is checked against opening hours and travel time, which can take up to a minute. You can leave this screen and come back to it.';
