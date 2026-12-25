/**
 * The Plan screen's assessment, and the one rule for whether it may be shown.
 *
 * An assessment describes one schedule: a trip, one of its itineraries, and an
 * edit revision of that itinerary, read by one signed-in account. The screen
 * renders whatever the query hands it, so a correct cache key is not enough on
 * its own — a response that was in flight when the plan changed, or when the
 * traveller signed out, still arrives. Every surface (banner, timeline rows,
 * the review sheet and the answer to "Keep all visits") goes through
 * `matchesPlanIdentity` before it shows advice.
 *
 * This file has no runtime imports so it can be exercised directly in tests.
 */

export type PlanReviewStatus = 'complete' | 'partial' | 'failed' | 'no_plan';

export type PlanReviewIssue = {
  entry_id: string;
  experience_id: string | null;
  title: string;
  date: string;
  reason: string;
  severity: string;
  /** Absent from servers that predate it; see `issueCategory`. */
  category?: string;
  message: string;
  evidence: Record<string, unknown> | null;
  acknowledge_required: boolean;
  alternatives: { action: string; label: string }[];
};

export type PlanReview = {
  /** Absent from servers that predate it; see `reviewStatus`. */
  status?: PlanReviewStatus;
  checked_at: string;
  coverage: 'complete' | 'partial';
  issues: PlanReviewIssue[];
  summary: string;
  all_clear: boolean;
  entries_checked?: number;
  unverified?: { entry_id: string; title: string; reason: string }[];
  trip_id?: string;
  revision?: number | null;
  itinerary_id?: string | null;
  timing_issue_count?: number;
  repeat_issue_count?: number;
  affected_visit_count?: number;
  hard_conflict_count?: number;
  warning_count?: number;
  conflicted_visit_count?: number;
  category_counts?: Partial<Record<IssueCategory, number>>;
  retryable?: boolean;
  error_id?: string;
};

/** What the screen is displaying, captured when a request is made. */
export type PlanIdentity = {
  scope: number;
  tripId: string;
  itineraryId: string;
  revision: number;
};

/** An assessment together with the identity it was requested for. */
export type PlanCheckResult = {
  review: PlanReview;
  identity: PlanIdentity;
};

/** Thrown when the server answered for a different schedule than the one asked about. */
export class PlanIdentityMismatch extends Error {
  readonly kind = 'plan_identity_mismatch';

  constructor(
    /** True once the automatic refresh has already been spent for this identity. */
    readonly exhausted: boolean,
  ) {
    super('This plan changed while it was being checked.');
  }
}

/** Thrown when the account changed while the request was in flight. Never shown. */
export class PlanScopeChanged extends Error {
  readonly kind = 'plan_scope_changed';

  constructor() {
    super('The account changed while this plan was being checked.');
  }
}

export function planIdentity(
  scope: number,
  tripId: string | null | undefined,
  itineraryId: string | null | undefined,
  revision: number | null | undefined,
): PlanIdentity | null {
  if (!tripId || !itineraryId || typeof revision !== 'number' || !Number.isFinite(revision)) return null;

  return { scope, tripId, itineraryId, revision };
}

export function sameIdentity(a: PlanIdentity | null, b: PlanIdentity | null): boolean {
  if (!a || !b) return false;

  return (
    a.scope === b.scope &&
    a.tripId === b.tripId &&
    a.itineraryId.toLowerCase() === b.itineraryId.toLowerCase() &&
    a.revision === b.revision
  );
}

/**
 * Whether `review` describes the schedule `expected` names.
 *
 * Revision 0 is a real revision, so it is compared, never tested for truth.
 * An answer with no itinerary id or no revision is unverified and does not
 * match: a successful assessment that cannot say which plan it read is not
 * shown. trip_id is checked whenever the server sends it; the request path
 * already binds the trip, and servers before this change did not echo it.
 */
export function reviewMatches(review: PlanReview | null | undefined, expected: PlanIdentity | null): boolean {
  if (!review || !expected) return false;
  if (review.trip_id !== undefined && review.trip_id !== expected.tripId) return false;
  if (typeof review.itinerary_id !== 'string') return false;
  if (review.itinerary_id.toLowerCase() !== expected.itineraryId.toLowerCase()) return false;
  if (typeof review.revision !== 'number') return false;

  return review.revision === expected.revision;
}

/**
 * The single check every surface uses: the result was requested for what the
 * screen shows now (same account scope, trip, itinerary and revision), and the
 * server's answer names that same schedule.
 */
export function matchesPlanIdentity(result: PlanCheckResult | null | undefined, current: PlanIdentity | null): boolean {
  if (!result || !current) return false;

  return sameIdentity(result.identity, current) && reviewMatches(result.review, current);
}

/**
 * The status, falling back conservatively for servers that predate it.
 *
 * Failure is never inferred from zero issues or partial coverage: an old
 * server's "did not finish" answer is shown as partial, whose summary already
 * says nothing was marked clear.
 */
export function reviewStatus(review: PlanReview): PlanReviewStatus {
  if (review.status === 'complete' || review.status === 'partial' || review.status === 'failed' || review.status === 'no_plan') {
    return review.status;
  }

  return review.coverage === 'complete' ? 'complete' : 'partial';
}

/** A 409 stale_revision from the API, recognised without importing the HTTP client. */
export function isStaleRevision(error: unknown): boolean {
  if (!error || typeof error !== 'object') return false;
  const status = (error as { status?: unknown }).status;
  const body = (error as { body?: unknown }).body;
  const code = body && typeof body === 'object' ? (body as { code?: unknown }).code : undefined;

  return status === 409 && code === 'stale_revision';
}

export type PlanCheckView =
  | { kind: 'idle' }
  | { kind: 'checking' }
  | { kind: 'failed'; retrying: boolean }
  | { kind: 'refresh'; refreshing: boolean }
  | { kind: 'result'; review: PlanReview; status: Exclude<PlanReviewStatus, 'failed'> };

/**
 * What the Plan screen may show, from the query's state.
 *
 * Order matters. An error outranks data, because React Query keeps the last
 * success after a failed refetch and that success must not read as current.
 * Data that does not match the displayed schedule is never returned as a
 * result; while a refresh is under way it reads as "checking".
 */
export function planCheckView(input: {
  current: PlanIdentity | null;
  data: PlanCheckResult | undefined;
  error: unknown;
  isFetching: boolean;
}): PlanCheckView {
  const { current, data, error, isFetching } = input;

  if (!current) return { kind: 'idle' };

  if (error instanceof PlanScopeChanged) return { kind: 'checking' };
  if (error instanceof PlanIdentityMismatch || isStaleRevision(error)) {
    return error instanceof PlanIdentityMismatch && error.exhausted
      ? { kind: 'refresh', refreshing: isFetching }
      : { kind: 'checking' };
  }
  if (error) return { kind: 'failed', retrying: isFetching };

  if (!data || !matchesPlanIdentity(data, current)) {
    return { kind: 'checking' };
  }

  const status = reviewStatus(data.review);
  if (status === 'failed') return { kind: 'failed', retrying: isFetching };

  return { kind: 'result', review: data.review, status };
}

/**
 * Bounds the automatic refresh after a mismatch to one per displayed identity.
 *
 * The first mismatch for an identity refreshes the trip and lets the query
 * re-run for whatever identity the fresh read shows. A second mismatch for
 * the same identity does not refresh again: the screen offers a manual
 * refresh instead, so two clients editing at once cannot drive a loop.
 */
export class MismatchBudget {
  private spent = new Set<string>();

  private key(identity: PlanIdentity): string {
    return `${identity.scope}|${identity.tripId}|${identity.itineraryId.toLowerCase()}|${identity.revision}`;
  }

  /** True if an automatic refresh may run now; spends it. */
  take(identity: PlanIdentity): boolean {
    const key = this.key(identity);
    if (this.spent.has(key)) return false;
    this.spent.add(key);

    return true;
  }

  /** A matching answer arrived: later changes may refresh once again. */
  settle(identity: PlanIdentity): void {
    this.spent.delete(this.key(identity));
  }

  /** The traveller asked to refresh: allow one more automatic attempt. */
  reset(identity: PlanIdentity): void {
    this.spent.delete(this.key(identity));
  }
}

/** Issue messages for one timeline row, from a verified review only. */
export function issuesForItem(review: PlanReview | undefined, itemId: string): string[] {
  if (!review) return [];

  return review.issues
    .filter((issue) => {
      if (issue.entry_id === itemId) return true;
      const visits = Array.isArray(issue.evidence?.visits) ? (issue.evidence?.visits as { entry_id?: string }[]) : [];

      if (visits.some((visit) => visit.entry_id === itemId)) return true;

      /* One leg between two stops is reported once; both ends still show it. */
      const leg = Array.isArray(issue.evidence?.leg_entry_ids) ? (issue.evidence?.leg_entry_ids as unknown[]) : [];

      return leg.includes(itemId);
    })
    .map((issue) => issue.message);
}

export type IssueCategory =
  | 'hard_conflict'
  | 'travel_unverified'
  | 'hours_unverified'
  | 'flexible_block'
  | 'choice_required'
  | 'needs_review';

const CATEGORY_BY_CODE: Record<string, IssueCategory> = {
  closed: 'hard_conflict',
  outside_hours: 'hard_conflict',
  after_last_admission: 'hard_conflict',
  visit_overruns_close: 'hard_conflict',
  split_interval: 'hard_conflict',
  unreachable_previous: 'hard_conflict',
  unreachable_next: 'hard_conflict',
  overlaps_stop: 'hard_conflict',
  travel_unconfirmed: 'travel_unverified',
  travel_unavailable: 'travel_unverified',
  hours_unconfirmed: 'hours_unverified',
  hours_stale: 'hours_unverified',
  repeat_visit: 'choice_required',
};

const KNOWN_CATEGORIES = new Set<IssueCategory>([
  'hard_conflict',
  'travel_unverified',
  'hours_unverified',
  'flexible_block',
  'choice_required',
  'needs_review',
]);

/**
 * The one mapping the banner and rows share, mirroring the server's.
 * The server's own category wins; an older server is mapped by code. An
 * unknown code with error severity stays a conflict, otherwise it is shown
 * as needing a look. Nothing is dropped and nothing becomes all clear.
 */
export function issueCategory(issue: Pick<PlanReviewIssue, 'reason' | 'severity' | 'category'>): IssueCategory {
  if (issue.category && KNOWN_CATEGORIES.has(issue.category as IssueCategory)) return issue.category as IssueCategory;
  const mapped = CATEGORY_BY_CODE[issue.reason];
  if (mapped) return mapped;

  return issue.severity === 'error' ? 'hard_conflict' : 'needs_review';
}

export const CATEGORY_LABEL: Record<IssueCategory, string> = {
  hard_conflict: 'Timing conflict',
  travel_unverified: 'Travel time unverified',
  hours_unverified: 'Hours unverified',
  flexible_block: 'Flexible time',
  choice_required: 'Your choice needed',
  needs_review: 'Needs a look',
};

/** Confirmed conflicts only. Older servers counted every non-repeat issue. */
export function hardConflictCount(review: PlanReview): number {
  if (typeof review.hard_conflict_count === 'number') return review.hard_conflict_count;

  return review.issues.filter((issue) => issueCategory(issue) === 'hard_conflict').length;
}
