import { expect, test } from '@playwright/test';

import {
  MismatchBudget,
  PlanIdentityMismatch,
  PlanScopeChanged,
  issuesForItem,
  matchesPlanIdentity,
  planCheckView,
  planIdentity,
  reviewMatches,
  reviewStatus,
  type PlanCheckResult,
  type PlanReview,
} from '../../src/api/planCheck';

/*
 * PR #97 follow-up, FIX01 and FIX02: the identity rule and view state the Plan
 * screen relies on, exercised directly. These run in Node, not the browser,
 * and need no API. They pin the cases a browser race cannot reach reliably:
 * an account switch mid-request and a failed refetch after an earlier success.
 */

const review = (overrides: Partial<PlanReview> = {}): PlanReview => ({
  status: 'complete',
  checked_at: '2026-12-22T10:00:00+07:00',
  coverage: 'complete',
  issues: [],
  summary: 'No conflicts found on the latest saved plan.',
  all_clear: true,
  trip_id: 'trip-1',
  itinerary_id: 'itin-1',
  revision: 10,
  ...overrides,
});

const shown = planIdentity(1, 'trip-1', 'itin-1', 10)!;
const result = (r: PlanReview, identity = shown): PlanCheckResult => ({ review: r, identity });

test.describe('plan check identity (unit)', () => {
  test('matches only the displayed trip, itinerary and revision', () => {
    expect(matchesPlanIdentity(result(review()), shown)).toBe(true);
    expect(matchesPlanIdentity(result(review({ revision: 11 })), shown)).toBe(false);
    expect(matchesPlanIdentity(result(review({ itinerary_id: 'itin-2' })), shown)).toBe(false);
    expect(matchesPlanIdentity(result(review({ trip_id: 'trip-2' })), shown)).toBe(false);
  });

  test('revision zero is compared, not treated as missing', () => {
    const zero = planIdentity(1, 'trip-1', 'itin-1', 0)!;
    expect(zero).not.toBeNull();
    expect(reviewMatches(review({ revision: 0 }), zero)).toBe(true);
    expect(reviewMatches(review({ revision: 1 }), zero)).toBe(false);
    expect(reviewMatches(review({ revision: 0 }), shown)).toBe(false);
  });

  test('an answer without itinerary or revision is unverified', () => {
    expect(reviewMatches(review({ itinerary_id: undefined }), shown)).toBe(false);
    expect(reviewMatches(review({ revision: undefined }), shown)).toBe(false);
    expect(reviewMatches(review({ revision: null }), shown)).toBe(false);
    expect(planIdentity(1, 'trip-1', 'itin-1', undefined)).toBeNull();
  });

  test('a response requested under another account scope never renders', () => {
    const signedOut = planIdentity(2, 'trip-1', 'itin-1', 10)!;
    const late = result(review({ issues: [issue('temple', 'Old account warning')] }), shown);

    expect(matchesPlanIdentity(late, signedOut)).toBe(false);
    expect(planCheckView({ current: signedOut, data: late, error: null, isFetching: false }).kind).toBe('checking');
    expect(planCheckView({ current: signedOut, data: late, error: new PlanScopeChanged(), isFetching: false }).kind).toBe('checking');
  });

  test('an error outranks an earlier success, so an old all-clear is not shown', () => {
    const earlier = result(review());
    const view = planCheckView({ current: shown, data: earlier, error: new Error('503'), isFetching: false });
    expect(view).toEqual({ kind: 'failed', retrying: false });
    expect(planCheckView({ current: shown, data: earlier, error: new Error('503'), isFetching: true })).toEqual({
      kind: 'failed',
      retrying: true,
    });
  });

  test('a failed domain result is a failure, never a result', () => {
    const failed = result(review({ status: 'failed', all_clear: false, coverage: 'partial', summary: 'The plan check did not finish.' }));
    expect(planCheckView({ current: shown, data: failed, error: null, isFetching: false }).kind).toBe('failed');
  });

  test('failure is never inferred from zero issues or partial coverage', () => {
    expect(reviewStatus(review({ status: undefined, coverage: 'partial', all_clear: false, entries_checked: 0 }))).toBe('partial');
    expect(reviewStatus(review({ status: undefined, coverage: 'complete' }))).toBe('complete');
  });

  test('a partial result keeps its known conflicts', () => {
    const partial = review({
      status: 'partial',
      coverage: 'partial',
      all_clear: false,
      issues: [issue('temple', 'Outside recorded opening hours')],
    });
    const view = planCheckView({ current: shown, data: result(partial), error: null, isFetching: false });
    expect(view.kind).toBe('result');
    expect(view.kind === 'result' && view.status).toBe('partial');
    expect(issuesForItem(view.kind === 'result' ? view.review : undefined, 'temple')).toEqual(['Outside recorded opening hours']);
  });

  test('a mismatch reads as checking until the single refresh is spent', () => {
    expect(planCheckView({ current: shown, data: undefined, error: new PlanIdentityMismatch(false), isFetching: false }).kind).toBe(
      'checking',
    );
    expect(planCheckView({ current: shown, data: undefined, error: new PlanIdentityMismatch(true), isFetching: false }).kind).toBe(
      'refresh',
    );
    expect(planCheckView({ current: shown, data: undefined, error: { status: 409, body: { code: 'stale_revision' } }, isFetching: false }).kind).toBe(
      'checking',
    );
  });

  test('the automatic refresh is bounded to one per identity', () => {
    const budget = new MismatchBudget();
    expect(budget.take(shown)).toBe(true);
    expect(budget.take(shown)).toBe(false);
    expect(budget.take(planIdentity(1, 'trip-1', 'itin-1', 11)!)).toBe(true);
    budget.reset(shown);
    expect(budget.take(shown)).toBe(true);
    budget.settle(shown);
    expect(budget.take(shown)).toBe(true);
  });

  test('rows get no warnings from an unverified review', () => {
    expect(issuesForItem(undefined, 'temple')).toEqual([]);
  });
});

function issue(entryId: string, message: string) {
  return {
    entry_id: entryId,
    experience_id: `${entryId}-exp`,
    title: entryId,
    date: '2026-12-25',
    reason: 'outside_hours',
    severity: 'error',
    message,
    evidence: {},
    acknowledge_required: false,
    alternatives: [],
  };
}
