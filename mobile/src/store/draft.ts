import { create } from 'zustand';

/*
 * The dates of the trip, as plain YYYY-MM-DD calendar strings.
 *
 * This was `stayDays: 1 | 3 | 7 | 14`, which could only ever describe a trip
 * starting today — there was no way to plan one three weeks out, and the
 * three-day default was what every traveller silently got. Null means not yet
 * answered; style.tsx falls back to the old behaviour on skip.
 */

type Draft = {
  reason: string | null;
  familiarity: string;
  mission: string;
  interests: string[];
  adults: number;
  /* True while adults is 2 only because a couple reason raised it. */
  adultsBumped: boolean;
  children: number;
  /* One optional age per child, in order; null means not given. Ages only:
     never names or birth dates. Kept the same length as children. */
  childAges: (number | null)[];
  startsOn: string | null;
  endsOn: string | null;
  pace: 'slow' | 'moderate' | 'fast';
  budget: 'budget' | 'moderate' | 'premium' | 'luxury';
  touristStyle: number;
  set: (patch: Partial<Omit<Draft, 'set' | 'clear'>>) => void;
  clear: () => void;
};

const initial = {
  reason: null,
  familiarity: 'never',
  mission: '',
  interests: [] as string[],
  adults: 1,
  adultsBumped: false,
  children: 0,
  childAges: [] as (number | null)[],
  startsOn: null as string | null,
  endsOn: null as string | null,
  pace: 'moderate' as const,
  budget: 'moderate' as const,
  touristStyle: 60,
};

/** Resize the ages to the number of children: extra ages go, new children start unset. */
export function agesForChildren(ages: (number | null)[], children: number): (number | null)[] {
  const count = Math.max(0, Math.floor(children));
  return Array.from({ length: count }, (_, index) => ages[index] ?? null);
}

/** A typed age, or null when blank or not a child's age (0 to 17). */
export function parseChildAge(text: string): number | null {
  const trimmed = text.trim();
  if (!/^\d{1,2}$/.test(trimmed)) return null;
  const age = Number(trimmed);
  return age >= 0 && age <= 17 ? age : null;
}

/** What is sent: only the ages given, never more than one per child. */
export function childAgesForRequest(ages: (number | null)[], children: number): number[] {
  return agesForChildren(ages, children).filter((age): age is number => age !== null);
}

export const useOnboardingDraft = create<Draft>((set) => ({
  ...initial,
  set: (patch) => set(patch),
  clear: () => set(initial),
}));
