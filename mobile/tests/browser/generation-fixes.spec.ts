import { expect, test } from '@playwright/test';

import { closingLabel, venueTimeZone, visitFitsNow } from '../../src/lib/closingTime';
import { hardConflictCount, issueCategory, issuesForItem, type PlanReview } from '../../src/api/planCheck';
import {
  generateWithRecovery,
  isDroppedResponse,
  isStillRunning,
  SLOW_BUILD_MESSAGE,
} from '../../src/lib/generationRequest';

/*
 * 24 Dec 2026 audit, ISSUE-12 and ISSUE-07. Node-only: no API, no browser.
 * The device zone of the runner is irrelevant to every assertion here, which
 * is the point: closing times are formatted in the venue's zone.
 */

test.describe('closing time in the venue zone (unit, G10–G12)', () => {
  const now = new Date('2026-12-24T10:49:00Z'); // 17:49 Bangkok, 10:49 London

  test('G10: 11:00Z is 18:00 in Bangkok whatever the device zone', () => {
    expect(closingLabel('2026-12-24T11:00:00Z', 'Asia/Bangkok', now)).toBe('Closes 18:00');
    expect(closingLabel('2026-12-24T18:00:00+07:00', 'Asia/Bangkok', now)).toBe('Closes 18:00');
    /* The same instant in London would read 11:00: never what a Bangkok venue shows. */
    expect(closingLabel('2026-12-24T11:00:00Z', 'Europe/London', now)).toBe('Closes 11:00');
  });

  test('G12: overnight closing names the next local day', () => {
    const evening = new Date('2026-12-24T16:00:00Z'); // 23:00 Bangkok
    expect(closingLabel('2026-12-25T02:00:00+07:00', 'Asia/Bangkok', evening)).toBe('Closes 02:00 tomorrow');
  });

  test('G12: unknown or invalid zone gives neutral wording, never a device-local time', () => {
    expect(closingLabel('2026-12-24T11:00:00Z', null, now)).toBe('Check the local closing time');
    expect(closingLabel('2026-12-24T11:00:00Z', 'Not/AZone', now)).toBe('Check the local closing time');
    expect(closingLabel(null, 'Asia/Bangkok', now)).toBeNull();
    expect(closingLabel('not a date', 'Asia/Bangkok', now)).toBeNull();
  });

  test('DST: London spring gap and autumn repeat format by instant', () => {
    const march = new Date('2027-03-28T00:30:00Z');
    expect(closingLabel('2027-03-28T01:00:00Z', 'Europe/London', march)).toBe('Closes 02:00');
    const october = new Date('2026-10-25T00:10:00Z');
    expect(closingLabel('2026-10-25T00:30:00Z', 'Europe/London', october)).toBe('Closes 01:30');
    expect(closingLabel('2026-10-25T01:30:00Z', 'Europe/London', october)).toBe('Closes 01:30');
  });

  test('venue zone first, journey zone only when it is the same city', () => {
    expect(venueTimeZone({ venue: 'Asia/Bangkok', journeyTimeZone: 'Europe/London' })).toBe('Asia/Bangkok');
    expect(
      venueTimeZone({ journeyDestinationName: 'London', journeyTimeZone: 'Europe/London', venueDestinationName: 'Bangkok' }),
    ).toBeNull();
    expect(
      venueTimeZone({ journeyDestinationName: 'Bangkok', journeyTimeZone: 'Asia/Bangkok', venueDestinationName: 'Bangkok' }),
    ).toBe('Asia/Bangkok');
  });

  test('G11: only an explicit server yes is a feasible visit', () => {
    expect(visitFitsNow(false)).toBe('too_late');
    expect(visitFitsNow(null)).toBe('unknown');
    expect(visitFitsNow(undefined)).toBe('unknown');
    expect(visitFitsNow(true)).toBe('fits');
  });
});

test.describe('review categories (unit, G13/G15)', () => {
  const base: PlanReview = {
    status: 'partial',
    checked_at: '2026-12-27T10:00:00+00:00',
    coverage: 'complete',
    issues: [],
    summary: '',
    all_clear: false,
  };
  const issue = (reason: string, severity: string, category?: string) => ({
    entry_id: 'e',
    experience_id: null,
    title: 't',
    date: '2026-12-27',
    reason,
    severity,
    category,
    message: 'm',
    evidence: null,
    acknowledge_required: severity === 'warning',
    alternatives: [],
  });

  test('unknown travel is never a conflict, from new or old servers', () => {
    const old = { ...base, issues: [issue('travel_unconfirmed', 'warning'), issue('travel_unavailable', 'warning')] };
    expect(hardConflictCount(old)).toBe(0);
    expect(issueCategory(issue('travel_unavailable', 'warning'))).toBe('travel_unverified');
  });

  test('server count wins; hard conflicts survive alongside uncertainty and repeats', () => {
    const mixed = {
      ...base,
      issues: [issue('unreachable_previous', 'error'), issue('repeat_visit', 'warning'), issue('travel_unconfirmed', 'warning')],
    };
    expect(hardConflictCount(mixed)).toBe(1);
    expect(hardConflictCount({ ...mixed, hard_conflict_count: 2 })).toBe(2);
  });

  test('unknown codes stay visible: error stays a conflict, warning needs a look', () => {
    expect(issueCategory(issue('brand_new_rule', 'error'))).toBe('hard_conflict');
    expect(issueCategory(issue('brand_new_rule', 'warning'))).toBe('needs_review');
    expect(issueCategory(issue('closed', 'error', 'not_a_category'))).toBe('hard_conflict');
  });
});

test.describe('safe generation retry (unit, G23)', () => {
  const noWait = async () => {};
  const dropped = { status: 0, body: null };
  const running = { status: 409, body: { code: 'generation_in_progress' } };

  const status = (s: 'completed' | 'in_progress' | 'failed' | 'unknown', id: string | null = null) => ({
    status: s,
    itinerary_id: id,
  });

  test('GEN01: a dropped answer whose build finished is recovered from the operation status', async () => {
    const sent: string[] = [];
    const asked: string[] = [];
    const outcome = await generateWithRecovery({
      operationId: 'op-1',
      wait: noWait,
      post: async (id) => {
        sent.push(id);
        throw dropped;
      },
      operationStatus: async (id) => {
        asked.push(id);
        return status('completed', 'made-by-op-1');
      },
    });

    expect(outcome).toEqual({ kind: 'recovered', itineraryId: 'made-by-op-1' });
    expect(sent).toEqual(['op-1']);
    expect(asked).toEqual(['op-1']);
  });

  test('GEN02: a dropped answer the server does not know resends the same operation id', async () => {
    const sent: string[] = [];
    const outcome = await generateWithRecovery({
      operationId: 'op-2',
      wait: noWait,
      post: async (id) => {
        sent.push(id);
        if (sent.length === 1) throw dropped;
        return 'plan';
      },
      operationStatus: async () => status('unknown'),
    });

    expect(outcome).toEqual({ kind: 'built', result: 'plan' });
    expect(sent).toEqual(['op-2', 'op-2']);
  });

  test('GEN08: still running waits and asks again, without a second send', async () => {
    const waits: number[] = [];
    let asks = 0;
    let sends = 0;
    const outcome = await generateWithRecovery({
      operationId: 'op-3',
      retryDelayMs: 50,
      maxRetries: 3,
      wait: async (ms) => {
        waits.push(ms);
      },
      post: async () => {
        sends++;
        throw running;
      },
      operationStatus: async () => (++asks >= 2 ? status('completed', 'built-meanwhile') : status('in_progress')),
    });

    expect(outcome).toEqual({ kind: 'recovered', itineraryId: 'built-meanwhile' });
    expect(sends).toBe(1);
    expect(waits).toEqual([50, 50]);
  });

  test('GEN09: a failed operation is resent with its own id, never matched to whatever plan is current', async () => {
    const sent: string[] = [];
    const outcome = await generateWithRecovery({
      operationId: 'op-9',
      wait: noWait,
      post: async (id) => {
        sent.push(id);
        if (sent.length === 1) throw dropped;
        return 'replayed-plan';
      },
      operationStatus: async () => status('failed'),
    });

    expect(outcome).toEqual({ kind: 'built', result: 'replayed-plan' });
    expect(sent).toEqual(['op-9', 'op-9']);
  });

  test('a status check that fails falls back to resending the same id, never to guessing', async () => {
    const sent: string[] = [];
    const outcome = await generateWithRecovery({
      operationId: 'op-7',
      wait: noWait,
      post: async (id) => {
        sent.push(id);
        if (sent.length === 1) throw dropped;
        return 'plan';
      },
      operationStatus: async () => {
        throw dropped;
      },
    });

    expect(outcome).toEqual({ kind: 'built', result: 'plan' });
    expect(sent).toEqual(['op-7', 'op-7']);
  });

  test('a real answer is not retried', async () => {
    let sends = 0;
    const refused = { status: 409, body: { code: 'plan_not_published' } };
    await expect(
      generateWithRecovery({
        operationId: 'op-4',
        wait: noWait,
        post: async () => {
          sends++;
          throw refused;
        },
        operationStatus: async () => status('unknown'),
      }),
    ).rejects.toBe(refused);
    expect(sends).toBe(1);
  });

  test('GEN05: an operation id reused for a different request is an answer, not a retry', async () => {
    let sends = 0;
    const reused = { status: 409, body: { code: 'operation_reused' } };
    await expect(
      generateWithRecovery({
        operationId: 'op-r',
        wait: noWait,
        post: async () => {
          sends++;
          throw reused;
        },
        operationStatus: async () => status('unknown'),
      }),
    ).rejects.toBe(reused);
    expect(sends).toBe(1);
  });

  test('gives up honestly after the retries, with the last error', async () => {
    let sends = 0;
    await expect(
      generateWithRecovery({
        operationId: 'op-5',
        wait: noWait,
        maxRetries: 2,
        post: async () => {
          sends++;
          throw dropped;
        },
        operationStatus: async () => status('unknown'),
      }),
    ).rejects.toBe(dropped);
    expect(sends).toBe(3);
  });

  test('classification', () => {
    expect(isDroppedResponse(dropped)).toBe(true);
    expect(isDroppedResponse({ status: 504 })).toBe(true);
    expect(isDroppedResponse({ status: 422 })).toBe(false);
    expect(isStillRunning(running)).toBe(true);
    expect(isStillRunning({ status: 409, body: { code: 'operation_reused' } })).toBe(false);
    expect(isStillRunning({ status: 409, body: { code: 'generation_superseded' } })).toBe(true);
    expect(SLOW_BUILD_MESSAGE).not.toMatch(/%|\d+ ?percent/);
  });
});

test.describe('review findings after the independent review', () => {
  test('a shared leg warning shows on both stops it joins', () => {
    const review = {
      issues: [
        {
          code: 'travel_unconfirmed',
          severity: 'warning',
          message: 'Travel time could not be checked',
          entry_id: 'a',
          evidence: { leg: { from: 'a', to: 'b' }, leg_entry_ids: ['a', 'b'] },
        },
      ],
    } as unknown as PlanReview;

    expect(issuesForItem(review, 'a')).toEqual(['Travel time could not be checked']);
    expect(issuesForItem(review, 'b')).toEqual(['Travel time could not be checked']);
    expect(issuesForItem(review, 'c')).toEqual([]);
  });
});
