import React from 'react';
import { View } from 'react-native';

import type { useGenerationRecovery } from '../api/generation';
import { useAnnounce } from '../lib/useAnnounce';
import { buildFailureMessage } from '../lib/useBuildPlan';
import type { Reconciliation } from '../lib/generationRecovery';
import { space } from '../theme';
import { Button, Note } from './primitives';

type Action = 'check' | 'build' | 'latest' | 'sign_in';
type Notice = { message: string; tone: 'info' | 'warning'; action?: { label: string; does: Action } };

/** What an unsettled build means for the traveller, and the one useful thing to do about it. */
export function generationNotice(outcome: Reconciliation): Notice | null {
  switch (outcome.kind) {
    case 'in_progress':
      return {
        tone: 'info',
        message: 'Your plan is still being built. You can leave this screen; it will be here when you come back.',
        action: { label: 'Check again', does: 'check' },
      };
    case 'recovery_pending':
      switch (outcome.reason) {
        case 'not_retrieved':
          return {
            tone: 'warning',
            message:
              "Your plan has been created, but we couldn't confirm the latest version. We'll check again when you reconnect.",
            action: { label: 'Check again', does: 'check' },
          };
        case 'signed_out':
          return {
            tone: 'warning',
            message: 'Your sign-in has expired. Sign in again and we will check on your plan.',
            action: { label: 'Sign in', does: 'sign_in' },
          };
        case 'not_started':
          return {
            tone: 'warning',
            message: 'Your last plan was not finished. Try again and we will pick it up from there.',
            action: { label: 'Try again', does: 'build' },
          };
        default:
          return {
            tone: 'warning',
            message:
              "We couldn't reconnect to check your plan. Your request may still be processing. Try checking again when you're online.",
            action: { label: 'Check again', does: 'check' },
          };
      }
    case 'superseded':
      return {
        tone: 'info',
        message: "Your plan was updated elsewhere. We've kept the latest version available for you.",
        action: { label: 'View latest plan', does: 'latest' },
      };
    case 'failed':
      return {
        tone: 'warning',
        message: buildFailureMessage(outcome.error),
        ...(outcome.retryable ? { action: { label: 'Try again', does: 'build' as const } } : {}),
      };
    default:
      return null;
  }
}

/** Shown wherever a plan can be built. Announced, because nothing else on screen moves. */
export function GenerationNotice({
  recovery,
  sending,
  onBuild,
  onViewLatest,
  onSignIn,
}: {
  recovery: ReturnType<typeof useGenerationRecovery>;
  /** This screen is sending a build itself and already says so. */
  sending: boolean;
  onBuild: () => void;
  onViewLatest: () => void;
  onSignIn: () => void;
}) {
  const notice = sending ? null : generationNotice(recovery.outcome);
  useAnnounce(notice?.message);

  const act: Record<Action, () => void> = {
    check: () => void recovery.checkAgain(),
    build: () => {
      recovery.dismiss();
      onBuild();
    },
    latest: () => {
      recovery.dismiss();
      onViewLatest();
    },
    sign_in: onSignIn,
  };
  const action = notice?.action;

  return (
    <View accessibilityLiveRegion="polite">
      {notice ? (
        <View style={{ gap: space.xs, marginTop: space.sm }}>
          <Note tone={notice.tone}>{notice.message}</Note>
          {action ? (
            <Button
              label={action.label}
              tone="secondary"
              loading={action.does === 'check' && recovery.checking}
              onPress={act[action.does]}
            />
          ) : null}
        </View>
      ) : null}
    </View>
  );
}
