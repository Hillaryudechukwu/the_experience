import { useRef } from 'react';

import { ApiError, identityEpoch } from '../api/client';
import { useBuildItinerary, useGenerationRecovery, type BuildOutcome } from '../api/generation';
import { useCreateTrip } from '../api/hooks';
import { useSession } from '../store/session';
import { confirmAction } from './alert';

/** What to tell a traveller when a build is refused. Never an address or a status code. */
export function buildFailureMessage(cause: unknown): string {
  if (cause instanceof ApiError) {
    const code = (cause.body as { code?: string } | null)?.code;
    const answered = cause.status >= 400 && cause.status < 500 && cause.status !== 404;
    if (answered && (code || cause.status === 422)) return cause.message;
    if (cause.status === 0) return 'We could not connect. Check your connection and try again.';
    if (cause.status === 429) return 'That was a lot of requests at once. Wait a minute and try again.';

    return 'Something went wrong on our side. Your current plan is unchanged. Try again in a moment.';
  }

  return cause instanceof Error && cause.message ? cause.message : 'Try again.';
}

/**
 * The one way screens build a plan: create the trip if there is none, build
 * it, and know what is still open from before.
 *
 * `build` resolves to null when there was nothing to do (a second tap, or the
 * traveller declined), and rejects when the build was refused.
 */
export function useBuildPlan(journeyId: string | null, tripId: string | null) {
  const createTrip = useCreateTrip();
  const generate = useBuildItinerary();
  const recovery = useGenerationRecovery(tripId);
  const setTrip = useSession((state) => state.setTrip);
  /* isPending updates on the next render, so a fast double tap would pass it
     twice. The ref is set before anything is awaited. */
  const started = useRef(false);

  const sending = createTrip.isPending || generate.isPending;
  const building = sending || recovery.outcome.kind === 'in_progress';

  const attempt = async (allowUnsaved: boolean): Promise<BuildOutcome | null> => {
    if (started.current || building) return null;
    started.current = true;

    try {
      const session = identityEpoch();
      let id = tripId;

      if (!id) {
        if (!journeyId) return null;
        const created = await createTrip.mutateAsync(journeyId);
        if (identityEpoch() !== session) return { kind: 'account_changed' };
        await setTrip(created.id);
        id = created.id;
      }

      return await generate.mutateAsync({ tripId: id, allowUnsaved });
    } finally {
      started.current = false;
    }
  };

  const build = async (): Promise<BuildOutcome | null> => {
    const outcome = await attempt(false);
    if (outcome?.kind !== 'not_saved') return outcome;

    /* Nothing has been sent yet: whether to go on without a safety net is
       the traveller's decision, not ours. */
    return new Promise((resolve, reject) => {
      confirmAction(
        'Build without a safety net?',
        'This device could not save your request, usually because its storage is full. If the connection drops while we build, we may not be able to find this plan again.',
        {
          confirmLabel: 'Build anyway',
          cancelLabel: 'Not now',
          onConfirm: () => attempt(true).then(resolve, reject),
          onCancel: () => resolve(null),
        },
      );
    });
  };

  return { build, building, sending, recovery };
}
