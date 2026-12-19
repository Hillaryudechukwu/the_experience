import { ApiError } from '../api/client';

export const SCHEDULE_ACKNOWLEDGEMENTS = [
  'hours_unconfirmed',
  'travel_unconfirmed',
  'travel_unavailable',
] as const;

export type ScheduleAcknowledgement = (typeof SCHEDULE_ACKNOWLEDGEMENTS)[number];

export type ScheduleIssue = {
  code?: string;
  message?: string;
  acknowledgeable?: boolean;
};

const LABELS: Record<ScheduleAcknowledgement, string> = {
  hours_unconfirmed:
    "We could not confirm this place's opening hours for that time. I understand and want it in my plan anyway.",
  travel_unconfirmed:
    'Travel time to or from a neighbouring stop is unknown. I understand and want it in my plan anyway.',
  travel_unavailable:
    'Travel time could not be checked. I understand and want it in my plan anyway.',
};

const CHIP_SUFFIX: Record<ScheduleAcknowledgement, string> = {
  hours_unconfirmed: 'hours unconfirmed',
  travel_unconfirmed: 'travel unknown',
  travel_unavailable: 'travel unchecked',
};

export function isScheduleAcknowledgement(code: string): code is ScheduleAcknowledgement {
  return (SCHEDULE_ACKNOWLEDGEMENTS as readonly string[]).includes(code);
}

export function acknowledgeableCodes(issues: ScheduleIssue[] | undefined): ScheduleAcknowledgement[] {
  const codes: ScheduleAcknowledgement[] = [];

  for (const issue of issues ?? []) {
    const code = issue.code ?? '';
    if (issue.acknowledgeable && isScheduleAcknowledgement(code) && !codes.includes(code)) {
      codes.push(code);
    }
  }

  return codes;
}

export function uniqueAcknowledgements(codes: readonly string[]): ScheduleAcknowledgement[] {
  return codes.filter(isScheduleAcknowledgement).filter((code, index, all) => all.indexOf(code) === index);
}

export function acknowledgementLabel(codes: readonly string[]): string {
  const unique = uniqueAcknowledgements(codes);
  if (unique.length === 0) {
    return LABELS.hours_unconfirmed;
  }

  return unique.map((code) => LABELS[code]).join(' ');
}

export function acknowledgementChipSuffix(codes: readonly string[]): string {
  const unique = uniqueAcknowledgements(codes);
  if (unique.length === 0) return 'needs confirmation';
  if (unique.length === 1) return CHIP_SUFFIX[unique[0]];

  return 'needs confirmation';
}

export function acknowledgementsFromError(cause: unknown): ScheduleAcknowledgement[] | null {
  if (!(cause instanceof ApiError) || cause.status !== 422) return null;

  const body = cause.body as {
    acknowledge_required?: boolean;
    issues?: ScheduleIssue[];
  } | null;

  if (!body?.acknowledge_required) return null;

  const codes = acknowledgeableCodes(body.issues);

  return codes.length > 0 ? codes : null;
}
