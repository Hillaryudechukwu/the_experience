import type { TravelConstraintReport } from '../api/types';

/**
 * What a search did with "within 15 minutes", in the traveller's words.
 *
 * A limit is described as kept only when the server says it was applied. In
 * every other case, an older server that says nothing included, the results
 * are shown with no promise about distance.
 */

/** A change to the limit the sentence asked for. Zero minutes removes it. */
export type TravelOverride = { max_travel_minutes?: number; travel_mode?: 'walk' | 'transit' };

export type TravelAction = 'use_location' | 'remove' | 'more_time' | 'walk' | 'transit' | 'retry';

export type TravelNotice = { message: string; tone: 'info' | 'warning'; actions: TravelAction[] };

const ECHO = /^within (\d+) minutes( on foot)?$/;

const STEPS = [10, 15, 20, 30, 45, 60, 90, 120, 180, 240];

/** The next longer limit worth offering, or null at the server's maximum. */
export function moreTime(minutes: number): number | null {
  return STEPS.find((step) => step >= minutes * 1.5) ?? (minutes < 240 ? 240 : null);
}

/** What was picked up from the sentence, without the limit: that has its own, checked, wording. */
export function withoutTravelEcho(tokens: string[]): string[] {
  return tokens.filter((token) => !ECHO.test(token));
}

const plural = (count: number, one: string, many: string) => (count === 1 ? one : many);

export function travelLimitView(
  report: TravelConstraintReport | null | undefined,
  understood: string[],
  shown: number,
): { chip: string | null; notice: TravelNotice | null; empty: TravelNotice | null } {
  const none = { chip: null, notice: null, empty: null };

  if (!report) {
    /* Null: no limit was asked for. Absent: a server that cannot say. */
    const asked = report === undefined ? understood.map((token) => ECHO.exec(token)).find((match) => match) : null;
    if (!asked) return none;

    return {
      ...none,
      notice: {
        tone: 'info',
        message: `You asked for places within ${asked[1]} minutes. We couldn't confirm travel times, so check each place before you set off.`,
        actions: [],
      },
    };
  }

  const minutes = report.max_minutes;

  if (!report.applied) {
    switch (report.reason) {
      case 'origin_unknown':
        return {
          ...none,
          notice: {
            tone: 'warning',
            message:
              "We couldn't confirm travel times because your starting location is unavailable. These results may be further away.",
            actions: ['use_location', 'remove'],
          },
        };
      case 'mode_unsupported':
        return {
          ...none,
          notice: {
            tone: 'warning',
            message:
              "We couldn't verify travel times for this transport option. We're showing matching places without the travel-time limit.",
            actions: ['walk', 'transit', 'remove'],
          },
        };
      default:
        return {
          ...none,
          notice: {
            tone: 'warning',
            message:
              "Travel times are temporarily unavailable. We're showing matching places without the travel-time limit.",
            actions: ['retry', 'remove'],
          },
        };
    }
  }

  const unchecked = report.excluded_unknown_travel ?? 0;
  const left = unchecked > 0
    ? `${unchecked} matching ${plural(unchecked, 'place is', 'places are')} not shown because we couldn't confirm how long ${plural(unchecked, 'it takes', 'they take')} to reach.`
    : null;
  const by = report.mode === 'walk' ? "minutes' walk" : 'minutes';

  if (shown === 0) {
    return {
      ...none,
      empty: {
        tone: 'info',
        message: [`No matching places were found within ${minutes} ${by}.`, left].filter(Boolean).join(' '),
        actions: [
          ...(moreTime(minutes) !== null ? (['more_time'] as const) : []),
          ...(report.mode === 'walk' ? (['transit'] as const) : []),
          'use_location',
          'remove',
        ],
      },
    };
  }

  const said = [
    report.origin === 'approximate' ? 'Travel times are estimated from your approximate location.' : null,
    left,
  ].filter(Boolean);

  return {
    chip: `Within ${minutes} ${by} (estimated)`,
    notice: said.length > 0 ? { tone: 'info', message: said.join(' '), actions: left ? ['remove'] : [] } : null,
    empty: null,
  };
}
