import { expect, test, type Page } from '@playwright/test';

const SESSION_KEY = 'experience.session';
const GUEST_TOKEN_KEY = 'experience.guest_token';

const bangkok = {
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
  destination: bangkok,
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

async function boot(page: Page, session: Record<string, unknown>) {
  await page.addInitScript(
    ([sessionKey, guestKey, value]) => {
      window.localStorage.setItem(sessionKey, value);
      window.localStorage.setItem(guestKey, 'guest-commercial');
    },
    [SESSION_KEY, GUEST_TOKEN_KEY, JSON.stringify(session)] as const,
  );
}

const entitled = {
  can_use: true,
  tester: false,
  state: 'active',
  paid_until: '2027-01-09T00:00:00Z',
  auto_renew: true,
  pause_resumes_at: null,
  store: null,
};

test('R01 plan heading and summary agree after a stale generated sentence', async ({ page }) => {
  await boot(page, {
    destinationSlug: 'bangkok',
    destinationId: bangkok.id,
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
  });

  await page.route('**/api/**', async (route) => {
    const url = route.request().url();
    const cors = { 'access-control-allow-origin': '*', 'content-type': 'application/json' };

    if (url.includes('/billing/entitlement')) {
      await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: entitled }) });
      return;
    }

    if (url.includes('/journeys/')) {
      await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: journey }) });
      return;
    }

    if (url.includes('/trips/trip-bkk/review')) {
      await route.fulfill({
        status: 200,
        headers: cors,
        body: JSON.stringify({
          data: {
            checked_at: '2026-12-19T14:46:00+07:00',
            coverage: 'complete',
            issues: [],
            summary: 'No conflicts found on the latest saved plan.',
            all_clear: true,
            revision: 2,
            itinerary_id: 'itin-1',
            timing_issue_count: 0,
            repeat_issue_count: 0,
          },
        }),
      });
      return;
    }

    if (url.includes('/trips/trip-bkk')) {
      await route.fulfill({
        status: 200,
        headers: cors,
        body: JSON.stringify({
          data: {
            id: 'trip-bkk',
            title: 'Bangkok',
            status: 'planning',
            journey_id: journey.id,
            itinerary: {
              id: 'itin-1',
              version: 1,
              edit_revision: 2,
              is_current: true,
              generated_at: '2026-12-19T00:00:00Z',
              engine_version: 'test',
              objective_value: 1,
              days: [
                {
                  id: 'day-fri',
                  date: '2026-12-25',
                  summary: '4 experiences planned',
                  stop_count: 4,
                  experience_count: 4,
                  count_label: '4 stops',
                  items: [1, 2, 3, 4].map((n) => ({
                    id: `item-${n}`,
                    kind: 'experience',
                    title: `Stop ${n}`,
                    starts_at: `2026-12-25T0${n + 8}:00:00+07:00`,
                    ends_at: `2026-12-25T0${n + 9}:00:00+07:00`,
                    travel_minutes_from_previous: 0,
                    travel_mode: null,
                    locked: false,
                    score: 70,
                    reason: null,
                    experience: { id: `exp-${n}`, title: `Stop ${n}`, image_url: null, lat: 13.75, lng: 100.5 },
                  })),
                },
              ],
            },
          },
        }),
      });
      return;
    }

    await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: [] }) });
  });

  await page.goto('/trip');
  await expect(page.getByText('4 stops')).toBeVisible({ timeout: 15_000 });
  await expect(page.getByText('3 experiences planned')).toHaveCount(0);
});

test('R04 plan issues are visible without pressing review', async ({ page }) => {
  await boot(page, {
    destinationSlug: 'bangkok',
    destinationId: bangkok.id,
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
  });

  await page.route('**/api/**', async (route) => {
    const url = route.request().url();
    const cors = { 'access-control-allow-origin': '*', 'content-type': 'application/json' };

    if (url.includes('/billing/entitlement')) {
      await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: entitled }) });
      return;
    }

    if (url.includes('/journeys/')) {
      await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: journey }) });
      return;
    }

    if (url.includes('/trips/trip-bkk/review')) {
      await route.fulfill({
        status: 200,
        headers: cors,
        body: JSON.stringify({
          data: {
            checked_at: '2026-12-19T14:46:00+07:00',
            coverage: 'complete',
            issues: [
              {
                entry_id: 'temple',
                experience_id: 'temple-exp',
                title: 'Temple of the Emerald Buddha',
                date: '2026-12-25',
                reason: 'outside_hours',
                severity: 'error',
                message: 'Outside recorded opening hours',
                evidence: {},
                acknowledge_required: false,
                alternatives: [],
              },
            ],
            summary: '5 timing conflicts and 1 repeat to review',
            all_clear: false,
            revision: 1,
            itinerary_id: 'itin-1',
            timing_issue_count: 5,
            repeat_issue_count: 1,
          },
        }),
      });
      return;
    }

    if (url.includes('/trips/trip-bkk')) {
      await route.fulfill({
        status: 200,
        headers: cors,
        body: JSON.stringify({
          data: {
            id: 'trip-bkk',
            title: 'Bangkok',
            status: 'planning',
            journey_id: journey.id,
            itinerary: {
              id: 'itin-1',
              version: 1,
              edit_revision: 1,
              is_current: true,
              generated_at: '2026-12-19T00:00:00Z',
              engine_version: 'test',
              objective_value: 1,
              days: [
                {
                  id: 'day-fri',
                  date: '2026-12-25',
                  summary: '4 experiences planned',
                  stop_count: 4,
                  experience_count: 4,
                  count_label: '4 stops',
                  items: [
                    {
                      id: 'temple',
                      kind: 'experience',
                      title: 'Temple of the Emerald Buddha',
                      starts_at: '2026-12-25T17:39:00+07:00',
                      ends_at: '2026-12-25T18:39:00+07:00',
                      travel_minutes_from_previous: 0,
                      travel_mode: null,
                      locked: false,
                      score: 80,
                      reason: null,
                      experience: { id: 'temple-exp', title: 'Temple of the Emerald Buddha', image_url: null, lat: 13.75, lng: 100.49 },
                    },
                  ],
                },
              ],
            },
          },
        }),
      });
      return;
    }

    await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: [] }) });
  });

  await page.goto('/trip');
  await expect(page.getByText('5 timing conflicts and 1 repeat to review')).toBeVisible({ timeout: 15_000 });
  await expect(page.getByText('Outside recorded opening hours')).toBeVisible();
});

test('R05 search names the submitted words and city', async ({ page }) => {
  await boot(page, {
    destinationSlug: 'bangkok',
    destinationId: bangkok.id,
    destinationName: 'Bangkok',
    destinationTimezone: 'Asia/Bangkok',
    destinationImportId: null,
    journeyId: journey.id,
    tripId: null,
    coords: null,
    coordsAt: null,
    locationPrecision: 'precise',
    locationSource: 'destination',
    onboarded: true,
  });

  await page.route('**/api/discovery/search', async (route) => {
    const body = route.request().postDataJSON() as { q?: string };
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      headers: { 'access-control-allow-origin': '*' },
      body: JSON.stringify({
        data:
          body.q === 'Museum Siam'
            ? [
                {
                  id: 'museum-siam',
                  slug: 'museum-siam',
                  title: 'Museum Siam',
                  summary: 'A museum',
                  image_url: null,
                  image_attribution: null,
                  categories: [],
                  duration_minutes: 75,
                  is_free: false,
                  price_from: null,
                  price_freshness: { source: null, verified_at: null, class: 'unknown', age_seconds: null, is_stale: true, is_trusted: false, label: '' },
                  weather_exposure: 'indoor',
                  location: { lat: 13.74, lng: 100.49, name: 'Museum Siam', neighbourhood: null },
                  rating: null,
                  experience_score: 70,
                  travel: null,
                  why: [],
                  caveats: [],
                },
              ]
            : [],
        interpreted: { understood_as: [], filters: {}, query: body.q },
        notice: null,
        recommendation_set_id: null,
      }),
    });
  });

  await page.goto('/search');
  await page.getByPlaceholder('What do you feel like doing?').fill('Museum Siam');
  await expect(page.getByText("Searching Bangkok for ‘Museum Siam’")).toBeVisible({ timeout: 15_000 });
  await page.getByPlaceholder('What do you feel like doing?').fill('zzqxnonexistent987');
  await expect(page.getByText("Searching Bangkok for ‘zzqxnonexistent987’")).toBeVisible({ timeout: 15_000 });
  await expect(page.getByText(/No matches for/i)).toBeVisible();
});

test('R06 Bangkok evening greeting uses destination time', async ({ page }) => {
  await boot(page, {
    destinationSlug: 'bangkok',
    destinationId: bangkok.id,
    destinationName: 'Bangkok',
    destinationTimezone: 'Asia/Bangkok',
    destinationImportId: null,
    journeyId: journey.id,
    tripId: null,
    coords: null,
    coordsAt: null,
    locationPrecision: 'precise',
    locationSource: 'destination',
    onboarded: true,
  });

  await page.route('**/api/**', async (route) => {
    const url = route.request().url();
    const cors = { 'access-control-allow-origin': '*', 'content-type': 'application/json' };

    if (url.includes('/billing/entitlement')) {
      await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: entitled }) });
      return;
    }

    if (url.includes('/journeys/')) {
      await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: journey }) });
      return;
    }

    if (url.includes('/discovery/now')) {
      await route.fulfill({
        status: 200,
        headers: cors,
        body: JSON.stringify({
          data: [],
          primary: null,
          recommendation_set_id: 'set-1',
          candidates_considered: 0,
          notice: null,
          context: {
            local_time: '2026-12-19T14:46:00Z',
            location_precision: 'city',
            window_minutes: null,
            weather: null,
            next_anchor: null,
            journey: { id: journey.id, reason: 'holiday', familiarity: 'first_time' },
            engine_version: 'test',
          },
        }),
      });
      return;
    }

    if (url.includes('/destinations/bangkok')) {
      await route.fulfill({
        status: 200,
        headers: cors,
        body: JSON.stringify({ data: { ...bangkok, neighbourhoods: [], dont_leave_without: [], city_essentials: [] } }),
      });
      return;
    }

    await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: {} }) });
  });

  await page.goto('/');
  await expect(page.getByText('21:46')).toBeVisible({ timeout: 15_000 });
  await expect(page.getByText(/Good evening/)).toBeVisible();
  await expect(page.getByText(/Good afternoon/)).toHaveCount(0);
});

const greetingBounds: Array<{ localTime: string; clock: string; greeting: string }> = [
  { localTime: '2026-12-19T04:59:00Z', clock: '11:59', greeting: 'Good morning' },
  { localTime: '2026-12-19T05:00:00Z', clock: '12:00', greeting: 'Good afternoon' },
  { localTime: '2026-12-19T10:59:00Z', clock: '17:59', greeting: 'Good afternoon' },
  { localTime: '2026-12-19T11:00:00Z', clock: '18:00', greeting: 'Good evening' },
  { localTime: '2026-12-19T17:00:00Z', clock: '00:00', greeting: 'Good morning' },
];

for (const bound of greetingBounds) {
  test(`R06 greeting boundary ${bound.clock} is ${bound.greeting}`, async ({ page }) => {
    await boot(page, {
      destinationSlug: 'bangkok',
      destinationId: bangkok.id,
      destinationName: 'Bangkok',
      destinationTimezone: 'Asia/Bangkok',
      destinationImportId: null,
      journeyId: journey.id,
      tripId: null,
      coords: null,
      coordsAt: null,
      locationPrecision: 'precise',
      locationSource: 'destination',
      onboarded: true,
    });

    await page.route('**/api/**', async (route) => {
      const url = route.request().url();
      const cors = { 'access-control-allow-origin': '*', 'content-type': 'application/json' };

      if (url.includes('/billing/entitlement')) {
        await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: entitled }) });
        return;
      }

      if (url.includes('/journeys/')) {
        await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: journey }) });
        return;
      }

      if (url.includes('/discovery/now')) {
        await route.fulfill({
          status: 200,
          headers: cors,
          body: JSON.stringify({
            data: [],
            primary: null,
            recommendation_set_id: 'set-1',
            candidates_considered: 0,
            notice: null,
            context: {
              local_time: bound.localTime,
              location_precision: 'city',
              window_minutes: null,
              weather: null,
              next_anchor: null,
              journey: { id: journey.id, reason: 'holiday', familiarity: 'first_time' },
              engine_version: 'test',
            },
          }),
        });
        return;
      }

      if (url.includes('/destinations/bangkok')) {
        await route.fulfill({
          status: 200,
          headers: cors,
          body: JSON.stringify({ data: { ...bangkok, neighbourhoods: [], dont_leave_without: [], city_essentials: [] } }),
        });
        return;
      }

      await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: {} }) });
    });

    await page.goto('/');
    await expect(page.getByText(bound.clock)).toBeVisible({ timeout: 15_000 });
    await expect(page.getByText(new RegExp(bound.greeting))).toBeVisible();
  });
}

test('R03 map list names venues rather than bare scores', async ({ page }) => {
  await boot(page, {
    destinationSlug: 'bangkok',
    destinationId: bangkok.id,
    destinationName: 'Bangkok',
    destinationTimezone: 'Asia/Bangkok',
    destinationImportId: null,
    journeyId: journey.id,
    tripId: null,
    coords: null,
    coordsAt: null,
    locationPrecision: 'precise',
    locationSource: 'destination',
    onboarded: true,
  });

  await page.route('**/api/billing/entitlement', async (route) => {
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      headers: { 'access-control-allow-origin': '*' },
      body: JSON.stringify({ data: entitled }),
    });
  });

  await page.route('**/api/discovery/now', async (route) => {
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      headers: { 'access-control-allow-origin': '*' },
      body: JSON.stringify({
        data: [
          {
            id: 'k1',
            slug: 'k1',
            title: 'K1 Kids Free',
            summary: 'One',
            image_url: null,
            image_attribution: null,
            categories: [{ key: 'family', label: 'Family' }],
            duration_minutes: 60,
            is_free: true,
            price_from: null,
            price_freshness: { source: null, verified_at: null, class: 'unknown', age_seconds: null, is_stale: true, is_trusted: false, label: '' },
            weather_exposure: 'indoor',
            location: { lat: 13.75, lng: 100.5, name: 'K1', neighbourhood: null },
            rating: null,
            experience_score: 74,
            travel: null,
            why: [],
            caveats: [],
          },
          {
            id: 'k2',
            slug: 'k2',
            title: 'K2 Kids Paid',
            summary: 'Two',
            image_url: null,
            image_attribution: null,
            categories: [{ key: 'family', label: 'Family' }],
            duration_minutes: 60,
            is_free: false,
            price_from: null,
            price_freshness: { source: null, verified_at: null, class: 'unknown', age_seconds: null, is_stale: true, is_trusted: false, label: '' },
            weather_exposure: 'indoor',
            location: { lat: 13.75, lng: 100.5, name: 'K2', neighbourhood: null },
            rating: null,
            experience_score: 74,
            travel: null,
            why: [],
            caveats: [],
          },
          {
            id: 'x1',
            slug: 'x1',
            title: 'Unmapped Hall',
            summary: 'No pin',
            image_url: null,
            image_attribution: null,
            categories: [],
            duration_minutes: 60,
            is_free: true,
            price_from: null,
            price_freshness: { source: null, verified_at: null, class: 'unknown', age_seconds: null, is_stale: true, is_trusted: false, label: '' },
            weather_exposure: 'indoor',
            location: null,
            rating: null,
            experience_score: 61,
            travel: null,
            why: [],
            caveats: [],
          },
        ],
        primary: null,
        recommendation_set_id: 'set-map',
        candidates_considered: 3,
        notice: null,
        context: {
          local_time: '2026-12-19T14:46:00Z',
          location_precision: 'city',
          window_minutes: null,
          weather: null,
          next_anchor: null,
          journey: null,
          engine_version: 'test',
        },
      }),
    });
  });

  await page.goto('/map');
  await expect(page.getByRole('button', { name: 'K1 Kids Free, score 74, open details' })).toBeVisible({ timeout: 15_000 });
  await expect(page.getByRole('button', { name: 'K2 Kids Paid, score 74, open details' })).toBeVisible();
  await expect(page.getByText('2 on the map · 1 without a location')).toBeVisible();

  /* Later venues, including unmapped ones, stay reachable by scrolling the list. */
  const places = page.getByLabel('Places matching this map');
  await places.evaluate((node) => {
    const scroller = node instanceof HTMLElement && node.scrollHeight > node.clientHeight
      ? node
      : (node.querySelector('[data-scrollable], div') as HTMLElement | null) ?? node;
    if (scroller instanceof HTMLElement) scroller.scrollTop = scroller.scrollHeight;
  });
  await expect(page.getByRole('button', { name: 'Unmapped Hall, score 61, open details' })).toBeVisible();
  await page.getByRole('button', { name: 'Unmapped Hall, score 61, open details' }).click();
  await expect(page.getByRole('button', { name: 'Open experience' })).toBeVisible();
  await expect(page.getByText('Unmapped Hall').nth(1)).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.getByRole('button', { name: 'Open experience' })).toHaveCount(0);

  await places.evaluate((node) => {
    const scroller = node instanceof HTMLElement && node.scrollHeight > node.clientHeight
      ? node
      : (node.querySelector('[data-scrollable], div') as HTMLElement | null) ?? node;
    if (scroller instanceof HTMLElement) scroller.scrollTop = 0;
  });
  await page.getByRole('button', { name: 'K2 Kids Paid, score 74, open details' }).click();
  await expect(page.getByRole('button', { name: 'Open experience' })).toBeVisible();
  await expect(page.getByText('K2 Kids Paid').nth(1)).toBeVisible();
});

const freshness = {
  source: null,
  verified_at: null,
  class: 'unknown',
  age_seconds: null,
  is_stale: true,
  is_trusted: false,
  label: '',
};

function plannedItem(id: string, title: string, startsAt: string) {
  return {
    id,
    kind: 'experience',
    title,
    starts_at: startsAt,
    ends_at: startsAt,
    travel_minutes_from_previous: 0,
    travel_mode: null,
    locked: false,
    score: 70,
    reason: 'You added this',
    experience: { id, title, image_url: null, lat: 51.5, lng: -0.1 },
  };
}

function tripPayload(items: ReturnType<typeof plannedItem>[]) {
  return {
    id: 'trip-lon',
    title: 'London',
    status: 'planning',
    journey_id: journey.id,
    itinerary: {
      id: 'itin-lon',
      version: 1,
      edit_revision: items.length,
      is_current: true,
      generated_at: '2026-12-19T00:00:00Z',
      engine_version: 'test',
      objective_value: 1,
      days: [
        {
          id: 'day-fri',
          date: '2026-12-25',
          summary: 'Added by you',
          stop_count: items.length,
          experience_count: items.length,
          count_label: items.length === 1 ? '1 stop' : `${items.length} stops`,
          items,
        },
      ],
    },
  };
}

test('A09 lost add response shows the recovered stop on Plan', async ({ page }) => {
  /* The plan below is dated 25 December 2026 and offers a 07:00 slot, which
     the app rightly stops offering once that morning has passed. The clock is
     set to before it, so the test does not depend on the day it runs. */
  await page.clock.install({ time: new Date('2026-12-25T05:00:00Z') });
  await boot(page, {
    destinationSlug: 'london',
    destinationId: 'london-id',
    destinationName: 'London',
    destinationTimezone: 'Europe/London',
    destinationImportId: null,
    journeyId: journey.id,
    tripId: 'trip-lon',
    coords: null,
    coordsAt: null,
    locationPrecision: 'precise',
    locationSource: 'destination',
    onboarded: true,
  });

  let canalSaved = false;
  const tate = plannedItem('tate', 'Tate Modern and the Millennium Bridge', '2026-12-25T10:00:00+00:00');
  const canal = plannedItem('canal', 'Little Venice to Camden canal walk', '2026-12-25T07:00:00+00:00');

  await page.route('**/api/**', async (route) => {
    const url = route.request().url();
    const cors = { 'access-control-allow-origin': '*', 'content-type': 'application/json' };

    if (route.request().method() === 'OPTIONS') {
      await route.fulfill({ status: 204, headers: { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' } });
      return;
    }

    if (url.includes('/billing/entitlement')) {
      await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: entitled }) });
      return;
    }

    if (url.includes('/journeys/')) {
      await route.fulfill({
        status: 200,
        headers: cors,
        body: JSON.stringify({
          data: {
            ...journey,
            destination: { ...bangkok, id: 'london-id', slug: 'london', name: 'London', timezone: 'Europe/London', currency: 'GBP' },
          },
        }),
      });
      return;
    }

    if (url.includes('/experiences/canal')) {
      await route.fulfill({
        status: 200,
        headers: cors,
        body: JSON.stringify({
          data: {
            id: 'canal',
            slug: 'canal',
            title: 'Little Venice to Camden canal walk',
            descriptive: {
              summary: 'A canal walk',
              why_it_matters: 'Walk',
              best_for: null,
              what_to_wear: null,
              traveller_tip: null,
              know_before_you_go: [],
              expected_duration_minutes: 75,
              duration_range_minutes: [60, 90],
              weather_exposure: 'outdoor',
              energy_level: 'easy',
              best_time_of_day: ['morning'],
              image_url: null,
              image_attribution: null,
              categories: [],
              destination: 'London',
              neighbourhood: 'Little Venice',
            },
            dynamic: {
              price_from: { value: null, is_free: true, freshness },
              opening_hours: { known: true, schedule: null, open_now: true, closes_at: '21:00', freshness },
              rating: null,
              offers: [],
              requires_booking: false,
              booking_lead_time_hours: null,
            },
            location: { name: 'Little Venice', address: null, lat: 51.52, lng: -0.18, website: null, phone: null, directions_url: 'https://maps.example' },
            accessibility: { claims: {}, source: null, note: '' },
            signals: { uniqueness: 1, tourist_concentration: 1, value_for_money: 1, queue_risk: 1 },
            experience_score: 70,
            explanation: null,
            related: {},
            sources: [],
            data_source: 'seed',
            is_saved: false,
            is_completed: false,
          },
        }),
      });
      return;
    }

    if (url.includes('/schedule-preview')) {
      await route.fulfill({
        status: 200,
        headers: cors,
        body: JSON.stringify({
          data: {
            experience_id: 'canal',
            title: 'Little Venice to Camden canal walk',
            timezone: 'Europe/London',
            duration_minutes: 75,
            existing_visits: [],
            days: [
              {
                date: '2026-12-25',
                label: 'Friday 25 Dec',
                hours_known: true,
                open_intervals: [{ open: '07:00', close: '21:00' }],
                suggestions: [
                  {
                    starts_at: '2026-12-25T07:00:00+00:00',
                    ends_at: '2026-12-25T08:15:00+00:00',
                    label: '07:00',
                    available: true,
                    reason: null,
                    code: null,
                    acknowledge_required: false,
                    issues: [],
                  },
                ],
              },
            ],
          },
        }),
      });
      return;
    }

    if (url.includes('/trips/trip-lon/review')) {
      await route.fulfill({
        status: 200,
        headers: cors,
        body: JSON.stringify({
          data: {
            checked_at: '2026-12-19T14:46:00+00:00',
            coverage: 'complete',
            issues: [],
            summary: 'No conflicts found on the latest saved plan.',
            all_clear: true,
            revision: canalSaved ? 2 : 1,
            itinerary_id: 'itin-lon',
            timing_issue_count: 0,
            repeat_issue_count: 0,
            writes: 0,
          },
        }),
      });
      return;
    }

    if (url.includes('/trips/trip-lon/items') && route.request().method() === 'POST') {
      canalSaved = true;
      await route.abort();
      return;
    }

    if (url.includes('/trips/trip-lon')) {
      await route.fulfill({
        status: 200,
        headers: cors,
        body: JSON.stringify({ data: tripPayload(canalSaved ? [canal, tate] : [tate]) }),
      });
      return;
    }

    await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: [] }) });
  });

  await page.goto('/experience/canal');
  await page.getByRole('button', { name: 'Add to my day' }).click();
  await expect(page.getByRole('button', { name: 'Add to Friday at 07:00' })).toBeVisible({ timeout: 15_000 });
  await page.getByRole('button', { name: 'Add to Friday at 07:00' }).click();
  await expect(page).toHaveURL(/\/trip/, { timeout: 15_000 });
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page.getByText('2 stops')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Edit Little Venice to Camden canal walk' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Edit Tate Modern and the Millennium Bridge' })).toBeVisible();
});

test('S05 tab names stay complete when the viewport matches 200 percent zoom', async ({ page }) => {
  await boot(page, {
    destinationSlug: 'bangkok',
    destinationId: bangkok.id,
    destinationName: 'Bangkok',
    destinationTimezone: 'Asia/Bangkok',
    destinationImportId: null,
    journeyId: journey.id,
    tripId: null,
    coords: null,
    coordsAt: null,
    locationPrecision: 'precise',
    locationSource: 'destination',
    onboarded: true,
  });

  await page.route('**/api/**', async (route) => {
    const url = route.request().url();
    const cors = { 'access-control-allow-origin': '*', 'content-type': 'application/json' };

    if (url.includes('/billing/entitlement')) {
      await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: entitled }) });
      return;
    }

    if (url.includes('/journeys/')) {
      await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: journey }) });
      return;
    }

    if (url.includes('/discovery/now')) {
      await route.fulfill({
        status: 200,
        headers: cors,
        body: JSON.stringify({
          data: [],
          primary: null,
          recommendation_set_id: 'set-1',
          candidates_considered: 0,
          notice: null,
          context: {
            local_time: '2026-12-19T14:46:00Z',
            location_precision: 'city',
            window_minutes: null,
            weather: null,
            next_anchor: null,
            journey: { id: journey.id, reason: 'holiday', familiarity: 'first_time' },
            engine_version: 'test',
          },
        }),
      });
      return;
    }

    if (url.includes('/destinations/bangkok')) {
      await route.fulfill({
        status: 200,
        headers: cors,
        body: JSON.stringify({ data: { ...bangkok, neighbourhoods: [], dont_leave_without: [], city_essentials: [] } }),
      });
      return;
    }

    await route.fulfill({ status: 200, headers: cors, body: JSON.stringify({ data: {} }) });
  });

  await page.goto('/');
  await expect(page.getByRole('tab', { name: 'Bookings' })).toBeVisible({ timeout: 15_000 });
  await page.setViewportSize({ width: 195, height: 422 });
  await expect(page.getByRole('tab', { name: 'Home' })).toBeVisible();
  await expect(page.getByRole('tab', { name: 'Explore' })).toBeVisible();
  await expect(page.getByRole('tab', { name: 'Plan' })).toBeVisible();
  await expect(page.getByRole('tab', { name: 'Bookings' })).toBeVisible();
  await expect(page.getByRole('tab', { name: 'Profile' })).toBeVisible();
  await expect(page.getByText('Ho...')).toHaveCount(0);
  await expect(page.getByText('Exp...')).toHaveCount(0);
  await expect(page.getByText('Bo...')).toHaveCount(0);
  await expect(page.getByText('Pro...')).toHaveCount(0);
});
