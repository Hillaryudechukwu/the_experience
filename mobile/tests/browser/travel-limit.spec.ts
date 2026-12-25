import type { Page, Route } from '@playwright/test';

import type { TravelConstraintReport } from '../../src/api/types';
import { moreTime, travelLimitView, withoutTravelEcho } from '../../src/lib/travelLimit';
import { expect, settle, test } from './fixtures';

/*
 * PR99-09: the search screen says what really happened to "within 15 minutes".
 * Responses are scripted, except in the last test, which uses the seeded API.
 */

const BOX = 'What do you feel like doing?';

const applied: TravelConstraintReport = {
  max_minutes: 15, mode: 'walk', origin: 'precise', considered: 9, applied: true, estimate: true,
  eligible: 1, excluded_over_limit: 8, excluded_unknown_travel: 0,
};
const notApplied = (reason: TravelConstraintReport['reason'], over: Partial<TravelConstraintReport> = {}): TravelConstraintReport => ({
  max_minutes: 15, mode: 'walk', origin: 'precise', considered: 9, applied: false, reason, ...over,
});

const card = (title: string) => ({
  id: title, slug: title, title, summary: '', image_url: null, image_attribution: null, categories: [], duration_minutes: 60,
  is_free: true, price_from: null,
  price_freshness: { source: null, verified_at: null, class: 'unknown', age_seconds: null, is_stale: true, is_trusted: false, label: '' },
  weather_exposure: 'indoor', location: { lat: 51.5, lng: -0.12, name: title, neighbourhood: null }, rating: null,
  experience_score: 70, travel: null, why: [], caveats: [],
});

type Body = { q: string; max_travel_minutes?: number; travel_mode?: string; lat?: number; location_precision?: string };
type Answer = { report?: TravelConstraintReport | null; titles?: string[]; echo?: string[]; notice?: string; wait?: Promise<void> };

async function search(page: Page, answer: (body: Body, call: number) => Answer, query = 'tea within 15 minutes on foot') {
  const asked: Body[] = [];
  await page.route('**/api/discovery/search', async (route: Route) => {
    const body = route.request().postDataJSON() as Body;
    asked.push(body);
    const { report, titles = ['Tea Room'], echo = ['tea', 'within 15 minutes on foot'], notice = null, wait } = answer(body, asked.length);
    if (wait) await wait;
    await route
      .fulfill({
        headers: { 'access-control-allow-origin': '*' },
        json: {
          data: titles.map(card), notice, recommendation_set_id: null,
          interpreted: { understood_as: echo, filters: {}, query: body.q },
          ...(report === undefined ? {} : { travel_constraint: report }),
        },
      })
      .catch(() => {});
  });
  await settle(page, '/search');
  await ask(page, query);
  return asked;
}

async function ask(page: Page, query: string) {
  await page.getByPlaceholder(BOX).fill(query);
  await page.getByPlaceholder(BOX).press('Enter');
}

const claim = (page: Page) => page.getByText(/^Within 15 minutes/);

test('TRAVEL01: an applied limit is shown as an estimate, once', async ({ seeded: page }) => {
  await search(page, () => ({ report: applied }));
  await expect(page.getByText("Within 15 minutes' walk (estimated)")).toBeVisible();
  await expect(page.getByText('within 15 minutes on foot', { exact: true })).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Remove travel limit' })).toHaveCount(0);
});

test('TRAVEL02: without a starting point it says so, makes no claim, and does not ask for location by itself', async ({ seeded: page }) => {
  await page.addInitScript(() => {
    (window as unknown as { asked: number }).asked = 0;
    navigator.geolocation.getCurrentPosition = () => {
      (window as unknown as { asked: number }).asked++;
    };
  });
  await search(page, () => ({ report: notApplied('origin_unknown', { origin: 'none' }), notice: 'server wording' }));
  await expect(page.getByText(/your starting location is unavailable\. These results may be further away/)).toBeVisible();
  await expect(claim(page)).toHaveCount(0);
  await expect(page.getByText('server wording')).toHaveCount(0);
  expect(await page.evaluate(() => (window as unknown as { asked: number }).asked)).toBe(0);
});

test('TRAVEL03/13: routing down, then restored: results and wording both change', async ({ seeded: page }) => {
  await search(page, (_body, call) =>
    call === 1 ? { report: notApplied('routing_unavailable'), titles: ['Far Cafe'] } : { report: applied, titles: ['Near Cafe'] },
  );
  await expect(page.getByText(/Travel times are temporarily unavailable/)).toBeVisible();
  await expect(claim(page)).toHaveCount(0);
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByText('Near Cafe', { exact: true })).toBeVisible();
  await expect(page.getByText('Far Cafe', { exact: true })).toHaveCount(0);
  await expect(page.getByText(/temporarily unavailable/)).toHaveCount(0);
  await expect(claim(page)).toBeVisible();
});

test('TRAVEL04: driving is not promised; a supported way of travelling can be chosen', async ({ seeded: page }) => {
  const asked = await search(page, (body) =>
    body.travel_mode ? { report: applied } : { report: notApplied('mode_unsupported', { mode: 'drive' }) },
  );
  await expect(page.getByText(/couldn't verify travel times for this transport option/)).toBeVisible();
  await expect(claim(page)).toHaveCount(0);
  await page.getByRole('button', { name: 'Walking' }).click();
  await expect(claim(page)).toBeVisible();
  expect(asked.at(-1)?.travel_mode).toBe('walk');
});

test('TRAVEL05: an approximate starting point is described as one', async ({ seeded: page }) => {
  await search(page, () => ({ report: { ...applied, origin: 'approximate' } }));
  await expect(page.getByText(/estimated from your approximate location/)).toBeVisible();
});

test('TRAVEL06: places whose travel time is unknown are counted, not hidden', async ({ seeded: page }) => {
  await search(page, () => ({ report: { ...applied, excluded_unknown_travel: 3 } }));
  await expect(page.getByText(/3 matching places are not shown because we couldn't confirm/)).toBeVisible();
});

test('TRAVEL07/08: nothing within the limit offers ways forward that work', async ({ seeded: page }) => {
  const asked = await search(page, (body) =>
    body.max_travel_minutes === undefined
      ? { report: { ...applied, eligible: 0 }, titles: [] }
      : body.max_travel_minutes === 0
        ? { report: null, titles: ['Anywhere Cafe'], echo: ['tea'] }
        : { report: { ...applied, max_minutes: 30, eligible: 0 }, titles: [] },
  );
  await expect(page.getByText("No matching places were found within 15 minutes' walk.")).toBeVisible();
  await page.getByRole('button', { name: 'Allow 30 minutes' }).click();
  await expect(page.getByText("No matching places were found within 30 minutes' walk.")).toBeVisible();
  await page.getByRole('button', { name: 'Remove travel limit' }).click();
  await expect(page.getByText('Anywhere Cafe', { exact: true })).toBeVisible();
  await expect(page.getByText(/minutes/)).toHaveCount(0);
  expect(asked.map((body) => body.max_travel_minutes)).toEqual([undefined, 30, 0]);
});

test('TRAVEL09: a new search clears the warning and the adjusted limit', async ({ seeded: page }) => {
  const asked = await search(page, (body) =>
    body.q === 'gardens' ? { report: null, titles: ['Garden'], echo: [] } : { report: notApplied('mode_unsupported') },
  );
  await page.getByRole('button', { name: 'Public transport' }).click();
  await expect.poll(() => asked.length).toBe(2);
  await ask(page, 'gardens');
  await expect(page.getByText('Garden', { exact: true })).toBeVisible();
  await expect(page.getByText(/couldn't verify/)).toHaveCount(0);
  expect(asked.at(-1)).not.toHaveProperty('travel_mode');
});

test('TRAVEL10: a late answer for the old limit cannot replace the current one', async ({ seeded: page }) => {
  let release!: () => void;
  const late = new Promise<void>((resolve) => (release = resolve));
  /* A guest who is already known: a brand-new one sends its first request alone. */
  await page.addInitScript(() => window.localStorage.setItem('experience.guest_token', 'browser-travel-limit'));
  await search(page, (body) =>
    body.q === 'slow within 15 minutes'
      ? { report: notApplied('routing_unavailable'), titles: ['Stale Cafe'], wait: late }
      : { report: applied, titles: ['Current Cafe'] },
    'slow within 15 minutes',
  );
  await ask(page, 'tea within 15 minutes on foot');
  await expect(page.getByText('Current Cafe', { exact: true })).toBeVisible();
  const landed = page.waitForEvent('requestfinished', { predicate: (r) => r.postData()?.includes('slow within') ?? false, timeout: 5_000 }).catch(() => null);
  release();
  await landed;
  await expect(page.getByText('Stale Cafe', { exact: true })).toHaveCount(0);
  await expect(claim(page)).toBeVisible();
});

test('TRAVEL11: an older server that says nothing gets no promise made on its behalf', async ({ seeded: page }) => {
  await search(page, () => ({}));
  await expect(page.getByText('Tea Room', { exact: true })).toBeVisible();
  await expect(page.getByText(/You asked for places within 15 minutes\. We couldn't confirm/)).toBeVisible();
  await expect(page.getByText(/estimated/)).toHaveCount(0);
});

test('TRAVEL12: refusing location is explained, and removing the limit still works', async ({ seeded: page }) => {
  await page.addInitScript(() => {
    navigator.geolocation.getCurrentPosition = (_ok, fail) => fail?.({ code: 1, message: 'denied' } as GeolocationPositionError);
  });
  await search(page, (body) =>
    body.max_travel_minutes === 0 ? { report: null, titles: ['Anywhere Cafe'], echo: [] } : { report: notApplied('origin_unknown', { origin: 'none' }) },
  );
  await page.getByRole('button', { name: 'Use my location' }).click();
  await expect(page.getByText(/Location access is off for this app/)).toBeVisible();
  await page.getByRole('button', { name: 'Remove travel limit' }).click();
  await expect(page.getByText('Anywhere Cafe', { exact: true })).toBeVisible();
});

test('using my location searches again from there', async ({ seeded: page, context }) => {
  await context.grantPermissions(['geolocation']);
  await context.setGeolocation({ latitude: 51.5, longitude: -0.12 });
  const asked = await search(page, (body) =>
    body.lat === undefined ? { report: notApplied('origin_unknown', { origin: 'none' }) } : { report: applied },
  );
  await page.getByRole('button', { name: 'Use my location' }).click();
  await expect(claim(page)).toBeVisible();
  expect(asked.at(-1)?.lat).toBe(51.5);
});

test('TRAVEL14/15: announced, and every action fits a small screen at a usable size', async ({ seeded: page }) => {
  await search(page, () => ({ report: notApplied('mode_unsupported') }));
  const message = page.getByText(/couldn't verify travel times/);
  await expect(message).toBeVisible();
  expect(await message.evaluate((node) => node.closest('[aria-live="polite"]') !== null)).toBe(true);
  const width = page.viewportSize()!.width;
  for (const name of ['Walking', 'Public transport', 'Remove travel limit']) {
    const box = (await page.getByRole('button', { name }).boundingBox())!;
    expect(box.height).toBeGreaterThanOrEqual(44);
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(width);
  }
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});

test('wording rules (unit)', () => {
  expect(withoutTravelEcho(['tea', 'within 20 minutes', 'within 15 minutes on foot', 'free'])).toEqual(['tea', 'free']);
  expect([10, 15, 60, 200, 240].map(moreTime)).toEqual([15, 30, 90, 240, null]);
  expect(travelLimitView(null, ['within 15 minutes'], 3)).toEqual({ chip: null, notice: null, empty: null });
  for (const reason of ['origin_unknown', 'mode_unsupported', 'routing_unavailable'] as const) {
    const view = travelLimitView(notApplied(reason), [], 3);
    expect(view.chip).toBeNull();
    expect(view.notice?.actions).toContain('remove');
  }
});

test('real API: a limit with no location is reported, and can be removed', async ({ seeded: page }) => {
  await settle(page, '/search');
  await ask(page, 'museums within 15 minutes on foot');
  await expect(page.getByText(/your starting location is unavailable/)).toBeVisible({ timeout: 20_000 });
  await expect(claim(page)).toHaveCount(0);
  await page.getByRole('button', { name: 'Remove travel limit' }).click();
  await expect(page.getByText(/starting location is unavailable/)).toHaveCount(0);
  await expect(page.getByText(/experiences? fit/).first()).toBeVisible();
});
