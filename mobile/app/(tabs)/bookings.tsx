import React from 'react';
import { Linking, View } from 'react-native';
import { useRouter } from 'expo-router';

import { useBookings, useCancelBooking, useCancellationQuote, type BookingSummary } from '../../src/api/hooks';
import { Icon } from '../../src/components/Icon';
import { StatusPill, type StatusKind } from '../../src/components/StatusPill';
import {
  ASK_CLEARANCE,
  Button,
  Card,
  Divider,
  EmptyState,
  Gutter,
  Loading,
  Row,
  Screen,
  SectionHeader,
  T,
} from '../../src/components/primitives';
import { clock, sourceLabel } from '../../src/lib/format';
import { space, useTheme } from '../../src/theme';
import { confirmAction, showAlert } from '../../src/lib/alert';

/** Booking state → the pill vocabulary travellers understand. */
function pillFor(state: string): { kind: StatusKind; label: string } {
  switch (state) {
    case 'confirmed':
      return { kind: 'booked', label: 'Confirmed' };
    case 'partially_confirmed':
      return { kind: 'booked', label: 'Partly confirmed' };
    case 'awaiting_payment':
      return { kind: 'available', label: 'Finish on supplier site' };
    case 'processing':
      return { kind: 'available', label: 'Processing' };
    case 'cancel_requested':
      return { kind: 'available', label: 'Cancellation pending' };
    case 'cancelled':
    case 'refunded':
      return { kind: 'closed', label: 'Cancelled' };
    case 'partially_refunded':
      return { kind: 'closed', label: 'Partly refunded' };
    case 'failed':
      return { kind: 'sold-out', label: 'Did not complete' };
    default:
      return { kind: 'unknown', label: state.replace(/_/g, ' ') };
  }
}

/** States that have finished one way or another: nothing is still to happen. */
const TERMINAL_STATES = ['cancelled', 'refunded', 'partially_refunded', 'failed'];

function canAttemptCancel(state: string): boolean {
  return !TERMINAL_STATES.includes(state);
}

/** Older API builds send no `cancellation`; fall back to what the state allows. */
function canCancel(booking: BookingSummary): boolean {
  return booking.cancellation ? booking.cancellation.eligible : canAttemptCancel(booking.state);
}

/** When the booked experience starts, from the booking or its first item. */
function startsAtOf(booking: BookingSummary): string | null {
  return booking.starts_at ?? booking.items.find((item) => item.starts_at)?.starts_at ?? null;
}

/**
 * Upcoming or history. The server's answer wins; without one, a booking is
 * history when it has ended in a terminal state or its start has passed.
 */
function bucketOf(booking: BookingSummary, now: number): 'upcoming' | 'history' {
  if (booking.bucket === 'upcoming' || booking.bucket === 'history') return booking.bucket;
  if (TERMINAL_STATES.includes(booking.state)) return 'history';

  const starts = startsAtOf(booking);
  if (starts && new Date(starts).getTime() < now) return 'history';

  return 'upcoming';
}

/** Missing times sort last, so an undated booking never leads the list. */
function startTime(booking: BookingSummary): number {
  const starts = startsAtOf(booking);

  return starts ? new Date(starts).getTime() : Number.POSITIVE_INFINITY;
}

/** "Fri 9 Oct", or "Fri 9 Oct 2025" when it is not this year. */
function bookingDay(iso: string): string {
  const date = new Date(iso);

  return date.toLocaleDateString('en-GB', {
    weekday: 'short',
    day: 'numeric',
    month: 'short',
    year: 'numeric',
  });
}

export default function Bookings() {
  const router = useRouter();
  const { data: bookings, isLoading } = useBookings();

  if (isLoading) {
    return (
      <Screen>
        <Loading />
      </Screen>
    );
  }

  if (!bookings || bookings.length === 0) {
    return (
      <Screen>
        <Gutter style={{ paddingTop: space.sm, paddingRight: ASK_CLEARANCE }}>
          <T variant="displayL">Bookings</T>
          <EmptyState
            title="No bookings yet"
            body="Experiences you book will appear here, with your tickets, meeting point and when to leave."
            action={<Button label="Find something to book" onPress={() => router.push('/(tabs)/index')} />}
          />
        </Gutter>
      </Screen>
    );
  }

  const now = Date.now();
  const upcoming = bookings
    .filter((b) => bucketOf(b, now) === 'upcoming')
    .sort((a, b) => startTime(a) - startTime(b));
  const past = bookings
    .filter((b) => bucketOf(b, now) === 'history')
    .sort((a, b) => (Number.isFinite(startTime(b)) ? startTime(b) : 0) - (Number.isFinite(startTime(a)) ? startTime(a) : 0));

  return (
    <Screen>
      <Gutter style={{ paddingTop: space.sm }}>
        <T variant="displayL">Bookings</T>
      </Gutter>

      {upcoming.length > 0 ? (
        <Gutter style={{ paddingRight: ASK_CLEARANCE }}>
          <SectionHeader title="Upcoming" />
          {upcoming.map((booking) => (
            <BookingCard key={booking.id} booking={booking} />
          ))}
        </Gutter>
      ) : null}

      {past.length > 0 ? (
        <Gutter style={{ paddingRight: ASK_CLEARANCE }}>
          <SectionHeader title="History" />
          {past.map((booking) => (
            <BookingCard key={booking.id} booking={booking} />
          ))}
        </Gutter>
      ) : null}
    </Screen>
  );
}

function BookingCard({ booking }: { booking: BookingSummary }) {
  const colors = useTheme();
  const quoteCancellation = useCancellationQuote();
  const cancel = useCancelBooking();
  const pill = pillFor(booking.state);
  const first = booking.items[0];
  const startsAt = startsAtOf(booking);

  const onCancel = async () => {
    try {
      const quote = await quoteCancellation.mutateAsync(booking.id);
      if (!quote.cancellable) {
        showAlert('Could not cancel here', quote.reason ?? 'This booking cannot be cancelled here.');
        return;
      }

      const money = (minor: number) =>
        new Intl.NumberFormat('en-GB', { style: 'currency', currency: quote.currency }).format(minor / 100);
      const terms = `Fee ${money(quote.fee_minor)}. Expected refund ${money(quote.refund_minor)}.`;

      confirmAction('Cancel this booking?', terms, {
        confirmLabel: 'Cancel booking',
        cancelLabel: 'Keep it',
        destructive: true,
        onConfirm: async () => {
          try {
            const result = await cancel.mutateAsync({ bookingId: booking.id, quoteHash: quote.quote_hash });
            if (result.pending) {
              showAlert(
                'Cancellation pending',
                result.message ?? 'The supplier has not confirmed the cancellation yet.',
              );
              return;
            }
            if (result.code === 'quote_changed' || result.code === 'quote_expired' || result.code === 'quote_required') {
              showAlert(
                'Cancellation terms changed',
                result.message ?? 'Review the new quote before confirming.',
              );
              return;
            }
            if (result.cancellable_here === false) {
              showAlert('Could not cancel here', result.message ?? 'Please cancel with the supplier.');
              return;
            }
            showAlert(
              'Cancelled',
              result.refund_expected
                ? 'The supplier has cancelled it. Any refund follows their policy.'
                : 'This booking is cancelled.',
            );
          } catch {
            /* useCancelBooking already alerts */
          }
        },
      });
    } catch {
      /* useCancellationQuote already alerts */
    }
  };

  return (
    <Card style={{ marginBottom: space.sm }}>
      <View style={{ padding: space.md, gap: space.sm }}>
        <Row justify="space-between" align="flex-start" gap={space.sm}>
          <View style={{ flex: 1, gap: 4 }}>
            <T variant="bodyStrong" numberOfLines={2}>
              {first?.title ?? 'Booking'}
            </T>
            <T variant="caption" color={colors.text.tertiary}>
              {booking.reference} · {sourceLabel(booking.provider)}
            </T>
          </View>
          <StatusPill kind={pill.kind} label={pill.label} />
        </Row>

        {booking.starts_at_label ? (
          <T variant="small" color={colors.text.secondary}>
            {booking.starts_at_label}
          </T>
        ) : null}

        {startsAt ? (
          <Row gap={space.sm} wrap>
            <Row gap={5}>
              <Icon name="calendar" size={14} color={colors.text.tertiary} />
              <T variant="small" color={colors.text.secondary}>
                {bookingDay(startsAt)}
              </T>
            </Row>
            <Row gap={5}>
              <Icon name="clock" size={14} color={colors.text.tertiary} />
              <T variant="small" color={colors.text.secondary}>
                {clock(startsAt)}
              </T>
            </Row>
            {booking.total ? (
              <Row gap={5}>
                <Icon name="money" size={14} color={colors.text.tertiary} />
                <T variant="small" color={colors.text.secondary}>
                  {booking.total.formatted}
                </T>
              </Row>
            ) : null}
          </Row>
        ) : null}

        {booking.failure_reason ? (
          <T variant="small" color={colors.status.error}>
            {booking.failure_reason}
          </T>
        ) : null}

        {booking.cancellation_policy ? (
          <>
            <Divider />
            <T variant="caption" color={colors.text.tertiary}>
              {booking.cancellation_policy}
            </T>
          </>
        ) : null}

        <Row gap={space.sm} wrap>
          {booking.redirect_url && booking.state === 'awaiting_payment' ? (
            <Button
              label="Continue on supplier site"
              tone="secondary"
              size="small"
              onPress={() => Linking.openURL(booking.redirect_url!)}
            />
          ) : null}

          {canCancel(booking) ? (
            <Button
              label={quoteCancellation.isPending || cancel.isPending ? 'Cancelling…' : 'Cancel'}
              tone="secondary"
              size="small"
              disabled={quoteCancellation.isPending || cancel.isPending}
              onPress={() => void onCancel()}
            />
          ) : null}
        </Row>

        {booking.cancellation && !booking.cancellation.eligible && booking.cancellation.reason ? (
          <T variant="caption" color={colors.text.tertiary}>
            {booking.cancellation.reason}
          </T>
        ) : null}
      </View>
    </Card>
  );
}
