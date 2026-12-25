import { expect, test, type Page } from '@playwright/test';

import { gate, itinerary, pendingRecords, reconnectLater, signInTraveller, TripServer } from './tripServer';

/*
 * PR99-07/08 on the real screens: what the traveller sees after a refresh, a
 * lost answer, a second tab, or time away. The server is a stand-in.
 */

const buildButton = (page: Page) => page.getByRole('button', { name: 'Build my itinerary' });

async function open(page: Page, server: TripServer, path = '/trip', over = {}) {
  await signInTraveller(page, over);
  await server.attach(page);
  await page.goto(path);
}

/** Loses the page while a build is running, then lets the server finish it. */
async function leaveMidBuild(page: Page, server: TripServer) {
  const running = gate();
  server.beforeCommit = running.wait;
  await buildButton(page).click();
  await expect.poll(() => server.posts.length).toBe(1);
  return running;
}

test('REC02/REC03: a refresh mid-build finds the same operation and its plan, with one send', async ({ page }) => {
  const server = new TripServer();
  await open(page, server);
  const running = await leaveMidBuild(page, server);
  const [record] = await pendingRecords(page);
  expect(record.operationId).toBe(server.posts[0]);

  await page.reload();
  await expect(page.getByText(/Your plan is still being built/)).toBeVisible();
  expect(server.statusChecks).toContain(record.operationId);

  running.open();
  await expect(page.getByText('New Stop 1')).toBeVisible({ timeout: 10_000 });
  await expect(page.getByText(/still being built/)).toHaveCount(0);
  expect(server.posts).toHaveLength(1);
  expect(await pendingRecords(page)).toEqual([]);
});

test('REC12: offline, “Check again” asks and never builds', async ({ page }) => {
  const server = new TripServer();
  await open(page, server);
  const running = await leaveMidBuild(page, server);
  running.open();
  await expect(page.getByText('New Stop 1')).toBeVisible();
  /* Put back the record a lost answer would have left. */
  server.beforeCommit = null;
  server.dropAnswers = true;
  server.current = null;
  await page.reload();
  await expect(buildButton(page)).toBeVisible();
  server.offline = false;
  page.on('request', () => {});
  await page.route('**/generation-operations/**', (route) => route.abort('internetdisconnected'));
  await page.route('**/generate-itinerary', async (route, request) => {
    if (request.method() === 'POST' && server.posts.length >= 2) return route.abort('internetdisconnected');
    return route.fallback();
  });
  await buildButton(page).click();
  await expect(page.getByText(/couldn't reconnect to check your plan/)).toBeVisible({ timeout: 15_000 });
  const sent = server.posts.length;
  await page.getByRole('button', { name: 'Check again' }).click();
  await expect(page.getByText(/couldn't reconnect to check your plan/)).toBeVisible();
  expect(server.posts).toHaveLength(sent);

  await page.unroute('**/generation-operations/**');
  await page.getByRole('button', { name: 'Check again' }).click();
  await expect(page.getByText('New Stop 2')).toBeVisible({ timeout: 10_000 });
  expect(server.posts).toHaveLength(sent);
  expect(server.made).toHaveLength(2);
});

test('RECON02/03: the plan is ready but the trip will not load: kept, then shown without a build', async ({ page }) => {
  const server = new TripServer();
  await open(page, server);
  await expect(buildButton(page)).toBeVisible();
  server.dropAnswers = true;
  server.tripReads = 'drop';
  await buildButton(page).click();
  await expect(page.getByText(/Your plan has been created, but we couldn't confirm the latest version/)).toBeVisible({ timeout: 15_000 });
  expect(await pendingRecords(page)).toHaveLength(1);

  server.tripReads = 'ok';
  await page.getByRole('button', { name: 'Check again' }).click();
  await expect(page.getByText('New Stop 1')).toBeVisible({ timeout: 10_000 });
  expect(server.posts).toHaveLength(1);
  expect(await pendingRecords(page)).toEqual([]);
});

test('RECON04/13: a newer plan from elsewhere is kept, said, and can be opened', async ({ page }) => {
  const server = new TripServer();
  await open(page, server);
  const running = await leaveMidBuild(page, server);
  await page.goto('about:blank');
  running.open();
  await expect.poll(() => server.made.length).toBe(1);
  server.current = itinerary('elsewhere', 'Edited Elsewhere');

  await page.goto('/trip');
  await expect(page.getByText("Your plan was updated elsewhere. We've kept the latest version available for you.")).toBeVisible();
  await expect(page.getByText('Edited Elsewhere')).toBeVisible();
  await expect(page.getByText('New Stop 1')).toHaveCount(0);
  await page.getByRole('button', { name: 'View latest plan' }).click();
  await expect(page.getByText(/updated elsewhere/)).toHaveCount(0);
  await expect(page.getByText('Edited Elsewhere')).toBeVisible();
  expect(server.posts).toHaveLength(1);
});

test('REC16: two tabs building at once send one build', async ({ context }) => {
  const server = new TripServer();
  await signInTraveller(context);
  await server.attach(context);
  const [one, two] = [await context.newPage(), await context.newPage()];
  await one.goto('/trip');
  await two.goto('/trip');
  await expect(buildButton(one)).toBeVisible();
  await expect(buildButton(two)).toBeVisible();
  const running = gate();
  server.beforeCommit = running.wait;
  await buildButton(one).click();
  await expect.poll(() => server.posts.length).toBe(1);
  await buildButton(two).click();
  await expect(two.getByText(/Your plan is still being built/)).toBeVisible();
  running.open();
  await expect(one.getByText('New Stop 1')).toBeVisible({ timeout: 10_000 });
  await expect(two.getByText('New Stop 1')).toBeVisible({ timeout: 10_000 });
  expect(new Set(server.posts).size).toBe(1);
  expect(server.made).toHaveLength(1);
});

test('REC17: returning to the app checks at once', async ({ page }) => {
  const server = new TripServer();
  await open(page, server);
  const running = await leaveMidBuild(page, server);
  await page.reload();
  await expect(page.getByText(/still being built/)).toBeVisible();
  const asked = server.statusChecks.length;
  await page.evaluate(() => {
    Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true });
    document.dispatchEvent(new Event('visibilitychange'));
    Object.defineProperty(document, 'visibilityState', { value: 'visible', configurable: true });
    document.dispatchEvent(new Event('visibilitychange'));
  });
  await expect.poll(() => server.statusChecks.length, { timeout: 2_000 }).toBeGreaterThan(asked);
  running.open();
  await expect(page.getByText('New Stop 1')).toBeVisible({ timeout: 10_000 });
  expect(server.posts).toHaveLength(1);
});

test('REC14: with storage full the traveller decides, and nothing is sent before that', async ({ page }) => {
  const server = new TripServer();
  await page.addInitScript(() => {
    const save = Storage.prototype.setItem;
    Storage.prototype.setItem = function (key: string, value: string) {
      if (key.startsWith('experience.generation')) throw new DOMException('full', 'QuotaExceededError');
      return save.call(this, key, value);
    };
  });
  await open(page, server);
  const answers = [false, true];
  const asked: string[] = [];
  page.on('dialog', async (dialog) => {
    asked.push(dialog.message());
    await (answers.shift() ? dialog.accept() : dialog.dismiss());
  });
  await buildButton(page).click();
  await expect.poll(() => asked.length).toBe(1);
  expect(asked[0]).toContain('storage is full');
  expect(server.posts).toHaveLength(0);
  await buildButton(page).click();
  await expect(page.getByText('New Stop 1')).toBeVisible({ timeout: 10_000 });
  expect(server.posts).toHaveLength(1);
});

test('REC19: an answer lost while creating the trip does not make a second trip', async ({ page }) => {
  const server = new TripServer();
  server.hasTrip = false;
  server.dropTripCreation = 1;
  page.on('dialog', (dialog) => dialog.dismiss());
  await open(page, server, '/trip', { tripId: null });
  const failed = page.waitForEvent('dialog');
  await buildButton(page).click();
  expect((await failed).message()).toContain('Check your connection');
  await buildButton(page).click();
  await expect(page.getByText('New Stop 1')).toBeVisible({ timeout: 10_000 });
  expect(server.tripRequests.every((body) => body.reuse_existing === true)).toBe(true);
  expect(server.tripsCreated).toBe(1);
  expect(server.made).toHaveLength(1);
});

test('RECON11: onboarding stays put while the plan is not there, then opens it', async ({ page }) => {
  const server = new TripServer();
  await open(page, server, '/onboarding/ready');
  const cta = page.getByRole('button', { name: /Build|itinerary/ }).last();
  await expect(cta).toBeEnabled({ timeout: 10_000 });
  server.dropAnswers = true;
  server.tripReads = 'drop';
  await cta.click();
  await expect(page.getByText(/Your plan has been created, but we couldn't confirm the latest version/)).toBeVisible({ timeout: 15_000 });
  await expect(page).toHaveURL(/onboarding\/ready/);
  server.tripReads = 'ok';
  await page.getByRole('button', { name: 'Check again' }).click();
  await page.getByRole('button', { name: 'See my plan' }).click();
  await expect(page).toHaveURL(/\/trip/);
  await expect(page.getByText('New Stop 1')).toBeVisible();
  expect(server.posts).toHaveLength(1);
});

/* PR99-14: the confirming read is held while the trip's own refetch, on
   reconnect, brings in a newer plan. Onboarding only leaves for a plan the
   build made, so staying here is how a false success would show. */
test('ADOPT17: a newer plan arrives while the build is being confirmed: said, and not opened as this build’s plan', async ({ page }) => {
  const server = new TripServer();
  await open(page, server, '/onboarding/ready');
  const cta = page.getByRole('button', { name: /Build|itinerary/ }).last();
  await expect(cta).toBeEnabled({ timeout: 10_000 });

  const travelling = gate();
  let reads = 0;
  await page.route('**/api/trips/trip-1', async (route) => {
    if (route.request().method() !== 'GET' || server.made.length === 0 || ++reads > 1) return route.fallback();
    const answer = { data: { id: 'trip-1', title: 'London', status: 'draft', journey_id: 'journey-1', itinerary: server.current } };
    await travelling.wait();
    return route.fulfill({ json: answer, headers: { 'access-control-allow-origin': '*' } });
  });

  await cta.click();
  await expect.poll(() => reads).toBe(1);
  server.current = { ...itinerary('elsewhere', 'Edited Elsewhere'), version: 2 };
  const refetched = page.waitForResponse((answer) => answer.url().endsWith('/trips/trip-1'));
  await reconnectLater(page);
  await (await refetched).finished();
  expect(reads).toBe(2);
  travelling.open();

  await expect(page.getByText("Your plan was updated elsewhere. We've kept the latest version available for you.")).toBeVisible();
  await expect(page).toHaveURL(/onboarding\/ready/);
  expect(server.posts).toHaveLength(1);
  expect(server.statusChecks).toEqual([]);
  expect(await pendingRecords(page)).toEqual([]);
  await page.getByRole('button', { name: 'View latest plan' }).click();
  await expect(page.getByText('Edited Elsewhere')).toBeVisible();
});

test('the recovery message is announced and fits a small screen', async ({ page }) => {
  const server = new TripServer();
  await open(page, server);
  const running = await leaveMidBuild(page, server);
  await page.reload();
  const message = page.getByText(/Your plan is still being built/);
  await expect(message).toBeVisible();
  expect(await message.evaluate((node) => node.closest('[aria-live="polite"]') !== null)).toBe(true);
  const button = await page.getByRole('button', { name: 'Check again' }).boundingBox();
  const width = page.viewportSize()!.width;
  expect(button!.height).toBeGreaterThanOrEqual(44);
  expect(button!.x + button!.width).toBeLessThanOrEqual(width);
  running.open();
});

test('a refusal from something in between is not taken as the server’s answer', async ({ page }) => {
  const server = new TripServer();
  await open(page, server);
  await expect(buildButton(page)).toBeVisible();
  server.dropAnswers = false;
  let committed = false;
  await page.route('**/generate-itinerary', async (route, request) => {
    if (request.method() !== 'POST' || committed) return route.fallback();
    committed = true;
    server.posts.push(request.postDataJSON().operation_id);
    server.publish(request.postDataJSON().operation_id);
    return route.fulfill({ status: 409, contentType: 'text/html', body: '<html>Sign in to this network</html>' });
  });
  await buildButton(page).click();
  await expect(page.getByText(/couldn't reconnect to check your plan/)).toBeVisible();
  await page.getByRole('button', { name: 'Check again' }).click();
  await expect(page.getByText('New Stop 1')).toBeVisible();
  expect(server.made).toHaveLength(1);
  expect(server.posts).toHaveLength(1);
});
