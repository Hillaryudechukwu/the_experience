/*
 * Runs the browser suite as if today were DATE_SHIFT_DAYS later, to catch a
 * fixture that only works on the day it was written. Test-only: loaded with
 * NODE_OPTIONS="--require ./tests/browser/support/date-shift.cjs" by the
 * browser-date-shift CI job. Nothing in the app reads it.
 *
 * In Playwright's runner and test workers it moves the test process's clock
 * (so fixtures and test titles that compute dates move too) and installs a Playwright clock at
 * the same instant in every new browser context. The web export and the
 * static server run unshifted. date-shift.spec.ts fails the run if either
 * clock did not move, so a Playwright upgrade cannot turn this into a run
 * that silently checks nothing.
 *
 * The real API is not shifted. Tests whose dates must agree with the
 * server's clock are tagged @server-clock and left out of shifted runs.
 */
const days = Number(process.env.DATE_SHIFT_DAYS || 0);

/* Only Playwright's runner, which lists the tests (some titles hold dates),
   and its workers, which run them; never the web export or static server.
   If an upgrade moves these entry points, a test listed under one date is
   not found under another, or the guard in date-shift.spec.ts fails: the run
   cannot pass unshifted. */
const entry = process.argv[1] || '';
const isPlaywright =
  /[\\/]playwright[\\/]lib[\\/]worker[\\/]/.test(entry) || /[\\/]\.bin[\\/]playwright$|[\\/]playwright[\\/]cli\.js$/.test(entry);

if (days && isPlaywright) {
  const Real = Date;
  const offset = days * 86_400_000;
  class Shifted extends Real {
    constructor(...args) {
      if (args.length === 0) super(Real.now() + offset);
      else super(...args);
    }
    static now() {
      return Real.now() + offset;
    }
  }
  globalThis.Date = Shifted;
  globalThis.__dateShift = { offset, realNow: () => Real.now(), browserPatched: false };

  const { chromium } = require(require.resolve('playwright-core', { paths: [process.cwd()] }));
  const browserType = Object.getPrototypeOf(chromium);
  const launch = browserType.launch;
  browserType.launch = async function (...args) {
    const browser = await launch.apply(this, args);
    const proto = Object.getPrototypeOf(browser);
    if (!proto.__dateShifted) {
      proto.__dateShifted = true;
      for (const name of ['newContext', '_newContextForReuse']) {
        const original = proto[name];
        if (typeof original !== 'function') continue;
        proto[name] = async function (...contextArgs) {
          const context = await original.apply(this, contextArgs);
          await context.clock.install({ time: new Real(Real.now() + offset) });
          globalThis.__dateShift.browserPatched = true;
          return context;
        };
      }
    }
    return browser;
  };
}
