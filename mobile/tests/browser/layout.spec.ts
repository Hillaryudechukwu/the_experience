import type { Page } from '@playwright/test';
import { test, expect, settle } from './fixtures';
import { ROUTES } from './routes';

/**
 * Defects that only a layout engine can see.
 *
 * Each check here corresponds to something that actually shipped in this
 * project, not to a category someone imagined. A type checker cannot catch any
 * of them, and neither can a screenshot read by a person — two of the three are
 * invisible precisely because the element is still there.
 */

/**
 * Text present in the DOM but crushed below a legible height.
 *
 * The failure is specific to a fixed-height flex container whose contents
 * outgrow it: React Native Web shrinks whichever child has no height of its
 * own rather than overflowing visibly. The element keeps its width, keeps its
 * text, and still reads correctly to a screen reader, so the only evidence is
 * the measured height.
 *
 * It has happened twice — the five tab bar labels at 0px, and a Creative
 * Commons photo credit at 2px, which was also a licensing problem.
 */
test.describe('text is not silently crushed', () => {
  for (const path of ROUTES) {
    test(path, async ({ seeded: page }) => {
      await settle(page, path);

      const crushed = await page.evaluate(() => {
        const found: { text: string; height: number; fontSize: number }[] = [];

        for (const el of document.querySelectorAll('div,span,p')) {
          if (el.children.length > 0) continue;

          const text = (el as HTMLElement).innerText?.trim();
          if (!text) continue;

          const box = el.getBoundingClientRect();
          if (box.width <= 0) continue; // unmounted or display:none

          const fontSize = parseFloat(getComputedStyle(el).fontSize) || 12;

          /* A rendered line is 1.2 to 1.6 times its font size. Anything under
             0.6 is not a tight line height, it is a collapsed box. */
          if (box.height < fontSize * 0.6) {
            found.push({ text: text.slice(0, 60), height: +box.height.toFixed(1), fontSize });
          }
        }

        return found;
      });

      expect(crushed, `crushed text on ${path}`).toEqual([]);
    });
  }
});

/**
 * One interactive control inside another.
 *
 * The browser rejects a button inside a button, but the reason it matters is
 * that a keyboard or screen-reader user cannot reach the inner one — so the
 * save control on a tappable card worked for pointers only. Making the card
 * surface incapable of being a button removed the class of bug; this makes
 * sure it stays removed.
 */
test.describe('no nested interactive controls', () => {
  for (const path of ROUTES) {
    test(path, async ({ seeded: page }) => {
      await settle(page, path);

      const nested = await page.evaluate(() =>
        [...document.querySelectorAll('button,[role="button"]')]
          .filter((el) => el.querySelector('button,[role="button"]'))
          .map((el) => ({
            outer: el.getAttribute('aria-label') || (el as HTMLElement).innerText?.trim().slice(0, 40) || '(unlabelled)',
            inner:
              el.querySelector('button,[role="button"]')?.getAttribute('aria-label') ??
              '(unlabelled)',
          })),
      );

      expect(nested, `nested controls on ${path}`).toEqual([]);
    });
  }
});

/**
 * The checks above assert an empty list, which is exactly the shape of
 * assertion that passes when it has stopped looking.
 *
 * This suite has already produced one false green: before the session fixture
 * existed, every route redirected to the welcome screen and eighteen tests
 * reported success while measuring the same page. So each detector is pointed
 * at a deliberately broken element and required to find it. If a selector
 * drifts, or React Native Web changes what it emits, these fail before the
 * real checks start passing for the wrong reason.
 */
test.describe('the detectors can fail', () => {
  /*
   * The one that would have caught the false green. Every check in this file
   * runs against whatever the router decided to show, and with no session that
   * is the welcome screen for all eighteen routes — so the suite measured one
   * page, found nothing wrong with it, and reported the app as sound.
  */
  test('the fixture reaches the app rather than onboarding', async ({ seeded: page }) => {
    const successfulApiResponses: string[] = [];
    page.on('response', (response) => {
      if (response.url().includes('/api/') && response.ok()) {
        successfulApiResponses.push(response.url());
      }
    });

    await settle(page, '/');

    expect(page.url()).not.toContain('/onboarding');

    /* The tab bar exists only inside the app, so it is the cheapest proof that
       the session took and the gate let us through. */
    await expect(page.getByRole('tab', { name: 'Home' })).toBeVisible();

    /* Real API traffic succeeded. Requiring an image was an accidental content
       assertion: a valid empty recommendation state need not render one. */
    expect(successfulApiResponses.length).toBeGreaterThan(0);
  });

  test('crushed text is detected', async ({ seeded: page }) => {
    await settle(page, '/');

    const found = await page.evaluate(() => {
      const victim = document.createElement('div');
      victim.textContent = 'crushed on purpose';
      victim.setAttribute('style', 'height:2px;width:200px;font-size:14px;overflow:hidden');
      document.body.appendChild(victim);

      const hits = [...document.querySelectorAll('div,span,p')].filter((el) => {
        if (el.children.length > 0) return false;
        const text = (el as HTMLElement).innerText?.trim();
        if (!text) return false;
        const box = el.getBoundingClientRect();
        if (box.width <= 0) return false;
        const fontSize = parseFloat(getComputedStyle(el).fontSize) || 12;

        return box.height < fontSize * 0.6;
      }).map((el) => (el as HTMLElement).innerText.trim());

      victim.remove();

      return hits;
    });

    expect(found).toContain('crushed on purpose');
  });

  test('nested controls are detected', async ({ seeded: page }) => {
    await settle(page, '/');

    const found = await page.evaluate(() => {
      const outer = document.createElement('button');
      outer.setAttribute('aria-label', 'outer on purpose');
      const inner = document.createElement('button');
      inner.setAttribute('aria-label', 'inner on purpose');
      outer.appendChild(inner);
      document.body.appendChild(outer);

      const hits = [...document.querySelectorAll('button,[role="button"]')]
        .filter((el) => el.querySelector('button,[role="button"]'))
        .map((el) => el.getAttribute('aria-label') ?? '(unlabelled)');

      outer.remove();

      return hits;
    });

    expect(found).toContain('outer on purpose');
  });
});

/**
 * Back controls on a screen with nothing behind it.
 *
 * Every back control called router.back() unconditionally, which does nothing
 * when the screen is the first entry in the stack — React Navigation warns
 * "the action GO_BACK was not handled by any navigator" and the button
 * silently fails.
 *
 * Opening a route directly is exactly that situation, and it stopped being
 * hypothetical when the app began claiming /experience/... as an Android App
 * Link: a traveller following a shared link arrives with no history, and the
 * only control in the corner does not work.
 */
/**
 * react-native-web's Alert.alert is a no-op. Delete used to put the erase +
 * redirect inside a button onPress on that alert, so web never left the page.
 */
test('delete account confirms and leaves the screen on web', async ({ seeded: page }) => {
  page.on('dialog', async (dialog) => {
    await dialog.accept();
  });

  await settle(page, '/account/delete');
  await page.getByRole('button', { name: 'Delete my account' }).click();

  await page.waitForURL((url) => url.pathname.startsWith('/onboarding'), { timeout: 20_000 });
  expect(new URL(page.url()).pathname.startsWith('/onboarding')).toBe(true);
});

/**
 * Ask is a floating action. Reserving a column for it on every row made Home,
 * Plan, Bookings and the map sit in a narrow left strip with a dead margin on
 * the right — the 1.0.3 layout regression. Page gutters stay equal, and the
 * last cards can still scroll clear of the button.
 */
test.describe('tab screens keep equal side gutters', () => {
  for (const path of ['/', '/trip', '/bookings']) {
    test(path, async ({ seeded: page }) => {
      await settle(page, path);

      /* Only page gutters, and measured from the viewport edges rather than
         from padding alone, so a clearance put back as a margin or a narrower
         width is caught too. Rows inside a gutter may be asymmetric. */
      const imbalance = await page.evaluate(() => {
        const width = window.innerWidth;
        const gutters = [...document.querySelectorAll('[data-testid="page-gutter"]')]
          .map((el) => {
            const style = getComputedStyle(el);
            const box = el.getBoundingClientRect();
            return {
              left: Math.round(box.left + (parseFloat(style.paddingLeft) || 0)),
              right: Math.round(width - box.right + (parseFloat(style.paddingRight) || 0)),
              width: box.width,
              text: (el as HTMLElement).innerText?.trim().slice(0, 40) ?? '',
            };
          })
          .filter((row) => row.width > 0 && row.text.length > 0);

        if (gutters.length === 0) return ['no page gutters'];

        return gutters
          .filter((row) => Math.abs(row.left - row.right) > 1)
          .map((row) => `${row.text}: left ${row.left} right ${row.right}`);
      });

      expect(imbalance, `uneven gutters on ${path}`).toEqual([]);
    });
  }

  test('the map canvas uses the full screen width', async ({ seeded: page }) => {
    await settle(page, '/map');

    /* The canvas itself, not a fallback: while pins load, or with nothing to
       plot, there is no canvas and this must fail rather than measure the page. */
    const canvas = page.locator('iframe').first();
    await canvas.waitFor({ state: 'visible', timeout: 15_000 });
    const box = await canvas.boundingBox();
    expect(box, 'map canvas has no box').not.toBeNull();
    const gap = Math.round(page.viewportSize()!.width - (box!.x + box!.width));

    expect(gap, 'map leaves a dead strip on the trailing edge').toBeLessThan(8);
  });
});

/**
 * Ask must not sit on another control.
 *
 * The gutters no longer reserve a column for it. On a scrolling tab it stays
 * hidden at the top of the page, where it would sit on the Home chips, and
 * comes out once the traveller scrolls; the map has no page scroll and keeps
 * it, so there it must not cover anything.
 *
 * Map rows stay mounted while the list clips overflow, so a later venue can
 * keep a layout box under Ask without being visible or tappable. Measure the
 * clipped box, which is the part a tap can actually reach.
 */
async function controlsUnderAsk(page: Page) {
  return page.evaluate(() => {
    const visibleBox = (el: Element) => {
      const raw = el.getBoundingClientRect();
      let left = raw.left;
      let right = raw.right;
      let top = raw.top;
      let bottom = raw.bottom;

      for (let node = el.parentElement; node; node = node.parentElement) {
        const style = getComputedStyle(node);
        const clipsX = /(auto|scroll|hidden|clip)/.test(style.overflowX);
        const clipsY = /(auto|scroll|hidden|clip)/.test(style.overflowY);
        if (!clipsX && !clipsY) continue;

        const clip = node.getBoundingClientRect();
        if (clipsX) {
          left = Math.max(left, clip.left);
          right = Math.min(right, clip.right);
        }
        if (clipsY) {
          top = Math.max(top, clip.top);
          bottom = Math.min(bottom, clip.bottom);
        }
        if (right - left <= 0 || bottom - top <= 0) return null;
      }

      return { left, right, top, bottom };
    };

    const ask = [...document.querySelectorAll('[role="button"]')].find((el) =>
      (el.getAttribute('aria-label') ?? '').includes('Guide'),
    );
    if (!ask) return ['Ask is missing'];

    const askBox = ask.getBoundingClientRect();
    if (askBox.width <= 0 || askBox.height <= 0) return ['Ask is not visible'];

    return [...document.querySelectorAll('button,[role="button"],[role="tab"],a[href]')]
      .filter((el) => el !== ask && !ask.contains(el) && !el.contains(ask))
      .filter((el) => {
        const box = visibleBox(el);
        if (!box) return false;
        return !(
          askBox.right <= box.left ||
          askBox.left >= box.right ||
          askBox.bottom <= box.top ||
          askBox.top >= box.bottom
        );
      })
      .map((el) => el.getAttribute('aria-label') || (el as HTMLElement).innerText?.trim().slice(0, 40) || '(unlabelled)');
  });
}

/** Whether a tap at the middle of Ask lands on Ask, rather than on what is under it. */
async function askTakesTaps(page: Page) {
  return page.evaluate(() => {
    const ask = [...document.querySelectorAll('[role="button"]')].find((el) =>
      (el.getAttribute('aria-label') ?? '').includes('Guide'),
    );
    if (!ask) return false;
    const box = ask.getBoundingClientRect();
    const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
    return !!hit && ask.contains(hit) && parseFloat(getComputedStyle(ask.parentElement ?? ask).opacity) > 0.5;
  });
}

test.describe('Ask does not cover another control', () => {
  test('/map', async ({ seeded: page }) => {
    await settle(page, '/map');
    expect(await controlsUnderAsk(page), 'Ask covers a control on /map').toEqual([]);
  });

  /* Home is always tall enough to scroll, so Ask must be out at its top. */
  test('/ hides Ask at the top and shows it after a scroll', async ({ seeded: page }) => {
    await settle(page, '/');
    await expect.poll(() => askTakesTaps(page), { message: 'Ask is out at the top of Home' }).toBe(false);

    /* Down, then back up a little: the reverse is what brings Ask out. */
    await page.mouse.move(page.viewportSize()!.width / 2, page.viewportSize()!.height / 2);
    await page.mouse.wheel(0, 600);
    await page.waitForTimeout(300);
    await page.mouse.wheel(0, -200);
    await expect.poll(() => askTakesTaps(page), { message: 'Ask never comes out on Home' }).toBe(true);
  });

  /* Plan and Bookings may be too short to scroll, and then Ask stays out —
     so there it must not cover anything. Either way it has to be reachable. */
  for (const path of ['/trip', '/bookings']) {
    test(path, async ({ seeded: page }) => {
      await settle(page, path);
      await page.waitForTimeout(400);

      if (await askTakesTaps(page)) {
        expect(await controlsUnderAsk(page), `Ask covers a control on ${path}`).toEqual([]);
        return;
      }

      await page.mouse.move(page.viewportSize()!.width / 2, page.viewportSize()!.height / 2);
      await page.mouse.wheel(0, 600);
      await page.waitForTimeout(300);
      await page.mouse.wheel(0, -200);
      await expect.poll(() => askTakesTaps(page), { message: `Ask never comes out on ${path}` }).toBe(true);
    });
  }

  /* Phone projects never open the tablet column, where the first Home card
     reached under Ask. */
  test('/ at tablet width keeps Ask out at the top', async ({ seeded: page }) => {
    await page.setViewportSize({ width: 768, height: 1024 });
    await settle(page, '/');
    await expect.poll(() => askTakesTaps(page), { message: 'Ask is out at the top of Home at 768x1024' }).toBe(false);
  });
});

test.describe('back works on a directly opened screen', () => {
  const ENTRY_POINTS = [
    { path: '/search', label: 'Back' },
    { path: '/essentials', label: 'Back' },
    { path: '/passport', label: 'Back' },
    { path: '/anchors', label: 'Back' },
    { path: '/guide', label: 'Close' },
    { path: '/account/delete', label: 'Keep my account' },
  ];

  for (const { path, label } of ENTRY_POINTS) {
    test(path, async ({ seeded: page }) => {
      const warnings: string[] = [];
      page.on('console', (message) => {
        if (/GO_BACK was not handled/i.test(message.text())) warnings.push(message.text());
      });

      await settle(page, path);

      await page.getByRole('button', { name: label }).first().click();
      await page.waitForTimeout(900);

      /* It must actually leave, and it must not complain on the way. */
      expect(new URL(page.url()).pathname, `${path} did not navigate`).not.toBe(path);
      expect(warnings, `${path} warned about an unhandled GO_BACK`).toEqual([]);
    });
  }
});
