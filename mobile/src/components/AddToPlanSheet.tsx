import React, { useEffect, useMemo, useState } from 'react';
import { Pressable, TextInput, View } from 'react-native';

import {
  useSchedulePreview,
  type ExistingVisit,
  type RepeatVisitConflict,
  type SchedulePreview,
  type SchedulePreviewDay,
} from '../api/hooks';
import type { Journey } from '../api/types';
import { addCalendarDays, clock, dayLabel, isoDate, minutesLabel, stayDayCount, stayRangeLabel } from '../lib/format';
import {
  acknowledgementChipSuffix,
  acknowledgementLabel,
  acknowledgeableCodes,
  uniqueAcknowledgements,
} from '../lib/scheduleAcknowledgements';
import { radius, space, useTheme } from '../theme';
import { Icon } from './Icon';
import { Sheet } from './Sheet';
import { Button, Chip, Loading, Note, Row, T } from './primitives';

/* ── Choosing a time ─────────────────────────────────────────────────────
 *
 * The sheet and the trip's "Change time" / "Move day" both ask the same
 * question — which day, which time — so the answer lives here once. Nothing
 * in this file writes to the plan: picking a suggestion only changes what the
 * confirm button says.
 */

export type SlotChoice = {
  date: string | null;
  /** The `starts_at` of the suggestion picked, or null while typing a time. */
  suggestion: string | null;
  manual: boolean;
  /** What was typed, "H:MM" or "HH:MM". */
  time: string;
  acknowledged: boolean;
};

export type SlotSelection = {
  date: string;
  starts_at: string;
  /** "14:00" — what the button and the screen reader say. */
  time: string;
  needsAcknowledge: boolean;
  acknowledgements: string[];
  /** Complete, and acknowledged where hours or travel are unconfirmed. */
  ready: boolean;
};

const TIME_PATTERN = /^([01]?\d|2[0-3]):([0-5]\d)$/;

/** The day's name as a traveller says it: "Friday". The date is a calendar day, so no zone applies. */
export function weekdayOf(date: string): string {
  const [year, month, day] = date.split('-').map(Number);

  return new Date(Date.UTC(year, month - 1, day)).toLocaleDateString('en-GB', { weekday: 'long', timeZone: 'UTC' });
}

function dateLabel(date: string): string {
  const [year, month, day] = date.split('-').map(Number);

  return new Date(Date.UTC(year, month - 1, day)).toLocaleDateString('en-GB', {
    weekday: 'long',
    day: 'numeric',
    month: 'short',
    timeZone: 'UTC',
  });
}

/** An ISO time with an offset can be compared with now; a bare clock time cannot. */
function hasOffset(iso: string): boolean {
  return /([zZ]|[+-]\d{2}:?\d{2})$/.test(iso);
}

function hasPassed(iso: string): boolean {
  return hasOffset(iso) && new Date(iso).getTime() < Date.now();
}

/**
 * A preview built on the phone, for when there is no trip to ask yet or the
 * stop has no place behind it. It makes no claim about opening hours: the
 * server checks those when the stop is added, and says so if they fail.
 */
export function buildLocalPreview({
  title,
  dates,
  timezone,
  durationMinutes,
  suggestHours = [10, 14, 18],
}: {
  title: string;
  dates: string[];
  timezone: string;
  durationMinutes: number;
  suggestHours?: number[];
}): SchedulePreview {
  return {
    experience_id: '',
    title,
    timezone,
    duration_minutes: durationMinutes,
    existing_visits: [],
    days: dates.map((date) => ({
      date,
      label: dateLabel(date),
      hours_known: true,
      open_intervals: [],
      suggestions: suggestHours.map((hour) => {
        const label = `${String(hour).padStart(2, '0')}:00`;

        return {
          starts_at: `${date}T${label}:00`,
          ends_at: `${date}T${label}:00`,
          label,
          available: true,
          reason: null,
          code: null,
          acknowledge_required: false,
          issues: [],
        };
      }),
    })),
  };
}

/** Every calendar day of a stay, or just `fallback` when the trip has no dates. */
export function stayDates(starts: string | null | undefined, ends: string | null | undefined, fallback: string): string[] {
  if (!starts || !ends) return [fallback];

  const count = stayDayCount(starts, ends);
  if (count === null) return [fallback];

  return Array.from({ length: Math.min(count, 60) }, (_, index) => addCalendarDays(starts, index));
}

/** Days still ahead (or today) in the destination, so a finished trip reads as finished. */
export function upcomingDays(preview: SchedulePreview): SchedulePreviewDay[] {
  const today = isoDate(new Date(), preview.timezone);

  return preview.days.filter((day) => day.date >= today);
}

function isOffered(day: SchedulePreviewDay | undefined, suggestion: SchedulePreviewDay['suggestions'][number]): boolean {
  return !!day && suggestion.available && !hasPassed(suggestion.starts_at);
}

/** The offered time nearest the hour that suits the place, on the earliest day that has one. */
export function initialChoice(days: SchedulePreviewDay[], preferredHour: number, preferredDate?: string | null): SlotChoice {
  const ordered = preferredDate
    ? [...days.filter((day) => day.date === preferredDate), ...days.filter((day) => day.date !== preferredDate)]
    : days;

  for (const day of ordered) {
    const offered = day.suggestions.filter((suggestion) => isOffered(day, suggestion));
    if (offered.length === 0) continue;

    const hourOf = (value: string) => Number(value.slice(0, 2));
    const best = offered.reduce((nearest, candidate) =>
      Math.abs(hourOf(candidate.label) - preferredHour) < Math.abs(hourOf(nearest.label) - preferredHour) ? candidate : nearest,
    );

    return { date: day.date, suggestion: best.starts_at, manual: false, time: '', acknowledged: false };
  }

  return { date: ordered[0]?.date ?? null, suggestion: null, manual: false, time: '', acknowledged: false };
}

export function resolveSelection(
  preview: SchedulePreview,
  choice: SlotChoice,
  pendingAcknowledgements: readonly string[] = [],
): SlotSelection | null {
  const day = preview.days.find((candidate) => candidate.date === choice.date);
  if (!day || !choice.date) return null;

  if (choice.manual) {
    const match = TIME_PATTERN.exec(choice.time.trim());
    if (!match) return null;

    const time = `${match[1].padStart(2, '0')}:${match[2]}`;
    /* Typed by hand against hours we could not read: that is the traveller's call. */
    const acknowledgements = uniqueAcknowledgements([
      ...(!day.hours_known && preview.experience_id !== '' ? ['hours_unconfirmed'] : []),
      ...pendingAcknowledgements,
    ]);

    return {
      date: choice.date,
      starts_at: `${choice.date}T${time}:00`,
      time,
      needsAcknowledge: acknowledgements.length > 0,
      acknowledgements,
      ready: acknowledgements.length === 0 || choice.acknowledged,
    };
  }

  const suggestion = day.suggestions.find((candidate) => candidate.starts_at === choice.suggestion);
  if (!suggestion || !isOffered(day, suggestion)) return null;

  const acknowledgements = uniqueAcknowledgements([
    ...acknowledgeableCodes(suggestion.issues),
    ...(suggestion.acknowledge_required && acknowledgeableCodes(suggestion.issues).length === 0
      ? ['hours_unconfirmed']
      : []),
    ...pendingAcknowledgements,
  ]);

  return {
    date: choice.date,
    starts_at: suggestion.starts_at,
    time: suggestion.label,
    needsAcknowledge: acknowledgements.length > 0 || suggestion.acknowledge_required,
    acknowledgements,
    ready: !(acknowledgements.length > 0 || suggestion.acknowledge_required) || choice.acknowledged,
  };
}

function Checkbox({ checked, onToggle, label }: { checked: boolean; onToggle: () => void; label: string }) {
  const colors = useTheme();

  return (
    <Pressable
      accessibilityRole="checkbox"
      accessibilityState={{ checked }}
      accessibilityLabel={label}
      onPress={onToggle}
      style={{ flexDirection: 'row', alignItems: 'flex-start', gap: space.sm, minHeight: 44, paddingVertical: space.xs }}
    >
      <View
        style={{
          width: 24,
          height: 24,
          borderRadius: 6,
          borderWidth: 1.5,
          borderColor: checked ? colors.action.primary : colors.border.strong,
          backgroundColor: checked ? colors.action.primary : colors.background.elevated,
          alignItems: 'center',
          justifyContent: 'center',
          marginTop: 1,
        }}
      >
        {checked ? <Icon name="check" size={15} color={colors.text.onAccent} strokeWidth={2.4} /> : null}
      </View>
      <T variant="small" color={colors.text.secondary} style={{ flex: 1 }}>
        {label}
      </T>
    </Pressable>
  );
}

/** Day chips, suggested times, a time of your own, and unconfirmed hours or travel. */
export function SlotChooser({
  preview,
  days,
  choice,
  onChange,
  lockDay = false,
  pendingAcknowledgements = [],
}: {
  preview: SchedulePreview;
  days: SchedulePreviewDay[];
  choice: SlotChoice;
  onChange: (next: SlotChoice) => void;
  /** Keep the stop on its day: only the time is being changed. */
  lockDay?: boolean;
  pendingAcknowledgements?: readonly string[];
}) {
  const colors = useTheme();
  const day = days.find((candidate) => candidate.date === choice.date) ?? days[0];
  const selection = resolveSelection(preview, choice, pendingAcknowledgements);
  const typed = choice.time.trim();
  const typedInvalid = choice.manual && typed.length > 0 && !TIME_PATTERN.test(typed);
  const offered = day ? day.suggestions.filter((suggestion) => isOffered(day, suggestion)) : [];

  return (
    <View style={{ gap: space.md }}>
      {!lockDay && days.length > 1 ? (
        <View style={{ gap: space.xs }}>
          <T variant="label" color={colors.text.tertiary}>
            Day
          </T>
          <Row gap={space.xs} wrap>
            {days.map((candidate) => (
              <Chip
                key={candidate.date}
                label={candidate.label}
                selected={candidate.date === day?.date}
                tone="accent"
                size="small"
                onPress={() =>
                  /* A time offered on one day means nothing on another: pick again there. */
                  onChange({
                    ...initialChoice([candidate], Number(choice.suggestion?.slice(11, 13) ?? 14)),
                    manual: choice.manual,
                    time: choice.time,
                    acknowledged: false,
                  })
                }
              />
            ))}
          </Row>
        </View>
      ) : null}

      {day && day.suggestions.length > 0 ? (
        <View style={{ gap: space.xs }}>
          <T variant="label" color={colors.text.tertiary}>
            Suggested times
          </T>
          <Row gap={space.xs} wrap>
            {day.suggestions.map((suggestion) => {
              const usable = isOffered(day, suggestion);
              const label = !usable
                ? `${suggestion.label} · ${hasPassed(suggestion.starts_at) ? 'passed' : 'unavailable'}`
                : suggestion.acknowledge_required
                  ? `${suggestion.label} · ${acknowledgementChipSuffix(acknowledgeableCodes(suggestion.issues))}`
                  : suggestion.label;

              return (
                <Chip
                  key={suggestion.starts_at}
                  label={label}
                  size="small"
                  tone="accent"
                  selected={!choice.manual && choice.suggestion === suggestion.starts_at}
                  onPress={
                    usable
                      ? () => onChange({ ...choice, manual: false, suggestion: suggestion.starts_at, acknowledged: false })
                      : undefined
                  }
                />
              );
            })}
          </Row>
          {day.open_intervals.length > 0 ? (
            <T variant="caption" color={colors.text.tertiary}>
              Open {day.open_intervals.map((interval) => `${interval.open}–${interval.close}`).join(', ')}
            </T>
          ) : null}
        </View>
      ) : null}

      {day && offered.length === 0 && day.suggestions.length > 0 ? (
        <Note tone="warning">
          Nothing fits on {weekdayOf(day.date)}. Try another day, or enter a time yourself.
        </Note>
      ) : null}

      <View style={{ gap: space.xs }}>
        <T variant="label" color={colors.text.tertiary}>
          Your own time
        </T>
        <Row gap={space.sm}>
          <Chip
            label={choice.manual ? 'Using my time' : 'Enter a time'}
            size="small"
            tone="accent"
            selected={choice.manual}
            onPress={() => onChange({ ...choice, manual: !choice.manual, acknowledged: false })}
          />
          {choice.manual ? (
            <TextInput
              accessibilityLabel="Start time, 24-hour clock, for example 14:30"
              value={choice.time}
              onChangeText={(time) => onChange({ ...choice, time: time.replace(/[^0-9:]/g, '').slice(0, 5), acknowledged: false })}
              placeholder="14:30"
              placeholderTextColor={colors.text.tertiary}
              keyboardType="numbers-and-punctuation"
              maxLength={5}
              style={{
                minWidth: 96,
                minHeight: 44,
                borderWidth: 1,
                borderColor: typedInvalid ? colors.status.error : colors.border.strong,
                borderRadius: radius.control,
                paddingHorizontal: space.md,
                color: colors.text.primary,
                backgroundColor: colors.background.elevated,
              }}
            />
          ) : null}
        </Row>
        {typedInvalid ? (
          <T variant="caption" color={colors.status.error}>
            Use the 24-hour clock, like 09:30 or 14:00.
          </T>
        ) : null}
      </View>

      {selection?.needsAcknowledge ? (
        <Checkbox
          checked={choice.acknowledged}
          onToggle={() => onChange({ ...choice, acknowledged: !choice.acknowledged })}
          label={acknowledgementLabel(selection.acknowledgements)}
        />
      ) : null}
    </View>
  );
}

/* ── The sheet ─────────────────────────────────────────────────────────── */

export type AddToPlanChoice = {
  date: string;
  starts_at: string;
  acknowledge: boolean;
  acknowledgements: string[];
  repeat?: { mode: 'move_existing' | 'add_another'; moveItemId?: string };
};

/** The hour that suits a place, from when it is best visited. */
function preferredHourFor(best: string[]): number {
  if (best.includes('morning')) return 10;
  if (best.includes('evening') || best.includes('night') || best.includes('golden_hour')) return 18;

  return 14;
}

function visitLabel(visit: ExistingVisit, timezone: string): string {
  return `${dayLabel(visit.starts_at, timezone)} at ${clock(visit.starts_at, timezone)}`;
}

/**
 * Add to plan.
 *
 * "Add to my day" used to write on the first tap, choosing the day and the
 * hour for the traveller. This is the look before the write: the trip's days,
 * what is already there, and times that fit. Dismissing it, from the close
 * control, the scrim or Cancel, leaves the itinerary as it was.
 */
export function AddToPlanSheet({
  visible,
  onClose,
  experience,
  journey,
  journeyId,
  tripId,
  timezone,
  today,
  busy,
  repeat,
  error,
  pendingAcknowledgements = [],
  onConfirm,
  onCancelRepeat,
  onGoToTrip,
}: {
  visible: boolean;
  onClose: () => void;
  experience: { id: string; title: string; durationMinutes: number; bestTimeOfDay: string[] };
  journey: Journey | null | undefined;
  journeyId: string | null;
  tripId: string | null;
  timezone: string;
  /** The stay's first usable day, or null when the trip is over. */
  today: string | null;
  busy: boolean;
  repeat: RepeatVisitConflict | null;
  error: string | null;
  pendingAcknowledgements?: readonly string[];
  onConfirm: (choice: AddToPlanChoice) => void;
  onCancelRepeat: () => void;
  onGoToTrip: () => void;
}) {
  const colors = useTheme();
  const needsTrip = !journeyId;
  const finished = !needsTrip && today === null;

  const live = useSchedulePreview(tripId, experience.id, today, visible && !needsTrip && !finished);
  const askingServer = !!tripId;

  /* No trip yet means nothing to ask: offer the stay's days and let the server
     check hours when the place is added. */
  const localPreview = useMemo(
    () =>
      today
        ? buildLocalPreview({
            title: experience.title,
            dates: stayDates(journey?.starts_on, journey?.ends_on, today),
            timezone,
            durationMinutes: experience.durationMinutes,
          })
        : null,
    [experience.title, experience.durationMinutes, journey?.starts_on, journey?.ends_on, today, timezone],
  );

  const preview = askingServer ? (live.data ?? null) : localPreview;
  const days = useMemo(() => (preview ? upcomingDays(preview) : []), [preview]);
  const hour = preferredHourFor(experience.bestTimeOfDay);

  const [choice, setChoice] = useState<SlotChoice | null>(null);
  const [moveId, setMoveId] = useState<string | null>(null);

  useEffect(() => {
    if (!visible) {
      setChoice(null);
      setMoveId(null);
      return;
    }

    if (preview && days.length > 0) {
      setChoice((current) => current ?? initialChoice(days, hour, today));
    }
  }, [visible, preview, days, hour, today]);

  useEffect(() => {
    if (pendingAcknowledgements.length === 0) return;
    setChoice((current) => (current ? { ...current, acknowledged: false } : current));
  }, [pendingAcknowledgements]);

  const selection = preview && choice ? resolveSelection(preview, choice, pendingAcknowledgements) : null;
  const existing = repeat?.existing_visits ?? preview?.existing_visits ?? [];
  const activeMove = moveId ?? existing[0]?.entry_id ?? null;
  const when = selection ? `${weekdayOf(selection.date)} at ${selection.time}` : null;
  const anyOffered = days.some((day) => day.suggestions.some((suggestion) => isOffered(day, suggestion)));

  const submit = (mode?: 'move_existing' | 'add_another') => {
    if (!selection || !selection.ready || busy) return;

    const acknowledgements = uniqueAcknowledgements([
      ...selection.acknowledgements,
      ...(!askingServer && choice?.acknowledged ? ['hours_unconfirmed'] : []),
    ]);
    const accepted = !!choice?.acknowledged;

    onConfirm({
      date: selection.date,
      starts_at: selection.starts_at,
      acknowledge: accepted && acknowledgements.includes('hours_unconfirmed'),
      acknowledgements: accepted ? acknowledgements : [],
      ...(mode ? { repeat: { mode, moveItemId: mode === 'move_existing' ? (activeMove ?? undefined) : undefined } } : {}),
    });
  };

  const stay =
    journey?.starts_on && journey.ends_on
      ? `${stayRangeLabel(journey.starts_on, journey.ends_on)} · ${stayDayCount(journey.starts_on, journey.ends_on)} ${stayDayCount(journey.starts_on, journey.ends_on) === 1 ? 'day' : 'days'}`
      : 'No dates set, so this goes on today';

  return (
    <Sheet visible={visible} onClose={() => !busy && onClose()} title="Add to your plan">
      {needsTrip ? (
        <View style={{ gap: space.md }}>
          <Note tone="info">You need a trip before you can plan a day. Set one up and this will be waiting for you.</Note>
          <Button label="Set up your trip" onPress={onGoToTrip} />
          <Button label="Cancel" tone="tertiary" onPress={onClose} />
        </View>
      ) : finished ? (
        <View style={{ gap: space.md }}>
          <Note tone="warning">This trip has ended. Start a new trip to add places to a day.</Note>
          <Button label="Close" tone="secondary" onPress={onClose} />
        </View>
      ) : (
        <View style={{ gap: space.md }}>
          <View style={{ gap: 2 }}>
            <T variant="bodyStrong">{experience.title}</T>
            <T variant="small" color={colors.text.secondary}>
              About {minutesLabel(preview?.duration_minutes ?? experience.durationMinutes)}
            </T>
          </View>

          <Row gap={6} align="flex-start">
            <Icon name="calendar" size={15} color={colors.text.tertiary} />
            <T variant="small" color={colors.text.secondary} style={{ flex: 1 }}>
              {journey?.destination.name ? `${journey.destination.name} · ` : ''}
              {stay}
            </T>
          </Row>

          {askingServer && live.isLoading ? <Loading label="Checking times" /> : null}

          {askingServer && live.isError ? (
            <View style={{ gap: space.sm }}>
              <Note tone="warning">
                {live.error instanceof Error ? live.error.message : 'Could not check times for this trip.'}
              </Note>
              <Button label="Try again" tone="secondary" onPress={() => void live.refetch()} />
            </View>
          ) : null}

          {preview && days.length === 0 && !live.isLoading ? (
            <Note tone="warning">There are no days left on this trip to add this to.</Note>
          ) : null}

          {existing.length > 0 && !repeat ? (
            <Note tone="info" icon={<Icon name="info" size={16} color={colors.action.onSoft} />}>
              Already on your plan: {existing.map((visit) => visitLabel(visit, timezone)).join('; ')}.
            </Note>
          ) : null}

          {preview && days.length > 0 && choice ? (
            <>
              {!anyOffered ? (
                <Note tone="warning">
                  No suggested time fits this place&apos;s opening hours on any day left. You can still enter a time yourself.
                </Note>
              ) : null}

              <SlotChooser
                preview={preview}
                days={days}
                choice={choice}
                onChange={setChoice}
                pendingAcknowledgements={pendingAcknowledgements}
              />
            </>
          ) : null}

          {!askingServer && preview && choice ? (
            <View style={{ gap: space.xxs }}>
              <T variant="caption" color={colors.text.tertiary}>
                Opening hours are checked when you add this.
              </T>
              {/* Without a trip there is nothing to ask beforehand, so the answer to
                  "hours unconfirmed" has to be given up front rather than after a refusal. */}
              <Checkbox
                checked={choice.acknowledged}
                onToggle={() => setChoice({ ...choice, acknowledged: !choice.acknowledged })}
                label="Add it even if its opening hours cannot be confirmed."
              />
            </View>
          ) : null}

          {error ? <Note tone="warning">{error}</Note> : null}

          {repeat ? (
            <View style={{ gap: space.sm }}>
              <Note tone="warning">
                {repeat.message} What would you like to do?
              </Note>

              {existing.length > 1 ? (
                <View style={{ gap: space.xs }}>
                  <T variant="label" color={colors.text.tertiary}>
                    Which visit to move
                  </T>
                  <Row gap={space.xs} wrap>
                    {existing.map((visit) => (
                      <Chip
                        key={visit.entry_id}
                        label={visitLabel(visit, timezone)}
                        size="small"
                        tone="accent"
                        selected={visit.entry_id === activeMove}
                        onPress={() => setMoveId(visit.entry_id)}
                      />
                    ))}
                  </Row>
                </View>
              ) : null}

              <Button
                label={when ? `Move existing visit to ${when}` : 'Move existing visit'}
                haptic="medium"
                loading={busy}
                disabled={!selection?.ready || busy}
                onPress={() => submit('move_existing')}
              />
              <Button
                label={when ? `Add another visit on ${when}` : 'Add another visit'}
                tone="secondary"
                disabled={!selection?.ready || busy}
                onPress={() => submit('add_another')}
              />
              <Button label="Cancel" tone="tertiary" disabled={busy} onPress={onCancelRepeat} />
            </View>
          ) : (
            <View style={{ gap: space.xs }}>
              <View accessibilityLiveRegion="polite">
                {when ? (
                  <T variant="caption" color={colors.text.tertiary} align="center">
                    Nothing is added until you confirm.
                  </T>
                ) : null}
              </View>
              <Button
                label={busy ? 'Adding…' : when ? `Add to ${when}` : 'Choose a time'}
                haptic="medium"
                loading={busy}
                disabled={!selection?.ready || busy}
                onPress={() => submit()}
              />
              <Button label="Cancel" tone="tertiary" disabled={busy} onPress={onClose} />
            </View>
          )}
        </View>
      )}
    </Sheet>
  );
}
