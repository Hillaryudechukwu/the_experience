import { useEffect } from 'react';
import { useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';

import type { OperationStatus } from '../lib/generationRequest';
import {
  GenerationRecoveryService,
  type GenerationOutcome,
  type Reconciliation,
} from '../lib/generationRecovery';
import { useSession } from '../store/session';
import { actorScope, http, identityEpoch } from './client';
import { adoptReadTrip } from '../lib/itineraryFreshness';
import { pendingGenerations } from './generationStore';
import { keys } from './hooks';
import type { Itinerary, Journey, Trip } from './types';

/** A build that did not fail. Which kind it is decides what the traveller is told. */
export type BuildOutcome = Exclude<GenerationOutcome, { kind: 'failed' }>;

const services = new WeakMap<QueryClient, GenerationRecoveryService>();

function serviceFor(client: QueryClient): GenerationRecoveryService {
  const known = services.get(client);
  if (known) return known;

  const service = new GenerationRecoveryService(
    pendingGenerations,
    {
      post: (tripId, body, operationId) =>
        http
          .post<{ data: Itinerary }>(`/trips/${tripId}/generate-itinerary`, { ...body, operation_id: operationId })
          .then((answer) => answer.data),
      status: (tripId, operationId) =>
        http
          .get<{ data: OperationStatus }>(`/trips/${tripId}/generation-operations/${encodeURIComponent(operationId)}`)
          .then((answer) => answer.data),
      trip: (tripId) => http.get<{ data: Trip }>(`/trips/${tripId}`).then((answer) => answer.data),
    },
    async (session) => ({ scope: await actorScope(), isCurrent: () => identityEpoch() === session }),
    /* The cache moves only forward, and the outcome follows what it kept:
       see itineraryFreshness.ts (PR99-12, PR99-14). */
    (tripId, { trip, readStartedAt, isCurrent }) => adoptReadTrip(client, keys.trip(tripId), trip, readStartedAt, isCurrent),
  );
  services.set(client, service);

  return service;
}

/** Per account, so one traveller's progress is never read as another's. */
const recoveryKey = (tripId: string) => ['generation', identityEpoch(), tripId] as const;

/** When this app first saw each build waiting, to slow down and then stop asking. */
const waitingSince = new Map<string, number>();

/**
 * How long until the next look at a waiting build: often at first, then
 * rarely, then not until the traveller asks or comes back to the app. At most
 * about 35 requests for one build, however long it stays unanswered.
 */
export function nextCheckDelay(outcome: Reconciliation | undefined, now = Date.now()): number | false {
  if (!outcome) return false;
  const waiting =
    outcome.kind === 'in_progress' ||
    (outcome.kind === 'recovery_pending' && (outcome.reason === 'unreachable' || outcome.reason === 'not_retrieved'));
  if (!waiting) return false;

  const waited = now - (waitingSince.get(outcome.operationId) ?? now);
  if (waited < 15_000) return 3_000;
  if (waited < 60_000) return 5_000;

  return waited < 6 * 60_000 ? 15_000 : false;
}

function noteWaiting<T extends Reconciliation>(outcome: T): T {
  if (outcome.kind === 'in_progress' || outcome.kind === 'recovery_pending') {
    if (!waitingSince.has(outcome.operationId)) waitingSince.set(outcome.operationId, Date.now());
  }

  return outcome;
}

/**
 * Build a plan for a trip whose id is only known at call time.
 *
 * Resolves with what became of the build, which is not always a plan: check
 * `kind`. Rejects when the build was refused or failed.
 */
export function useBuildItinerary() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: async ({
      tripId,
      body,
      allowUnsaved,
    }: {
      tripId: string;
      body?: Record<string, unknown>;
      allowUnsaved?: boolean;
    }): Promise<BuildOutcome> => {
      const session = identityEpoch();
      const journeyId = useSession.getState().journeyId;
      const outcome = await serviceFor(client).build(session, {
        tripId,
        body,
        journeyRevision: (journeyId && client.getQueryData<Journey>(keys.journey(journeyId))?.revision) || null,
        allowUnsaved,
      });

      if (identityEpoch() !== session) return { kind: 'account_changed' };
      if (outcome.kind === 'failed') {
        client.setQueryData<Reconciliation>(recoveryKey(tripId), { kind: 'none' });
        throw outcome.error;
      }
      client.setQueryData<Reconciliation>(recoveryKey(tripId), noteWaiting(outcome));

      /* A finished outcome names the plan now in the cache (PR99-12, PR99-14),
         so nothing is read again here. */
      return outcome;
    },
  });
}

/** Said once, then kept on screen until the traveller has dealt with it. */
const isNotice = (outcome: Reconciliation | undefined) => outcome?.kind === 'superseded' || outcome?.kind === 'failed';

/**
 * What is still open for this trip from earlier: before a restart, a refresh,
 * a dropped connection, or time in the background. One query per trip, so
 * however many screens ask, there is one check at a time.
 */
export function useGenerationRecovery(tripId: string | null) {
  const client = useQueryClient();
  const ready = useSession((state) => state.ready);
  const key = recoveryKey(tripId ?? '');

  const query = useQuery<Reconciliation>({
    queryKey: key,
    enabled: ready && !!tripId,
    queryFn: async () => {
      const session = key[1];
      const found = noteWaiting(await serviceFor(client).reconcile(session, tripId!));
      if (identityEpoch() !== session) return { kind: 'none' };
      const shown = client.getQueryData<Reconciliation>(key);

      if (found.kind !== 'none' || !shown) return found;
      if (isNotice(shown)) return shown;
      /* It was waiting and now nothing is: another tab settled it. That tab
         has the plan; this one still has to read it. */
      if (shown.kind === 'in_progress' || shown.kind === 'recovery_pending') {
        await client.invalidateQueries({ queryKey: keys.trip(tripId!) });
      }

      return found;
    },
    retry: false,
    staleTime: 0,
    refetchOnMount: 'always',
    refetchOnWindowFocus: 'always',
    refetchOnReconnect: 'always',
    /* Offline is an answer here ("we could not check"), not a reason to wait. */
    networkMode: 'always',
    refetchInterval: (current) => nextCheckDelay(current.state.data),
  });

  return {
    outcome: query.data ?? ({ kind: 'none' } as Reconciliation),
    checking: query.isFetching,
    /** Ask again now, and resume regular checks. */
    checkAgain: async () => {
      const waiting = client.getQueryData<Reconciliation>(key);
      if (waiting && 'operationId' in waiting) waitingSince.delete(waiting.operationId);
      await query.refetch({ cancelRefetch: false });
    },
    dismiss: () => client.setQueryData<Reconciliation>(key, { kind: 'none' }),
  };
}

/** Settles an earlier build as soon as the app opens, whichever screen that is. */
export function GenerationRecoveryWatch() {
  const ready = useSession((state) => state.ready);
  const tripId = useSession((state) => state.tripId);
  useGenerationRecovery(tripId);

  useEffect(() => {
    if (ready) void actorScope().then((scope) => pendingGenerations.prune(scope)).catch(() => {});
  }, [ready]);

  return null;
}
