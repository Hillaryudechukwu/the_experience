import React, { useEffect, useMemo, useRef, useState } from 'react';
import { ActivityIndicator, Linking, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useQueryClient } from '@tanstack/react-query';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { SafeAreaView, useSafeAreaInsets } from 'react-native-safe-area-context';

import {
  newIdempotencyKey,
  recordEvents,
  repeatVisitFrom,
  useAddTripItem,
  useAvailability,
  useCreateBooking,
  useCreateTrip,
  useTrip,
  useExperience,
  useRefreshHours,
  useJournal,
  useJourney,
  useMarkComplete,
  useToggleSave,
  useWriteJournal,
  type RepeatVisitConflict,
} from '../../src/api/hooks';
import { http } from '../../src/api/client';
import { acknowledgementsFromError } from '../../src/lib/scheduleAcknowledgements';
import type { AvailabilitySlot, Freshness, Offer, Trip } from '../../src/api/types';
import { AddToPlanSheet, type AddToPlanChoice } from '../../src/components/AddToPlanSheet';
import { ScoreBadge, ScoreExplanation } from '../../src/components/ExperienceScore';
import { Icon, type IconName } from '../../src/components/Icon';
import { Photo } from '../../src/components/Photo';
import { Sheet } from '../../src/components/Sheet';
import { openingStatus, StatusPill } from '../../src/components/StatusPill';
import {
  Button,
  Card,
  Chip,
  Divider,
  Gutter,
  Loading,
  Note,
  Row,
  SectionHeader,
  T,
} from '../../src/components/primitives';
import { toFitReasons, WhyThisFits } from '../../src/components/WhyThisFits';
import { confirmAction, showAlert } from '../../src/lib/alert';
import { clock, minutesLabel, relatedLabel, sourceLabel, titleCase } from '../../src/lib/format';
import { closingLabel, venueTimeZone, visitFitsNow } from '../../src/lib/closingTime';
import { registerForPush } from '../../src/lib/push';
import { shareExperience } from '../../src/lib/share';
import { useSession } from '../../src/store/session';
import { elevation, radius, space, TOUCH_TARGET, useTheme } from '../../src/theme';
import { useBackTo } from '../../src/lib/navigation';

/**
 * Experience detail (Figma: 20).
 *
 * Immersive hero, then the reasoning, then the facts — in that order, because
 * "why this suits you" is the thing this product has that a directory does not.
 * Live context and descriptive content stay visually separate so a traveller
 * can tell what is current from what is merely true in general.
 */
export default function ExperienceScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const colors = useTheme();
  const router = useRouter();
  const goBack = useBackTo('/(tabs)');
  const insets = useSafeAreaInsets();

  const session = useSession();
  const queryClient = useQueryClient();
  const { data: journey, isLoading: journeyIsLoading, refetch: refetchJourney } = useJourney(session.journeyId);
  const createTrip = useCreateTrip();
  const addToDay = useAddTripItem();
  const trip = useTrip(session.tripId);
  const adding = createTrip.isPending || addToDay.isPending;
  /* Without the stay's dates the day would be guessed, so wait for them. */
  const journeyLoading = !!session.journeyId && journeyIsLoading;

  const { data, isLoading, isError, error } = useExperience(id!);
  const refreshHours = useRefreshHours(id!);
  const toggleSave = useToggleSave(id!);
  const markComplete = useMarkComplete(id!);
  const writeJournal = useWriteJournal(id!);

  const [explaining, setExplaining] = useState(false);
  const [planning, setPlanning] = useState(false);
  const [repeat, setRepeat] = useState<RepeatVisitConflict | null>(null);
  const [planError, setPlanError] = useState<string | null>(null);
  const [pendingAcknowledgements, setPendingAcknowledgements] = useState<string[]>([]);
  /* One id per distinct request, so a retried tap is the same operation and a
     changed choice (a repeat answer, a new time) is a new one. */
  const operation = useRef<{ signature: string; id: string } | null>(null);
  const [expanded, setExpanded] = useState<string | null>(null);
  const [journalOpen, setJournalOpen] = useState(false);
  const [rating, setRating] = useState(5);
  const [bestPart, setBestPart] = useState('');
  const [privateNote, setPrivateNote] = useState('');
  const [journalHydratedFor, setJournalHydratedFor] = useState<string | null>(null);

  const journal = useJournal(id!, journalOpen);

  /* Reload the sheet from the server whenever it opens, so a second edit
     cannot overwrite a prior note with empty defaults. */
  useEffect(() => {
    if (!journalOpen) {
      setJournalHydratedFor(null);
      return;
    }

    if (journal.isLoading || journal.isFetching) return;
    if (journalHydratedFor === id) return;

    if (journal.data) {
      setRating(journal.data.rating);
      setBestPart(journal.data.best_part ?? '');
      setPrivateNote(journal.data.private_note ?? '');
    } else {
      setRating(5);
      setBestPart('');
      setPrivateNote('');
    }

    setJournalHydratedFor(id ?? null);
  }, [journalOpen, journal.isLoading, journal.isFetching, journal.data, journalHydratedFor, id]);

  if (isLoading) {
    return (
      <SafeAreaView style={{ flex: 1, backgroundColor: colors.background.base }}>
        <Loading />
      </SafeAreaView>
    );
  }

  if (isError || !data) {
    return (
      <SafeAreaView style={{ flex: 1, backgroundColor: colors.background.base }}>
        <Gutter style={{ paddingTop: space.lg }}>
          <Note tone="warning">{error instanceof Error ? error.message : 'Could not load this experience.'}</Note>
          <Button label="Back" tone="secondary" onPress={goBack} style={{ marginTop: space.md }} />
        </Gutter>
      </SafeAreaView>
    );
  }

  const { descriptive, dynamic, location, signals, explanation } = data;
  const status = openingStatus(dynamic.opening_hours.known, dynamic.opening_hours.open_now, dynamic.opening_hours.closes_at);

  const timezone = journey?.destination.timezone ?? session.destinationTimezone ?? 'UTC';
  /* The venue's own clock: the device's zone, or a journey in another city,
     must never decide what "Closes 18:00" means. */
  const venueZone = venueTimeZone({
    venue: dynamic.opening_hours.timezone,
    journeyDestinationName: journey?.destination.name,
    journeyTimeZone: journey?.destination.timezone,
    venueDestinationName: descriptive.destination,
  });
  const closesLabel = closingLabel(dynamic.opening_hours.closes_at, venueZone);
  const firstDay = dayForStay(journey?.starts_on, journey?.ends_on, timezone);

  const closePlanning = () => {
    setPlanning(false);
    setRepeat(null);
    setPlanError(null);
    setPendingAcknowledgements([]);
  };

  /* Adaptive CTA (Figma: 20) — what this place actually needs next. It opens
     the plan sheet; nothing is written until the traveller confirms there. */
  const addThisToTheDay = () => {
    if (adding || journeyLoading) return;
    if (session.journeyId && !journey) {
      /* The trip did not load (a 404 clears it from the session on its own). */
      void refetchJourney();
      showAlert('Your trip did not load', 'Check your connection and try again.');
      return;
    }

    setRepeat(null);
    setPlanError(null);
    setPendingAcknowledgements([]);
    setPlanning(true);
  };

  const confirmAddToDay = async (choice: AddToPlanChoice) => {
    if (adding) return;
    setPlanError(null);

    try {
      let tripId = session.tripId;
      if (!tripId) {
        if (!session.journeyId) {
          closePlanning();
          router.push('/(tabs)/trip');
          return;
        }
        const created = await createTrip.mutateAsync(session.journeyId);
        await session.setTrip(created.id);
        tripId = created.id;
      }

      const body = {
        tripId,
        experience_id: data.id,
        date: choice.date,
        starts_at: choice.starts_at,
        ...(choice.acknowledge ? { acknowledge_unconfirmed_hours: true } : {}),
        ...(choice.acknowledgements.length > 0 ? { acknowledgements: choice.acknowledgements } : {}),
        ...(choice.repeat
          ? { repeat_mode: choice.repeat.mode, move_item_id: choice.repeat.moveItemId ?? null }
          : {}),
        ...(trip.data?.itinerary?.edit_revision !== undefined
          ? { expected_revision: trip.data.itinerary.edit_revision }
          : {}),
      };
      const signature = JSON.stringify(body);
      if (operation.current?.signature !== signature) {
        operation.current = { signature, id: newIdempotencyKey() };
      }

      await addToDay.mutateAsync({ ...body, operation_id: operation.current.id });
      operation.current = null;
      closePlanning();
      router.push('/(tabs)/trip');
    } catch (cause) {
      const conflict = repeatVisitFrom(cause);
      if (conflict) {
        setRepeat(conflict);
        return;
      }

      /* The write can succeed after the response is lost. Re-read the plan
         before telling the traveller it failed, so a retry cannot add twice. */
      const currentTripId = useSession.getState().tripId;
      if (currentTripId) {
        const fresh = await http.get<{ data: Trip }>(`/trips/${currentTripId}`).then((payload) => payload.data).catch(() => null);
        const recovered = fresh?.itinerary?.days
          .find((day) => day.date === choice.date)
          ?.items.some((item) => item.experience?.id === data.id && clock(item.starts_at, timezone) === clock(choice.starts_at, timezone));

        if (recovered) {
          operation.current = null;
          closePlanning();
          await queryClient.invalidateQueries({ queryKey: ['trip', currentTripId] });
          router.push('/(tabs)/trip');
          return;
        }
      }

      const pending = acknowledgementsFromError(cause);
      if (pending) {
        setPendingAcknowledgements(pending);
      }
      setPlanError(cause instanceof Error ? cause.message : 'Could not add this. Try again in a moment.');
    }
  };

  const primaryCta = dynamic.offers.length > 0
    ? { label: 'Check tickets', onPress: () => setExpanded('offers'), disabled: false }
    : {
        label: adding ? 'Adding…' : 'Add to my day',
        onPress: addThisToTheDay,
        disabled: journeyLoading,
      };

  return (
    <View style={{ flex: 1, backgroundColor: colors.background.base }}>
      <ScrollView contentContainerStyle={{ paddingBottom: 140 }} showsVerticalScrollIndicator={false}>
        {/* ── Hero ───────────────────────────────────────────────────── */}
        <Photo
          id={data.id}
          uri={descriptive.image_url}
          attribution={descriptive.image_attribution}
          category={descriptive.categories[0]?.key}
          height={320}
          overlay
        >
          <View style={{ flex: 1, justifyContent: 'space-between', paddingTop: insets.top + space.xs }}>
            <Row justify="space-between" style={{ paddingHorizontal: space.md }}>
              <CircleButton icon="back" onPress={goBack} label="Back" />
              <Row gap={space.xs}>
                <CircleButton
                  icon={data.is_saved ? 'saved' : 'save'}
                  onPress={() => toggleSave.mutate(data.is_saved)}
                  label={data.is_saved ? 'Remove from saved' : 'Save'}
                  active={data.is_saved}
                />
                <CircleButton
                  icon="share"
                  onPress={async () => {
                    try {
                      await shareExperience(data.id, data.title);
                    } catch (cause) {
                      showAlert(
                        'Could not share',
                        cause instanceof Error ? cause.message : 'Try again in a moment.',
                      );
                    }
                  }}
                  label="Share"
                />
              </Row>
            </Row>

            <View style={{ padding: space.lg, gap: 6 }}>
              {descriptive.neighbourhood ? (
                <Row gap={5}>
                  <Icon name="location" size={14} color="rgba(255,255,255,0.85)" />
                  <T variant="smallStrong" color="rgba(255,255,255,0.85)">
                    {descriptive.neighbourhood}
                    {descriptive.destination ? ` · ${descriptive.destination}` : ''}
                  </T>
                </Row>
              ) : null}
              <T variant="displayL" color="#FFFFFF">
                {data.title}
              </T>
            </View>
          </View>
        </Photo>

        {/* ── Score + external rating ────────────────────────────────── */}
        <Gutter style={{ marginTop: space.lg }}>
          <Card level="card">
            <View style={{ padding: space.md, gap: space.md }}>
              {data.experience_score !== null ? (
                <ScoreBadge score={data.experience_score} size="large" onExplain={() => setExplaining(true)} />
              ) : null}

              {dynamic.rating ? (
                <>
                  <Divider />
                  <Row justify="space-between">
                    <View>
                      <T variant="label" color={colors.text.tertiary}>
                        Public rating
                      </T>
                      <T variant="small" color={colors.text.secondary}>
                        {dynamic.rating.value.toFixed(1)} from {dynamic.rating.count.toLocaleString()} reviews
                      </T>
                    </View>
                    <T variant="caption" color={colors.text.tertiary}>
                      {sourceLabel(dynamic.rating.freshness.source)}
                    </T>
                  </Row>
                </>
              ) : null}
            </View>
          </Card>
        </Gutter>

        {/* ── Categories ─────────────────────────────────────────────── */}
        <Gutter style={{ marginTop: space.md }}>
          <Row gap={space.xs} wrap>
            {descriptive.categories.map((category) => (
              <Chip key={category.key} label={category.label} size="small" />
            ))}
          </Row>
        </Gutter>

        {/* ── Why you'll like it ─────────────────────────────────────── */}
        {explanation && explanation.positive.length > 0 ? (
          <Gutter>
            <SectionHeader title="Why you'll like it" />
            <WhyThisFits reasons={toFitReasons(explanation.positive)} title="For this trip" tone="warm" />
          </Gutter>
        ) : null}

        {/* ── Live context ───────────────────────────────────────────── */}
        <Gutter>
          <SectionHeader title="Right now" caption="Facts that change, with where they came from" />
          <Card>
            <View style={{ padding: space.md, gap: space.md }}>
              <Row justify="space-between" align="center">
                <StatusPill kind={status} />
                {closesLabel && !dynamic.opening_hours.always_open && status !== 'closed' ? (
                  <T variant="small" color={colors.text.secondary}>
                    {closesLabel}
                  </T>
                ) : null}
              </Row>
              {status !== 'closed' && visitFitsNow(dynamic.opening_hours.fits_before_close) === 'too_late' ? (
                <Note tone="warning">Not enough time to get there and visit before it closes today.</Note>
              ) : null}

              <Divider />

              <Fact
                label="Price"
                value={dynamic.price_from.is_free ? 'Free' : (dynamic.price_from.value?.formatted ?? 'Not verified')}
                freshness={dynamic.price_from.freshness}
                caption={dynamic.price_from.is_free && !dynamic.price_from.freshness.source ? 'Listed as free' : undefined}
                icon="money"
              />
              <Fact
                label="Opening hours"
                value={dynamic.opening_hours.known ? 'Checked' : 'Not verified'}
                freshness={dynamic.opening_hours.freshness}
                icon="clock"
              />
              {dynamic.opening_hours.freshness.is_stale || !dynamic.opening_hours.known ? (
                <Button
                  label="Refresh opening hours"
                  tone="secondary"
                  onPress={() => refreshHours.mutate()}
                  loading={refreshHours.isPending}
                />
              ) : null}

              {dynamic.requires_booking ? (
                <Note tone="warning" icon={<Icon name="ticket" size={16} color={colors.status.warning} />}>
                  Usually needs booking ahead
                  {dynamic.booking_lead_time_hours ? ` — about ${dynamic.booking_lead_time_hours} hours` : ''}.
                </Note>
              ) : null}
            </View>
          </Card>
        </Gutter>

        {/* ── Quick facts ────────────────────────────────────────────── */}
        <Gutter>
          <SectionHeader title="Quick facts" />
          <Row gap={space.xs} wrap>
            <FactTile icon="clock" label="Duration" value={minutesLabel(descriptive.expected_duration_minutes)} />
            <FactTile icon="weather" label="Setting" value={titleCase(descriptive.weather_exposure)} />
            <FactTile icon="walk" label="Effort" value={titleCase(descriptive.energy_level)} />
            {descriptive.best_time_of_day.length > 0 ? (
              <FactTile icon="camera" label="Best time" value={titleCase(descriptive.best_time_of_day[0])} />
            ) : null}
          </Row>
        </Gutter>

        {/* ── Why it matters ─────────────────────────────────────────── */}
        <Gutter>
          <SectionHeader title="Why it matters" />
          <T variant="bodyL">{descriptive.why_it_matters}</T>
          {descriptive.best_for ? (
            <View style={{ marginTop: space.md }}>
              <T variant="label" color={colors.text.tertiary}>
                Best for
              </T>
              <T variant="body" color={colors.text.secondary}>
                {descriptive.best_for}
              </T>
            </View>
          ) : null}
        </Gutter>

        {/* ── Know before you go ─────────────────────────────────────── */}
        {descriptive.know_before_you_go.length > 0 ? (
          <Gutter>
            <SectionHeader title="Know before you go" />
            <Card>
              <View style={{ padding: space.md, gap: space.sm }}>
                {descriptive.know_before_you_go.map((line) => (
                  <Row key={line} align="flex-start" gap={space.xs}>
                    <Icon name="info" size={15} color={colors.text.tertiary} />
                    <T variant="small" color={colors.text.secondary} style={{ flex: 1 }}>
                      {line}
                    </T>
                  </Row>
                ))}
              </View>
            </Card>
          </Gutter>
        ) : null}

        {descriptive.what_to_wear ? (
          <Gutter>
            <SectionHeader title="At this place" />
            <Card>
              <View style={{ padding: space.md }}>
                <Row align="flex-start" gap={space.xs}>
                  <Icon name="person" size={15} color={colors.text.tertiary} />
                  <T variant="small" color={colors.text.secondary} style={{ flex: 1 }}>
                    {descriptive.what_to_wear}
                  </T>
                </Row>
              </View>
            </Card>
          </Gutter>
        ) : null}

        {descriptive.traveller_tip ? (
          <Gutter>
            <SectionHeader title="Traveller tip" />
            <Note tone="success" icon={<Icon name="sparkle" size={16} color={colors.status.open} />}>
              {descriptive.traveller_tip}
            </Note>
          </Gutter>
        ) : null}

        {/* ── Signals (not a "tourist trap" label) ───────────────────── */}
        <Gutter>
          <SectionHeader title="Signals" caption="Transparent measures rather than a verdict" />
          <Card>
            <View style={{ padding: space.md, gap: space.md }}>
              <Meter label="Distinctive for this city" value={signals.uniqueness} />
              <Meter label="Value for money" value={signals.value_for_money} />
              <Meter label="Tourist concentration" value={signals.tourist_concentration} inverted />
              <Meter label="Queue risk" value={signals.queue_risk} inverted />
            </View>
          </Card>
        </Gutter>

        {/* ── Accessibility ──────────────────────────────────────────── */}
        <Gutter>
          <SectionHeader title="Accessibility" />
          <Card>
            <View style={{ padding: space.md, gap: space.xs }}>
              {Object.entries(data.accessibility.claims).length === 0 ? (
                <T variant="small" color={colors.text.secondary}>
                  No accessibility information has been verified for this yet.
                </T>
              ) : (
                Object.entries(data.accessibility.claims).map(([key, value]) => (
                  <Row key={key} justify="space-between">
                    <T variant="small" color={colors.text.secondary}>
                      {sentenceCase(key)}
                    </T>
                    <T variant="smallStrong">{claimValue(value)}</T>
                  </Row>
                ))
              )}
              <T variant="caption" color={colors.text.tertiary}>
                {data.accessibility.note}
                {data.accessibility.source ? ` Source: ${sourceLabel(data.accessibility.source)}.` : ''}
              </T>
            </View>
          </Card>
        </Gutter>

        {/* ── Offers ─────────────────────────────────────────────────── */}
        {dynamic.offers.length > 0 ? (
          <Gutter>
            <SectionHeader title="Tickets" caption="Provider-neutral — differences shown plainly" />
            {dynamic.offers.map((offer) => (
              <OfferCard
                key={`${offer.provider}-${offer.provider_product_id}`}
                offer={offer}
                experienceId={data.id}
              />
            ))}
          </Gutter>
        ) : null}

        {/* ── Combine with ───────────────────────────────────────────── */}
        {Object.keys(data.related).length > 0 ? (
          <Gutter>
            <SectionHeader title="Combine it with" caption="Close by, and sensible in sequence" />
            {Object.entries(data.related).map(([type, items]) => (
              <View key={type} style={{ marginBottom: space.md }}>
                <T variant="label" color={colors.text.tertiary} style={{ marginBottom: space.xs }}>
                  {relatedLabel(type)}
                </T>
                <Row gap={space.xs} wrap>
                  {items.map((item) => (
                    <Chip key={item.id} label={item.title} size="small" onPress={() => router.push(`/experience/${item.id}`)} />
                  ))}
                </Row>
              </View>
            ))}
          </Gutter>
        ) : null}

        {/* ── Getting there ──────────────────────────────────────────── */}
        {location ? (
          <Gutter>
            <SectionHeader title="Getting there" />
            <Card>
              <View style={{ padding: space.md, gap: space.sm }}>
                <T variant="bodyStrong">{location.name}</T>
                {location.address ? (
                  <T variant="small" color={colors.text.secondary}>
                    {location.address}
                  </T>
                ) : null}
                <Button
                  label="Open directions"
                  tone="secondary"
                  size="small"
                  icon={<Icon name="directions" size={16} color={colors.text.primary} />}
                  onPress={() => Linking.openURL(location.directions_url)}
                  style={{ alignSelf: 'flex-start', marginTop: space.xs }}
                />
              </View>
            </Card>
          </Gutter>
        ) : null}

        {/* ── Sources ────────────────────────────────────────────────── */}
        <Gutter>
          <SectionHeader title="Where this came from" />
          <Card tone="sunken" bordered={false} level="none">
            <View style={{ padding: space.md, gap: space.xs }}>
              {data.sources.length === 0 ? (
                <T variant="small" color={colors.text.secondary}>
                  Written in-house.
                </T>
              ) : (
                data.sources.map((source) => (
                  <Pressable
                    key={source.kind}
                    disabled={!source.url}
                    onPress={() => source.url && Linking.openURL(source.url)}
                  >
                    <Row justify="space-between" gap={space.sm}>
                      <T variant="small" color={colors.text.tertiary}>
                        {titleCase(source.kind)}
                      </T>
                      <T
                        variant="small"
                        color={source.url ? colors.action.primary : colors.text.primary}
                        style={{ flex: 1 }}
                        align="right"
                        numberOfLines={2}
                      >
                        {source.name}
                      </T>
                    </Row>
                  </Pressable>
                ))
              )}
            </View>
          </Card>
        </Gutter>

        {!data.is_completed ? (
          <Gutter style={{ marginBottom: space.lg }}>
            <Button
              label="I did this"
              tone="secondary"
              onPress={() =>
                markComplete.mutate(undefined, {
                  onSuccess: () => setJournalOpen(true),
                })
              }
            />
          </Gutter>
        ) : null}
      </ScrollView>

      {/* ── Sticky adaptive CTA ────────────────────────────────────────── */}
      <View
        style={{
          position: 'absolute',
          left: 0,
          right: 0,
          bottom: 0,
          paddingHorizontal: space.lg,
          paddingTop: space.sm,
          paddingBottom: insets.bottom + space.sm,
          backgroundColor: colors.background.elevated,
          borderTopWidth: 1,
          borderTopColor: colors.border.subtle,
          ...elevation.sheet,
        }}
      >
        <Row gap={space.xs}>
          <Button
            label={data.is_saved ? 'Saved' : 'Save'}
            tone="secondary"
            onPress={() => toggleSave.mutate(data.is_saved)}
            icon={<Icon name={data.is_saved ? 'saved' : 'save'} size={17} color={colors.text.primary} />}
            style={{ flex: 1 }}
          />
          {data.is_completed ? (
            <Button
              label="Journal"
              onPress={() => setJournalOpen(true)}
              haptic="medium"
              style={{ flex: 1.4 }}
            />
          ) : (
            <Button
              label={primaryCta.label}
              onPress={primaryCta.onPress}
              disabled={primaryCta.disabled}
              haptic="medium"
              style={{ flex: 1.4 }}
            />
          )}
        </Row>
      </View>

      {/* ── Add to plan ────────────────────────────────────────────────── */}
      <AddToPlanSheet
        visible={planning}
        onClose={closePlanning}
        experience={{
          id: data.id,
          title: data.title,
          durationMinutes: descriptive.expected_duration_minutes,
          bestTimeOfDay: descriptive.best_time_of_day,
        }}
        journey={journey}
        journeyId={session.journeyId}
        tripId={session.tripId}
        timezone={timezone}
        today={firstDay}
        busy={adding}
        repeat={repeat}
        error={planError}
        pendingAcknowledgements={pendingAcknowledgements}
        onConfirm={(choice) => void confirmAddToDay(choice)}
        onCancelRepeat={closePlanning}
        onGoToTrip={() => {
          closePlanning();
          router.push('/(tabs)/trip');
        }}
      />

      {/* ── Score explanation (Figma: 12) ──────────────────────────────── */}
      <Sheet visible={explaining} onClose={() => setExplaining(false)}>
        {explanation ? (
          <ScoreExplanation
            score={explanation.score}
            positives={explanation.positive}
            considerations={explanation.negative}
          />
        ) : null}
      </Sheet>

      {/* ── Offers sheet ───────────────────────────────────────────────── */}
      <Sheet visible={expanded === 'offers'} onClose={() => setExpanded(null)} title="Ticket options">
        <View style={{ gap: space.sm }}>
          {dynamic.offers.map((offer) => (
            <OfferCard
              key={`sheet-${offer.provider}-${offer.provider_product_id}`}
              offer={offer}
              experienceId={data.id}
            />
          ))}
          {!data.is_completed ? (
            <Button
              label="I did this"
              tone="secondary"
              onPress={() => {
                markComplete.mutate(undefined, {
                  onSuccess: () => {
                    setExpanded(null);
                    setJournalOpen(true);
                  },
                });
              }}
            />
          ) : (
            <Button label="Add a journal note" tone="secondary" onPress={() => {
              setExpanded(null);
              setJournalOpen(true);
            }} />
          )}
        </View>
      </Sheet>

      {/* ── Journal (private by default) ──────────────────────────────── */}
      <Sheet visible={journalOpen} onClose={() => setJournalOpen(false)} title="Journal">
        <View style={{ gap: space.md }}>
          <T variant="small" color={colors.text.secondary}>
            Private unless you choose otherwise. Your note stays on your passport.
          </T>
          {journal.isLoading || journal.isFetching || journalHydratedFor !== id ? (
            <ActivityIndicator color={colors.action.primary} />
          ) : (
            <>
              <View style={{ gap: space.xs }}>
                <T variant="label" color={colors.text.tertiary}>
                  Rating
                </T>
                <Row gap={space.xs}>
                  {[1, 2, 3, 4, 5].map((value) => (
                    <Chip
                      key={value}
                      label={String(value)}
                      selected={rating === value}
                      onPress={() => setRating(value)}
                    />
                  ))}
                </Row>
              </View>
              <View style={{ gap: 6 }}>
                <T variant="label" color={colors.text.tertiary}>
                  Best part
                </T>
                <TextInput
                  accessibilityLabel="Best part"
                  value={bestPart}
                  onChangeText={setBestPart}
                  placeholder="What should you remember?"
                  placeholderTextColor={colors.text.tertiary}
                  style={{
                    borderWidth: 1,
                    borderColor: colors.border.strong,
                    borderRadius: radius.control,
                    paddingHorizontal: space.md,
                    paddingVertical: 12,
                    color: colors.text.primary,
                    backgroundColor: colors.background.elevated,
                    minHeight: 48,
                  }}
                />
              </View>
              <View style={{ gap: 6 }}>
                <T variant="label" color={colors.text.tertiary}>
                  Private note
                </T>
                <TextInput
                  accessibilityLabel="Private note"
                  value={privateNote}
                  onChangeText={setPrivateNote}
                  placeholder="Only you will see this"
                  placeholderTextColor={colors.text.tertiary}
                  multiline
                  style={{
                    borderWidth: 1,
                    borderColor: colors.border.strong,
                    borderRadius: radius.control,
                    paddingHorizontal: space.md,
                    paddingVertical: 12,
                    color: colors.text.primary,
                    backgroundColor: colors.background.elevated,
                    minHeight: 96,
                    textAlignVertical: 'top',
                  }}
                />
              </View>
              <Button
                label={writeJournal.isPending ? 'Saving…' : 'Save journal note'}
                disabled={writeJournal.isPending}
                onPress={async () => {
                  try {
                    await writeJournal.mutateAsync({
                      rating,
                      best_part: bestPart.trim() || null,
                      private_note: privateNote.trim() || null,
                      is_public: false,
                    });
                    setJournalOpen(false);
                    showAlert('Saved', 'Your private journal note is on your passport.');
                  } catch {
                    /* hook alerts */
                  }
                }}
              />
            </>
          )}
        </View>
      </Sheet>
    </View>
  );
}

function CircleButton({
  icon,
  onPress,
  label,
  active,
}: {
  icon: IconName;
  onPress: () => void;
  label: string;
  active?: boolean;
}) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      onPress={onPress}
      hitSlop={6}
      style={({ pressed }) => ({
        width: TOUCH_TARGET,
        height: TOUCH_TARGET,
        borderRadius: TOUCH_TARGET / 2,
        backgroundColor: 'rgba(13,27,42,0.55)',
        alignItems: 'center',
        justifyContent: 'center',
        opacity: pressed ? 0.75 : 1,
      })}
    >
      <Icon name={icon} size={20} color={active ? '#FF6B5E' : '#FFFFFF'} strokeWidth={1.9} />
    </Pressable>
  );
}

function Fact({
  label,
  value,
  freshness,
  icon,
  caption,
}: {
  label: string;
  value: string;
  freshness: Freshness;
  icon: IconName;
  caption?: string;
}) {
  const colors = useTheme();

  return (
    <View style={{ gap: 2 }}>
      <Row justify="space-between">
        <Row gap={6}>
          <Icon name={icon} size={15} color={colors.text.tertiary} />
          <T variant="small" color={colors.text.secondary}>
            {label}
          </T>
        </Row>
        <T variant="bodyStrong">{value}</T>
      </Row>
      <T variant="caption" color={freshness.is_stale ? colors.status.warning : colors.text.tertiary} align="right">
        {caption ?? (freshness.source ? `${freshness.label} · ${sourceLabel(freshness.source)}` : 'Not verified')}
      </T>
    </View>
  );
}

function FactTile({ icon, label, value }: { icon: IconName; label: string; value: string }) {
  const colors = useTheme();

  return (
    <View
      style={{
        flexGrow: 1,
        minWidth: '46%',
        backgroundColor: colors.background.elevated,
        borderWidth: 1,
        borderColor: colors.border.subtle,
        borderRadius: radius.control,
        padding: space.sm,
        gap: 4,
      }}
    >
      <Row gap={6}>
        <Icon name={icon} size={15} color={colors.text.tertiary} />
        <T variant="caption" color={colors.text.tertiary}>
          {label}
        </T>
      </Row>
      <T variant="bodyStrong">{value}</T>
    </View>
  );
}

/** "step_free_route" → "Step free route". */
function sentenceCase(key: string): string {
  const words = key.replace(/_/g, ' ').trim();

  return words.charAt(0).toUpperCase() + words.slice(1).toLowerCase();
}

/** Raw claim values read as answers, not as data. */
function claimValue(value: unknown): string {
  if (value === true) return 'Yes';
  if (value === false) return 'No';
  if (value === null || value === undefined || value === '') return 'Unknown';

  return sentenceCase(String(value));
}

/** "Wed 28 Oct · 09:30" — the slot's own calendar day, not the phone's. */
function slotLabel(slot: AvailabilitySlot): string {
  const [year, month, day] = slot.date.split('-').map(Number);
  const date = new Date(Date.UTC(year, month - 1, day)).toLocaleDateString('en-GB', {
    weekday: 'short',
    day: 'numeric',
    month: 'short',
    timeZone: 'UTC',
  });

  return slot.start_time ? `${date} · ${slot.start_time.slice(0, 5)}` : date;
}

function slotStartsAt(slot: AvailabilitySlot): string {
  const time = slot.start_time && /^\d{2}:\d{2}/.test(slot.start_time)
    ? slot.start_time.slice(0, 5)
    : '11:30';

  return `${slot.date}T${time}:00`;
}

function OfferCard({ offer, experienceId }: { offer: Offer; experienceId: string }) {
  const colors = useTheme();
  const router = useRouter();
  const createBooking = useCreateBooking();
  const [picking, setPicking] = useState(false);
  const [busy, setBusy] = useState(false);

  const availability = useAvailability(experienceId, picking && offer.fulfilment === 'native');
  const slots = useMemo(() => {
    const row = availability.data?.find(
      (item) =>
        item.provider === offer.provider && item.provider_product_id === offer.provider_product_id,
    );

    return row?.slots ?? [];
  }, [availability.data, offer.provider, offer.provider_product_id]);

  const book = async (startsAt?: string | null) => {
    const key = newIdempotencyKey();
    setBusy(true);
    recordEvents([{ type: 'booking_started', subject_type: 'experience', subject_id: experienceId, properties: { provider: offer.provider } }]);

    try {
      const booking = await createBooking.mutateAsync({
        provider: offer.provider,
        provider_product_id: offer.provider_product_id,
        quantity: 1,
        starts_at: startsAt ?? undefined,
        idempotency_key: key,
      });

      recordEvents([
        {
          type: 'booking_confirmed',
          subject_type: 'experience',
          subject_id: experienceId,
          properties: { provider: offer.provider, state: booking.state, reference: booking.reference },
        },
      ]);

      setPicking(false);

      if (booking.state === 'confirmed') {
        registerForPush().catch(() => {});
      }

      if (booking.redirect_url) {
        await Linking.openURL(booking.redirect_url);
      }

      confirmAction(
        booking.state === 'confirmed' ? 'Booked' : 'Continue with the supplier',
        booking.state === 'confirmed'
          ? `Reference ${booking.reference}. Your tickets are in Bookings.`
          : `Reference ${booking.reference}. Finish payment with ${sourceLabel(offer.provider)}, then return to Bookings.`,
        {
          confirmLabel: 'Open Bookings',
          cancelLabel: 'Stay here',
          onConfirm: () => router.push('/(tabs)/bookings'),
        },
      );
    } catch (cause) {
      recordEvents([
        {
          type: 'booking_failed',
          subject_type: 'experience',
          subject_id: experienceId,
          properties: { provider: offer.provider, message: cause instanceof Error ? cause.message : 'unknown' },
        },
      ]);
    } finally {
      setBusy(false);
    }
  };

  const onPress = async () => {
    if (offer.degraded) {
      showAlert('Supplier unavailable', 'This supplier is not responding right now. Try another option or come back shortly.');
      return;
    }

    if (offer.fulfilment === 'redirect') {
      await book(null);
      return;
    }

    setPicking(true);
  };

  return (
    <Card style={{ marginBottom: space.sm }}>
      <View style={{ padding: space.md, gap: space.sm }}>
        <Row justify="space-between" align="flex-start" gap={space.sm}>
          <T variant="bodyStrong" style={{ flex: 1 }} numberOfLines={2}>
            {offer.title}
          </T>
          <T variant="h3" color={colors.action.primary}>
            {offer.price_from?.formatted ?? '—'}
          </T>
        </Row>

        <Row gap={space.xs} wrap>
          <StatusPill
            kind={offer.fulfilment === 'native' ? 'available' : 'unknown'}
            label={offer.fulfilment === 'native' ? 'Book here' : 'Supplier checkout'}
          />
          <T variant="caption" color={colors.text.tertiary}>
            {sourceLabel(offer.provider)}
          </T>
        </Row>

        {offer.cancellation_policy ? (
          <T variant="small" color={colors.text.secondary}>
            {offer.cancellation_policy}
          </T>
        ) : null}

        {offer.degraded ? (
          <Note tone="warning">This supplier is not responding, so its price may be out of date.</Note>
        ) : null}

        <Button
          label={
            busy
              ? 'Working…'
              : offer.fulfilment === 'native'
                ? 'Check availability'
                : 'Continue to supplier'
          }
          tone="secondary"
          size="small"
          onPress={onPress}
          disabled={busy}
          style={{ alignSelf: 'flex-start' }}
        />
      </View>

      <Sheet
        visible={picking}
        onClose={() => !busy && setPicking(false)}
        title="Choose a time"
      >
        <View style={{ gap: space.sm }}>
          {availability.isLoading ? (
            <ActivityIndicator color={colors.action.primary} />
          ) : null}

          {availability.isError ? (
            <Note tone="warning">
              {availability.error instanceof Error
                ? availability.error.message
                : 'Could not load availability.'}
            </Note>
          ) : null}

          {!availability.isLoading && !availability.isError && slots.length === 0 ? (
            <Note tone="warning">
              No live slots from {sourceLabel(offer.provider)} in the next few days. Nothing was booked.
            </Note>
          ) : null}

          {slots.map((slot) => {
            const startsAt = slotStartsAt(slot);
            const label = slotLabel(slot);

            return (
              <Button
                key={`${slot.date}-${slot.start_time ?? 'any'}`}
                label={slot.price ? `${label} · ${slot.price.formatted}` : label}
                tone="secondary"
                onPress={() =>
                  /* Tapping a time used to book it on the spot. A purchase
                     gets one look at what it is before it happens. */
                  confirmAction(
                    `Book ${offer.title}?`,
                    `${label}${slot.price ? ` · ${slot.price.formatted}` : ''}. ${offer.cancellation_policy ?? ''}`.trim(),
                    { confirmLabel: 'Book', onConfirm: () => book(startsAt) },
                  )
                }
                disabled={busy}
              />
            );
          })}
        </View>
      </Sheet>
    </Card>
  );
}

/** Today, kept inside the stay: its first day if it has not begun, null if it is over. */
function dayForStay(starts: string | null | undefined, ends: string | null | undefined, timezone: string): string | null {
  const today = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).format(new Date());

  if (ends && today > ends) return null;
  if (starts && today < starts) return starts;
  return today;
}

function Meter({ label, value, inverted }: { label: string; value: number; inverted?: boolean }) {
  const colors = useTheme();
  const good = inverted ? value <= 40 : value >= 65;

  return (
    <View style={{ gap: 6 }}>
      <Row justify="space-between">
        <T variant="small" color={colors.text.secondary}>
          {label}
        </T>
        <T variant="smallStrong" color={good ? colors.status.open : colors.text.secondary}>
          {value}
        </T>
      </Row>
      <View style={{ height: 6, borderRadius: 3, backgroundColor: colors.background.sunken, overflow: 'hidden' }}>
        <View
          style={{
            width: `${Math.max(2, Math.min(100, value))}%`,
            height: 6,
            borderRadius: 3,
            backgroundColor: good ? colors.status.open : colors.text.tertiary,
          }}
        />
      </View>
    </View>
  );
}
