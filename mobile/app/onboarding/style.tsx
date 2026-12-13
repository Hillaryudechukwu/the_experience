import React, { useEffect, useState } from 'react';
import { Pressable, View } from 'react-native';
import { useRouter } from 'expo-router';

import { useCreateJourney, useUpdateProfile } from '../../src/api/hooks';
import { Icon } from '../../src/components/Icon';
import { OnboardingChrome, OnboardingIntro } from '../../src/components/OnboardingChrome';
import { Button, Gutter, Note, Row, Screen, SectionHeader, T } from '../../src/components/primitives';
import { DateRangeCalendar } from '../../src/components/DateRangeCalendar';
import { isoDate, stayBounds, stayRangeLabel } from '../../src/lib/format';
import { useOnboardingDraft } from '../../src/store/draft';
import { useSession } from '../../src/store/session';
import { radius, space, useTheme } from '../../src/theme';

const PACE = [
  { key: 'slow', label: 'Slow', hint: '2 things a day' },
  { key: 'moderate', label: 'Balanced', hint: '3 things a day' },
  { key: 'fast', label: 'Packed', hint: '5 things a day' },
] as const;

const BUDGET = [
  { key: 'budget', label: 'Budget' },
  { key: 'moderate', label: 'Moderate' },
  { key: 'premium', label: 'Comfortable' },
  { key: 'luxury', label: 'Premium' },
] as const;

const TOURIST_STYLE = [
  { value: 85, label: 'Iconic first' },
  { value: 60, label: 'Balanced' },
  { value: 25, label: 'Mostly local' },
];

/** Travel style (Figma: 14.6), then everything is submitted at once. */
export default function TravelStyle() {
  const colors = useTheme();
  const router = useRouter();
  const draft = useOnboardingDraft();
  const session = useSession();
  const [error, setError] = useState<string | null>(null);

  const updateProfile = useUpdateProfile();
  const createJourney = useCreateJourney();

  const busy = updateProfile.isPending || createJourney.isPending;

  /* Romantic getaway says two people. The counter used to stay at 1 unless
     they noticed and raised it. */
  useEffect(() => {
    if (
      draft.reason
      && ['romantic', 'honeymoon', 'anniversary'].includes(draft.reason)
      && draft.adults < 2
    ) {
      draft.set({ adults: 2 });
    }
  }, [draft.reason]);

  const finish = async () => {
    setError(null);

    try {
      await updateProfile.mutateAsync({
        ...(draft.interests.length > 0
          ? { interests: Object.fromEntries(draft.interests.map((key) => [key, 85])) }
          : {}),
        travel_pace: draft.pace,
        budget_level: draft.budget,
        iconic_vs_local: draft.touristStyle,
      });

      if (session.destinationId && draft.reason) {
        /* Setup is free; the trip is not. Journeys stay open without a month
           so onboarding can finish under BILLING_ENFORCED. POST /trips is
           behind the paywall — ready / Plan create one only after can_use.
           Without dates we fall back to three days from today rather than a
           journey with no dates at all. */
        const fallback = stayBounds(3, new Date(), session.destinationTimezone ?? undefined);

        /* Both halves or neither. Falling back independently paired a chosen
           arrival with a departure counted from today, which is an invalid
           range whenever the arrival is further off than that — and Skip
           reaches here without passing the disabled button that is supposed
           to stop a half-picked range getting this far. */
        const { starts_on, ends_on } =
          draft.startsOn && draft.endsOn
            ? { starts_on: draft.startsOn, ends_on: draft.endsOn }
            : fallback;
        const journey = await createJourney.mutateAsync({
          destination_id: session.destinationId,
          reason: draft.reason,
          familiarity: draft.familiarity,
          adults: draft.adults,
          children: draft.children,
          starts_on,
          ends_on,
          ...(draft.mission.trim() ? { mission_text: draft.mission.trim() } : {}),
        });

        /* A trip belongs to one journey. Keeping the previous one's id here
           would let ready / Plan build the old journey's itinerary under the
           new dates — re-onboarding in the same city does not clear it. */
        await session.setJourney(journey.id);
        await session.setTrip(null);
      }

      await session.completeOnboarding();
      draft.clear();
      router.replace('/onboarding/ready');
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'Something went wrong. Try again.');
    }
  };

  /* An arrival with no departure is not an answer. The edit screen refuses to
     save one for the same reason; here the CTA sits directly under the
     calendar, so without this a stray tap books a one-day trip. */
  const rangeIncomplete = !!draft.startsOn && !draft.endsOn;

  const finishLabel = busy ? 'Saving your setup…' : 'Show me what is worth doing';

  return (
    <Screen>
      <OnboardingChrome step={5} total={6} onSkip={finish} />
      <OnboardingIntro title="How do you like to travel?" body="You can change any of this later." />

      <Gutter>
        <SectionHeader title="Pace" />
        <Row gap={space.xs}>
          {PACE.map((option) => (
            <Choice
              key={option.key}
              label={option.label}
              hint={option.hint}
              selected={draft.pace === option.key}
              onPress={() => draft.set({ pace: option.key })}
            />
          ))}
        </Row>

        <SectionHeader title="Budget for experiences" />
        <Row gap={space.xs} wrap>
          {BUDGET.map((option) => (
            <Choice
              key={option.key}
              label={option.label}
              selected={draft.budget === option.key}
              onPress={() => draft.set({ budget: option.key })}
            />
          ))}
        </Row>

        <SectionHeader title="Iconic or local?" />
        <Row gap={space.xs}>
          {TOURIST_STYLE.map((option) => (
            <Choice
              key={option.value}
              label={option.label}
              selected={draft.touristStyle === option.value}
              onPress={() => draft.set({ touristStyle: option.value })}
            />
          ))}
        </Row>

        <SectionHeader
          title="When are you going?"
          caption={
            draft.startsOn && draft.endsOn
              ? stayRangeLabel(draft.startsOn, draft.endsOn)
              : 'Pick the days you will be there'
          }
        />
        <DateRangeCalendar
          startsOn={draft.startsOn}
          endsOn={draft.endsOn}
          onChange={(startsOn, endsOn) => draft.set({ startsOn, endsOn })}
          minDate={isoDate(new Date(), session.destinationTimezone ?? undefined)}
        />

        <SectionHeader title="Who is travelling?" />
        <Row gap={space.xl}>
          <Counter label="Adults" value={draft.adults} min={1} onChange={(adults) => draft.set({ adults })} />
          <Counter label="Children" value={draft.children} min={0} onChange={(children) => draft.set({ children })} />
        </Row>
      </Gutter>

      {error ? (
        <Gutter style={{ marginTop: space.lg }}>
          <Note tone="warning">{error}</Note>
        </Gutter>
      ) : null}

      <Gutter style={{ marginTop: space.xxl }}>
        <Button
          label={finishLabel}
          size="large"
          onPress={finish}
          loading={busy}
          disabled={busy || rangeIncomplete}
          haptic="medium"
        />
        {rangeIncomplete ? (
          <T variant="caption" color={colors.text.tertiary} style={{ marginTop: space.xs }}>
            Pick the day you leave. Tap the same day again for a single-day trip.
          </T>
        ) : null}
      </Gutter>
    </Screen>
  );
}

function Choice({
  label,
  hint,
  selected,
  onPress,
}: {
  label: string;
  hint?: string;
  selected: boolean;
  onPress: () => void;
}) {
  const colors = useTheme();

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ selected }}
      onPress={onPress}
      style={({ pressed }) => ({
        flexGrow: 1,
        minWidth: '30%',
        paddingVertical: space.sm,
        paddingHorizontal: space.sm,
        borderRadius: radius.control,
        backgroundColor: selected ? colors.action.soft : colors.background.elevated,
        borderWidth: 1.5,
        borderColor: selected ? colors.action.primary : colors.border.subtle,
        gap: 2,
        opacity: pressed ? 0.9 : 1,
      })}
    >
      <T variant="bodyStrong" color={selected ? colors.action.onSoft : colors.text.primary}>
        {label}
      </T>
      {hint ? (
        <T variant="caption" color={selected ? colors.action.onSoft : colors.text.tertiary}>
          {hint}
        </T>
      ) : null}
    </Pressable>
  );
}

function Counter({
  label,
  value,
  min,
  onChange,
}: {
  label: string;
  value: number;
  min: number;
  onChange: (value: number) => void;
}) {
  const colors = useTheme();

  return (
    <View style={{ gap: space.xs }}>
      <T variant="small" color={colors.text.secondary}>
        {label}
      </T>
      <Row gap={space.md}>
        <Stepper icon="minus" onPress={() => onChange(Math.max(min, value - 1))} label={`Fewer ${label}`} />
        <T variant="h3" style={{ minWidth: 18, textAlign: 'center' }}>
          {value}
        </T>
        <Stepper icon="plus" onPress={() => onChange(Math.min(12, value + 1))} label={`More ${label}`} />
      </Row>
    </View>
  );
}

function Stepper({ icon, onPress, label }: { icon: 'plus' | 'minus'; onPress: () => void; label: string }) {
  const colors = useTheme();

  return (
    <Pressable
      onPress={onPress}
      hitSlop={8}
      accessibilityRole="button"
      accessibilityLabel={label}
      style={({ pressed }) => ({
        width: 38,
        height: 38,
        borderRadius: 19,
        alignItems: 'center',
        justifyContent: 'center',
        backgroundColor: colors.background.elevated,
        borderWidth: 1,
        borderColor: colors.border.subtle,
        opacity: pressed ? 0.7 : 1,
      })}
    >
      <Icon name={icon} size={16} color={colors.text.primary} strokeWidth={2} />
    </Pressable>
  );
}
