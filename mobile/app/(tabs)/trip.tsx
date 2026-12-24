import React, { useEffect, useRef, useState } from 'react';
import { Platform, Pressable, View } from 'react-native';
import { useRouter } from 'expo-router';

import {
  newIdempotencyKey,
  useAcceptReplan,
  useBuildItinerary,
  useCreateTrip,
  useJourney,
  useAcknowledgeRepeats,
  currentPlanScope,
  usePlanCheck,
  usePlanReview,
  useRefreshPlanCheck,
  useRemoveTripItem,
  useReplan,
  useRestoreTripItem,
  useTrip,
  useUpdateTripItem,
  recordEvents,
  type ReplanResult,
} from '../../src/api/hooks';
import {
  PlanIdentityMismatch,
  PlanScopeChanged,
  issuesForItem,
  matchesPlanIdentity,
  planCheckView,
  CATEGORY_LABEL,
  issueCategory,
  planIdentity,
  reviewStatus,
  type PlanCheckResult,
} from '../../src/api/planCheck';
import type { ItineraryItem } from '../../src/api/types';
import { stayDates, weekdayOf } from '../../src/components/AddToPlanSheet';
import { acknowledgementsFromError } from '../../src/lib/scheduleAcknowledgements';
import { Icon } from '../../src/components/Icon';
import { Sheet } from '../../src/components/Sheet';
import { StatusPill } from '../../src/components/StatusPill';
import { isEditableStop, StopSheet, type StopTarget, type StopView } from '../../src/components/StopSheet';
import {
  Button,
  Card,
  Divider,
  EmptyState,
  Gutter,
  Loading,
  Note,
  Row,
  Screen,
  SectionHeader,
  T,
} from '../../src/components/primitives';
import { toFitReasons, WhyThisFits } from '../../src/components/WhyThisFits';
import {
  buildPlanCtaLabel,
  clock,
  dayLabel,
  isoDate,
  stayDayCount,
  stayRangeLabel,
  titleCase,
} from '../../src/lib/format';
import { shareItinerary } from '../../src/lib/share';
import { useSession } from '../../src/store/session';
import { radius, space, useTheme } from '../../src/theme';
import { showAlert } from '../../src/lib/alert';
import { SLOW_BUILD_AFTER_MS, SLOW_BUILD_MESSAGE } from '../../src/lib/generationRequest';
import { useSlowFlag } from '../../src/lib/useSlowFlag';

/**
 * Trip timeline (Figma: 24–28).
 *
 * Time is the organising principle, not category. Anchors read as solid and
 * locked; the gaps between them read as invitations, because the free window is
 * the only part the traveller can actually act on.
 */
export default function TripScreen() {
  const colors = useTheme();
  const router = useRouter();
  const session = useSession();

  const { data: journey } = useJourney(session.journeyId);
  const { data: trip, isLoading } = useTrip(session.tripId);
  const tz = journey?.destination.timezone;

  const generate = useBuildItinerary();
  const replan = useReplan(session.tripId);
  const accept = useAcceptReplan(session.tripId);
  const createTrip = useCreateTrip();
  /* Creating the trip is part of the build, so a second tap during either
     request would create a second trip. */
  const building = createTrip.isPending || generate.isPending;
  /* isPending updates on the next render, so a fast double tap would pass
     the check twice. The ref is set before anything is awaited. */
  const buildStarted = useRef(false);
  const slowBuild = useSlowFlag(building, SLOW_BUILD_AFTER_MS);

  const review = usePlanReview(session.tripId);
  const planCheck = usePlanCheck(
    session.tripId,
    trip?.itinerary?.id ?? null,
    trip?.itinerary?.edit_revision,
  );
  const acknowledgeRepeats = useAcknowledgeRepeats(session.tripId);
  const refreshPlanCheck = useRefreshPlanCheck();
  /* The schedule on screen. Every piece of advice below is shown only when it
     was asked for, and answered, for exactly this. */
  const shownIdentity = planIdentity(
    currentPlanScope(),
    session.tripId,
    trip?.itinerary?.id,
    trip?.itinerary?.edit_revision,
  );
  const shownKey = shownIdentity
    ? `${shownIdentity.scope}|${shownIdentity.tripId}|${shownIdentity.itineraryId}|${shownIdentity.revision}`
    : '';
  const checkView = planCheckView({
    current: shownIdentity,
    data: planCheck.data,
    error: planCheck.error,
    isFetching: planCheck.isFetching,
  });
  const verifiedCheck = checkView.kind === 'result' ? checkView.review : undefined;
  const [refreshing, setRefreshing] = useState(false);
  const updateItem = useUpdateTripItem();
  const removeItem = useRemoveTripItem();
  const restoreItem = useRestoreTripItem();

  const [proposal, setProposal] = useState<ReplanResult | null>(null);
  /* What the check said, shown ahead of any replan. `reviewError` is separate
     from `planReview` on purpose: a check that did not run must never be read
     as a check that found nothing. */
  const [reviewResult, setPlanReview] = useState<PlanCheckResult | null>(null);
  /* A sheet opened for one schedule shows nothing once the plan moves on. */
  const planReview = reviewResult && matchesPlanIdentity(reviewResult, shownIdentity) ? reviewResult.review : null;
  const [reviewError, setReviewError] = useState<string | null>(null);
  const [reviewOpen, setReviewOpen] = useState(false);
  const [stop, setStop] = useState<StopTarget | null>(null);
  const [stopView, setStopView] = useState<StopView>('menu');
  const [stopError, setStopError] = useState<string | null>(null);
  const [pendingAcknowledgements, setPendingAcknowledgements] = useState<string[]>([]);
  const [undo, setUndo] = useState<{ token: string; title: string; expiresAt: number } | null>(null);

  /* A different schedule (or account) on screen: drop the previous answer and
     any sheet built from it, rather than leave old advice beside new rows. */
  useEffect(() => {
    setPlanReview((previous) => (previous && !matchesPlanIdentity(previous, shownIdentity) ? null : previous));
    setReviewOpen((open) => (open && !reviewError ? false : open));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [shownKey]);

  /* The undo offer lapses with the server's token. */
  useEffect(() => {
    if (!undo) return;

    const wait = Math.min(Math.max(0, undo.expiresAt - Date.now()), 5 * 60_000);
    const timer = setTimeout(() => setUndo(null), wait);

    return () => clearTimeout(timer);
  }, [undo]);

  if (!session.journeyId) {
    return (
      <Screen>
        <Gutter style={{ paddingTop: space.sm }}>
          <T variant="displayL">Trip</T>
          <EmptyState
            title="Your day is open"
            body="Tell us why you are here and I will build something around your plans."
            action={<Button label="Set up a journey" onPress={() => router.push('/onboarding/purpose')} />}
          />
        </Gutter>
      </Screen>
    );
  }

  const build = async () => {
    /* The button is disabled while building; this also covers the Rebuild link. */
    if (building || buildStarted.current) return;
    buildStarted.current = true;

    try {
      let tripId = session.tripId;

      if (!tripId) {
        const created = await createTrip.mutateAsync(session.journeyId!);
        await session.setTrip(created.id);
        tripId = created.id;
      }

      await generate.mutateAsync({ tripId });
    } catch (cause) {
      showAlert('Could not build the plan', cause instanceof Error ? cause.message : 'Try again.');
    } finally {
      buildStarted.current = false;
    }
  };

  const askForReplan = async () => {
    try {
      setProposal(await replan.mutateAsync());
    } catch (cause) {
      showAlert('Could not replan', cause instanceof Error ? cause.message : 'Try again.');
    }
  };

  /* Check the saved plan first. Issues are shown before anything is replanned;
     a clean (or merely incomplete) check carries on to the replan as before,
     and a check that failed stops here rather than imply all is well. */
  const askForReview = async () => {
    setReviewError(null);
    setPlanReview(null);

    let result: PlanCheckResult;
    try {
      result = await review.mutateAsync(shownIdentity);
    } catch (cause) {
      if (cause instanceof PlanScopeChanged) return;
      setReviewError(
        cause instanceof PlanIdentityMismatch
          ? 'Your plan changed while it was being checked. It has been refreshed; check again.'
          : cause instanceof Error
            ? cause.message
            : 'The connection dropped. Try again.',
      );
      setReviewOpen(true);
      return;
    }

    /* A check that did not finish is a failure, whatever HTTP status carried it. */
    if (reviewStatus(result.review) === 'failed') {
      setReviewError('The plan check did not finish. Nothing was marked as clear.');
      setReviewOpen(true);
      return;
    }

    setPlanReview(result);
    if (result.review.issues.length > 0) {
      setReviewOpen(true);
      return;
    }

    await askForReplan();
  };

  /* A modal presented while another dismisses is dropped on iOS. */
  const afterSheet = (next: () => void) => {
    if (Platform.OS === 'ios') setTimeout(next, 450);
    else next();
  };

  const closeStop = () => {
    setStop(null);
    setStopView('menu');
    setStopError(null);
    setPendingAcknowledgements([]);
  };

  const openStop = (target: StopTarget, view: StopView = 'menu') => {
    setStopError(null);
    setPendingAcknowledgements([]);
    setStopView(view);
    setStop(target);
  };

  const saveStop = async (change: { date: string; starts_at: string; acknowledge: boolean; acknowledgements: string[] }) => {
    if (!stop) return;
    setStopError(null);

    try {
      await updateItem.mutateAsync({
        itemId: stop.item.id,
        tripId: session.tripId,
        date: change.date,
        starts_at: change.starts_at,
        ...(change.acknowledge ? { acknowledge_unconfirmed_hours: true } : {}),
        ...(change.acknowledgements.length > 0 ? { acknowledgements: change.acknowledgements } : {}),
        expected_revision: itinerary?.edit_revision,
        operation_id: newIdempotencyKey(),
      });
      closeStop();
    } catch (cause) {
      const pending = acknowledgementsFromError(cause);
      if (pending) {
        setPendingAcknowledgements(pending);
      }
      setStopError(cause instanceof Error ? cause.message : 'Could not change that. Try again.');
    }
  };

  const toggleLock = async () => {
    if (!stop) return;
    setStopError(null);

    try {
      await updateItem.mutateAsync({
        itemId: stop.item.id,
        tripId: session.tripId,
        locked: !stop.item.locked,
        expected_revision: itinerary?.edit_revision,
        operation_id: newIdempotencyKey(),
      });
      closeStop();
    } catch (cause) {
      setStopError(cause instanceof Error ? cause.message : 'Could not change that. Try again.');
    }
  };

  const removeStop = async () => {
    if (!stop) return;
    const { item } = stop;

    try {
      const removed = await removeItem.mutateAsync({
        itemId: item.id,
        tripId: session.tripId,
        expected_revision: itinerary?.edit_revision,
      });
      setUndo({
        token: removed.undo.token,
        title: item.title,
        expiresAt: new Date(removed.undo.expires_at).getTime(),
      });
      closeStop();
    } catch {
      /* useRemoveTripItem already alerts */
    }
  };

  const undoRemove = async () => {
    if (!undo) return;
    const { token } = undo;

    try {
      await restoreItem.mutateAsync({ token, tripId: session.tripId });
    } catch {
      /* useRestoreTripItem already alerts. The server keeps the token after a refusal, but the plan has moved on by then, so the offer is withdrawn. */
    } finally {
      setUndo(null);
    }
  };

  const stopFor = (entryId: string): StopTarget | null => {
    for (const day of trip?.itinerary?.days ?? []) {
      const item = day.items.find((candidate) => candidate.id === entryId);
      if (item) return { item, date: day.date };
    }

    return null;
  };

  const itinerary = trip?.itinerary;
  const planDates = Array.from(
    new Set([
      ...stayDates(journey?.starts_on, journey?.ends_on, isoDate(new Date(), tz)),
      ...(itinerary?.days.map((day) => day.date) ?? []),
    ]),
  ).sort();
  const days = stayDayCount(journey?.starts_on, journey?.ends_on);
  const multiDay = days !== null && days > 1;

  return (
    <Screen>
      {/* ── Header ─────────────────────────────────────────────────────── */}
      <Gutter style={{ paddingTop: space.sm }}>
        <T variant="displayL">{journey?.destination.name ?? 'Your trip'}</T>
        {journey ? (
          <Row gap={space.xs} wrap style={{ marginTop: 4 }}>
            <T variant="small" color={colors.text.secondary}>
              {journey.reason_label}
            </T>
            <T variant="small" color={colors.text.tertiary}>
              ·
            </T>
            <T variant="small" color={colors.text.secondary}>
              {journey.adults} adult{journey.adults === 1 ? '' : 's'}
              {journey.children > 0 ? `, ${journey.children} child${journey.children === 1 ? '' : 'ren'}` : ''}
            </T>
            {days !== null && journey.starts_on && journey.ends_on ? (
              <>
                <T variant="small" color={colors.text.tertiary}>
                  ·
                </T>
                <T variant="small" color={colors.text.secondary}>
                  {days} day{days === 1 ? '' : 's'} ({stayRangeLabel(journey.starts_on, journey.ends_on)})
                </T>
              </>
            ) : (
              /* Dateless trips used to render nothing here at all — no dot, no
                 range, and no hint that dates were a thing you could give us.
                 The plan quietly covered three days from today instead. */
              <>
                <T variant="small" color={colors.text.tertiary}>
                  ·
                </T>
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel="Add your trip dates"
                  hitSlop={8}
                  onPress={() => router.push('/understanding')}
                >
                  <T variant="smallStrong" color={colors.action.primary}>
                    Add dates
                  </T>
                </Pressable>
              </>
            )}
          </Row>
        ) : null}
      </Gutter>

      {/* ── What we understood ─────────────────────────────────────────── */}
      {/* Shown whenever there is a trip, not only when we inferred something.
          Gating the whole section on having goals hid the way back to the
          answers from exactly the travellers who skipped them — the reading
          was visible when we had one and unreachable when we did not. */}
      {journey ? (
        <Gutter>
          <SectionHeader
            title="What we understood"
            caption="From what you told us about this trip"
            action="Edit"
            onAction={() => router.push('/understanding')}
          />
          {journey.mission_goals.length > 0 ? (
            <Card tone="warm">
              <View style={{ padding: space.md, gap: space.sm }}>
                {journey.mission_goals.slice(0, 4).map((goal) => (
                  <Row key={goal.goal} align="flex-start" gap={space.xs}>
                    <Icon name="sparkle" size={15} color={colors.text.secondary} />
                    <View style={{ flex: 1 }}>
                      <T variant="bodyStrong">{titleCase(goal.goal)}</T>
                      <T variant="small" color={colors.text.secondary}>
                        {goal.evidence}
                      </T>
                    </View>
                  </Row>
                ))}
              </View>
            </Card>
          ) : (
            <Note icon={<Icon name="sparkle" size={16} color={colors.text.secondary} />}>
              You have not told us what this trip is for yet. Say so and everything we suggest is
              reasoned from it rather than from averages.
            </Note>
          )}
        </Gutter>
      ) : null}

      {/* ── Fixed commitments ──────────────────────────────────────────── */}
      <Gutter>
        <SectionHeader title="Fixed commitments" action="Add" onAction={() => router.push('/anchors')} />
        {journey && journey.anchors.length === 0 ? (
          <Note icon={<Icon name="lock" size={16} color={colors.text.secondary} />}>
            Nothing fixed yet. Add flights, meetings or dinner bookings and the plan will be built around them
            rather than over them.
          </Note>
        ) : (
          <Card>
            <View style={{ padding: space.md, gap: space.md }}>
              {journey?.anchors.map((anchor, index) => (
                <React.Fragment key={anchor.id}>
                  {index > 0 ? <Divider /> : null}
                  <Row gap={space.sm} align="flex-start">
                    <View
                      style={{
                        width: 36,
                        height: 36,
                        borderRadius: radius.compact,
                        backgroundColor: colors.background.sunken,
                        alignItems: 'center',
                        justifyContent: 'center',
                      }}
                    >
                      <Icon name="lock" size={16} color={colors.text.secondary} />
                    </View>
                    <View style={{ flex: 1 }}>
                      <T variant="bodyStrong">{anchor.title}</T>
                      <T variant="small" color={colors.text.secondary}>
                        {dayLabel(anchor.starts_at, tz)} · {clock(anchor.starts_at, tz)}–{clock(anchor.ends_at, tz)}
                      </T>
                      <T variant="caption" color={colors.text.tertiary}>
                        Nothing scheduled after {clock(anchor.protected_from, tz)}
                      </T>
                    </View>
                  </Row>
                </React.Fragment>
              ))}
            </View>
          </Card>
        )}
      </Gutter>

      {/* ── Plan ───────────────────────────────────────────────────────── */}
      <Gutter>
        <SectionHeader
          title="Your plan"
          action={itinerary ? (building ? 'Rebuilding…' : 'Rebuild') : undefined}
          onAction={itinerary && !building ? build : undefined}
        />
        {/* Only what is true: a build is running, and after a while, that it is slow. */}
        <View accessibilityLiveRegion="polite">
          {building && itinerary ? (
            <View accessibilityRole="progressbar" accessibilityLabel="Building your plan" accessibilityState={{ busy: true }}>
              <T variant="small" color={colors.text.secondary}>
                Building your plan…
              </T>
            </View>
          ) : null}
          {slowBuild ? (
            <T variant="small" color={colors.text.secondary} style={{ marginTop: space.xs }}>
              {SLOW_BUILD_MESSAGE}
            </T>
          ) : null}
        </View>
      </Gutter>

      {itinerary ? (
        <Gutter style={{ marginTop: space.sm }}>
          <View accessibilityLiveRegion="polite">
            {checkView.kind === 'failed' ? (
              <View style={{ gap: space.xs }}>
                <Note tone="warning">
                  {checkView.retrying
                    ? 'Checking this plan again…'
                    : "We couldn't check this plan, so nothing is marked as clear. Your plan is unchanged."}
                </Note>
                <Button
                  label="Try the check again"
                  tone="secondary"
                  loading={checkView.retrying}
                  onPress={() => {
                    if (planCheck.isFetching) return;
                    void planCheck.refetch({ cancelRefetch: false });
                  }}
                />
              </View>
            ) : checkView.kind === 'refresh' ? (
              <View style={{ gap: space.xs }}>
                <Note tone="info">This plan changed while it was being checked. Refresh to check the latest version.</Note>
                <Button
                  label={refreshing || checkView.refreshing ? 'Refreshing…' : 'Refresh plan check'}
                  tone="secondary"
                  loading={refreshing || checkView.refreshing}
                  onPress={async () => {
                    if (refreshing || planCheck.isFetching) return;
                    setRefreshing(true);
                    try {
                      await refreshPlanCheck(shownIdentity, session.tripId);
                    } finally {
                      setRefreshing(false);
                    }
                  }}
                />
              </View>
            ) : checkView.kind === 'checking' ? (
              <Note tone="info">Checking this plan…</Note>
            ) : checkView.kind === 'result' ? (
              <Pressable
                accessibilityRole="button"
                accessibilityLabel={checkView.review.summary}
                onPress={() => {
                  if (!planCheck.data || !matchesPlanIdentity(planCheck.data, shownIdentity)) return;
                  setPlanReview(planCheck.data);
                  setReviewError(null);
                  setReviewOpen(true);
                }}
              >
                <Note
                  tone={
                    checkView.review.issues.length > 0
                      ? 'warning'
                      : checkView.status === 'complete' && checkView.review.all_clear
                        ? 'success'
                        : 'info'
                  }
                >
                  {checkView.review.summary}
                </Note>
              </Pressable>
            ) : null}
          </View>
        </Gutter>
      ) : null}

      {undo ? (
        <Gutter>
          <View accessibilityLiveRegion="polite">
            <Card tone="warm">
              <Row justify="space-between" gap={space.sm} style={{ padding: space.sm, paddingLeft: space.md }}>
                <T variant="small" style={{ flex: 1 }} numberOfLines={2}>
                  Removed {undo.title}
                </T>
                <Button
                  label={restoreItem.isPending ? 'Restoring…' : 'Undo'}
                  size="small"
                  tone="secondary"
                  disabled={restoreItem.isPending}
                  onPress={undoRemove}
                />
              </Row>
            </Card>
          </View>
        </Gutter>
      ) : null}

      {isLoading ? <Loading /> : null}

      {!itinerary && !isLoading ? (
        <Gutter>
          <EmptyState
            title="Nothing built yet"
            body={
              multiDay
                ? 'I will fit realistic options across your stay, around your commitments, with travel time and opening hours accounted for.'
                : 'I will fit realistic options into the gaps between your commitments, with travel time and opening hours accounted for.'
            }
            action={
              <Button
                label={buildPlanCtaLabel(days, building)}
                onPress={build}
                loading={building}
                haptic="medium"
              />
            }
          />
        </Gutter>
      ) : null}

      {itinerary?.days.map((day) => (
        <Gutter key={day.id} style={{ marginTop: space.lg }}>
          {/* Stacked, not beside the date: a free-day summary is a full
              sentence and overflowed the right edge when it shared the row. */}
          <View style={{ marginBottom: space.sm, gap: space.xs }}>
            <T variant="h2">{dayLabel(day.date, tz)}</T>
            {dayCountLabel(day) ? (
              <T variant="smallStrong" color={colors.text.secondary}>
                {dayCountLabel(day)}
              </T>
            ) : null}
            {day.summary && !hideDuplicateCountSummary(day) ? (
              <T variant="caption" color={colors.text.tertiary}>
                {day.summary}
              </T>
            ) : null}
          </View>

          <Card>
            <View style={{ padding: space.md }}>
              {day.items.length === 0 ? (
                <T variant="small" color={colors.text.secondary}>
                  Nothing planned for this day.
                </T>
              ) : null}
              {day.items.map((item, index) => (
                <TimelineRow
                  key={item.id}
                  item={item}
                  timezone={tz}
                  first={index === 0}
                  last={index === day.items.length - 1}
                  warnings={issuesForItem(verifiedCheck, item.id)}
                  onOpen={() => item.experience && router.push(`/experience/${item.experience.id}`)}
                  onEdit={isEditableStop(item) ? () => openStop({ item, date: day.date }) : undefined}
                />
              ))}
            </View>
          </Card>
        </Gutter>
      ))}

      {itinerary ? (
        <Gutter style={{ marginTop: space.lg, gap: space.sm }}>
          <Button
            label="Share my plan"
            tone="secondary"
            onPress={() => {
              const city = journey?.destination.name ?? session.destinationName ?? 'Trip';
              void shareItinerary(
                city,
                itinerary.days.map((day) => ({
                  label: dayLabel(day.date, tz),
                  countLabel: dayCountLabel(day),
                  items: day.items.map((item) => ({
                    time: clock(item.starts_at, tz),
                    title: item.title,
                    experienceId: item.experience?.id,
                  })),
                })),
              ).then(() => {
                recordEvents([{ type: 'share', surface: 'trip' }]);
              });
            }}
          />
          <Button
            label={review.isPending || replan.isPending ? 'Checking…' : 'Should I change anything?'}
            tone="secondary"
            onPress={askForReview}
            loading={review.isPending || replan.isPending}
          />
          <T variant="caption" color={colors.text.tertiary} align="center" style={{ marginTop: space.sm }}>
            Version {itinerary.version} · {itinerary.engine_version}
          </T>
        </Gutter>
      ) : null}

      {/* ── Replan sheet (Figma: 28) ───────────────────────────────────── */}
      <Sheet visible={!!proposal} onClose={() => setProposal(null)} title="Suggested changes">
        {proposal ? (
          <View style={{ gap: space.md }}>
            {/* Only a check that ran can speak for the plan. */}
            {planReview ? (
              <Note tone={planReview.all_clear ? 'success' : planReview.issues.length > 0 ? 'warning' : 'info'}>
                Plan check: {planReview.summary}
              </Note>
            ) : null}
            <Note tone={proposal.changes.length > 0 ? 'warning' : 'success'}>{proposal.message}</Note>

            {proposal.trigger ? (
              <Row gap={space.xs}>
                <Icon name="weather" size={16} color={colors.text.secondary} />
                <T variant="small" color={colors.text.secondary}>
                  Triggered by {proposal.trigger.type}
                  {proposal.trigger.condition ? `: ${proposal.trigger.condition.replace(/_/g, ' ')}` : ''}
                </T>
              </Row>
            ) : null}

            {proposal.changes.length > 0 ? (
              <Card tone="sunken" bordered={false} level="none">
                <View style={{ padding: space.md, gap: space.xs }}>
                  <T variant="label" color={colors.text.tertiary}>
                    What would change
                  </T>
                  {proposal.changes.slice(0, 8).map((change, index) => (
                    <Row key={`${change.title}-${index}`} gap={space.xs} align="flex-start">
                      <Icon
                        name={change.direction === 'added' ? 'plus' : change.direction === 'removed' ? 'close' : 'chevron'}
                        size={14}
                        color={
                          change.direction === 'added'
                            ? colors.status.open
                            : change.direction === 'removed'
                              ? colors.status.error
                              : colors.text.secondary
                        }
                      />
                      <T variant="small" color={colors.text.primary} style={{ flex: 1 }}>
                        {change.title}
                        {change.now ? ` → ${clock(change.now, tz)}` : ''}
                      </T>
                    </Row>
                  ))}
                </View>
              </Card>
            ) : null}

            {proposal.blocked_by_confirmed_bookings.length > 0 ? (
              <Note tone="warning">
                This would move something you have already booked, so it needs your confirmation first.
              </Note>
            ) : null}

            {proposal.proposal && proposal.changes.length > 0 ? (
              <Row gap={space.xs}>
                <Button
                  label="Apply changes"
                  haptic="medium"
                  onPress={async () => {
                    await accept.mutateAsync(proposal.proposal!.id);
                    setProposal(null);
                  }}
                  style={{ flex: 1 }}
                />
                <Button label="Keep mine" tone="secondary" onPress={() => setProposal(null)} style={{ flex: 1 }} />
              </Row>
            ) : (
              <Button label="Close" tone="secondary" onPress={() => setProposal(null)} />
            )}
          </View>
        ) : null}
      </Sheet>

      {/* ── Plan check ─────────────────────────────────────────────────── */}
      <Sheet visible={reviewOpen} onClose={() => setReviewOpen(false)} title="Plan check">
        {reviewError ? (
          <View style={{ gap: space.md }}>
            <Note tone="warning">
              We could not check your plan, so we cannot say whether it needs changes. {reviewError}
            </Note>
            <Button
              label="Try again"
              loading={review.isPending}
              onPress={() => {
                setReviewOpen(false);
                afterSheet(() => void askForReview());
              }}
            />
            <Button label="Close" tone="secondary" onPress={() => setReviewOpen(false)} />
          </View>
        ) : planReview ? (
          <View style={{ gap: space.md }}>
            <Note tone="warning">{planReview.summary}</Note>

            {planReview.issues.map((issue, index) => {
              const target = stopFor(issue.entry_id);
              const canMove = issue.alternatives.some((option) => option.action === 'move_existing');

              return (
                <Card key={`${issue.entry_id}-${issue.reason}-${index}`} tone="sunken" bordered={false} level="none">
                  <View style={{ padding: space.md, gap: space.xs }}>
                    <T variant="bodyStrong">{issue.title}</T>
                    <T variant="caption" color={colors.text.tertiary}>
                      {weekdayOf(issue.date)} · {CATEGORY_LABEL[issueCategory(issue)]}
                    </T>
                    <T variant="small" color={colors.text.secondary}>
                      {issue.message}
                    </T>
                    {target && isEditableStop(target.item) ? (
                      <Row gap={space.xs} wrap style={{ marginTop: space.xs }}>
                        <Button
                          label="Change time"
                          tone="secondary"
                          size="small"
                          onPress={() => {
                            setReviewOpen(false);
                            afterSheet(() => openStop(target, 'time'));
                          }}
                        />
                        {canMove ? (
                          <Button
                            label="Move to another day"
                            tone="secondary"
                            size="small"
                            onPress={() => {
                              setReviewOpen(false);
                              afterSheet(() => openStop(target, 'day'));
                            }}
                          />
                        ) : null}
                        {issue.reason === 'repeat_visit' ? (
                          <Button
                            label="Keep all visits"
                            tone="secondary"
                            size="small"
                            loading={acknowledgeRepeats.isPending}
                            onPress={async () => {
                              const visits = Array.isArray(issue.evidence?.visits)
                                ? (issue.evidence?.visits as { entry_id: string }[])
                                : [];
                              const ids = visits.map((visit) => visit.entry_id);
                              if (ids.length === 0) return;
                              const advisedFor = reviewResult?.identity;
                              if (!advisedFor || acknowledgeRepeats.isPending) return;
                              try {
                                const next = await acknowledgeRepeats.mutateAsync({ entryIds: ids, identity: advisedFor });
                                if (reviewStatus(next.review) === 'failed') {
                                  setPlanReview(null);
                                  setReviewError('Your choice was saved, but the plan check did not finish. Nothing was marked as clear.');
                                  return;
                                }
                                setPlanReview(next);
                              } catch (cause) {
                                if (cause instanceof PlanScopeChanged) return;
                                setPlanReview(null);
                                setReviewError(
                                  cause instanceof PlanIdentityMismatch
                                    ? 'Your plan changed, so these visits were not confirmed. Check the latest plan.'
                                    : 'We could not confirm these visits. Check the plan again before relying on it.',
                                );
                              }
                            }}
                          />
                        ) : null}
                      </Row>
                    ) : null}
                  </View>
                </Card>
              );
            })}

            <Button
              label="See suggested changes"
              loading={replan.isPending}
              onPress={() => {
                setReviewOpen(false);
                afterSheet(() => void askForReplan());
              }}
            />
            <Button label="Keep my plan as it is" tone="secondary" onPress={() => setReviewOpen(false)} />
          </View>
        ) : null}
      </Sheet>

      {/* ── One stop: change time, move day, lock, remove ──────────────── */}
      <StopSheet
        stop={stop}
        view={stopView}
        onView={(next) => {
          setStopError(null);
          setPendingAcknowledgements([]);
          setStopView(next);
        }}
        onClose={closeStop}
        tripId={session.tripId}
        timezone={tz ?? 'UTC'}
        dates={planDates}
        busy={updateItem.isPending || removeItem.isPending}
        error={stopError}
        pendingAcknowledgements={pendingAcknowledgements}
        onSave={(change) => void saveStop(change)}
        onToggleLock={() => void toggleLock()}
        onRemove={() => void removeStop()}
      />
    </Screen>
  );
}

function dayCountLabel(day: { items: ItineraryItem[]; count_label?: string | null; experience_count?: number }): string | null {
  if (day.count_label) return day.count_label;
  const stops = day.items.length;
  if (stops === 0) return null;
  const experiences = day.experience_count ?? day.items.filter((item) => item.kind === 'experience').length;
  if (experiences === stops || experiences === 0) return stops === 1 ? '1 stop' : `${stops} stops`;

  return `${stops} ${stops === 1 ? 'stop' : 'stops'} including ${experiences} ${experiences === 1 ? 'experience' : 'experiences'}`;
}

function isCountOnlySummary(summary: string): boolean {
  return /^\d+ experiences? planned(?: among \d+ stops)?$/.test(summary);
}

function hideDuplicateCountSummary(day: {
  items: ItineraryItem[];
  summary: string | null;
  experience_count?: number;
  count_label?: string | null;
}): boolean {
  if (!day.summary || !isCountOnlySummary(day.summary)) return false;

  /* The count label is the visible total. A second count sentence is how
     "5 stops including 3 experiences" sat beside "3 experiences planned". */
  return Boolean(day.count_label) || (day.experience_count ?? day.items.filter((item) => item.kind === 'experience').length) === day.items.length;
}

/** One row of the vertical timeline, with its rail and marker. */
function TimelineRow({
  item,
  timezone,
  first,
  last,
  onOpen,
  onEdit,
  warnings = [],
}: {
  item: ItineraryItem;
  timezone?: string;
  first: boolean;
  last: boolean;
  onOpen: () => void;
  /** Present only for stops the traveller may change. */
  onEdit?: () => void;
  warnings?: string[];
}) {
  const colors = useTheme();

  const marker =
    item.kind === 'anchor'
      ? { fill: colors.text.primary, icon: 'lock' as const }
      : item.kind === 'meal'
        ? { fill: colors.status.closingSoon, icon: 'food' as const }
        : { fill: colors.status.open, icon: 'location' as const };

  return (
    <Row align="flex-start" gap={space.sm} style={{ paddingBottom: last ? 0 : space.md }}>
      <T variant="smallStrong" color={colors.text.tertiary} style={{ width: 42, paddingTop: 6 }}>
        {clock(item.starts_at, timezone)}
      </T>

      {/* Rail */}
      <View style={{ alignItems: 'center', alignSelf: 'stretch', width: 22 }}>
        <View style={{ height: 6, width: 2, backgroundColor: first ? 'transparent' : colors.border.subtle }} />
        <View
          style={{
            width: 22,
            height: 22,
            borderRadius: 11,
            backgroundColor: marker.fill,
            alignItems: 'center',
            justifyContent: 'center',
          }}
        >
          <Icon name={marker.icon} size={12} color="#FFFFFF" strokeWidth={2.1} />
        </View>
        {!last ? <View style={{ flex: 1, width: 2, backgroundColor: colors.border.subtle }} /> : null}
      </View>

      <View style={{ flex: 1, gap: 4 }}>
        <Row justify="space-between" align="flex-start" gap={space.xs}>
          <T variant="bodyStrong" style={{ flex: 1 }} numberOfLines={2}>
            {item.title}
          </T>
          {item.score !== null ? (
            <T variant="smallStrong" color={colors.text.tertiary}>
              {item.score}
            </T>
          ) : null}
        </Row>

        {item.travel_minutes_from_previous > 0 ? (
          <Row gap={5}>
            <Icon name={item.travel_mode === 'walk' ? 'walk' : 'transit'} size={13} color={colors.text.tertiary} />
            <T variant="caption" color={colors.text.tertiary}>
              {item.travel_minutes_from_previous} min to get there
            </T>
          </Row>
        ) : null}

        {item.locked ? <StatusPill kind="booked" label="Fixed" /> : null}

        {warnings.map((warning) => (
          <T key={warning} variant="caption" color={colors.status.closingSoon}>
            {warning}
          </T>
        ))}

        {item.reason && item.kind === 'experience' ? (
          <WhyThisFits reasons={toFitReasons([item.reason])} title="Why here" tone="plain" />
        ) : item.reason ? (
          <T variant="small" color={colors.text.secondary}>
            {item.reason}
          </T>
        ) : null}

        {item.experience || onEdit ? (
          <Row gap={space.md}>
            {item.experience ? (
              <Button label="Open" tone="tertiary" size="small" onPress={onOpen} style={{ alignSelf: 'flex-start', paddingHorizontal: 0 }} />
            ) : null}
            {onEdit ? (
              <Pressable
                accessibilityRole="button"
                accessibilityLabel={`Edit ${item.title}`}
                accessibilityHint="Change time, move day, lock or remove this stop"
                onPress={onEdit}
                hitSlop={8}
                style={{ minHeight: 44, justifyContent: 'center' }}
              >
                <T variant="smallStrong" color={colors.action.primary}>
                  Edit
                </T>
              </Pressable>
            ) : null}
          </Row>
        ) : null}
      </View>
    </Row>
  );
}
