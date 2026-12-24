/**
 * A venue's closing time, in the venue's own clock.
 *
 * The device may be in London while the venue is in Bangkok: the closing
 * instant is formatted in the venue's zone, never the device's. When the zone
 * cannot be established the label is neutral instead of a guessed time.
 *
 * No runtime imports, so it can be exercised directly in tests.
 */

function validZone(timeZone: string | null | undefined): string | null {
  if (!timeZone) return null;
  try {
    new Intl.DateTimeFormat('en-GB', { timeZone }).format(0);
    return timeZone;
  } catch {
    return null;
  }
}

/**
 * The zone to show a venue's times in: the venue's own, else its city's when
 * the journey is in that city. Null when neither is known.
 */
export function venueTimeZone(input: {
  venue?: string | null;
  journeyDestinationName?: string | null;
  journeyTimeZone?: string | null;
  venueDestinationName?: string | null;
}): string | null {
  const own = validZone(input.venue);
  if (own) return own;

  if (
    input.journeyDestinationName &&
    input.venueDestinationName &&
    input.journeyDestinationName === input.venueDestinationName
  ) {
    return validZone(input.journeyTimeZone);
  }

  return null;
}

function localDate(instant: Date, timeZone: string): string {
  return instant.toLocaleDateString('en-CA', { timeZone });
}

function localClock(instant: Date, timeZone: string): string {
  return new Intl.DateTimeFormat('en-GB', {
    timeZone,
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).format(instant);
}

/**
 * "Closes 18:00", "Closes 02:00 tomorrow", or a neutral line when the zone
 * or the instant cannot be read. Opening status compares instants; only the
 * label is in local time.
 */
export function closingLabel(
  closesAt: string | null | undefined,
  timeZone: string | null | undefined,
  now: Date = new Date(),
): string | null {
  if (!closesAt) return null;
  const instant = new Date(closesAt);
  if (Number.isNaN(instant.getTime())) return null;

  const zone = validZone(timeZone);
  if (!zone) return 'Check the local closing time';

  const clock = localClock(instant, zone);
  const today = localDate(now, zone);
  const closingDay = localDate(instant, zone);
  if (closingDay === today) return `Closes ${clock}`;

  const tomorrow = localDate(new Date(now.getTime() + 86_400_000), zone);
  if (closingDay === tomorrow) return `Closes ${clock} tomorrow`;

  const weekday = instant.toLocaleDateString('en-GB', { timeZone: zone, weekday: 'long' });
  return `Closes ${weekday} ${clock}`;
}

/**
 * Whether the screen may suggest going now. Only an explicit true from the
 * server (travel + visit fit before closing) is a yes; unknown is not.
 */
export function visitFitsNow(fitsBeforeClose: boolean | null | undefined): 'fits' | 'too_late' | 'unknown' {
  if (fitsBeforeClose === true) return 'fits';
  if (fitsBeforeClose === false) return 'too_late';
  return 'unknown';
}
