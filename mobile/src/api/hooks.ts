import { isCancelledError, keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { ApiError, clearIdentity, http, setAuthToken } from './client';
import { useAppLock } from '../store/appLock';
import { showAlert } from '../lib/alert';
import type {
  AssistantReply,
  Destination,
  DestinationActivation,
  DestinationDetail,
  DestinationImport,
  DateNightOptions,
  DateNightSave,
  DateNightSaved,
  DateNightResponse,
  DiscoveryResponse,
  ExperienceCard,
  ExploreCityResponse,
  ExploreRange,
  ExperienceDetail,
  ExperienceDna,
  Itinerary,
  Journey,
  Passport,
  ProviderAvailability,
  TravellerProfile,
  UncoveredPlace,
  Trip,
} from './types';
import { discoveryPayload, useSession } from '../store/session';
import { generateWithRecovery, isDroppedResponse, isStillRunning, type OperationStatus } from '../lib/generationRequest';
import {
  MismatchBudget,
  PlanIdentityMismatch,
  PlanScopeChanged,
  isStaleRevision,
  planIdentity,
  reviewMatches,
  sameIdentity,
  type PlanCheckResult,
  type PlanIdentity,
  type PlanReview,
} from './planCheck';

/** Stable per-intent key so a retried tap cannot create a second booking. */
export function newIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }

  return `idem-${Date.now()}-${Math.random().toString(36).slice(2, 11)}`;
}

const wrapped = <T>(p: Promise<{ data: T }>) => p.then((r) => r.data);

export const keys = {
  destinations: (q?: string, worldwide = false) => ['destinations', q ?? '', worldwide] as const,
  destination: (slug: string) => ['destination', slug] as const,
  destinationImport: (id: string) => ['destination-import', id] as const,
  profile: () => ['profile'] as const,
  entitlement: () => ['entitlement', entitlementScope] as const,
  dna: () => ['dna'] as const,
  journey: (id: string) => ['journey', id] as const,
  trip: (id: string) => ['trip', id] as const,
  planCheck: (tripId: string, itineraryId: string, revision: number) =>
    ['plan-check', entitlementScope, tripId, itineraryId, revision] as const,
  experience: (id: string) => ['experience', id] as const,
  saved: () => ['saved'] as const,
  passport: () => ['passport'] as const,
  journal: (id: string) => ['journal', id] as const,
  recap: (journeyId: string) => ['recap', journeyId] as const,
  discovery: (surface: string, payload: unknown) => ['discovery', surface, payload] as const,
  dateNight: (payload: unknown) => ['date-night', payload] as const,
  exploreCity: (payload: unknown) => ['explore-city', payload] as const,
  missionSuggestions: (reason: string, destination?: string | null, familiarity?: string | null) =>
    ['mission-suggestions', reason, destination ?? '', familiarity ?? ''] as const,
  notifications: () => ['notifications'] as const,
};

export type TravellerNotification = {
  id: string;
  kind: string;
  title: string;
  body: string;
  status: string;
  payload: {
    booking_id?: string | null;
    trip_id?: string | null;
    destination_id?: string | null;
    import_id?: string | null;
    itinerary_id?: string | null;
    experience_id?: string | null;
    reference?: string | null;
    path?: string | null;
  };
  read_at: string | null;
  created_at: string | null;
};

export type MissionSuggestions = {
  suggestions: string[];
  source: 'anthropic' | 'playbook' | string;
  reason: string;
};

export function useMissionSuggestions(
  reason: string | null | undefined,
  destination?: string | null,
  familiarity?: string | null,
) {
  return useQuery({
    enabled: !!reason,
    queryKey: keys.missionSuggestions(reason ?? '', destination, familiarity),
    queryFn: async () => {
      const params = new URLSearchParams({ reason: reason! });
      if (destination) params.set('destination', destination);
      if (familiarity) params.set('familiarity', familiarity);
      return wrapped(http.get<{ data: MissionSuggestions }>(`/journeys/mission-suggestions?${params}`));
    },
    staleTime: 60 * 60 * 1000,
  });
}

/**
 * Covered cities, and — when none match — the places that exist anyway.
 *
 * The two come back under separate keys and stay separate here. A geocoded
 * city has no experiences behind it, so merging them would let a screen offer
 * one as though it were bookable.
 */
export function useDestinations(q?: string, worldwide = false) {
  return useQuery({
    queryKey: keys.destinations(q, worldwide),
    queryFn: async () => {
      const params = new URLSearchParams();
      if (q) params.set('q', q);
      if (worldwide) params.set('worldwide', '1');
      const path = `/destinations${params.size > 0 ? `?${params.toString()}` : ''}`;
      const body = await http.get<{ data: Destination[]; elsewhere?: UncoveredPlace[] }>(path);

      return { covered: body.data ?? [], elsewhere: body.elsewhere ?? [] };
    },
  });
}

export function useActivateDestination() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: (candidateToken: string) =>
      wrapped(http.post<{ data: DestinationActivation }>('/destinations/activate', {
        candidate_token: candidateToken,
      })),
    onSuccess: () => client.invalidateQueries({ queryKey: ['destinations'] }),
    onError: (cause) => {
      /* 402 is the paywall. The screen that asked sends the traveller there
         and says why; an alert on top of that is a second, easy-to-miss dialog. */
      if (cause instanceof ApiError && cause.status === 402) return;

      if (cause instanceof ApiError && cause.status === 429) {
        showActivationLimit(cause);

        return;
      }

      reportFailure('prepare that city')(cause);
    },
  });
}

/**
 * Two different limits answer 429 here. The daily ones (per traveller, per
 * network, overall) say how long they last in `retry_after_seconds`, which can
 * be most of a day; telling someone to wait a minute then would have them
 * retry for hours. The per-minute limit says only "Too Many Attempts.", which
 * tells a traveller nothing, so it gets plain words of its own.
 */
function showActivationLimit(cause: ApiError) {
  const body = (cause.body ?? {}) as { retry_after_seconds?: unknown };
  const seconds = typeof body.retry_after_seconds === 'number' ? body.retry_after_seconds : null;

  if (seconds === null || seconds <= 60) {
    showAlert(
      'Give it a moment',
      'You have asked for several cities in a row. Wait a minute, then try again.',
    );

    return;
  }

  const wait =
    seconds < 3600
      ? `${Math.ceil(seconds / 60)} minutes`
      : `${Math.ceil(seconds / 3600)} ${Math.ceil(seconds / 3600) === 1 ? 'hour' : 'hours'}`;

  showAlert(
    'That is all for today',
    `New cities can only be prepared a few times a day. You can prepare another in about ${wait}.`,
  );
}

export function useDestinationImport(id: string | null) {
  return useQuery({
    enabled: !!id,
    queryKey: keys.destinationImport(id ?? ''),
    queryFn: () => wrapped(http.get<{ data: DestinationImport }>(`/destination-imports/${id}`)),
    refetchInterval: (query) => {
      const data = query.state.data;
      return data && ['queued', 'running'].includes(data.status)
        ? (data.poll_after_seconds ?? 3) * 1000
        : false;
    },
  });
}

export function useRetryDestinationImport() {
  return useMutation({
    mutationFn: (id: string) => wrapped(http.post<{ data: { import_id: string } }>(`/destination-imports/${id}/retry`)),
    onError: reportFailure('retry that city'),
  });
}

export function useDestination(slug: string | null) {
  return useQuery({
    enabled: !!slug,
    queryKey: keys.destination(slug ?? ''),
    queryFn: () => wrapped(http.get<{ data: DestinationDetail }>(`/destinations/${slug}`)),
  });
}

/**
 * Tells the traveller when a write did not land.
 *
 * These mutations were fired and forgotten: no onError anywhere, and no
 * optimistic update either, so a failed request meant the tap simply did
 * nothing. Tapping an interest and watching the chip not move is
 * indistinguishable from the control being broken — and quietly losing a
 * stated preference matters more here than in most apps, because the whole
 * product is built on them.
 *
 * It lives on the hooks rather than at each call site so that a new screen
 * cannot forget it.
 */
function reportFailure(what: string) {
  return (cause: unknown) => {
    showAlert(
      `Could not ${what}`,
      cause instanceof Error ? cause.message : 'The connection dropped. Please try again.',
    );
  };
}

export type Entitlement = {
  can_use: boolean;
  /** On the BILLING_TESTER_EMAILS list: in without a purchase. Absent from older API builds. */
  tester?: boolean;
  state: 'pending' | 'active' | 'active_until_period_end' | 'paused' | 'expired' | 'revoked' | 'inactive';
  paid_until: string | null;
  auto_renew: boolean;
  pause_resumes_at: string | null;
  store: 'apple' | 'google' | null;
};

/** Bumped on sign-in and sign-out so a previous account's in-flight answer cannot land. */
let entitlementScope = 0;

export function bumpEntitlementScope(): void {
  entitlementScope += 1;
}

const entitlementQuery = () => ({
  queryKey: keys.entitlement(),
  queryFn: () => wrapped(http.get<{ data: Entitlement }>('/billing/entitlement')),
});

/**
 * Whether a paid month covers now (Subscription JEM §11 P4).
 *
 * The server decides; this is a read of that decision. The screen uses it to
 * show a paywall instead of an error, which is the only reason the client
 * knows about it at all — a client that decided for itself would be bypassed
 * by anyone willing to edit a response.
 *
 * Deliberately not gated: a traveller with no month has to be able to ask
 * whether they have one.
 */
export function useEntitlement() {
  return useQuery({
    ...entitlementQuery(),
    /*
     * Re-asked whenever the app comes back, against the global default.
     * A month bought on another device, or a renewal that landed overnight,
     * should not need the app killed and reopened to be noticed — and a
     * denial that lingers is somebody locked out of what they just paid for.
     */
    refetchOnWindowFocus: true,
    staleTime: 30 * 1000,
  });
}

/** Posts a StoreKit 2 JWS (iOS purchaseToken) so Laravel can claim the month. */
/** A claimed month, and whether the API queued a confirmation email for it. */
export type RefreshResult = { entitlement: Entitlement; confirmationEmailed: boolean };

type RefreshResponse = { data: Entitlement; confirmation_emailed?: boolean };

const refreshResult = (response: RefreshResponse): RefreshResult => ({
  entitlement: response.data,
  confirmationEmailed: response.confirmation_emailed === true,
});

export function useRefreshAppleSubscription() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: (signed_transaction: string) =>
      http.post<RefreshResponse>('/billing/apple/refresh', { signed_transaction }).then(refreshResult),
    onSuccess: (result) => {
      client.setQueryData(keys.entitlement(), result.entitlement);
    },
  });
}

/** Posts a Play purchase token so Laravel can read the period and claim it. */
export function useRefreshGoogleSubscription() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: (body: { purchase_token: string; product_id?: string }) =>
      http.post<RefreshResponse>('/billing/google/refresh', body).then(refreshResult),
    onSuccess: (result) => {
      client.setQueryData(keys.entitlement(), result.entitlement);
    },
  });
}

export function useProfile() {
  return useQuery({
    queryKey: keys.profile(),
    queryFn: () => wrapped(http.get<{ data: TravellerProfile }>('/traveller/profile')),
  });
}

export function useExperienceDna() {
  return useQuery({
    queryKey: keys.dna(),
    queryFn: () => wrapped(http.get<{ data: ExperienceDna }>('/traveller/experience-dna')),
  });
}

export function useUpdateProfile() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: (body: Record<string, unknown>) =>
      wrapped(http.patch<{ data: TravellerProfile }>('/traveller/profile', body)),
    onSuccess: () => {
      client.invalidateQueries({ queryKey: keys.profile() });
      client.invalidateQueries({ queryKey: keys.dna() });
      client.invalidateQueries({ queryKey: ['discovery'] });
    },
    onError: reportFailure('save that change'),
  });
}

/**
 * Route segment to the name the API records the surface under.
 *
 * The two differ, and deliberately: the routes are hyphenated while the
 * server labels surfaces in snake_case — `discovery/surprise-me` has always
 * been recorded as `surprise_me`. Tagging client-side events with the route
 * segment put both `time-boxed` and `time_boxed` into behavioural_events for
 * one surface, so anything grouping by it saw two half-sized surfaces.
 */
export const SURFACE_LABEL = {
  now: 'now',
  'time-boxed': 'time_boxed',
  mood: 'mood',
} as const;

/** The three context-engine surfaces: now, time-boxed, mood. */
export function useDiscovery(
  surface: 'now' | 'time-boxed' | 'mood',
  payload: Record<string, unknown> = {},
  enabled = true,
) {
  const session = useSession();
  const body = discoveryPayload(payload);

  return useQuery({
    enabled: enabled && session.ready && (!!session.destinationId || !!session.coords),
    queryKey: keys.discovery(surface, body),
    queryFn: () => http.post<DiscoveryResponse>(`/discovery/${surface}`, body),
    staleTime: 60_000,
  });
}

export function useSearch(query: string, enabled: boolean) {
  const body = discoveryPayload({ q: query });

  return useQuery({
    enabled: enabled && query.trim().length > 2,
    queryKey: keys.discovery('search', body),
    queryFn: () => http.post<DiscoveryResponse>('/discovery/search', body),
  });
}

export function useSurpriseMe() {
  return useMutation({
    mutationFn: (payload: Record<string, unknown> = {}) =>
      http.post<{ data: ExperienceCard | null; message?: string }>('/discovery/surprise-me', discoveryPayload(payload)),
  });
}

/**
 * A date night for the given evening.
 *
 * A query rather than a mutation so the plan screen can be reopened or
 * refreshed from its route alone. Not under the 'discovery' key on purpose:
 * clearing today's mood or window must not throw away next week's plan.
 */
export function useDateNight(options: DateNightOptions | null, { nearMe }: { nearMe: boolean }) {
  const session = useSession();
  const { lat: _lat, lng: _lng, location_precision: _precision, ...cityWide } = discoveryPayload({ ...options }) as Record<string, unknown>;
  /* Where the phone is now says where tonight starts. It says nothing about
     next Saturday, which is planned around the city instead. */
  const body = nearMe ? discoveryPayload({ ...options }) : cityWide;

  return useQuery({
    enabled: !!options && session.ready && (!!session.destinationId || !!session.coords),
    queryKey: keys.dateNight(body),
    queryFn: () => http.post<DateNightResponse>('/discovery/date-night', body),
    staleTime: 5 * 60_000,
    /* A swap re-plans the evening; keep the current one on screen meanwhile. */
    placeholderData: keepPreviousData,
    /* A 422 is an answer about the evening, not a blip worth retrying. */
    retry: (count, error) => !(error instanceof ApiError && error.status === 422) && count < 2,
  });
}

/**
 * Explore my city: what is on and what is good where the phone is.
 *
 * Takes the position explicitly rather than from the session, because the
 * screen reads it fresh and the session's may be the city centre. Only the
 * journey rides along from the session: the server drops it if it belongs to
 * another city. Not under the 'discovery' key, for the same reason as date
 * night: clearing today's mood must not throw this away.
 */
export function useExploreCity(
  position: { lat: number; lng: number; precision: 'precise' | 'approximate' } | null,
  when: ExploreRange,
) {
  const journeyId = useSession((s) => s.journeyId);
  const body = position
    ? {
        lat: position.lat,
        lng: position.lng,
        location_precision: position.precision,
        when,
        ...(journeyId ? { journey_id: journeyId } : {}),
      }
    : null;

  return useQuery({
    enabled: !!body,
    queryKey: keys.exploreCity(body),
    queryFn: () => http.post<ExploreCityResponse>('/discovery/explore-city', body),
    staleTime: 5 * 60_000,
    /* A city still being prepared is not an error here; poll it until it is ready. */
    refetchInterval: (query) => {
      const preparing = query.state.data?.data.preparing;
      return preparing?.code === 'destination_preparing' ? (preparing.retry_after_seconds ?? 3) * 1000 : false;
    },
  });
}

/** The whole evening in one request: every stop or none, plus the reminder on the day. */
export function useSaveDateNight(tripId: string | null, itineraryId: string | null) {
  const client = useQueryClient();

  return useMutation({
    mutationFn: (body: DateNightSave) =>
      wrapped(http.post<{ data: DateNightSaved }>(`/itineraries/${itineraryId}/date-night`, body)),
    /* A refused stop means the plan on screen is stale: fetch a fresh one rather than fail on every retry.
       Other refusals (an overlap with the trip) are not fixed by a new plan, so they leave it alone. */
    onError: (cause) => {
      const errors = cause instanceof ApiError && cause.status === 422 ? (cause.body as { errors?: object } | null)?.errors : undefined;
      if (errors && Object.keys(errors).some((field) => field.endsWith('.experience_id'))) {
        void client.invalidateQueries({ queryKey: ['date-night'] });
      }
    },
    onSettled: () => client.invalidateQueries({ queryKey: keys.trip(tripId ?? '') }),
  });
}

export function useExperience(id: string) {
  return useQuery({
    queryKey: keys.experience(id),
    queryFn: () => wrapped(http.get<{ data: ExperienceDetail }>(`/experiences/${id}?${queryString(discoveryPayload())}`)),
  });
}

export function useRefreshHours(id: string) {
  const client = useQueryClient();

  return useMutation({
    mutationFn: () =>
      wrapped(
        http.post<{
          data: {
            ok: boolean;
            code: string;
            message: string;
            known: boolean;
            verified_at: string | null;
          };
        }>(`/experiences/${id}/refresh-hours`),
      ),
    onSuccess: (result) => {
      if (!result.ok) {
        showAlert('Opening hours not refreshed', result.message);
      }
      void client.invalidateQueries({ queryKey: keys.experience(id) });
    },
    onError: () => {
      showAlert('Opening hours not refreshed', 'The last checked time is unchanged.');
    },
  });
}

export function useSaved() {
  return useQuery({
    queryKey: keys.saved(),
    queryFn: () => wrapped(http.get<{ data: ExperienceCard[] }>('/experiences/saved')),
  });
}

export function useToggleSave(id: string) {
  const client = useQueryClient();

  return useMutation({
    mutationFn: (saved: boolean) =>
      saved ? http.delete(`/experiences/${id}/save`) : http.post(`/experiences/${id}/save`),
    onSuccess: () => {
      client.invalidateQueries({ queryKey: keys.experience(id) });
      client.invalidateQueries({ queryKey: keys.saved() });
    },
    onError: reportFailure('update your saved list'),
  });
}

/**
 * Erases the traveller (Apple 5.1.1(v)).
 *
 * The whole query cache is cleared rather than invalidated: invalidation would
 * refetch, and there is nothing left to fetch. A guest sends no password —
 * there is no account and nothing to prove.
 */
export function useDeleteAccount() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: (proof?: { password?: string; id_token?: string; provider?: 'google' | 'apple' }) =>
      http.delete<{ status: string; retained_bookings: number }>(
        '/auth/account',
        proof?.password
          ? { password: proof.password }
          : proof?.id_token
            ? { id_token: proof.id_token, provider: proof.provider }
            : undefined,
      ),
    onSuccess: async () => {
      await clearIdentity();
      useAppLock.getState().onSignedOut();
      client.clear();
    },
  });
}

export function useMarkComplete(id: string) {
  const client = useQueryClient();
  const journeyId = useSession((s) => s.journeyId);

  return useMutation({
    mutationFn: () =>
      http.post(`/experiences/${id}/complete`, {
        ...(journeyId ? { journey_id: journeyId } : {}),
      }),
    onSuccess: () => {
      client.invalidateQueries({ queryKey: keys.experience(id) });
      client.invalidateQueries({ queryKey: keys.passport() });
      if (journeyId) {
        client.invalidateQueries({ queryKey: keys.recap(journeyId) });
      }
    },
    onError: reportFailure('mark that as done'),
  });
}

export type JournalInput = {
  rating: number;
  would_recommend?: boolean;
  best_part?: string | null;
  private_note?: string | null;
  is_public?: boolean;
};

export type JournalEntry = {
  id: string;
  experience_id: string;
  rating: number;
  would_recommend: boolean | null;
  best_part: string | null;
  private_note: string | null;
  is_public: boolean;
  has_private_note: boolean;
};

export function useJournal(experienceId: string, enabled = false) {
  return useQuery({
    enabled: enabled && !!experienceId,
    queryKey: keys.journal(experienceId),
    queryFn: () => wrapped(http.get<{ data: JournalEntry | null }>(`/passport/journal/${experienceId}`)),
  });
}

export function useWriteJournal(experienceId: string) {
  const client = useQueryClient();
  const journeyId = useSession((s) => s.journeyId);

  return useMutation({
    mutationFn: (body: JournalInput) =>
      wrapped(http.post<{ data: JournalEntry }>(`/passport/journal/${experienceId}`, body)),
    onSuccess: () => {
      client.invalidateQueries({ queryKey: keys.passport() });
      client.invalidateQueries({ queryKey: keys.experience(experienceId) });
      client.invalidateQueries({ queryKey: keys.journal(experienceId) });
      if (journeyId) {
        client.invalidateQueries({ queryKey: keys.recap(journeyId) });
      }
    },
    onError: reportFailure('save that journal note'),
  });
}

export type JourneyRecap = {
  destination: string;
  days: number | null;
  experiences: number;
  iconic: number;
  hidden_gems: number;
  food_experiences: number;
  average_rating: number | null;
  highlights: { experience_id: string; rating: number; best_part: string | null }[];
};

export function useJourneyRecap(journeyId: string | null) {
  return useQuery({
    enabled: !!journeyId,
    queryKey: keys.recap(journeyId ?? ''),
    queryFn: () => wrapped(http.get<{ data: JourneyRecap }>(`/passport/recap/${journeyId}`)),
  });
}

export function useExportPrivacyData() {
  return useMutation({
    mutationFn: () => wrapped(http.get<{ data: Record<string, unknown> }>('/privacy/export')),
    onError: reportFailure('export your data'),
  });
}

function isMissing(error: unknown): boolean {
  return error instanceof ApiError && error.status === 404;
}

type CurrentJourney = { data: Journey | null; trip_id: string | null };

/**
 * Point the device at the journey this actor still has.
 *
 * Sign-in moves a guest journey onto the account without changing its id, but
 * a device that signed out — or lost its guest token — is now somebody else.
 * The stored id 404s. The account's journey is still there; this is how the
 * device finds it again. A miss is ignored so an API that predates the route
 * does not wipe a journey adoption already kept.
 */
async function restoreOwnedJourney(): Promise<void> {
  try {
    const current = await http.get<CurrentJourney>('/journeys/current');
    const nextJourney = current.data?.id ?? null;
    const nextTrip = current.trip_id ?? null;
    const state = useSession.getState();

    /* Signing in on a fresh device: the account knows the city even though
       this device does not. Set it first, because choosing a city clears the
       journey and trip ids that are restored next. */
    const destination = current.data?.destination;
    if (destination && state.destinationId !== destination.id) {
      await state.setDestination({
        id: destination.id,
        slug: destination.slug,
        name: destination.name,
        timezone: destination.timezone,
      });
    }

    if (useSession.getState().journeyId !== nextJourney) await state.setJourney(nextJourney);
    if (useSession.getState().tripId !== nextTrip) await state.setTrip(nextTrip);
    if (destination && !useSession.getState().onboarded) await state.completeOnboarding();
  } catch {
    /* Leave the stored ids. The caller decides whether a 404 should drop them. */
  }
}

let releasing: Promise<void> | null = null;

/** The stored journey 404'd. Take this actor's real one, or forget the id. */
function releaseStaleJourney(): Promise<void> {
  if (releasing) return releasing;

  releasing = (async () => {
    const before = useSession.getState().journeyId;

    try {
      const current = await http.get<CurrentJourney>('/journeys/current');
      const nextJourney = current.data?.id ?? null;
      const nextTrip = nextJourney === null ? null : (current.trip_id ?? null);

      /* show() refused an id current still names. The two reads disagree;
         wiping here would drop a journey this actor does have. */
      if (nextJourney === before) return;
      if (useSession.getState().journeyId !== before) return;

      await useSession.getState().setJourney(nextJourney);
      await useSession.getState().setTrip(nextTrip);
    } catch {
      /* Could not ask. The id already 404'd, so keeping it only repeats that. */
      if (useSession.getState().journeyId === before) {
        await useSession.getState().setJourney(null);
        await useSession.getState().setTrip(null);
      }
    }
  })().finally(() => {
    releasing = null;
  });

  return releasing;
}

export function useJourney(id: string | null) {
  return useQuery({
    enabled: !!id,
    queryKey: keys.journey(id ?? ''),
    /* A missing journey will not appear on the second try. Retrying just
       repeats the 404 the console is already full of. */
    retry: (failureCount, error) => !isMissing(error) && failureCount < 1,
    queryFn: async () => {
      try {
        return await wrapped(http.get<{ data: Journey }>(`/journeys/${id}`));
      } catch (error) {
        if (isMissing(error) && id && useSession.getState().journeyId === id) {
          await releaseStaleJourney();
        }
        throw error;
      }
    },
  });
}

export function useCreateJourney() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: (body: Record<string, unknown>) => wrapped(http.post<{ data: Journey }>('/journeys', body)),
    onSuccess: () => client.invalidateQueries({ queryKey: ['discovery'] }),
  });
}

/**
 * Change what we were told about this trip.
 *
 * The API re-derives mission_goals whenever reason or mission_text moves, so
 * "What we understood" on the trip screen is a read of the answers rather than
 * a second copy of them — invalidating the journey is enough to redraw it.
 * Discovery and the trip plan both read the journey, so they go too: leaving
 * them cached would let the traveller change their mind and still be shown
 * the old reasoning.
 */
export function useUpdateJourney(journeyId: string) {
  const client = useQueryClient();

  return useMutation({
    mutationFn: (body: Record<string, unknown>) =>
      wrapped(http.patch<{ data: Journey }>(`/journeys/${journeyId}`, body)),
    onSuccess: () => {
      client.invalidateQueries({ queryKey: keys.journey(journeyId) });
      client.invalidateQueries({ queryKey: ['discovery'] });
      client.invalidateQueries({ queryKey: ['trip'] });
    },
  });
}

export function useAddAnchor(journeyId: string) {
  const client = useQueryClient();

  return useMutation({
    mutationFn: (body: Record<string, unknown>) => http.post(`/journeys/${journeyId}/anchors`, body),
    onSuccess: () => {
      client.invalidateQueries({ queryKey: keys.journey(journeyId) });
      client.invalidateQueries({ queryKey: ['discovery'] });
    },
  });
}

export function useTrip(id: string | null) {
  return useQuery({
    enabled: !!id,
    queryKey: keys.trip(id ?? ''),
    retry: (failureCount, error) => !isMissing(error) && failureCount < 1,
    queryFn: async () => {
      try {
        return await wrapped(http.get<{ data: Trip }>(`/trips/${id}`));
      } catch (error) {
        if (isMissing(error) && id && useSession.getState().tripId === id) {
          await useSession.getState().setTrip(null);
        }
        throw error;
      }
    },
  });
}

export function useCreateTrip() {
  return useMutation({
    mutationFn: (journeyId: string) => wrapped(http.post<{ data: Trip }>('/trips', { journey_id: journeyId })),
  });
}

/** One existing visit to a place already on the plan, as the API reports it. */
export type ExistingVisit = { entry_id: string; date: string; starts_at: string; title: string };

/** The 409 the API answers with when the place is already on the trip. */
export type RepeatVisitConflict = {
  code: 'repeat_visit';
  message: string;
  existing_visits: ExistingVisit[];
  options: { action: 'move_existing' | 'add_another' | 'cancel'; label: string }[];
};

/** Reads a repeat-visit conflict off a failed request, or null for any other failure. */
export function repeatVisitFrom(cause: unknown): RepeatVisitConflict | null {
  if (!(cause instanceof ApiError) || cause.status !== 409) return null;

  const body = cause.body as Partial<RepeatVisitConflict> | null;
  if (!body || body.code !== 'repeat_visit') return null;

  return {
    code: 'repeat_visit',
    message: body.message ?? 'This place is already on your trip.',
    existing_visits: Array.isArray(body.existing_visits) ? body.existing_visits : [],
    options: Array.isArray(body.options) ? body.options : [],
  };
}

export type AddTripItemInput = {
  tripId: string;
  experience_id: string;
  date: string;
  starts_at?: string;
  acknowledge_unconfirmed_hours?: boolean;
  acknowledgements?: string[];
  repeat_mode?: 'add_another' | 'move_existing';
  move_item_id?: string | null;
  expected_revision?: number;
  /** Makes a retried tap the same request, not a second stop. */
  operation_id?: string;
};

export type PlannedItem = {
  id: string;
  kind: string;
  title: string;
  experience_id: string | null;
  starts_at: string;
  ends_at: string;
  locked: boolean;
  reason: string | null;
};

/**
 * Puts one place on a day, and creates the plan if the trip does not have one yet.
 *
 * Failures are not alerted here: a repeat visit (409) is a question for the
 * sheet to ask, and a refused time is shown in the sheet beside the choice.
 */
export function useAddTripItem() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: ({ tripId, ...body }: AddTripItemInput) =>
      wrapped(http.post<{ data: PlannedItem }>(`/trips/${tripId}/items`, body)),
    onSettled: (_data, _error, body) => {
      /* A lost 201 still wrote the stop. Refresh even when the client saw a
         network failure, otherwise Plan keeps the pre-add cache. */
      void client.invalidateQueries({ queryKey: keys.trip(body.tripId) });
      void client.invalidateQueries({ queryKey: ['schedule-preview', body.tripId] });
    },
  });
}

export type SlotSuggestion = {
  starts_at: string;
  ends_at: string;
  label: string;
  available: boolean;
  reason: string | null;
  code: string | null;
  acknowledge_required: boolean;
  issues?: { code?: string; message?: string; acknowledgeable?: boolean }[];
};

export type SchedulePreviewDay = {
  date: string;
  label: string;
  hours_known: boolean;
  open_intervals: { open: string; close: string }[];
  suggestions: SlotSuggestion[];
};

export type SchedulePreview = {
  experience_id: string;
  title: string;
  timezone: string;
  duration_minutes: number;
  existing_visits: ExistingVisit[];
  days: SchedulePreviewDay[];
};

/** Feasible times for putting a place on the trip. Reads only; nothing is written. */
export function useSchedulePreview(tripId: string | null, experienceId: string | null, date?: string | null, enabled = true) {
  return useQuery({
    enabled: enabled && !!tripId && !!experienceId,
    queryKey: ['schedule-preview', tripId ?? '', experienceId ?? '', date ?? ''] as const,
    queryFn: () => {
      const params = new URLSearchParams({ experience_id: experienceId! });
      if (date) params.set('date', date);

      return wrapped(http.get<{ data: SchedulePreview }>(`/trips/${tripId}/schedule-preview?${params}`));
    },
    /* Hours and the plan both move; a stale slot is a refused request later. */
    staleTime: 0,
    gcTime: 60_000,
    retry: false,
  });
}

export type UpdateTripItemInput = {
  itemId: string;
  tripId: string | null;
  date?: string;
  starts_at?: string;
  ends_at?: string;
  locked?: boolean;
  acknowledge_unconfirmed_hours?: boolean;
  acknowledgements?: string[];
  expected_revision?: number;
  operation_id?: string;
};

/** Changes a stop's time or day, or locks and unlocks it. */
export function useUpdateTripItem() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: ({ itemId, tripId: _tripId, ...body }: UpdateTripItemInput) =>
      wrapped(http.patch<{ data: PlannedItem }>(`/itinerary-items/${itemId}`, body)),
    onSuccess: (_data, body) => {
      void client.invalidateQueries({ queryKey: body.tripId ? keys.trip(body.tripId) : ['trip'] });
      void client.invalidateQueries({ queryKey: ['schedule-preview'] });
    },
    /* No alert: the sheet that asked shows the refusal beside the time it refused. */
  });
}

export type RemovedItem = {
  status: string;
  undo: { token: string; expires_at: string; item: PlannedItem; date: string };
};

/** Removes a stop. The result carries the token Undo needs. */
export function useRemoveTripItem() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: ({ itemId, expected_revision }: { itemId: string; tripId: string | null; expected_revision?: number }) =>
      http.delete<RemovedItem>(`/itinerary-items/${itemId}`, expected_revision === undefined ? undefined : { expected_revision }),
    onSuccess: (_data, body) => {
      void client.invalidateQueries({ queryKey: body.tripId ? keys.trip(body.tripId) : ['trip'] });
      void client.invalidateQueries({ queryKey: ['schedule-preview'] });
    },
    onError: reportFailure('remove that stop'),
  });
}

/** Puts back a stop removed in the last few minutes. */
export function useRestoreTripItem() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: ({ token }: { token: string; tripId: string | null }) =>
      wrapped(http.post<{ data: PlannedItem }>('/itinerary-items/restore', { token })),
    onSuccess: (_data, body) => {
      void client.invalidateQueries({ queryKey: body.tripId ? keys.trip(body.tripId) : ['trip'] });
      void client.invalidateQueries({ queryKey: ['schedule-preview'] });
    },
    onError: reportFailure('undo that'),
  });
}

export type { PlanReview, PlanReviewIssue, PlanReviewStatus, PlanIdentity, PlanCheckResult } from './planCheck';

const planMismatchBudget = new MismatchBudget();

/** The account scope a request is made under; see bumpEntitlementScope. */
export function currentPlanScope(): number {
  return entitlementScope;
}

function reviewPath(tripId: string, identity: PlanIdentity | null): string {
  if (!identity) return `/trips/${tripId}/review`;
  const params = new URLSearchParams({ itinerary_id: identity.itineraryId, revision: String(identity.revision) });

  return `/trips/${tripId}/review?${params}`;
}

/** One request; a 409 stale_revision is an answer ("not this plan"), not a failure. */
async function requestReview(
  run: () => Promise<PlanReview>,
): Promise<{ review: PlanReview } | { stale: true }> {
  try {
    return { review: await run() };
  } catch (cause) {
    if (isStaleRevision(cause)) return { stale: true };
    throw cause;
  }
}

/**
 * The server's check of the saved plan. A mutation, because the traveller asks
 * for it ("Should I change anything?") — it is POST and never runs by itself.
 * `usePlanReview(tripId)` binds the trip id like useReplan does. The caller
 * passes the identity it displays; an answer for any other schedule throws
 * PlanIdentityMismatch and refreshes the trip instead of being shown.
 */
export function usePlanReview(tripId: string | null) {
  const client = useQueryClient();

  return useMutation({
    mutationFn: async (identity: PlanIdentity | null): Promise<PlanCheckResult> => {
      if (!identity) throw new PlanIdentityMismatch(true);
      const outcome = await requestReview(() =>
        wrapped(
          http.post<{ data: PlanReview }>(`/trips/${tripId}/review`, {
            itinerary_id: identity.itineraryId,
            revision: identity.revision,
          }),
        ),
      );
      if (identity.scope !== entitlementScope) throw new PlanScopeChanged();
      if ('stale' in outcome || !reviewMatches(outcome.review, identity)) {
        void client.invalidateQueries({ queryKey: keys.trip(tripId ?? '') });
        throw new PlanIdentityMismatch(false);
      }

      return { review: outcome.review, identity };
    },
    onSuccess: (result) => {
      /* The manual answer is the freshest for this identity: share it rather
         than invalidate, which would only ask the same question again. */
      client.setQueryData(
        keys.planCheck(result.identity.tripId, result.identity.itineraryId, result.identity.revision),
        result,
      );
    },
  });
}

/**
 * Read-only plan assessment for the Plan screen.
 *
 * Keyed by account scope, trip, itinerary and revision, and also verified: the
 * request names the schedule on screen and the answer must name it back. On a
 * mismatch the trip is re-read once. If the fresh read shows a different
 * schedule, the key changes and that query is the recheck; if it shows the
 * same one, the check is asked once more and then stops, offering a manual
 * refresh rather than looping.
 */
export function usePlanCheck(
  tripId: string | null,
  itineraryId: string | null,
  revision: number | undefined,
) {
  const client = useQueryClient();
  const scope = entitlementScope;
  const identity = planIdentity(scope, tripId, itineraryId, revision);

  return useQuery({
    enabled: identity !== null,
    queryKey: keys.planCheck(tripId ?? '', itineraryId ?? '', revision ?? -1),
    queryFn: async (): Promise<PlanCheckResult> => {
      const expected = identity!;
      const ask = () => requestReview(() => wrapped(http.get<{ data: PlanReview }>(reviewPath(expected.tripId, expected))));
      const settled = (outcome: Awaited<ReturnType<typeof ask>>): PlanCheckResult | null => {
        if (expected.scope !== entitlementScope) throw new PlanScopeChanged();
        if ('stale' in outcome) return null;
        /* A failed check names its plan too, but it carries no advice; it is
           still verified so a failure for an old plan is not shown either. */
        if (!reviewMatches(outcome.review, expected)) return null;
        planMismatchBudget.settle(expected);

        return { review: outcome.review, identity: expected };
      };

      const first = settled(await ask());
      if (first) return first;

      if (!planMismatchBudget.take(expected)) throw new PlanIdentityMismatch(true);
      await client.refetchQueries({ queryKey: keys.trip(expected.tripId), exact: true });
      if (expected.scope !== entitlementScope) throw new PlanScopeChanged();

      const fresh = client.getQueryData<Trip>(keys.trip(expected.tripId));
      const freshIdentity = planIdentity(scope, expected.tripId, fresh?.itinerary?.id, fresh?.itinerary?.edit_revision);
      if (!sameIdentity(freshIdentity, expected)) throw new PlanIdentityMismatch(false);

      const second = settled(await ask());
      if (second) return second;

      throw new PlanIdentityMismatch(true);
    },
    /* Mismatches are handled above, a changed account is never retried, and
       a 4xx is an answer. One retry for a dropped connection, as elsewhere. */
    retry: (failureCount, error) =>
      !(error instanceof PlanIdentityMismatch) &&
      !(error instanceof PlanScopeChanged) &&
      !(error instanceof ApiError && error.status >= 400 && error.status < 500) &&
      failureCount < 1,
    staleTime: 30_000,
    refetchOnWindowFocus: true,
  });
}

/** The traveller asked to refresh after a repeated mismatch: re-read the trip, then check once more. */
export function useRefreshPlanCheck() {
  const client = useQueryClient();

  return async (identity: PlanIdentity | null, tripId: string | null) => {
    if (identity) planMismatchBudget.reset(identity);
    if (!tripId) return;
    await client.refetchQueries({ queryKey: keys.trip(tripId), exact: true });
    await client.invalidateQueries({ queryKey: ['plan-check', entitlementScope, tripId] });
  };
}

/**
 * "Keep all visits". Sends the identity the advice was for, so the server
 * refuses to approve repeats on a plan the traveller has not seen.
 */
export function useAcknowledgeRepeats(tripId: string | null) {
  const client = useQueryClient();

  return useMutation({
    mutationFn: async ({ entryIds, identity }: { entryIds: string[]; identity: PlanIdentity }): Promise<PlanCheckResult> => {
      const outcome = await requestReview(() =>
        wrapped(
          http.post<{ data: PlanReview }>(`/trips/${tripId}/review/repeats`, {
            entry_ids: entryIds,
            itinerary_id: identity.itineraryId,
            revision: identity.revision,
          }),
        ),
      );
      if (identity.scope !== entitlementScope) throw new PlanScopeChanged();
      if ('stale' in outcome || !reviewMatches(outcome.review, identity)) throw new PlanIdentityMismatch(false);

      return { review: outcome.review, identity };
    },
    onSuccess: (result) => {
      client.setQueryData(
        keys.planCheck(result.identity.tripId, result.identity.itineraryId, result.identity.revision),
        result,
      );
    },
    onError: () => {
      void client.invalidateQueries({ queryKey: keys.trip(tripId ?? '') });
      void client.invalidateQueries({ queryKey: ['plan-check'] });
    },
  });
}

export function useGenerateItinerary(tripId: string | null) {
  const client = useQueryClient();

  return useMutation({
    mutationFn: (body: Record<string, unknown> = {}) =>
      wrapped(http.post<{ data: Itinerary }>(`/trips/${tripId}/generate-itinerary`, body)),
    onSuccess: () => client.invalidateQueries({ queryKey: keys.trip(tripId ?? '') }),
  });
}

/**
 * Build a plan for a trip whose id is only known at call time.
 *
 * useGenerateItinerary binds its id when the component renders, which is no
 * use when the trip is created a moment before the plan is asked for — the
 * request would go to /trips/null/generate-itinerary.
 */
export function useBuildItinerary() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: async ({ tripId, body = {} }: { tripId: string; body?: Record<string, unknown> }) => {
      /* One operation id per intended build. A build whose answer was lost
         keeps its id, so tapping again replays it instead of building twice. */
      const intent = `${tripId}|${JSON.stringify(body)}`;
      /* The same build asked for again while it is running joins it. */
      const running = inFlightBuilds.get(intent);
      if (running) return running;

      const operationId = pendingBuilds.get(intent) ?? newIdempotencyKey();
      pendingBuilds.set(intent, operationId);

      const attempt = (async () => {
        try {
          const outcome = await generateWithRecovery<Itinerary>({
            operationId,
            post: (id) =>
              wrapped(
                http.post<{ data: Itinerary }>(`/trips/${tripId}/generate-itinerary`, {
                  ...body,
                  operation_id: id,
                }),
              ),
            /* Only the server's answer for this operation id counts as recovery. */
            operationStatus: (id) =>
              wrapped(
                http.get<{ data: OperationStatus }>(
                  `/trips/${tripId}/generation-operations/${encodeURIComponent(id)}`,
                ),
              ),
          });

          pendingBuilds.delete(intent);

          if (outcome.kind === 'built') return outcome.result;

          /* The server confirmed this operation made that itinerary: show it. */
          const trip = await wrapped(http.get<{ data: Trip }>(`/trips/${tripId}`));
          return trip.itinerary?.id === outcome.itineraryId ? trip.itinerary : null;
        } catch (error) {
          /* An answer (not a lost response) ends the intent; the next tap is a new build. */
          if (!isDroppedResponse(error) && !isStillRunning(error)) pendingBuilds.delete(intent);
          throw error;
        }
      })();

      inFlightBuilds.set(intent, attempt);
      try {
        return await attempt;
      } finally {
        inFlightBuilds.delete(intent);
      }
    },
    onSuccess: (_result, { tripId }) => client.invalidateQueries({ queryKey: keys.trip(tripId) }),
  });
}

/** Builds whose answer was lost, by trip and request, so a retry reuses the id. */
const pendingBuilds = new Map<string, string>();

/** Builds running now, by trip and request, so a repeated tap joins rather than repeats. */
const inFlightBuilds = new Map<string, Promise<Itinerary | null>>();

export type ReplanResult = {
  message: string;
  trigger: { type: string; condition?: string; affects?: string } | null;
  changes: { direction: string; title: string; was?: string; now?: string }[];
  blocked_by_confirmed_bookings: unknown[];
  proposal: Itinerary | null;
};

export function useReplan(tripId: string | null) {
  return useMutation({
    mutationFn: () => wrapped(http.post<{ data: ReplanResult }>(`/trips/${tripId}/replan`, {})),
  });
}

export function useAcceptReplan(tripId: string | null) {
  const client = useQueryClient();

  return useMutation({
    mutationFn: (itineraryId: string) =>
      wrapped(http.post<{ data: Itinerary }>(`/trips/${tripId}/itineraries/${itineraryId}/accept`, {})),
    onSuccess: () => client.invalidateQueries({ queryKey: keys.trip(tripId ?? '') }),
  });
}

export type BookingSummary = {
  id: string;
  reference: string;
  state: string;
  provider: string;
  fulfilment: string;
  redirect_url: string | null;
  provider_booking_id: string | null;
  total: { minor: number; currency: string; formatted: string } | null;
  cancellation_policy: string | null;
  failure_reason: string | null;
  replayed?: boolean;
  /** Where the server files it. Absent from older API builds; the client derives it then. */
  bucket?: 'upcoming' | 'history';
  /** When the booked experience starts; absent from older API builds. */
  starts_at?: string | null;
  /** Whether Cancel is on offer, and why not. Absent from older API builds. */
  cancellation?: {
    eligible: boolean;
    reason: string | null;
    fee_minor?: number;
    refund_minor?: number;
    currency?: string;
    cutoff_at?: string | null;
  };
  starts_at_label?: string | null;
  pending_cancellation?: boolean;
  items: { id: string; title: string; experience_id: string | null; quantity: number; starts_at: string | null }[];
};

export type CreateBookingInput = {
  provider: string;
  provider_product_id: string;
  quantity?: number;
  starts_at?: string | null;
  journey_id?: string | null;
  trip_id?: string | null;
  idempotency_key?: string;
};

export type CancelBookingResult = BookingSummary & {
  cancellable_here?: boolean;
  message?: string;
  refund_expected?: boolean;
  pending?: boolean;
  code?: string;
};

export function useBookings() {
  return useQuery({
    queryKey: ['bookings'],
    queryFn: () => wrapped(http.get<{ data: BookingSummary[] }>('/bookings')),
  });
}

export function useNotifications() {
  return useQuery({
    queryKey: keys.notifications(),
    queryFn: () => wrapped(http.get<{ data: TravellerNotification[] }>('/notifications')),
  });
}

export function useMarkNotificationRead() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: (id: string) =>
      wrapped(http.post<{ data: TravellerNotification }>(`/notifications/${id}/read`, {})),
    onSuccess: () => {
      client.invalidateQueries({ queryKey: keys.notifications() });
    },
  });
}

export function useMarkAllNotificationsRead() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: () => wrapped(http.post<{ data: { updated: number } }>('/notifications/read-all', {})),
    onSuccess: () => {
      client.invalidateQueries({ queryKey: keys.notifications() });
    },
  });
}

export function useAvailability(experienceId: string, enabled = false) {
  return useQuery({
    enabled: enabled && !!experienceId,
    queryKey: ['availability', experienceId],
    queryFn: () =>
      wrapped(http.get<{ data: ProviderAvailability[] }>(`/experiences/${experienceId}/availability`)),
    staleTime: 30_000,
  });
}

export function useCreateBooking() {
  const client = useQueryClient();
  const session = useSession();

  return useMutation({
    mutationFn: (input: CreateBookingInput) => {
      const key = input.idempotency_key ?? newIdempotencyKey();
      const { idempotency_key: _omit, ...body } = input;

      return wrapped(
        http.post<{ data: BookingSummary }>(
          '/bookings',
          {
            ...body,
            quantity: body.quantity ?? 1,
            journey_id: body.journey_id ?? session.journeyId,
            trip_id: body.trip_id ?? session.tripId,
          },
          { 'Idempotency-Key': key },
        ),
      );
    },
    onSuccess: () => {
      client.invalidateQueries({ queryKey: ['bookings'] });
    },
    onError: reportFailure('complete that booking'),
  });
}

export type CancellationQuote = {
  quote_id: string;
  quote_hash: string;
  cancellable: boolean;
  fee_minor: number;
  refund_minor: number;
  paid_minor: number;
  currency: string;
  cutoff_at: string | null;
  expires_at: string;
  reason: string | null;
};

export function useCancellationQuote() {
  return useMutation({
    mutationFn: (bookingId: string) =>
      wrapped(http.post<{ data: CancellationQuote }>(`/bookings/${bookingId}/cancellation-quote`, {})),
    onError: reportFailure('check the cancellation terms'),
  });
}

export function useCancelBooking() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: ({ bookingId, quoteHash }: { bookingId: string; quoteHash: string }) =>
      wrapped(
        http.post<{ data: CancelBookingResult }>(`/bookings/${bookingId}/cancel`, {
          quote_hash: quoteHash,
        }),
      ),
    onSuccess: () => {
      client.invalidateQueries({ queryKey: ['bookings'] });
    },
    onError: reportFailure('cancel that booking'),
  });
}

export type AuthUser = {
  id: number;
  name: string;
  email: string;
  email_verified?: boolean;
  providers?: string[];
};

/*
 * Everything a new token changes. The cached entitlement was asked as a
 * guest, so it is fetched again with the token before the caller routes:
 * a tester or paid account must not meet the paywall on a stale denial.
 * A guest fetch still in flight is cancelled first, or the fetch below would
 * join it and hand back the guest answer. If the fresh fetch fails, sign-in
 * has still worked: the stale denial is reset to "unknown" so the gate waits
 * for the next answer rather than routing on it. A cancelled fetch is not a
 * failure: something else (the 402 handler's invalidate) started a newer one
 * with the same token, so the cache is left to that.
 *
 * The journey and the entitlement are independent reads, so they are asked
 * together; the rest of the cache is invalidated once the journey ids it is
 * keyed by are restored.
 */
async function afterSignIn(client: ReturnType<typeof useQueryClient>) {
  bumpEntitlementScope();
  const refreshEntitlement = async () => {
    await client.cancelQueries({ queryKey: ['entitlement'] });
    try {
      await client.fetchQuery({ ...entitlementQuery(), staleTime: 0 });
    } catch (cause) {
      if (isCancelledError(cause)) return;
      void client.resetQueries({ queryKey: keys.entitlement() }).catch(() => undefined);
    }
  };

  await Promise.all([
    restoreOwnedJourney().then(() => {
      /* Not awaited: routing should not wait on every screen's data. */
      void client.invalidateQueries({ predicate: (query) => query.queryKey[0] !== keys.entitlement()[0] });
    }),
    refreshEntitlement(),
  ]);
}

export function useRegister() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: async (body: { name: string; email: string; password: string }) => {
      const result = await http.post<{ token: string; user: AuthUser }>('/auth/register', body);
      await setAuthToken(result.token);
      return result.user;
    },
    onSuccess: () => afterSignIn(client),
    /* Screens surface field errors inline; a second system alert stacks badly
       behind the keyboard on small phones. */
  });
}

export function useLogin() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: async (body: { email: string; password: string }) => {
      const result = await http.post<{ token: string; user: AuthUser }>('/auth/login', body);
      await setAuthToken(result.token);
      return result.user;
    },
    onSuccess: () => afterSignIn(client),
  });
}

export function useForgotPassword() {
  return useMutation({
    mutationFn: (email: string) =>
      http.post<{ status: string; message: string }>('/auth/password/forgot', { email }),
  });
}

export function useResetPassword() {
  return useMutation({
    mutationFn: (body: {
      email: string;
      token: string;
      password: string;
      password_confirmation: string;
    }) => http.post<{ status: string; message: string }>('/auth/password/reset', body),
  });
}

export function useSendVerificationEmail() {
  return useMutation({
    mutationFn: () => http.post<{ status: string }>('/auth/email/verification-notification'),
  });
}

export function useVerifyEmail() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: (body: { id: number; expires: number; signature: string }) =>
      http.post<{ status: string; user: AuthUser }>('/auth/email/verify', body),
    onSuccess: () => {
      client.invalidateQueries({ queryKey: keys.profile() });
    },
  });
}

export function useIdentitySignIn() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: async (body: { provider: 'google' | 'apple'; id_token: string; name?: string | null }) => {
      const result = await http.post<{ token: string; user: AuthUser }>(`/auth/${body.provider}`, {
        id_token: body.id_token,
        ...(body.name ? { name: body.name } : {}),
      });
      await setAuthToken(result.token);
      return result.user;
    },
    onSuccess: () => afterSignIn(client),
  });
}

export function useLogout() {
  const client = useQueryClient();

  return useMutation({
    mutationFn: async () => {
      /*
       * Signing out is forgetting the token on this device. A refused or
       * dropped request only leaves the server's copy to expire, so it is not
       * a failure to report — "Could not sign out" would be untrue by then.
       */
      try {
        await http.post('/auth/logout');
      } catch {
        /* the token is about to be forgotten either way */
      }
      await clearIdentity();
      useAppLock.getState().onSignedOut();
      /*
       * The journey stays on the account. This device is about to be a new
       * guest, and the id in the session is the account's — the next read
       * is the 404 "No query results for model Journey".
       */
      await useSession.getState().setJourney(null);
      await useSession.getState().setTrip(null);
    },
    /* Clearing local storage can still fail part-way, after the token in
       memory is gone, so the cache goes either way. */
    onSettled: () => {
      bumpEntitlementScope();
      client.clear();
    },
    onError: reportFailure('sign out'),
  });
}

export function usePassport() {
  return useQuery({
    queryKey: keys.passport(),
    queryFn: () => wrapped(http.get<{ data: Passport }>('/passport')),
  });
}

export function useAssistant() {
  return useMutation({
    mutationFn: (input: { message: string; conversationId?: string | null }) =>
      wrapped(
        http.post<{ data: AssistantReply }>(
          '/assistant/message',
          discoveryPayload({ message: input.message, conversation_id: input.conversationId ?? undefined }),
        ),
      ),
  });
}

export function recordEvents(events: Record<string, unknown>[]) {
  /* Analytics must never block or break a screen. */
  http.post('/events', { events }).catch(() => {});
}

function queryString(payload: Record<string, unknown>): string {
  return Object.entries(payload)
    .filter(([, v]) => v !== undefined && v !== null)
    .map(([k, v]) => `${k}=${encodeURIComponent(String(v))}`)
    .join('&');
}
