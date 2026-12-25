import type { BrowserContext, Page, Route } from '@playwright/test';

/*
 * A small stand-in for the trip API, shared by every tab of one browser
 * context. It keeps one plan per operation id, as the real one does; that
 * guarantee itself is proven against the real API in tests/e2e.
 */

export const OPERATIONS_PREFIX = 'experience.generation.v1:';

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
  revision: 'rev-1',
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

export function itinerary(id: string, title: string) {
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
          },
        ],
      },
    ],
  };
}

type Plan = ReturnType<typeof itinerary>;

export class TripServer {
  posts: string[] = [];
  statusChecks: string[] = [];
  tripsCreated = 0;
  tripRequests: Record<string, unknown>[] = [];
  made: string[] = [];
  current: Plan | null = null;
  hasTrip = true;
  operations = new Map<string, { status: string; plan: string | null }>();
  offline = false;
  /** Runs before a build is committed; hold it to keep a build running. */
  beforeCommit: (() => Promise<void>) | null = null;
  dropAnswers = false;
  tripReads: 'ok' | 'drop' = 'ok';
  dropTripCreation = 0;

  publish(id: string): Plan {
    const plan = itinerary(`plan-${this.made.length + 1}`, `New Stop ${this.made.length + 1}`);
    this.made.push(plan.id);
    this.operations.set(id, { status: 'completed', plan: plan.id });
    this.current = plan;
    return plan;
  }

  async attach(target: Page | BrowserContext) {
    await target.route('**/api/**', (route) => this.answer(route).catch(() => {}));
  }

  private async answer(route: Route) {
    const request = route.request();
    const path = new URL(request.url()).pathname.replace(/^\/api/, '');
    const method = request.method();
    const headers = { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' };
    const json = (body: unknown, status = 200) => route.fulfill({ status, json: body, headers });

    if (method === 'OPTIONS') return route.fulfill({ status: 204, headers });
    if (this.offline) return route.abort('internetdisconnected');
    if (path === '/journeys/journey-1') return json({ data: journey });
    if (path === '/billing/entitlement' || path === '/entitlement') return json({ data: { can_use: true, state: 'active' } });

    if (method === 'POST' && path === '/trips') {
      this.tripRequests.push(request.postDataJSON());
      if (!this.hasTrip) this.tripsCreated++;
      this.hasTrip = true;
      if (this.dropTripCreation-- > 0) return route.abort('connectionreset');
      return json({ data: { id: 'trip-1', title: 'London', status: 'draft', journey_id: 'journey-1', itinerary: null } }, 201);
    }

    if (method === 'GET' && path === '/trips/trip-1') {
      if (this.tripReads === 'drop') return route.abort('connectionreset');
      return json({ data: { id: 'trip-1', title: 'London', status: 'draft', journey_id: 'journey-1', itinerary: this.current } });
    }

    const status = path.match(/^\/trips\/trip-1\/generation-operations\/(.+)$/);
    if (status) {
      const id = decodeURIComponent(status[1]);
      this.statusChecks.push(id);
      const known = this.operations.get(id);
      return json({ data: { operation_id: id, status: known?.status ?? 'unknown', itinerary_id: known?.plan ?? null } });
    }

    if (method === 'POST' && path === '/trips/trip-1/generate-itinerary') {
      const id = String(request.postDataJSON().operation_id ?? '');
      this.posts.push(id);
      if (this.operations.get(id)?.status === 'completed') return json({ data: this.current, meta: { replayed: true } });
      this.operations.set(id, { status: 'in_progress', plan: null });
      if (this.beforeCommit) await this.beforeCommit();
      const plan = this.publish(id);
      if (this.dropAnswers) return route.abort('connectionreset');
      return json({ data: plan, meta: { replayed: false } }, 201);
    }

    return json({ message: `Unexpected request: ${path}` }, 404);
  }
}

/** A traveller with a journey, already past onboarding. */
export async function signInTraveller(target: Page | BrowserContext, over: Record<string, unknown> = {}) {
  await target.addInitScript(
    ([over]) => {
      if (window.localStorage.getItem('experience.session')) return;
      window.localStorage.setItem(
        'experience.session',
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
          ...over,
        }),
      );
      window.localStorage.setItem('experience.guest_token', 'browser-generation-recovery');
    },
    [over] as const,
  );
}

export const pendingRecords = (page: Page) =>
  page.evaluate(
    (prefix) =>
      Object.keys(localStorage)
        .filter((key) => key.startsWith(prefix))
        .flatMap((key) => JSON.parse(localStorage.getItem(key) ?? '[]') as { operationId: string; state: string }[]),
    OPERATIONS_PREFIX,
  );

export function gate() {
  let open!: () => void;
  const opened = new Promise<void>((resolve) => (open = resolve));
  return { open, wait: () => opened };
}

/**
 * The device loses its connection and gets it back a minute later. The app
 * then reads again whatever it holds that is older than 30 seconds, as it
 * would by itself. Requests already on their way are not affected.
 */
export async function reconnectLater(page: Page) {
  const now = await page.evaluate(() => Date.now());
  await page.clock.setSystemTime(now + 60_000);
  await page.evaluate(() => {
    window.dispatchEvent(new Event('offline'));
    window.dispatchEvent(new Event('online'));
  });
}
