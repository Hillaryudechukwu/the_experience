/// <reference types="node" />
import { execFile, spawn } from 'node:child_process';
import { resolve } from 'node:path';
import { promisify } from 'node:util';

import { expect, type APIRequestContext, type BrowserContext, type Page, type Route } from '@playwright/test';

export const API = process.env.EXPO_PUBLIC_API_URL ?? 'http://127.0.0.1:8099/api';
const DB = resolve(__dirname, 'db.php');
const run = promisify(execFile);

const CORS = {
  'access-control-allow-origin': '*',
  'access-control-allow-headers': '*',
  'access-control-allow-methods': 'GET,POST,PATCH,DELETE,OPTIONS',
  'access-control-expose-headers': 'X-Guest-Token',
};

export type Stored = {
  driver: string;
  itineraries: { id: string; version: number; is_current: boolean }[];
  operations: Record<string, { status: string; itinerary_id: string | null }[]>;
  trips_for_journey: number;
  orphans: number;
};

/** What the database holds for a trip, and for the operation ids the app used. */
export async function stored(trip: string, operations: string[] = []): Promise<Stored> {
  const { stdout } = await run('php', [DB, 'inspect', trip, ...new Set(operations)]);

  return JSON.parse(stdout) as Stored;
}

/** Keeps every build of this trip from publishing until released. */
export async function holdTrip(trip: string): Promise<() => Promise<void>> {
  const holder = spawn('php', [DB, 'hold', trip], { stdio: ['pipe', 'pipe', 'inherit'] });
  const ended = new Promise<void>((done) => holder.once('exit', () => done()));
  await new Promise<void>((held, failed) => {
    holder.stdout.once('data', () => held());
    holder.once('exit', (code) => failed(new Error(`Could not hold the trip (exit ${code})`)));
  });

  return async () => {
    holder.stdin.end();
    await ended;
  };
}

type Verdict = 'pass' | 'lose_request' | 'lose_answer';
export type Sent = { method: string; path: string; operationId: string | null };

/**
 * The connection between the app and the API. Every request that passes
 * reaches Laravel; a test may only lose it on the way there or back.
 */
export class Connection {
  /** Requests the API received. */
  readonly received: Sent[] = [];
  /** Answers the API gave, whether or not the app got them. */
  readonly answered: (Sent & { status: number })[] = [];
  rule: (request: Sent) => Verdict = () => 'pass';
  /**
   * Holds a real answer, already given by Laravel, before it reaches the app
   * (or is lost): an answer still in transit. No answer is changed.
   */
  holdAnswer: (request: Sent) => Promise<void> | undefined = () => undefined;

  async attach(target: BrowserContext | Page) {
    await target.route(`${API}/**`, (route) => this.carry(route).catch(() => {}));
  }

  offline() {
    this.rule = () => 'lose_request';
  }
  restore() {
    this.rule = () => 'pass';
  }

  builds() {
    return this.received.filter((r) => r.method === 'POST' && r.path.endsWith('/generate-itinerary'));
  }
  operationIds() {
    return [...new Set(this.builds().map((r) => r.operationId!))];
  }
  buildAnswers() {
    return this.answered.filter((r) => r.method === 'POST' && r.path.endsWith('/generate-itinerary'));
  }

  private async carry(route: Route) {
    const request = route.request();
    if (request.method() === 'OPTIONS') return route.fulfill({ status: 204, headers: CORS });

    const body = request.method() === 'POST' ? (request.postDataJSON() as { operation_id?: string } | null) : null;
    const sent: Sent = { method: request.method(), path: new URL(request.url()).pathname.replace(/^\/api/, ''), operationId: body?.operation_id ?? null };
    const verdict = this.rule(sent);
    if (verdict === 'lose_request') return route.abort('connectionreset');

    this.received.push(sent);
    const response = await route.fetch({ timeout: 60_000 });
    this.answered.push({ ...sent, status: response.status() });
    await this.holdAnswer(sent);
    if (verdict === 'lose_answer') return route.abort('connectionreset');

    return route.fulfill({ response, headers: { ...response.headers(), ...CORS } });
  }
}

export const isBuild = (r: Sent) => r.method === 'POST' && r.path.endsWith('/generate-itinerary');
export const isTripRead = (r: Sent) => r.method === 'GET' && /^\/trips\/[^/]+$/.test(r.path);

export type Traveller = { headers: Record<string, string>; journeyId: string; tripId: string; destination: { id: string; slug: string; name: string; timezone: string } };

const inDays = (days: number) => new Date(Date.now() + days * 86_400_000).toISOString().slice(0, 10);

/** A real journey and trip, for a guest or a signed-in traveller. */
export async function traveller(request: APIRequestContext, auth?: string): Promise<Traveller> {
  const found = await request.get(`${API}/destinations?q=london`);
  expect(found.ok(), `The seeded API at ${API} is not answering.`).toBe(true);
  const destination = (await found.json()).data[0];
  const headers: Record<string, string> = auth
    ? { Authorization: `Bearer ${auth}`, Accept: 'application/json' }
    : { 'X-Guest-Token': found.headers()['x-guest-token'], Accept: 'application/json' };

  const journey = await request.post(`${API}/journeys`, {
    headers,
    data: { destination: destination.slug, destination_id: destination.id, reason: 'holiday', starts_on: inDays(30), ends_on: inDays(31), adults: 2 },
  });
  expect(journey.status(), await journey.text()).toBe(201);
  const journeyId = (await journey.json()).data.id as string;
  const trip = await request.post(`${API}/trips`, { headers, data: { journey_id: journeyId } });
  expect(trip.status(), await trip.text()).toBe(201);

  return { headers, journeyId, tripId: (await trip.json()).data.id, destination };
}

/** Another device of the same traveller builds, straight against the API. */
export async function buildElsewhere(request: APIRequestContext, who: Traveller, operationId: string): Promise<string> {
  const answer = await request.post(`${API}/trips/${who.tripId}/generate-itinerary`, { headers: who.headers, data: { operation_id: operationId } });
  expect(answer.ok(), await answer.text()).toBe(true);

  return (await answer.json()).data.id;
}

/** This traveller's app, opened for the first time in this browser. */
export async function installed(target: BrowserContext | Page, who: Traveller) {
  await target.addInitScript(
    ([session, guest]) => {
      if (localStorage.getItem('experience.session')) return;
      localStorage.setItem('experience.session', session);
      if (guest) localStorage.setItem('experience.guest_token', guest);
    },
    [
      JSON.stringify({
        destinationSlug: who.destination.slug,
        destinationId: who.destination.id,
        destinationName: who.destination.name,
        destinationTimezone: who.destination.timezone,
        destinationImportId: null,
        journeyId: who.journeyId,
        tripId: who.tripId,
        coords: null,
        coordsAt: null,
        locationPrecision: 'precise',
        locationSource: 'destination',
        onboarded: true,
      }),
      who.headers['X-Guest-Token'] ?? '',
    ] as const,
  );
}

export const pendingIds = (page: Page) =>
  page.evaluate(() =>
    Object.keys(localStorage)
      .filter((key) => key.startsWith('experience.generation.v1:'))
      .flatMap((key) => (JSON.parse(localStorage.getItem(key) ?? '[]') as { operationId: string }[]).map((r) => r.operationId)),
  );

/** A promise a test opens when it chooses. */
export function deferred() {
  let open!: () => void;
  const promise = new Promise<void>((done) => (open = done));
  return { promise, open };
}

/**
 * Every plan version the trip screen renders, in order, from the first paint.
 * Read from the page ("Version N"), so it is what the traveller saw, however
 * briefly. Test-only: an init script in this browser, nothing in the app.
 */
export async function watchRenderedVersions(target: BrowserContext | Page) {
  await target.addInitScript(() => {
    const seen: string[] = [];
    (window as unknown as { __versionsSeen: string[] }).__versionsSeen = seen;
    const look = () => {
      const found = (document.body?.innerText.match(/Version \d+(?= ·)/g) ?? []).join(',');
      if (seen[seen.length - 1] !== found) seen.push(found);
    };
    new MutationObserver(look).observe(document, { subtree: true, childList: true, characterData: true });
  });
}

export const renderedVersions = (page: Page) =>
  page.evaluate(() => (window as unknown as { __versionsSeen: string[] }).__versionsSeen.filter(Boolean));
