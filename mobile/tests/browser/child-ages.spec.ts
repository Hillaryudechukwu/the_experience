import { request as playwrightRequest } from '@playwright/test';

import { agesForChildren, childAgesForRequest, parseChildAge } from '../../src/store/draft';
import { expect, test } from './fixtures';

const API = process.env.EXPO_PUBLIC_API_URL ?? 'http://127.0.0.1:8099/api';
const SESSION_KEY = 'experience.session';

/*
 * PR99-05 FAM09: optional child ages through the real onboarding UI, against
 * the real seeded API (the `seeded` fixture proxies it). Synthetic traveller.
 */

test.describe('child ages (unit)', () => {
  test('ages follow the number of children', () => {
    expect(agesForChildren([6, 11, 3], 2)).toEqual([6, 11]);
    expect(agesForChildren([6], 3)).toEqual([6, null, null]);
    expect(agesForChildren([6, 11], 0)).toEqual([]);
  });

  test('only whole ages 0 to 17 count, and blanks are skipped', () => {
    expect(parseChildAge(' 7 ')).toBe(7);
    expect(parseChildAge('0')).toBe(0);
    expect(parseChildAge('18')).toBeNull();
    expect(parseChildAge('-1')).toBeNull();
    expect(parseChildAge('6.5')).toBeNull();
    expect(parseChildAge('')).toBeNull();
    expect(childAgesForRequest([6, null, 9], 2)).toEqual([6]);
    expect(childAgesForRequest([6, 9], 0)).toEqual([]);
  });
});

test('FAM09: onboarding saves the ages given, one box per child, through the real API', async ({ seeded: page }) => {
  /* Start a fresh, not yet onboarded traveller (runs after the fixture's script). */
  await page.addInitScript((key) => {
    const stored = JSON.parse(window.localStorage.getItem(key) ?? '{}');
    window.localStorage.setItem(key, JSON.stringify({ ...stored, journeyId: null, tripId: null, onboarded: false }));
  }, SESSION_KEY);

  const journeyBodies: Record<string, unknown>[] = [];
  page.on('request', (request) => {
    if (request.method() === 'POST' && new URL(request.url()).pathname.endsWith('/api/journeys')) {
      journeyBodies.push(request.postDataJSON());
    }
  });

  await page.goto('/onboarding/purpose');
  await page.getByRole('button', { name: /Holiday/i }).click();
  await page.getByRole('button', { name: 'Continue' }).click();
  await page.getByRole('button', { name: /essentials without feeling/i }).click();
  await page.getByRole('button', { name: 'Continue' }).click();
  await page.getByRole('button', { name: 'History' }).click();
  await page.getByRole('button', { name: 'Continue' }).click();
  await expect(page).toHaveURL(/\/onboarding\/style/);

  /* No children: no age boxes. */
  await expect(page.getByLabel(/Age of child/)).toHaveCount(0);

  await page.getByRole('button', { name: 'More Children' }).click();
  await page.getByRole('button', { name: 'More Children' }).click();
  await expect(page.getByLabel(/Age of child/)).toHaveCount(2);
  await expect(page.getByText('Ages are optional', { exact: false })).toBeVisible();

  /* Out of range is explained, then corrected. */
  await page.getByLabel('Age of child 1 (optional)').fill('19');
  await expect(page.getByText('Use 0 to 17')).toBeVisible();
  await page.getByLabel('Age of child 1 (optional)').fill('6');
  await expect(page.getByText('Use 0 to 17')).toHaveCount(0);

  /* A child removed takes its age away; added back, it starts blank. */
  await page.getByLabel('Age of child 2 (optional)').fill('9');
  await page.getByRole('button', { name: 'Fewer Children' }).click();
  await expect(page.getByLabel(/Age of child/)).toHaveCount(1);
  await page.getByRole('button', { name: 'More Children' }).click();
  await expect(page.getByLabel('Age of child 2 (optional)')).toHaveValue('');
  await expect(page.getByLabel('Age of child 1 (optional)')).toHaveValue('6');

  await page.getByRole('button', { name: 'Show me what is worth doing' }).click();
  await expect(page).toHaveURL(/\/onboarding\/ready/, { timeout: 20_000 });

  /* What was sent: only the age given. */
  expect(journeyBodies).toHaveLength(1);
  expect(journeyBodies[0]).toMatchObject({ children: 2, child_ages: [6] });

  /* What the server kept, read back with this traveller's own token. */
  const session = await page.evaluate((key) => JSON.parse(window.localStorage.getItem(key) ?? '{}'), SESSION_KEY);
  const token = await page.evaluate(() => window.localStorage.getItem('experience.guest_token'));
  expect(session.journeyId).toBeTruthy();
  const api = await playwrightRequest.newContext();
  const saved = await api.get(`${API}/journeys/${session.journeyId}`, { headers: { 'X-Guest-Token': token ?? '' } });
  expect(saved.ok()).toBe(true);
  expect((await saved.json()).data).toMatchObject({ children: 2, child_ages: [6] });
  await api.dispose();
});
