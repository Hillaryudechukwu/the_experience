import { defineConfig } from '@playwright/test';
import base from './playwright.config';

/**
 * Candidate verification against a fresh export on 4174.
 * Port 4173 is left untouched. The API must be the isolated 8100 process.
 */
export default defineConfig({
  ...base,
  use: {
    ...base.use,
    baseURL: 'http://127.0.0.1:4174',
  },
  webServer: undefined,
});
