import type { Page, Route } from '@playwright/test';

import { expect, settle, test } from './fixtures';

/*
 * G22: rapid search switching in the real search screen. Responses are
 * delayed and reordered on purpose; the screen must only ever show the
 * answer to what is in the box now. The last test uses the real seeded API
 * with no interception. Synthetic venues.
 */

const BOX = 'What do you feel like doing?';

function card(id: string, title: string) {
  return {
    id,
    slug: id,
    title,
    summary: `${title} summary`,
    image_url: null,
    image_attribution: null,
    categories: [],
    duration_minutes: 60,
    is_free: true,
    price_from: null,
    price_freshness: { source: null, verified_at: null, class: 'unknown', age_seconds: null, is_stale: true, is_trusted: false, label: '' },
    weather_exposure: 'indoor',
    location: { lat: 51.5, lng: -0.12, name: title, neighbourhood: null },
    rating: null,
    experience_score: 70,
    travel: null,
    why: [],
    caveats: [],
  };
}

type Plan = { delayMs?: number; status?: number; titles?: string[] };

/** Answers each query by plan, recording what was asked, in order. */
async function scriptSearch(page: Page, plans: Record<string, Plan>, asked: string[] = []) {
  await page.route('**/api/discovery/search', async (route: Route) => {
    const q = String((route.request().postDataJSON() as { q?: string }).q ?? '');
    asked.push(q);
    const plan = plans[q] ?? { titles: [] };
    if (plan.delayMs) await new Promise((resolve) => setTimeout(resolve, plan.delayMs));
    if ((plan.status ?? 200) !== 200) {
      await route
        .fulfill({
          status: plan.status,
          contentType: 'application/json',
          headers: { 'access-control-allow-origin': '*' },
          body: JSON.stringify({ message: 'Search is temporarily unavailable.' }),
        })
        .catch(() => {});
      return;
    }
    await route
      .fulfill({
        status: 200,
        contentType: 'application/json',
        headers: { 'access-control-allow-origin': '*' },
        body: JSON.stringify({
          data: (plan.titles ?? []).map((title, index) => card(`${q}-${index}`, title)),
          interpreted: { understood_as: [], filters: {}, query: q },
          notice: null,
          recommendation_set_id: null,
        }),
      })
      .catch(() => {});
  });

  return asked;
}

test('a slow earlier answer never replaces the answer to the current search', async ({ seeded: page }) => {
  await scriptSearch(page, {
    'old museums': { delayMs: 2500, titles: ['Stale Museum'] },
    'riverside parks': { delayMs: 100, titles: ['Fresh Park'] },
  });
  await settle(page, '/search');

  await page.getByPlaceholder(BOX).fill('old museums');
  await page.getByPlaceholder(BOX).press('Enter');
  await page.getByPlaceholder(BOX).fill('riverside parks');
  await page.getByPlaceholder(BOX).press('Enter');

  await expect(page.getByText('Fresh Park', { exact: true })).toBeVisible({ timeout: 10_000 });
  /* Let the slow answer land, then check it changed nothing. */
  await page.waitForTimeout(3000);
  await expect(page.getByText('Fresh Park', { exact: true })).toBeVisible();
  await expect(page.getByText('Stale Museum', { exact: true })).toHaveCount(0);
  await expect(page.getByText(/Searching .+ for ‘riverside parks’/)).toBeVisible();
});

test('typing fast searches once for what was finally typed', async ({ seeded: page }) => {
  const asked = await scriptSearch(page, { 'tea rooms': { titles: ['Tea Room'] } });
  await settle(page, '/search');

  await page.getByPlaceholder(BOX).pressSequentially('tea rooms', { delay: 20 });
  await expect(page.getByText('Tea Room', { exact: true })).toBeVisible({ timeout: 10_000 });
  expect(asked.filter((q) => q !== 'tea rooms')).toEqual([]);
});

test('switching between example categories shows only the latest category', async ({ seeded: page }) => {
  await scriptSearch(page, {
    'Something romantic tonight': { delayMs: 1500, titles: ['Candlelit Bistro'] },
    'Good rainy-day picks': { delayMs: 50, titles: ['Covered Market Hall'] },
  });
  await settle(page, '/search');

  await page.getByRole('button', { name: 'Something romantic tonight' }).click();
  await page.getByPlaceholder(BOX).fill('');
  await page.getByRole('button', { name: 'Good rainy-day picks' }).click();

  await expect(page.getByText('Covered Market Hall', { exact: true })).toBeVisible({ timeout: 10_000 });
  await page.waitForTimeout(2000);
  await expect(page.getByText('Candlelit Bistro', { exact: true })).toHaveCount(0);
  await expect(page.getByPlaceholder(BOX)).toHaveValue('Good rainy-day picks');
});

test('clearing while an answer is on its way leaves a clean screen', async ({ seeded: page }) => {
  await scriptSearch(page, { 'late answer': { delayMs: 1500, titles: ['Late Venue'] } });
  await settle(page, '/search');

  await page.getByPlaceholder(BOX).fill('late answer');
  await page.getByPlaceholder(BOX).press('Enter');
  await page.getByRole('button', { name: 'Clear' }).click();

  await page.waitForTimeout(2200);
  await expect(page.getByText('Late Venue', { exact: true })).toHaveCount(0);
  await expect(page.getByPlaceholder(BOX)).toHaveValue('');
  await expect(page.getByText('Ask in your own words')).toBeVisible();
});

test('a failure for one search does not stick to the next one', async ({ seeded: page }) => {
  await scriptSearch(page, {
    'broken query': { status: 503 },
    'working query': { titles: ['Working Venue'] },
  });
  await settle(page, '/search');

  await page.getByPlaceholder(BOX).fill('broken query');
  await page.getByPlaceholder(BOX).press('Enter');
  await expect(page.getByText('Search did not load')).toBeVisible({ timeout: 10_000 });

  await page.getByPlaceholder(BOX).fill('working query');
  await page.getByPlaceholder(BOX).press('Enter');
  await expect(page.getByText('Working Venue', { exact: true })).toBeVisible({ timeout: 10_000 });
  await expect(page.getByText('Search did not load')).toHaveCount(0);
});

test('nonsense then a real name: the empty state goes away', async ({ seeded: page }) => {
  await scriptSearch(page, {
    qqqzzzxxx: { titles: [] },
    'Tower Gardens': { titles: ['Tower Gardens'] },
  });
  await settle(page, '/search');

  await page.getByPlaceholder(BOX).fill('qqqzzzxxx');
  await page.getByPlaceholder(BOX).press('Enter');
  await expect(page.getByText(/No matches for/)).toBeVisible({ timeout: 10_000 });

  await page.getByPlaceholder(BOX).fill('Tower Gardens');
  await page.getByPlaceholder(BOX).press('Enter');
  await expect(page.getByText('Tower Gardens', { exact: true }).first()).toBeVisible({ timeout: 10_000 });
  await expect(page.getByText(/No matches for/)).toHaveCount(0);
});

test('non-English text is sent as typed and its results render', async ({ seeded: page }) => {
  const asked = await scriptSearch(page, {
    'musée d’art': { titles: ['Musée Test'] },
    '博物館': { titles: ['博物館テスト'] },
  });
  await settle(page, '/search');

  await page.getByPlaceholder(BOX).fill('musée d’art');
  await page.getByPlaceholder(BOX).press('Enter');
  await expect(page.getByText('Musée Test', { exact: true })).toBeVisible({ timeout: 10_000 });

  await page.getByPlaceholder(BOX).fill('博物館');
  await page.getByPlaceholder(BOX).press('Enter');
  await expect(page.getByText('博物館テスト', { exact: true })).toBeVisible({ timeout: 10_000 });
  expect(asked).toContain('musée d’art');
  expect(asked).toContain('博物館');
});

test('whitespace alone does not search, and surrounding spaces are trimmed', async ({ seeded: page }) => {
  const asked = await scriptSearch(page, { gardens: { titles: ['Trimmed Gardens'] } });
  await settle(page, '/search');

  await page.getByPlaceholder(BOX).fill('     ');
  await page.getByPlaceholder(BOX).press('Enter');
  await page.waitForTimeout(800);
  expect(asked).toEqual([]);
  await expect(page.getByText('Ask in your own words')).toBeVisible();

  await page.getByPlaceholder(BOX).fill('   gardens   ');
  await page.getByPlaceholder(BOX).press('Enter');
  await expect(page.getByText('Trimmed Gardens', { exact: true })).toBeVisible({ timeout: 10_000 });
  expect(asked.every((q) => q === 'gardens')).toBe(true);
});

test('leaving and coming back starts a fresh search screen', async ({ seeded: page }) => {
  await scriptSearch(page, { 'first visit': { delayMs: 1200, titles: ['First Visit Venue'] } });
  await settle(page, '/search');

  await page.getByPlaceholder(BOX).fill('first visit');
  await page.getByPlaceholder(BOX).press('Enter');
  await page.getByRole('button', { name: 'Back' }).click();
  await page.waitForTimeout(1500);

  await settle(page, '/search');
  await expect(page.getByPlaceholder(BOX)).toHaveValue('');
  await expect(page.getByText('First Visit Venue', { exact: true })).toHaveCount(0);
});

test('real API: switching from one exact venue name to another shows only the second', async ({ seeded: page }) => {
  await settle(page, '/search');

  await page.getByPlaceholder(BOX).fill('British Museum');
  await page.getByPlaceholder(BOX).press('Enter');
  await page.getByPlaceholder(BOX).fill('Tower of London');
  await page.getByPlaceholder(BOX).press('Enter');

  await expect(page.getByText(/Searching .+ for ‘Tower of London’/)).toBeVisible({ timeout: 20_000 });
  await expect(page.getByText('Tower of London', { exact: true }).first()).toBeVisible();
  await expect(page.getByText('British Museum', { exact: true })).toHaveCount(0);
});
