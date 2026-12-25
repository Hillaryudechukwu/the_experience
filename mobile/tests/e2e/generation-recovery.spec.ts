/// <reference types="node" />
import { randomUUID } from 'node:crypto';

import { expect, test, type Page } from '@playwright/test';

import {
  API,
  buildElsewhere,
  Connection,
  deferred,
  holdTrip,
  installed,
  isBuild,
  isTripRead,
  pendingIds,
  renderedVersions,
  stored,
  traveller,
  watchRenderedVersions,
  type Sent,
  type Traveller,
} from './harness';
import { reconnectLater } from '../browser/tripServer';

/*
 * PR99-10: the exported app, the real Laravel API and a real database. Every
 * claim about "one plan" is read from the database, not from the screen.
 */

const buildButton = (page: Page) => page.getByRole('button', { name: 'Build my itinerary' });
/** Shown only when a plan is on screen. */
const rebuild = (page: Page) => page.getByText('Rebuild', { exact: true });

async function openTrip(page: Page, who: Traveller): Promise<Connection> {
  const connection = new Connection();
  await installed(page, who);
  await connection.attach(page);
  await page.goto('/trip');
  await expect(buildButton(page).or(rebuild(page))).toBeVisible({ timeout: 15_000 });

  return connection;
}

async function onePublishedPlan(who: Traveller, connection: Connection) {
  const ids = connection.operationIds();
  const db = await stored(who.tripId, ids);
  expect(ids).toHaveLength(1);
  expect(db.operations[ids[0]]).toEqual([{ status: 'completed', itinerary_id: db.itineraries[0].id }]);
  expect(db.itineraries).toEqual([{ id: db.itineraries[0].id, version: 1, is_current: true }]);
  expect(db.trips_for_journey).toBe(1);
  expect(db.orphans).toBe(0);

  return db.itineraries[0].id;
}

test('E2E01: answer lost after commit, then a refresh: the same operation, the same plan', async ({ page, request }) => {
  const who = await traveller(request);
  const connection = await openTrip(page, who);
  connection.rule = (r) => (isBuild(r) && connection.builds().length === 0 ? 'lose_answer' : 'lose_request');
  await buildButton(page).click();
  await expect.poll(() => connection.buildAnswers().map((r) => r.status), { timeout: 30_000 }).toEqual([201]);
  const saved = await pendingIds(page);
  expect(saved).toEqual(connection.operationIds());

  await page.reload();
  expect(await pendingIds(page)).toEqual(saved);
  connection.restore();
  await page.goto('/trip');
  await expect(rebuild(page)).toBeVisible({ timeout: 15_000 });
  await expect.poll(() => pendingIds(page)).toEqual([]);

  expect(connection.builds()).toHaveLength(1);
  await onePublishedPlan(who, connection);
});

test('E2E02: lost before the server: retried with the same id, one plan', async ({ page, request }) => {
  const who = await traveller(request);
  const connection = await openTrip(page, who);
  connection.offline();
  await buildButton(page).click();
  await expect.poll(() => pendingIds(page)).toHaveLength(1);
  const [id] = await pendingIds(page);
  await page.reload();
  expect((await stored(who.tripId, [id])).operations[id]).toEqual([]);

  connection.restore();
  await page.goto('/trip');
  await expect(page.getByText(/Your last plan was not finished/)).toBeVisible({ timeout: 15_000 });
  expect(connection.builds()).toHaveLength(0);
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(rebuild(page)).toBeVisible({ timeout: 30_000 });

  expect(connection.operationIds()).toEqual([id]);
  await onePublishedPlan(who, connection);
});

test('E2E03: a hard refresh while the real build is running', async ({ page, request }) => {
  const who = await traveller(request);
  const connection = await openTrip(page, who);
  const release = await holdTrip(who.tripId);
  try {
    await buildButton(page).click();
    await expect
      .poll(async () => (await stored(who.tripId, connection.operationIds())).operations[connection.operationIds()[0]]?.[0]?.status, { timeout: 15_000 })
      .toBe('in_progress');
    await page.reload();
    await expect(page.getByText(/Your plan is still being built/)).toBeVisible({ timeout: 15_000 });
    expect((await stored(who.tripId)).itineraries).toEqual([]);
  } finally {
    await release();
  }
  await expect(rebuild(page)).toBeVisible({ timeout: 30_000 });
  expect(connection.builds()).toHaveLength(1);
  await onePublishedPlan(who, connection);
});

test('E2E04: two tabs build at once: one operation, one plan, both show it', async ({ context, request }) => {
  const who = await traveller(request);
  const connection = new Connection();
  await installed(context, who);
  await connection.attach(context);
  const [one, two] = [await context.newPage(), await context.newPage()];
  await Promise.all([one.goto('/trip'), two.goto('/trip')]);
  await expect(buildButton(one)).toBeVisible({ timeout: 15_000 });
  await expect(buildButton(two)).toBeVisible({ timeout: 15_000 });

  const release = await holdTrip(who.tripId);
  try {
    await Promise.all([buildButton(one).click(), buildButton(two).click()]);
    await expect.poll(() => connection.builds().length, { timeout: 15_000 }).toBeGreaterThan(0);
    /* Neither offers to build again while the one build runs. */
    await expect(buildButton(one)).toHaveCount(0);
    await expect(buildButton(two)).toHaveCount(0);
    expect((await stored(who.tripId)).itineraries).toEqual([]);
  } finally {
    await release();
  }
  await expect(rebuild(one)).toBeVisible({ timeout: 30_000 });
  await expect(rebuild(two)).toBeVisible({ timeout: 30_000 });
  await onePublishedPlan(who, connection);
});

test('E2E05: another device publishes a newer plan: it is kept, and said', async ({ page, request }) => {
  const who = await traveller(request);
  const connection = await openTrip(page, who);
  connection.rule = (r) => (isBuild(r) && connection.builds().length === 0 ? 'lose_answer' : 'lose_request');
  await buildButton(page).click();
  await expect.poll(() => connection.buildAnswers().length, { timeout: 30_000 }).toBe(1);
  const newer = await buildElsewhere(request, who, `other-device-${randomUUID()}`);

  connection.restore();
  await page.goto('/trip');
  await expect(page.getByText(/Your plan was updated elsewhere/)).toBeVisible({ timeout: 15_000 });
  await expect(rebuild(page)).toBeVisible();
  await page.getByRole('button', { name: 'View latest plan' }).click();
  await expect(page.getByText(/updated elsewhere/)).toHaveCount(0);

  const [id] = connection.operationIds();
  const db = await stored(who.tripId, [id]);
  expect(connection.builds()).toHaveLength(1);
  expect(db.itineraries.map((i) => [i.version, i.is_current])).toEqual([[1, false], [2, true]]);
  expect(db.itineraries[1].id).toBe(newer);
  expect(db.operations[id][0].itinerary_id).toBe(db.itineraries[0].id);
  expect(db.orphans).toBe(0);
});

test('E2E06: finished, but the trip will not load: kept, then shown without another build', async ({ page, request }) => {
  const who = await traveller(request);
  const connection = await openTrip(page, who);
  connection.rule = (r) => (isBuild(r) ? 'lose_answer' : isTripRead(r) ? 'lose_request' : 'pass');
  await buildButton(page).click();
  await expect(page.getByText(/Your plan has been created, but we couldn't confirm the latest version/)).toBeVisible({ timeout: 30_000 });
  expect(await pendingIds(page)).toEqual(connection.operationIds());

  connection.restore();
  await page.getByRole('button', { name: 'Check again' }).click();
  await expect(rebuild(page)).toBeVisible({ timeout: 15_000 });
  expect(await pendingIds(page)).toEqual([]);
  expect(connection.builds()).toHaveLength(1);
  await onePublishedPlan(who, connection);
});

test('E2E07: signing out and in as somebody else inherits nothing; the owner still recovers', async ({ page, request }) => {
  const account = async (name: string) => {
    const login = { email: `${name}-${randomUUID()}@example.test`, password: randomUUID() };
    const made = await request.post(`${API}/auth/register`, { data: { name, ...login } });
    expect(made.ok(), await made.text()).toBe(true);
    return { login, who: await traveller(request, (await made.json()).token) };
  };
  const a = await account('traveller-a');
  const b = await account('traveller-b');

  const connection = new Connection();
  await connection.attach(page);
  page.on('dialog', (dialog) => dialog.accept());
  const signIn = async ({ login }: typeof a) => {
    await page.goto('/account/login');
    await page.getByLabel('Email').fill(login.email);
    await page.getByLabel('Password', { exact: true }).fill(login.password);
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    await expect(page).not.toHaveURL(/login/, { timeout: 15_000 });
    await expect
      .poll(() => page.evaluate(() => JSON.parse(localStorage.getItem('experience.session') ?? '{}').tripId), { timeout: 15_000 })
      .toBeTruthy();
    await page.goto('/trip');
    await expect(buildButton(page)).toBeVisible({ timeout: 15_000 });
  };

  await signIn(a);
  connection.rule = (r) => (isBuild(r) && connection.builds().length === 0 ? 'lose_answer' : 'lose_request');
  await buildButton(page).click();
  await expect.poll(() => connection.buildAnswers().length, { timeout: 30_000 }).toBe(1);
  const [idA] = connection.operationIds();

  connection.restore();
  /* Straight to the profile, so the trip screen does not settle it first. */
  await page.evaluate(() => localStorage.setItem('experience.session', JSON.stringify({ ...JSON.parse(localStorage.getItem('experience.session')!), tripId: null })));
  await page.goto('/you');
  await page.getByRole('button', { name: 'Sign out' }).click();
  await expect.poll(() => page.evaluate(() => localStorage.getItem('experience.auth_token'))).toBeNull();
  expect(await pendingIds(page)).toEqual([idA]);

  const before = connection.received.length;
  await signIn(b);
  await expect(page.getByText(/updated elsewhere|still being built|not finished|couldn't reconnect/)).toHaveCount(0);
  expect(connection.received.slice(before).filter((r) => r.path.includes(idA) || r.path.includes(a.who.tripId))).toEqual([]);
  await buildButton(page).click();
  await expect(rebuild(page)).toBeVisible({ timeout: 30_000 });
  const [, idB] = connection.operationIds();
  expect(idB).not.toBe(idA);
  expect((await stored(b.who.tripId, [idA, idB])).operations[idA]).toEqual([]);
  expect((await stored(b.who.tripId)).itineraries).toHaveLength(1);

  await page.goto('/you');
  await page.getByRole('button', { name: 'Sign out' }).click();
  await expect.poll(() => page.evaluate(() => localStorage.getItem('experience.auth_token'))).toBeNull();
  await page.goto('/account/login');
  await page.getByLabel('Email').fill(a.login.email);
  await page.getByLabel('Password', { exact: true }).fill(a.login.password);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect(page).not.toHaveURL(/login/, { timeout: 15_000 });
  await expect.poll(() => pendingIds(page), { timeout: 15_000 }).toEqual([]);
  await page.goto('/trip');
  await expect(rebuild(page)).toBeVisible({ timeout: 15_000 });
  const own = await stored(a.who.tripId, [idA]);
  expect(own.itineraries).toHaveLength(1);
  expect(own.operations[idA]).toEqual([{ status: 'completed', itinerary_id: own.itineraries[0].id }]);
});

test('E2E08: a rebuild that cannot be published leaves the original plan', async ({ page, request }) => {
  const who = await traveller(request);
  const original = await buildElsewhere(request, who, `first-${randomUUID()}`);
  const connection = await openTrip(page, who);
  await expect(rebuild(page)).toBeVisible();

  const refused = page.waitForEvent('dialog', { timeout: 30_000 });
  const release = await holdTrip(who.tripId);
  try {
    await rebuild(page).click();
    await expect
      .poll(async () => (await stored(who.tripId, connection.operationIds())).operations[connection.operationIds()[0]]?.[0]?.status, { timeout: 15_000 })
      .toBe('in_progress');
    /* The trip's details change on another device while this plan is made. */
    const edit = await request.patch(`${API}/journeys/${who.journeyId}`, { headers: who.headers, data: { adults: 4 } });
    expect(edit.ok(), await edit.text()).toBe(true);
  } finally {
    await release();
  }
  const dialog = await refused;
  expect(dialog.message()).toContain('your previous plan was kept');
  await dialog.dismiss();
  await expect(rebuild(page)).toBeVisible();

  const [id] = connection.operationIds();
  const db = await stored(who.tripId, [id]);
  expect(db.itineraries).toEqual([{ id: original, version: 1, is_current: true }]);
  expect(db.operations[id].every((o) => o.status !== 'completed')).toBe(true);
  expect(db.orphans).toBe(0);
  expect(await pendingIds(page)).toEqual([]);
});

test('a lost answer while creating the trip does not leave two trips', async ({ page, request }) => {
  const who = await traveller(request);
  const connection = new Connection();
  await installed(page, { ...who, tripId: null as unknown as string });
  await connection.attach(page);
  page.on('dialog', (dialog) => dialog.dismiss());
  await page.goto('/trip');
  await expect(buildButton(page)).toBeVisible({ timeout: 15_000 });
  connection.rule = (r) => (r.method === 'POST' && r.path === '/trips' ? 'lose_answer' : 'pass');
  const failed = page.waitForEvent('dialog');
  await buildButton(page).click();
  await failed;
  connection.restore();
  await buildButton(page).click();
  await expect(rebuild(page)).toBeVisible({ timeout: 30_000 });
  await onePublishedPlan(who, connection);
});

/*
 * PR99-12 / PR99-13: the build's own answer, intact and real, but late. Every
 * plan version the screen renders is recorded from the first paint, so a plan
 * shown for an instant and then replaced still counts.
 */

test('E2E09: a successful answer held in transit while another device publishes: the older plan is never shown', async ({ page, request }) => {
  const who = await traveller(request);
  await watchRenderedVersions(page);
  const connection = await openTrip(page, who);
  const inTransit = deferred();
  connection.holdAnswer = (r) => (isBuild(r) && connection.buildAnswers().length === 1 ? inTransit.promise : undefined);

  await buildButton(page).click();
  await expect.poll(() => connection.buildAnswers().map((r) => r.status), { timeout: 30_000 }).toEqual([201]);
  const [id] = connection.operationIds();
  const held = await stored(who.tripId, [id]);
  expect(held.itineraries.map((i) => [i.version, i.is_current])).toEqual([[1, true]]);

  const newer = await buildElsewhere(request, who, `other-device-${randomUUID()}`);
  inTransit.open();

  await expect(page.getByText(/Your plan was updated elsewhere/)).toBeVisible({ timeout: 15_000 });
  await expect(page.getByText('Version 2', { exact: false })).toBeVisible();
  expect(await renderedVersions(page)).not.toContain('Version 1');
  await page.getByRole('button', { name: 'View latest plan' }).click();
  await expect(page.getByText(/updated elsewhere/)).toHaveCount(0);
  expect(await renderedVersions(page)).toEqual(['Version 2']);

  const db = await stored(who.tripId, [id]);
  expect(connection.builds()).toHaveLength(1);
  expect(db.itineraries.map((i) => [i.version, i.is_current])).toEqual([[1, false], [2, true]]);
  expect(db.itineraries[1].id).toBe(newer);
  expect(db.operations[id]).toEqual([{ status: 'completed', itinerary_id: held.itineraries[0].id }]);
  expect(db.orphans).toBe(0);
  expect(await pendingIds(page)).toEqual([]);
});

test('E2E10: the answer is lost after another device published, and the resend replays a plan no longer current: superseded', async ({ page, request }) => {
  const who = await traveller(request);
  await watchRenderedVersions(page);
  const connection = await openTrip(page, who);
  const inTransit = deferred();
  const firstBuild = (r: Sent) => isBuild(r) && connection.builds().length === 0;
  connection.rule = (r) => (firstBuild(r) ? 'lose_answer' : r.path.includes('/generation-operations/') ? 'lose_request' : 'pass');
  connection.holdAnswer = (r) => (isBuild(r) && connection.buildAnswers().length === 1 ? inTransit.promise : undefined);

  await buildButton(page).click();
  await expect.poll(() => connection.buildAnswers().length, { timeout: 30_000 }).toBe(1);
  await buildElsewhere(request, who, `other-device-${randomUUID()}`);
  inTransit.open();

  await expect(page.getByText(/Your plan was updated elsewhere/)).toBeVisible({ timeout: 30_000 });
  expect(await renderedVersions(page)).not.toContain('Version 1');
  const [id] = connection.operationIds();
  /* The resend named the same operation and made nothing new. */
  expect(connection.builds().map((r) => r.operationId)).toEqual([id, id]);
  const db = await stored(who.tripId, [id]);
  expect(db.itineraries.map((i) => [i.version, i.is_current])).toEqual([[1, false], [2, true]]);
  expect(await pendingIds(page)).toEqual([]);
});

test('E2E11: the answer arrives but the trip cannot be read to confirm it: said, kept, then confirmed without another build', async ({ page, request }) => {
  const who = await traveller(request);
  await watchRenderedVersions(page);
  const connection = await openTrip(page, who);
  let confirming = true;
  connection.rule = (r) => (confirming && isTripRead(r) && connection.buildAnswers().length > 0 ? 'lose_request' : 'pass');

  await buildButton(page).click();
  await expect(page.getByText(/Your plan has been created, but we couldn't confirm the latest version/)).toBeVisible({ timeout: 30_000 });
  expect(await renderedVersions(page)).toEqual([]);
  expect(await pendingIds(page)).toEqual(connection.operationIds());

  confirming = false;
  await page.getByRole('button', { name: 'Check again' }).click();
  await expect(rebuild(page)).toBeVisible({ timeout: 15_000 });
  expect(await renderedVersions(page)).toEqual(['Version 1']);
  expect(await pendingIds(page)).toEqual([]);
  expect(connection.builds()).toHaveLength(1);
  await onePublishedPlan(who, connection);
});

test('E2E12: two devices whose answers arrive in reverse order both end on the newer plan', async ({ browser, request }) => {
  const who = await traveller(request);
  const [first, second] = [await browser.newContext(), await browser.newContext()];
  try {
    const [one, two] = [await first.newPage(), await second.newPage()];
    await watchRenderedVersions(one);
    await watchRenderedVersions(two);
    const [lineOne, lineTwo] = [await openTrip(one, who), await openTrip(two, who)];
    const inTransit = deferred();
    lineOne.holdAnswer = (r) => (isBuild(r) ? inTransit.promise : undefined);

    await buildButton(one).click();
    await expect.poll(() => lineOne.buildAnswers().length, { timeout: 30_000 }).toBe(1);
    await buildButton(two).click();
    await expect(two.getByText('Version 2', { exact: false })).toBeVisible({ timeout: 30_000 });
    inTransit.open();

    await expect(one.getByText(/Your plan was updated elsewhere/)).toBeVisible({ timeout: 15_000 });
    await expect(one.getByText('Version 2', { exact: false })).toBeVisible();
    expect(await renderedVersions(one)).not.toContain('Version 1');
    expect(await renderedVersions(two)).toEqual(['Version 2']);
    const ids = [...lineOne.operationIds(), ...lineTwo.operationIds()];
    expect(new Set(ids).size).toBe(2);
    const db = await stored(who.tripId, ids);
    expect(db.itineraries.map((i) => [i.version, i.is_current])).toEqual([[1, false], [2, true]]);
    expect(db.orphans).toBe(0);
  } finally {
    await first.close();
    await second.close();
  }
});

test('E2E13: an ordinary build costs one send and one trip read, and shows its plan once', async ({ page, request }) => {
  const who = await traveller(request);
  await watchRenderedVersions(page);
  const connection = await openTrip(page, who);
  const before = connection.received.length;

  await buildButton(page).click();
  await expect(rebuild(page)).toBeVisible({ timeout: 30_000 });
  await expect(page.getByText('Version 1', { exact: false })).toBeVisible();
  /* Whatever else the screen asks for afterwards, the build itself is settled. */
  await expect.poll(() => pendingIds(page)).toEqual([]);

  const after = connection.received.slice(before);
  expect(after.filter(isBuild)).toHaveLength(1);
  expect(after.filter((r) => r.path.includes('/generation-operations/'))).toEqual([]);
  expect(after.filter(isTripRead)).toHaveLength(1);
  expect(await renderedVersions(page)).toEqual(['Version 1']);
  await onePublishedPlan(who, connection);
});

/*
 * PR99-14: the confirming trip read itself is overtaken. Laravel answered it
 * with plan 1; while that answer travels, another device publishes plan 2 and
 * this app's own trip refetch, on reconnect, brings plan 2 in.
 */
test('E2E14: a newer plan reaches the app while the read that confirms its build is in transit: kept, and said to be newer', async ({ page, request }) => {
  const who = await traveller(request);
  await watchRenderedVersions(page);
  const connection = await openTrip(page, who);
  const inTransit = deferred();
  /* Trip reads answered once the build itself had been. */
  const readsAfterBuild = () => {
    const built = connection.answered.findIndex(isBuild);
    return built < 0 ? 0 : connection.answered.slice(built).filter(isTripRead).length;
  };
  connection.holdAnswer = (r) => (isTripRead(r) && readsAfterBuild() === 1 ? inTransit.promise : undefined);

  await buildButton(page).click();
  await expect.poll(readsAfterBuild, { timeout: 30_000 }).toBe(1);
  const [id] = connection.operationIds();
  const held = await stored(who.tripId, [id]);
  expect(held.itineraries.map((i) => [i.version, i.is_current])).toEqual([[1, true]]);

  const newer = await buildElsewhere(request, who, `other-device-${randomUUID()}`);
  await reconnectLater(page);
  await expect(page.getByText('Version 2', { exact: false })).toBeVisible({ timeout: 15_000 });
  expect(await pendingIds(page)).toEqual([id]);
  inTransit.open();

  await expect(page.getByText(/Your plan was updated elsewhere/)).toBeVisible({ timeout: 15_000 });
  await expect(page.getByText('Version 2', { exact: false })).toBeVisible();
  expect(await renderedVersions(page)).toEqual(['Version 2']);
  expect(await pendingIds(page)).toEqual([]);
  expect(connection.builds()).toHaveLength(1);
  expect(readsAfterBuild()).toBe(2);

  const db = await stored(who.tripId, [id]);
  expect(db.itineraries.map((i) => [i.id, i.version, i.is_current])).toEqual([[held.itineraries[0].id, 1, false], [newer, 2, true]]);
  expect(db.operations[id]).toEqual([{ status: 'completed', itinerary_id: held.itineraries[0].id }]);
  expect(db.orphans).toBe(0);
});
