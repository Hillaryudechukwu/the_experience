import { expect, test } from '@playwright/test';

/*
 * Guards the browser-date-shift CI job (support/date-shift.cjs). In a shifted
 * run, both the test process and the browser must be DATE_SHIFT_DAYS ahead,
 * or every other result in that run means nothing. In a normal run, the two
 * clocks must agree.
 */

const shift = (globalThis as { __dateShift?: { offset: number; realNow: () => number; browserPatched: boolean } }).__dateShift;
const days = Number(process.env.DATE_SHIFT_DAYS || 0);
const MINUTE = 60_000;

test('the browser and the test process share one clock, shifted when asked', async ({ page }) => {
  await page.goto('about:blank');
  const browserNow = await page.evaluate(() => Date.now());
  expect(Math.abs(browserNow - Date.now())).toBeLessThan(MINUTE);

  if (days) {
    expect(shift, 'DATE_SHIFT_DAYS is set but support/date-shift.cjs was not loaded').toBeDefined();
    expect(shift!.browserPatched, 'the browser clock was not shifted').toBe(true);
    expect(Math.abs(Date.now() - (shift!.realNow() + days * 86_400_000))).toBeLessThan(MINUTE);
    expect(Math.abs(browserNow - (shift!.realNow() + days * 86_400_000))).toBeLessThan(MINUTE);
  } else {
    expect(shift).toBeUndefined();
  }
});
