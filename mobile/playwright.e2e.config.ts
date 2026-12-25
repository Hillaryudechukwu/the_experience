import { defineConfig } from '@playwright/test';

import base from './playwright.config';

/**
 * The real app against the real API and a real database.
 *
 * The browser suite scripts most of its answers. This one never does: requests
 * reach Laravel, and the tests only decide whether an answer gets back. It
 * needs a seeded API on a throwaway database whose name starts with
 * `experience_test`, and refuses to run against anything else (db.php).
 *
 * E2E_BASE_URL: use an already-served web build instead of exporting one.
 */
const served = process.env.E2E_BASE_URL;

export default defineConfig({
  ...base,
  testDir: './tests/e2e',
  workers: 2,
  projects: base.projects?.slice(0, 1),
  use: { ...base.use, ...(served ? { baseURL: served } : {}) },
  webServer: served ? undefined : base.webServer,
});
