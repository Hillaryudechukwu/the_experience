import React, { useEffect, useMemo, useState } from 'react';
import { View } from 'react-native';

import { useSchedulePreview } from '../api/hooks';
import type { ItineraryItem } from '../api/types';
import { clock } from '../lib/format';
import { space, useTheme } from '../theme';
import {
  buildLocalPreview,
  initialChoice,
  resolveSelection,
  SlotChooser,
  upcomingDays,
  weekdayOf,
  type SlotChoice,
} from './AddToPlanSheet';
import { Sheet } from './Sheet';
import { Button, Loading, Note, T } from './primitives';

export type StopView = 'menu' | 'time' | 'day';

export type StopTarget = { item: ItineraryItem; date: string };

/** Kinds the traveller can move or remove. Fixed commitments are edited on the trip, not here. */
export function isEditableStop(item: ItineraryItem): boolean {
  return item.kind === 'experience' || item.kind === 'meal';
}

/**
 * The actions for one stop on the plan, and the pickers behind two of them.
 *
 * One sheet rather than a menu that opens another: a modal presented while
 * another is dismissing is dropped on iOS, so the menu and its follow-ups
 * stay in the same window and only the content changes.
 */
export function StopSheet({
  stop,
  view,
  onView,
  onClose,
  tripId,
  timezone,
  dates,
  busy,
  error,
  pendingAcknowledgements = [],
  onSave,
  onToggleLock,
  onRemove,
}: {
  stop: StopTarget | null;
  view: StopView;
  onView: (view: StopView) => void;
  onClose: () => void;
  tripId: string | null;
  timezone: string;
  /** Every day of the trip, as calendar dates. */
  dates: string[];
  busy: boolean;
  error: string | null;
  pendingAcknowledgements?: readonly string[];
  onSave: (change: { date: string; starts_at: string; acknowledge: boolean; acknowledgements: string[] }) => void;
  onToggleLock: () => void;
  onRemove: () => void;
}) {
  const colors = useTheme();
  const item = stop?.item ?? null;
  const picking = view !== 'menu';
  const experienceId = item?.experience?.id ?? null;

  const live = useSchedulePreview(tripId, experienceId, stop?.date, !!stop && picking);

  const minutes = item ? Math.max(1, Math.round((new Date(item.ends_at).getTime() - new Date(item.starts_at).getTime()) / 60_000)) : 60;
  const local = useMemo(
    () =>
      buildLocalPreview({
        title: item?.title ?? '',
        dates: dates.length > 0 ? dates : stop ? [stop.date] : [],
        timezone,
        durationMinutes: minutes,
        suggestHours: [],
      }),
    [item?.title, dates, stop, timezone, minutes],
  );

  /* Without a place behind the stop, or when the check cannot be reached, the
     time is typed and the server checks it on save. */
  const preview = experienceId && !live.isError ? (live.data ?? null) : local;
  const days = useMemo(() => {
    if (!preview || !stop) return [];
    const upcoming = upcomingDays(preview);

    return view === 'time' ? upcoming.filter((day) => day.date === stop.date) : upcoming;
  }, [preview, stop, view]);

  const [choice, setChoice] = useState<SlotChoice | null>(null);

  useEffect(() => {
    setChoice(null);
  }, [view, item?.id]);

  useEffect(() => {
    if (pendingAcknowledgements.length === 0) return;
    setChoice((current) => (current ? { ...current, acknowledged: false } : current));
  }, [pendingAcknowledgements]);

  useEffect(() => {
    if (!picking || !stop || !item || choice || days.length === 0) return;

    const elsewhere = days.find((day) => day.date !== stop.date)?.date ?? days[0].date;
    const hour = Number(clock(item.starts_at, timezone).slice(0, 2)) || 14;
    const start = initialChoice(days, hour, view === 'day' ? elsewhere : stop.date);

    setChoice(start.suggestion ? start : { ...start, manual: true, time: clock(item.starts_at, timezone) });
  }, [picking, stop, item, choice, days, timezone, view]);

  const selection = preview && choice ? resolveSelection(preview, choice, pendingAcknowledgements) : null;
  const title = view === 'time' ? 'Change time' : view === 'day' ? 'Move to another day' : (item?.title ?? 'Stop');
  const when = selection ? `${weekdayOf(selection.date)} at ${selection.time}` : null;
  const stepsBack = (
    <Button label="Back" tone="tertiary" disabled={busy} onPress={() => onView('menu')} />
  );

  return (
    <Sheet visible={!!stop} onClose={() => !busy && onClose()} title={title}>
      {item ? (
        view === 'menu' ? (
          <View style={{ gap: space.sm }}>
            <T variant="small" color={colors.text.secondary}>
              {weekdayOf(stop!.date)} at {clock(item.starts_at, timezone)}
              {item.locked ? ' · fixed in place' : ''}
            </T>

            <Button label="Change time" tone="secondary" disabled={busy} onPress={() => onView('time')} />
            {dates.length > 1 ? (
              <Button label="Move to another day" tone="secondary" disabled={busy} onPress={() => onView('day')} />
            ) : null}
            <Button
              label={item.locked ? 'Unlock this stop' : 'Lock this stop in place'}
              tone="secondary"
              loading={busy}
              disabled={busy}
              onPress={onToggleLock}
            />
            <Button
              label="Remove from plan"
              tone="destructive"
              disabled={busy || item.locked}
              onPress={onRemove}
            />
            {item.locked ? (
              <T variant="caption" color={colors.text.tertiary}>
                Unlock this stop before removing it. You can undo a removal for a few minutes.
              </T>
            ) : (
              <T variant="caption" color={colors.text.tertiary}>
                You can undo a removal for a few minutes.
              </T>
            )}
            {error ? <Note tone="warning">{error}</Note> : null}
            <Button label="Close" tone="tertiary" disabled={busy} onPress={onClose} />
          </View>
        ) : (
          <View style={{ gap: space.md }}>
            {experienceId && live.isLoading ? <Loading label="Checking times" /> : null}

            {experienceId && live.isError ? (
              <Note tone="warning">
                Could not check opening hours, so enter the time you want and we will check it when you save.
              </Note>
            ) : null}

            {preview && days.length === 0 && !live.isLoading ? (
              <Note tone="warning">
                {view === 'time' ? 'That day has passed, so its times cannot be changed.' : 'There are no other days left on this trip.'}
              </Note>
            ) : null}

            {preview && choice && days.length > 0 ? (
              <SlotChooser
                preview={preview}
                days={days}
                choice={choice}
                onChange={setChoice}
                lockDay={view === 'time'}
                pendingAcknowledgements={pendingAcknowledgements}
              />
            ) : null}

            {error ? <Note tone="warning">{error}</Note> : null}

            <Button
              label={
                busy
                  ? 'Saving…'
                  : selection
                    ? view === 'time'
                      ? `Change time to ${selection.time}`
                      : `Move to ${when}`
                    : 'Choose a time'
              }
              haptic="medium"
              loading={busy}
              disabled={!selection?.ready || busy}
              onPress={() => {
                if (!selection?.ready) return;
                onSave({
                  date: selection.date,
                  starts_at: selection.starts_at,
                  acknowledge: selection.acknowledgements.includes('hours_unconfirmed') && !!choice?.acknowledged,
                  acknowledgements: choice?.acknowledged ? selection.acknowledgements : [],
                });
              }}
            />
            {stepsBack}
          </View>
        )
      ) : null}
    </Sheet>
  );
}
