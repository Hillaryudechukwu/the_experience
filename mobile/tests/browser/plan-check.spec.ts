import { expect, test, type Page, type Route } from '@playwright/test';

/*
 * PR #97 follow-up, FIX01 and FIX02, in the exported web build.
 *
 * ROUTE MOCKS. Every API answer here is scripted, so these prove what the
 * Plan screen does with a given sequence of answers: ordering, delays, 409s,
 * 503s and dropped connections that a seeded API cannot produce on demand.
 * They do not prove the API's behaviour; CommercialReadinessTest covers that
 * against a real database.
 */

const SESSION_KEY = 'experience.session';
const GUEST_TOKEN_KEY = 'experience.guest_token';

const destination = {
  id: '33333333-3333-4333-8333-333333333333',
  slug: 'bangkok',
  name: 'Bangkok',
  country: 'Thailand',
  timezone: 'Asia/Bangkok',
  currency: 'THB',
  lat: 13.7563,
  lng: 100.5018,
  summary: 'Bangkok',
  hero_image_url: null,
  hero_image_attribution: null,
  coverage_status: 'ready',
};

const journey = {
  id: 'journey-bkk',
  title: null,
  reason: 'holiday',
  reason_label: 'Holiday',
  destination,
  starts_on: '2026-12-25',
  ends_on: '2026-12-26',
  adults: 1,
  children: 0,
  child_ages: [],
  familiarity: 'first_time',
  daily_budget_minor: null,
  currency: 'THB',
  mission_text: null,
  mission_goals: [],
  must_do: [],
  avoid: [],
  accessibility_mode: false,
  anchors: [],
};

const entitled = {
  can_use: true,
  tester: false,
  state: 'active',
  paid_until: '2027-01-09T00:00:00Z',
  auto_renew: true,
  pause_resumes_at: null,
  store: null,
};

type Plan = { itineraryId: string; revision: number };
type Reply = { status: number; body?: unknown; delay?: number } | 'abort';

const cors = { 'access-control-allow-origin': '*', 'content-type': 'application/json' };

/** The stop on screen is named for its schedule, so the test can see which one is displayed. */
const stopTitle = (plan: Plan) => `Temple ${plan.itineraryId} r${plan.revision}`;
const warning = (plan: Plan) => `Warning for ${plan.itineraryId} r${plan.revision}`;

function tripBody(plan: Plan) {
  return {
    data: {
      id: 'trip-bkk',
      title: 'Bangkok',
      status: 'planning',
      journey_id: journey.id,
      itinerary: {
        id: plan.itineraryId,
        version: 1,
        edit_revision: plan.revision,
        is_current: true,
        generated_at: '2026-12-19T00:00:00Z',
        engine_version: 'test',
        objective_value: 1,
        days: [
          {
            id: `day-${plan.itineraryId}`,
            date: '2026-12-25',
            summary: null,
            stop_count: 1,
            experience_count: 1,
            count_label: '1 stop',
            items: [
              {
                id: `temple-${plan.itineraryId}`,
                kind: 'experience',
                title: stopTitle(plan),
                starts_at: '2026-12-25T17:39:00+07:00',
                ends_at: '2026-12-25T18:39:00+07:00',
                travel_minutes_from_previous: 0,
                travel_mode: null,
                locked: false,
                score: 80,
                reason: null,
                experience: { id: 'temple-exp', title: stopTitle(plan), image_url: null, lat: 13.75, lng: 100.49 },
              },
            ],
          },
        ],
      },
    },
  };
}

function reviewBody(plan: Plan, overrides: Record<string, unknown> = {}) {
  return {
    data: {
      status: 'partial',
      checked_at: '2026-12-22T10:00:00+07:00',
      coverage: 'partial',
      issues: [
        {
          entry_id: `temple-${plan.itineraryId}`,
          experience_id: 'temple-exp',
          title: stopTitle(plan),
          date: '2026-12-25',
          reason: 'outside_hours',
          severity: 'error',
          message: warning(plan),
          evidence: {},
          acknowledge_required: false,
          alternatives: [],
        },
      ],
      summary: `Summary for ${plan.itineraryId} r${plan.revision}`,
      all_clear: false,
      trip_id: 'trip-bkk',
      itinerary_id: plan.itineraryId,
      revision: plan.revision,
      timing_issue_count: 1,
      repeat_issue_count: 0,
      writes: 0,
      retryable: false,
      ...overrides,
    },
  };
}

const failedBody = (plan: Plan) =>
  reviewBody(plan, {
    status: 'failed',
    issues: [],
    summary: 'The plan check did not finish. Nothing was marked as clear.',
    entries_checked: 0,
    retryable: true,
    error_id: '00000000-0000-4000-8000-000000000001',
    timing_issue_count: 0,
  });

const stale = (plan: Plan): Reply => ({
  status: 409,
  body: { code: 'stale_revision', message: 'The plan changed. Refresh and try again.', revision: plan.revision, itinerary_id: plan.itineraryId },
});

type Counts = { trip: number; review: number; writes: string[] };

/**
 * Boot the Plan screen with scripted trip and review answers. Each handler is
 * called with the 1-based call number for its endpoint.
 */
async function mount(
  page: Page,
  handlers: {
    trip: (n: number) => Reply;
    review: (n: number, asked: Plan | null) => Reply;
  },
): Promise<Counts> {
  const counts: Counts = { trip: 0, review: 0, writes: [] };

  await page.addInitScript(
    ([sessionKey, guestKey, value]) => {
      window.localStorage.setItem(sessionKey, value);
      window.localStorage.setItem(guestKey, 'guest-plan-check');
    },
    [
      SESSION_KEY,
      GUEST_TOKEN_KEY,
      JSON.stringify({
        destinationSlug: 'bangkok',
        destinationId: destination.id,
        destinationName: 'Bangkok',
        destinationTimezone: 'Asia/Bangkok',
        destinationImportId: null,
        journeyId: journey.id,
        tripId: 'trip-bkk',
        coords: null,
        coordsAt: null,
        locationPrecision: 'precise',
        locationSource: 'destination',
        onboarded: true,
      }),
    ] as const,
  );

  const reply = async (route: Route, answer: Reply) => {
    if (answer === 'abort') {
      await route.abort('internetdisconnected');
      return;
    }
    if (answer.delay) await new Promise((resolve) => setTimeout(resolve, answer.delay));
    await route.fulfill({ status: answer.status, headers: cors, body: JSON.stringify(answer.body ?? {}) });
  };

  await page.route('**/api/**', async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    const method = request.method();

    if (method === 'OPTIONS') {
      await route.fulfill({
        status: 204,
        headers: {
          'access-control-allow-origin': '*',
          'access-control-allow-headers': '*',
          'access-control-allow-methods': 'GET,POST,PATCH,DELETE,OPTIONS',
        },
      });
      return;
    }

    if (method !== 'GET' && /\/(trips|itinerary-items)\//.test(url.pathname)) {
      counts.writes.push(`${method} ${url.pathname}`);
    }

    if (url.pathname.endsWith('/billing/entitlement')) {
      await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: entitled }) });
      return;
    }
    if (url.pathname.includes('/journeys/')) {
      await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: journey }) });
      return;
    }
    if (url.pathname.endsWith('/trips/trip-bkk/review') && method === 'GET') {
      counts.review += 1;
      const itinerary = url.searchParams.get('itinerary_id');
      const revision = url.searchParams.get('revision');
      const asked = itinerary !== null && revision !== null ? { itineraryId: itinerary, revision: Number(revision) } : null;
      await reply(route, handlers.review(counts.review, asked));
      return;
    }
    if (url.pathname.endsWith('/trips/trip-bkk') && method === 'GET') {
      counts.trip += 1;
      await reply(route, handlers.trip(counts.trip));
      return;
    }

    await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: [] }) });
  });

  return counts;
}

const ok = (body: unknown, delay = 0): Reply => ({ status: 200, body, delay });

/* ── FIX01 ─────────────────────────────────────────────────────────────── */

for (const server of ['echoes the newer plan', 'answers 409 stale_revision'] as const) {
  test(`FIX01 a delayed check for revision 10 never shows advice beside the wrong rows (server ${server})`, async ({ page }) => {
    const r10 = { itineraryId: 'itin-1', revision: 10 };
    const r11 = { itineraryId: 'itin-1', revision: 11 };

    const counts = await mount(page, {
      /* The second trip read is slow, leaving a window in which the screen
         still shows revision 10 and holds an answer about revision 11. */
      trip: (n) => (n === 1 ? ok(tripBody(r10)) : ok(tripBody(r11), 1500)),
      review: (_n, asked) =>
        asked?.revision === 10
          ? server === 'answers 409 stale_revision'
            ? { ...(stale(r11) as object), delay: 600 } as Reply
            : ok(reviewBody(r11), 600)
          : ok(reviewBody(r11)),
    });

    await page.goto('/trip');
    await expect(page.getByText(stopTitle(r10))).toBeVisible({ timeout: 15_000 });
    await expect(page.getByText('Checking this plan…')).toBeVisible();

    /* Inside the window: old rows, no advice from the newer plan. */
    await expect.poll(() => counts.trip, { timeout: 10_000 }).toBe(2);
    await expect(page.getByText(stopTitle(r10))).toBeVisible();
    await expect(page.getByText(warning(r11))).toHaveCount(0);
    await expect(page.getByText(`Summary for ${r11.itineraryId} r11`)).toHaveCount(0);

    /* After the refresh: the matching answer, once. */
    await expect(page.getByText(stopTitle(r11))).toBeVisible({ timeout: 10_000 });
    await expect(page.getByText(warning(r11))).toBeVisible();
    await expect(page.getByText(stopTitle(r10))).toHaveCount(0);
    await page.waitForTimeout(1000);
    expect(counts.review).toBe(2);
    expect(counts.trip).toBe(2);
    expect(counts.writes).toEqual([]);
  });
}

test('FIX01 a replacement itinerary at the same revision is not mistaken for the old one', async ({ page }) => {
  const old = { itineraryId: 'itin-1', revision: 10 };
  const replacement = { itineraryId: 'itin-2', revision: 10 };

  const counts = await mount(page, {
    trip: (n) => (n === 1 ? ok(tripBody(old)) : ok(tripBody(replacement), 1200)),
    review: () => ok(reviewBody(replacement)),
  });

  await page.goto('/trip');
  await expect(page.getByText(stopTitle(old))).toBeVisible({ timeout: 15_000 });
  await expect.poll(() => counts.trip, { timeout: 10_000 }).toBe(2);
  await expect(page.getByText(warning(replacement))).toHaveCount(0);

  await expect(page.getByText(stopTitle(replacement))).toBeVisible({ timeout: 10_000 });
  await expect(page.getByText(warning(replacement))).toBeVisible();
  expect(counts.review).toBe(2);
  expect(counts.writes).toEqual([]);
});

test('FIX01 revision zero is shown when it matches', async ({ page }) => {
  const zero = { itineraryId: 'itin-0', revision: 0 };
  const counts = await mount(page, { trip: () => ok(tripBody(zero)), review: () => ok(reviewBody(zero)) });

  await page.goto('/trip');
  await expect(page.getByText(warning(zero))).toBeVisible({ timeout: 15_000 });
  expect(counts.review).toBe(1);
  expect(counts.trip).toBe(1);
});

test('FIX01 a mismatch that persists stops after one refresh and recovers on request', async ({ page }) => {
  const shown = { itineraryId: 'itin-1', revision: 10 };
  const elsewhere = { itineraryId: 'itin-1', revision: 11 };
  let consistent = false;

  const counts = await mount(page, {
    trip: () => ok(tripBody(shown)),
    review: () => ok(reviewBody(consistent ? shown : elsewhere)),
  });

  await page.goto('/trip');
  await expect(page.getByText('Refresh plan check')).toBeVisible({ timeout: 15_000 });
  await expect(page.getByText(warning(elsewhere))).toHaveCount(0);
  await expect(page.getByText(warning(shown))).toHaveCount(0);

  /* Bounded: one trip re-read, one repeat question, then it waits. */
  expect(counts.review).toBe(2);
  expect(counts.trip).toBe(2);
  await page.waitForTimeout(2000);
  expect(counts.review).toBe(2);
  expect(counts.trip).toBe(2);

  consistent = true;
  await page.getByText('Refresh plan check').click();
  await expect(page.getByText(warning(shown))).toBeVisible({ timeout: 10_000 });
  expect(counts.review).toBe(3);
  expect(counts.writes).toEqual([]);
});

test('FIX01 an interrupted trip refresh ends in the recoverable state, not stale advice', async ({ page }) => {
  const shown = { itineraryId: 'itin-1', revision: 10 };
  const elsewhere = { itineraryId: 'itin-1', revision: 11 };

  const counts = await mount(page, {
    trip: (n) => (n === 2 ? 'abort' : ok(tripBody(shown))),
    review: (n) => ok(reviewBody(n <= 2 ? elsewhere : shown)),
  });

  await page.goto('/trip');
  await expect(page.getByText('Refresh plan check')).toBeVisible({ timeout: 15_000 });
  await expect(page.getByText(stopTitle(shown))).toBeVisible();
  await expect(page.getByText(warning(elsewhere))).toHaveCount(0);

  await page.getByText('Refresh plan check').click();
  await expect(page.getByText(warning(shown))).toBeVisible({ timeout: 10_000 });
  expect(counts.writes).toEqual([]);
});

/* ── FIX02 ─────────────────────────────────────────────────────────────── */

test('FIX02 a failed result over HTTP 200 offers retry, sends one request per tap, and recovers', async ({ page }) => {
  const plan = { itineraryId: 'itin-1', revision: 3 };
  const counts = await mount(page, {
    trip: () => ok(tripBody(plan)),
    review: (n) => (n === 1 ? ok(failedBody(plan)) : ok(reviewBody(plan), 3000)),
  });

  await page.goto('/trip');
  const retry = page.getByText('Try the check again');
  await expect(retry).toBeVisible({ timeout: 15_000 });
  await expect(page.getByText("We couldn't check this plan, so nothing is marked as clear. Your plan is unchanged.")).toBeVisible();
  await expect(page.getByText('No conflicts found')).toHaveCount(0);
  await expect(page.getByText(stopTitle(plan))).toBeVisible();

  await retry.click();
  /* While the retry is in flight the button reports progress and ignores taps. */
  await expect(page.getByText('Checking this plan again…')).toBeVisible();
  const busy = page.getByRole('button').filter({ has: page.getByRole('progressbar') });
  await expect(busy).toBeVisible();
  await expect(busy).toBeDisabled();
  await busy.click({ force: true, timeout: 1000 }).catch(() => undefined);
  await busy.click({ force: true, timeout: 1000 }).catch(() => undefined);

  await expect(page.getByText(warning(plan))).toBeVisible({ timeout: 10_000 });
  await expect(page.getByText('Try the check again')).toHaveCount(0);
  expect(counts.review).toBe(2);
  expect(counts.writes).toEqual([]);
});

test('FIX02 an HTTP 503 offers retry and recovers', async ({ page }) => {
  const plan = { itineraryId: 'itin-1', revision: 3 };
  const counts = await mount(page, {
    trip: () => ok(tripBody(plan)),
    review: (n) => (n <= 2 ? { status: 503, body: { message: 'Service Unavailable' } } : ok(reviewBody(plan))),
  });

  await page.goto('/trip');
  await expect(page.getByText('Try the check again')).toBeVisible({ timeout: 20_000 });
  /* One automatic retry for a server error, as for every other query. */
  expect(counts.review).toBe(2);

  await page.getByText('Try the check again').click();
  await expect(page.getByText(warning(plan))).toBeVisible({ timeout: 10_000 });
  expect(counts.review).toBe(3);
  expect(counts.writes).toEqual([]);
});

test('FIX02 offline offers retry and recovers', async ({ page }) => {
  const plan = { itineraryId: 'itin-1', revision: 3 };
  const counts = await mount(page, {
    trip: () => ok(tripBody(plan)),
    review: (n) => (n <= 2 ? 'abort' : ok(reviewBody(plan))),
  });

  await page.goto('/trip');
  await expect(page.getByText('Try the check again')).toBeVisible({ timeout: 20_000 });
  await expect(page.getByText(stopTitle(plan))).toBeVisible();

  await page.getByText('Try the check again').click();
  await expect(page.getByText(warning(plan))).toBeVisible({ timeout: 10_000 });
  expect(counts.writes).toEqual([]);
});

test('FIX02 partial with issues, partial without issues and complete stay distinct', async ({ page }) => {
  const plan = { itineraryId: 'itin-1', revision: 4 };
  let answer: unknown = reviewBody(plan);

  await mount(page, { trip: () => ok(tripBody(plan)), review: () => ok(answer) });

  await page.goto('/trip');
  await expect(page.getByText(warning(plan))).toBeVisible({ timeout: 15_000 });
  await expect(page.getByText(`Summary for itin-1 r4`)).toBeVisible();

  answer = reviewBody(plan, {
    issues: [],
    summary: 'Checked with incomplete opening-hours coverage. Some stops could not be verified.',
    timing_issue_count: 0,
  });
  await page.reload();
  await expect(page.getByText('Checked with incomplete opening-hours coverage. Some stops could not be verified.')).toBeVisible({
    timeout: 15_000,
  });
  await expect(page.getByText('No conflicts found')).toHaveCount(0);
  await expect(page.getByText('Try the check again')).toHaveCount(0);

  answer = reviewBody(plan, {
    status: 'complete',
    coverage: 'complete',
    issues: [],
    all_clear: true,
    summary: 'No conflicts found on the latest saved plan.',
    timing_issue_count: 0,
  });
  await page.reload();
  await expect(page.getByText('No conflicts found on the latest saved plan.')).toBeVisible({ timeout: 15_000 });
});
