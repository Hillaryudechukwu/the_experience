import React, { useEffect, useState } from 'react';
import { InputAccessoryView, Keyboard, Platform, Pressable, TextInput, View } from 'react-native';
import { useRouter } from 'expo-router';

import { useCreateJourney, useUpdateProfile } from '../../src/api/hooks';
import { Icon } from '../../src/components/Icon';
import { OnboardingChrome, OnboardingIntro } from '../../src/components/OnboardingChrome';
import { Button, Gutter, Note, Row, Screen, SectionHeader, T } from '../../src/components/primitives';
import { DateRangeCalendar } from '../../src/components/DateRangeCalendar';
import { isoDate, stayBounds, stayRangeLabel } from '../../src/lib/format';
import { agesForChildren, childAgesForRequest, parseChildAge, useOnboardingDraft } from '../../src/store/draft';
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
  { value: 60, label: 'A mix' },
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
          child_ages: childAgesForRequest(draft.childAges, draft.children),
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
              share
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
          <Counter label="Adults" value={draft.adults} min={1} onChange={(adults) => draft.set({ adults, adultsBumped: false })} />
          <Counter
            label="Children"
            value={draft.children}
            min={0}
            onChange={(children) => draft.set({ children, childAges: agesForChildren(draft.childAges, children) })}
          />
        </Row>
        {draft.children > 0 ? (
          <ChildAges
            ages={agesForChildren(draft.childAges, draft.children)}
            onChange={(childAges) => draft.set({ childAges })}
          />
        ) : null}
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
  share = false,
  onPress,
}: {
  label: string;
  hint?: string;
  selected: boolean;
  /** Two per row, so a fourth option stays half width rather than a full bar. */
  share?: boolean;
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
        ...(share ? { flexBasis: '40%' as const, maxWidth: '48%' as const } : { minWidth: '30%' as const }),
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

/**
 * One optional age box per child. Ages only leave out places a child may not
 * enter; leaving a box blank is fine and nothing is assumed.
 */
function ChildAges({ ages, onChange }: { ages: (number | null)[]; onChange: (ages: (number | null)[]) => void }) {
  const colors = useTheme();
  const [typed, setTyped] = useState<Record<number, string>>({});

  /* A child removed takes its typed text with it, so a child added back starts blank. */
  useEffect(() => {
    setTyped((current) =>
      Object.fromEntries(Object.entries(current).filter(([index]) => Number(index) < ages.length)),
    );
  }, [ages.length]);

  return (
    <View style={{ marginTop: space.md, gap: space.sm }}>
      <T variant="caption" color={colors.text.secondary}>
        Ages are optional. We only use them to leave out places with an age limit. Leave blank to skip.
      </T>
      <Row gap={space.sm} wrap>
        {ages.map((age, index) => {
          const text = typed[index] ?? (age === null ? '' : String(age));
          const invalid = text.trim() !== '' && parseChildAge(text) === null;

          return (
            <View key={index} style={{ gap: 4, minWidth: 96 }}>
              <T variant="small" color={colors.text.secondary}>
                Child {index + 1}
              </T>
              {/* Above the box, not below it: on iOS the keyboard's Done bar
                  sits directly under the focused field and would hide it. */}
              {invalid ? (
                <T variant="caption" color={colors.text.tertiary}>
                  Use 0 to 17
                </T>
              ) : null}
              <TextInput
                accessibilityLabel={`Age of child ${index + 1} (optional)`}
                accessibilityHint="Between 0 and 17. Leave blank to skip."
                placeholder="Age"
                placeholderTextColor={colors.text.tertiary}
                keyboardType="number-pad"
                inputMode="numeric"
                maxLength={2}
                inputAccessoryViewID={Platform.OS === 'ios' ? `${CHILD_AGE_ACCESSORY}-${index}` : undefined}
                value={text}
                onChangeText={(value) => {
                  setTyped((current) => ({ ...current, [index]: value }));
                  const next = [...ages];
                  next[index] = parseChildAge(value);
                  onChange(next);
                }}
                style={{
                  paddingVertical: 10,
                  paddingHorizontal: space.sm,
                  borderRadius: radius.control,
                  borderWidth: 1,
                  borderColor: invalid ? colors.status.warning : colors.border.subtle,
                  backgroundColor: colors.background.elevated,
                  color: colors.text.primary,
                  fontFamily: 'Inter_400Regular',
                  fontSize: 16,
                }}
              />
            </View>
          );
        })}
      </Row>
      {/* The iOS number pad has no return key, so give it a way to close. iOS attaches
          one of these to one box, so moving between boxes needs one each. */}
      {Platform.OS === 'ios'
        ? ages.map((_, index) => (
            <InputAccessoryView key={index} nativeID={`${CHILD_AGE_ACCESSORY}-${index}`}>
              <View
                style={{
                  flexDirection: 'row',
                  justifyContent: 'flex-end',
                  paddingHorizontal: space.md,
                  paddingVertical: space.xs,
                  backgroundColor: colors.background.elevated,
                  borderTopWidth: 1,
                  borderTopColor: colors.border.subtle,
                }}
              >
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel="Done"
                  onPress={() => Keyboard.dismiss()}
                  hitSlop={8}
                  style={{ paddingVertical: space.xs, paddingHorizontal: space.sm }}
                >
                  <T variant="label" color={colors.action.primary}>
                    Done
                  </T>
                </Pressable>
              </View>
            </InputAccessoryView>
          ))
        : null}
    </View>
  );
}

const CHILD_AGE_ACCESSORY = 'child-age-done';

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
