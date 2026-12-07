import React from 'react';
import { Redirect } from 'expo-router';

import { useEntitlement } from '../src/api/hooks';
import { Gutter, LoadFailure, Loading, Screen } from '../src/components/primitives';
import { useSession } from '../src/store/session';

export default function Gate() {
  const { ready, onboarded } = useSession();
  const { data: entitlement, isLoading, isFetching, isError, refetch } = useEntitlement();

  /*
   * Onboarding is free, so it is decided first and without waiting on the
   * entitlement — somebody who has not set a destination has nothing to buy
   * a month for.
   */
  if (ready && !onboarded) {
    return <Redirect href="/onboarding" />;
  }

  /* Never guess. Showing the tabs and snatching them back on a 402, or
     showing a paywall to somebody who has paid, are both worse than a
     moment of nothing. Sign-in refetches the entitlement before it routes
     here (afterSignIn in api/hooks), so a guest denial is never read as the
     signed-in answer. Wait whenever there is no answer yet and one is on its
     way (isLoading is false for an error state that is refetching), but not
     on background refetches of an answer we have. */
  if (!ready || isLoading || (entitlement === undefined && isFetching)) {
    return (
      <Screen scroll={false} contentStyle={{ justifyContent: 'center' }}>
        <Loading />
      </Screen>
    );
  }

  /* No answer at all (a failed check with nothing cached leaves the query
     in error with no data) is not a "no" — do not send somebody who may
     have paid to the paywall on a network blip. */
  if (entitlement === undefined && isError) {
    return (
      <Screen>
        <Gutter>
          <LoadFailure title="We couldn't check your access" onRetry={() => refetch()} />
        </Gutter>
      </Screen>
    );
  }

  return <Redirect href={entitlement?.can_use ? '/(tabs)' : '/paywall'} />;
}
