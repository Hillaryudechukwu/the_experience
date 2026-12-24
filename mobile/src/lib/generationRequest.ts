/**
 * Building a plan without building it twice.
 *
 * A build can take long enough for the connection to drop before the answer
 * arrives, even though the server finished. Tapping again would then start a
 * second build. So every intended build carries one operation id, and a
 * dropped answer is followed by a look at the saved trip before anything is
 * sent again:
 *
 * - a newer plan is already current → that was the answer, use it;
 * - nothing new yet → send the same operation id again. The server replays a
 *   finished build for that id, or says it is still running, so the retry
 *   cannot create a second plan.
 *
 * Errors that are answers (validation, payment, a stale plan, a plan that
 * failed its own checks) are thrown as they are: retrying them blindly would
 * hide a real reason from the traveller.
 */

export type ErrorLike = { status?: number; body?: unknown };

export type GenerationDeps<T> = {
  /** Sends the build with this operation id. */
  post: (operationId: string) => Promise<T>;
  /** The id of the trip's current itinerary, as saved now. */
  currentItineraryId: () => Promise<string | null>;
  /**
   * The current itinerary id, read from the server just before this build.
   * Undefined when it could not be read: then a lost answer is only ever
   * resent (the server replays it), never inferred from what is saved, because
   * an old plan would look like a new one.
   */
  previousItineraryId: string | null | undefined;
  operationId: string;
  wait?: (ms: number) => Promise<void>;
  /** Extra sends after the first one. */
  maxRetries?: number;
  retryDelayMs?: number;
};

export type GenerationOutcome<T> =
  | { kind: 'built'; result: T }
  | { kind: 'recovered'; itineraryId: string };

/** A response that never arrived, so the build may or may not have happened. */
export function isDroppedResponse(error: unknown): boolean {
  const status = (error as ErrorLike | null)?.status;

  return status === 0 || status === 408 || status === 502 || status === 503 || status === 504;
}

/** The server is still working on this same operation id. */
export function isStillRunning(error: unknown): boolean {
  const e = error as ErrorLike | null;
  const code = (e?.body as { code?: string } | null | undefined)?.code;

  return e?.status === 409 && code === 'generation_in_progress';
}

const sleep = (ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms));

export async function generateWithRecovery<T>(deps: GenerationDeps<T>): Promise<GenerationOutcome<T>> {
  const wait = deps.wait ?? sleep;
  const maxRetries = deps.maxRetries ?? 2;
  const delay = deps.retryDelayMs ?? 3000;

  let lastError: unknown = null;

  for (let attempt = 0; attempt <= maxRetries; attempt++) {
    if (attempt > 0) {
      /* Look before resending: the dropped build may have finished. */
      let current: string | null = null;
      try {
        current = await deps.currentItineraryId();
      } catch {
        current = null;
      }

      if (deps.previousItineraryId !== undefined && current !== null && current !== deps.previousItineraryId) {
        return { kind: 'recovered', itineraryId: current };
      }

      if (isStillRunning(lastError)) await wait(delay);
    }

    try {
      return { kind: 'built', result: await deps.post(deps.operationId) };
    } catch (error) {
      if (!isDroppedResponse(error) && !isStillRunning(error)) throw error;
      lastError = error;
    }
  }

  /* One last look, so a build that finished during the final wait still counts. */
  try {
    const current = await deps.currentItineraryId();
    if (deps.previousItineraryId !== undefined && current !== null && current !== deps.previousItineraryId) {
      return { kind: 'recovered', itineraryId: current };
    }
  } catch {
    /* fall through to the honest failure below */
  }

  throw lastError;
}

/** Shown only after a build has run this long, so quick builds stay quiet. */
export const SLOW_BUILD_AFTER_MS = 8000;

export const SLOW_BUILD_MESSAGE =
  'Still building. Each stop is checked against opening hours and travel time, which can take up to a minute. Keep this screen open.';
