import { expect, test, type Page, type Route } from '@playwright/test';

/*
 * G23: building a plan from the real trip screen, against a small in-test
 * server that keeps operation ids the way the API does (one plan per id,
 * replay on retry, status per id). Database-level guarantees (one
 * itinerary per operation, superseded workers, separate connections) are
 * asserted in the API suite: GenerationReviewAgreementTest and
 * GenerationLeaseConcurrencyTest. Synthetic trip.
 */

const SESSION_KEY = 'experience.session';
const GUEST_TOKEN_KEY = 'experience.guest_token';

const destination = {
  id: '11111111-1111-4111-8111-111111111111',
  slug: 'london-gb',
  name: 'London',
  country: 'United Kingdom',
  timezone: 'Europe/London',
  currency: 'GBP',
  lat: 51.5074,
  lng: -0.1278,
  summary: 'London',
  hero_image_url: null,
  hero_image_attribution: null,
  coverage_status: 'ready',
};

const journey = {
  id: 'journey-1',
  title: null,
  reason: 'holiday',
  reason_label: 'Holiday',
  destination,
  starts_on: '2026-11-01',
  ends_on: '2026-11-03',
  adults: 1,
  children: 0,
  child_ages: [],
  familiarity: 'first_time',
  daily_budget_minor: null,
  currency: 'GBP',
  mission_text: null,
  mission_goals: [],
  must_do: [],
  avoid: [],
  accessibility_mode: false,
  anchors: [],
};

function itinerary(id: string, title: string) {
  return {
    id,
    version: 1,
    edit_revision: 0,
    is_current: true,
    generated_at: '2026-11-01T08:00:00Z',
    engine_version: 'test',
    objective_value: 0,
    days: [
      {
        id: `${id}-day`,
        date: '2026-11-01',
        summary: null,
        items: [
          {
            id: `${id}-item`,
            kind: 'experience',
            title,
            starts_at: '2026-11-01T10:00:00Z',
            ends_at: '2026-11-01T11:00:00Z',
            travel_minutes_from_previous: 0,
            travel_mode: null,
            locked: false,
            score: null,
            reason: null,
            experience: null,
          },
        ],
      },
    ],
  };
}

type Behaviour = {
  /** What each send of generate-itinerary does, in order; the last repeats. */
  sends: ('ok' | 'slow' | 'commit_then_drop' | 'drop' | 'timeout' | 'refuse')[];
  slowMs?: number;
  existing?: string | null;
};

type Server = { posts: { operationId: string }[]; statusChecks: string[]; plans: string[] };

async function startTrip(page: Page, behaviour: Behaviour): Promise<Server> {
  const server: Server = { posts: [], statusChecks: [], plans: [] };
  const operations = new Map<string, string>();
  let current: ReturnType<typeof itinerary> | null = behaviour.existing ? itinerary('plan-old', behaviour.existing) : null;

  await page.addInitScript(
    ([sessionKey, guestKey]) => {
      window.localStorage.setItem(
        sessionKey,
        JSON.stringify({
          destinationSlug: 'london-gb',
          destinationId: '11111111-1111-4111-8111-111111111111',
          destinationName: 'London',
          destinationTimezone: 'Europe/London',
          destinationImportId: null,
          journeyId: 'journey-1',
          tripId: 'trip-1',
          coords: null,
          coordsAt: null,
          locationPrecision: 'precise',
          locationSource: 'destination',
          onboarded: true,
        }),
      );
      window.localStorage.setItem(guestKey, 'browser-generation-safety');
    },
    [SESSION_KEY, GUEST_TOKEN_KEY] as const,
  );

  page.on('dialog', (dialog) => dialog.dismiss().catch(() => {}));

  await page.route('**/api/**', async (route: Route) => {
    const request = route.request();
    const path = new URL(request.url()).pathname.replace(/^\/api/, '');
    const method = request.method();

    if (method === 'OPTIONS') return route.fulfill({ status: 204 });
    if (method === 'GET' && path === '/journeys/journey-1') return route.fulfill({ json: { data: journey } });
    if (method === 'GET' && path === '/trips/trip-1') {
      return route.fulfill({ json: { data: { id: 'trip-1', title: 'London', status: 'draft', journey_id: 'journey-1', itinerary: current } } });
    }

    const status = path.match(/^\/trips\/trip-1\/generation-operations\/(.+)$/);
    if (method === 'GET' && status) {
      const id = decodeURIComponent(status[1]);
      server.statusChecks.push(id);
      const made = operations.get(id);
      return route.fulfill({
        json: { data: { operation_id: id, status: made ? 'completed' : 'unknown', itinerary_id: made ?? null, is_current: !!made } },
      });
    }

    if (method === 'POST' && path === '/trips/trip-1/generate-itinerary') {
      const operationId = String((request.postDataJSON() as { operation_id?: string }).operation_id ?? '');
      server.posts.push({ operationId });
      const step = behaviour.sends[Math.min(server.posts.length - 1, behaviour.sends.length - 1)];

      /* The same id never makes a second plan. */
      const replay = operations.get(operationId);
      if (replay) {
        return route.fulfill({ status: 200, json: { data: current, meta: { replayed: true } } });
      }

      const commit = () => {
        const id = `plan-${server.plans.length + 1}`;
        server.plans.push(id);
        operations.set(operationId, id);
        current = itinerary(id, `New Stop ${server.plans.length}`);
      };

      if (step === 'refuse') {
        return route.fulfill({
          status: 409,
          json: { code: 'plan_not_published', message: 'We could not finish this plan safely, so your previous plan was kept. Try again.', retryable: true },
        });
      }
      if (step === 'drop') return route.abort('connectionreset');
      if (step === 'timeout') return route.fulfill({ status: 504, json: { message: 'Gateway timeout' } });
      if (step === 'commit_then_drop') {
        commit();
        return route.abort('connectionreset');
      }
      if (step === 'slow') await new Promise((resolve) => setTimeout(resolve, behaviour.slowMs ?? 9500));
      commit();
      return route.fulfill({ status: 201, json: { data: current, meta: { replayed: false } } }).catch(() => {});
    }

    return route.fulfill({ status: 404, json: { message: `Unexpected request: ${path}` } });
  });

  await page.goto('/trip');
  return server;
}

const buildButton = (page: Page) => page.getByRole('button', { name: 'Build my itinerary' });

test('double click sends one build', async ({ page }) => {
  const server = await startTrip(page, { sends: ['slow'], slowMs: 1500 });
  await buildButton(page).dblclick();
  await expect(page.getByText('New Stop 1')).toBeVisible({ timeout: 10_000 });
  expect(server.posts).toHaveLength(1);
  expect(server.plans).toHaveLength(1);
});

test('keyboard repeat sends one build', async ({ page }) => {
  const server = await startTrip(page, { sends: ['slow'], slowMs: 1500 });
  await buildButton(page).focus();
  for (let i = 0; i < 5; i++) await page.keyboard.press('Enter');
  await expect(page.getByText('New Stop 1')).toBeVisible({ timeout: 10_000 });
  expect(server.posts).toHaveLength(1);
});

test('a slow build says so honestly and still lands', async ({ page }) => {
  test.setTimeout(45_000);
  const server = await startTrip(page, { sends: ['slow'], slowMs: 10_000 });
  await buildButton(page).click();
  await expect(page.getByText(/Still building/)).toBeVisible({ timeout: 12_000 });
  await expect(page.getByText(/%/)).toHaveCount(0);
  await expect(page.getByText('New Stop 1')).toBeVisible({ timeout: 15_000 });
  await expect(page.getByText(/Still building/)).toHaveCount(0);
  expect(server.posts).toHaveLength(1);
});

test('committed then connection lost: recovered from the operation status, no second build', async ({ page }) => {
  const server = await startTrip(page, { sends: ['commit_then_drop'] });
  await buildButton(page).click();
  await expect(page.getByText('New Stop 1')).toBeVisible({ timeout: 15_000 });
  expect(server.posts).toHaveLength(1);
  expect(server.statusChecks).toEqual([server.posts[0].operationId]);
  expect(server.plans).toEqual(['plan-1']);
});

test('lost before commit: retried with the same operation id, one plan', async ({ page }) => {
  const server = await startTrip(page, { sends: ['drop', 'ok'] });
  await buildButton(page).click();
  await expect(page.getByText('New Stop 1')).toBeVisible({ timeout: 15_000 });
  expect(server.posts.map((p) => p.operationId)).toEqual([server.posts[0].operationId, server.posts[0].operationId]);
  expect(server.plans).toHaveLength(1);
});

test('a gateway timeout is retried with the same operation id', async ({ page }) => {
  const server = await startTrip(page, { sends: ['timeout', 'ok'] });
  await buildButton(page).click();
  await expect(page.getByText('New Stop 1')).toBeVisible({ timeout: 15_000 });
  expect(new Set(server.posts.map((p) => p.operationId)).size).toBe(1);
  expect(server.plans).toHaveLength(1);
});

test('a refused rebuild keeps the previous plan on screen', async ({ page }) => {
  const server = await startTrip(page, { sends: ['refuse'], existing: 'Kept Gallery' });
  await expect(page.getByText('Kept Gallery')).toBeVisible({ timeout: 10_000 });

  const alert = page.waitForEvent('dialog');
  await page.getByText('Rebuild', { exact: true }).click();
  expect((await alert).message()).toContain('previous plan was kept');

  await expect(page.getByText('Kept Gallery')).toBeVisible();
  expect(server.plans).toEqual([]);
  expect(server.posts).toHaveLength(1);
});

test('leaving the screen mid-build does not start another build', async ({ page }) => {
  const server = await startTrip(page, { sends: ['slow'], slowMs: 2500 });
  await buildButton(page).click();
  /* Mid-build means the server has the request; the id is saved on the device before it is sent. */
  await expect.poll(() => server.posts.length).toBe(1);
  await page.goto('/search');
  await page.waitForTimeout(3000);
  await page.goto('/trip');
  await expect(page.getByText('New Stop 1')).toBeVisible({ timeout: 10_000 });
  expect(server.posts).toHaveLength(1);
  expect(server.plans).toHaveLength(1);
});

test('leaving in the instant after the tap leaves one build or none, and never two', async ({ page }) => {
  const server = await startTrip(page, { sends: ['ok', 'ok'] });
  await buildButton(page).click({ noWaitAfter: true });
  await page.goto('/search');
  await page.goto('/trip');
  const stop = page.getByText('New Stop 1');
  await expect(stop.or(buildButton(page))).toBeVisible({ timeout: 10_000 });
  if (!(await stop.isVisible())) await buildButton(page).click();
  await expect(stop).toBeVisible({ timeout: 10_000 });
  expect(server.plans).toHaveLength(1);
});

test('after a failed build the screen still offers the same build', async ({ page }) => {
  const server = await startTrip(page, { sends: ['refuse', 'ok'] });
  /* Until the refusal is in, a second tap is a double tap and is rightly ignored. */
  const refused = page.waitForEvent('dialog');
  await buildButton(page).click();
  expect((await refused).message()).toContain('previous plan was kept');
  await expect(buildButton(page)).toBeEnabled({ timeout: 10_000 });
  await buildButton(page).click();
  await expect(page.getByText('New Stop 1')).toBeVisible({ timeout: 10_000 });
  expect(server.posts).toHaveLength(2);
  expect(server.plans).toHaveLength(1);
});
