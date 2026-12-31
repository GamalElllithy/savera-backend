import { defineConfig, devices } from '@playwright/test';

/**
 * SAVERA e2e (defined, NOT run in Wally's environment — no browser/PHP here).
 * Point SAVERA_BASE_URL at the integrated frontend+backend build. These
 * specs cover the frontend-side scenarios the backend cannot prove alone:
 * AC-CART-01/04, AC-A11Y-01..05, AC-PERF-01..03, plus e2e halves of
 * AC-CART-02/05, AC-OFFER-04, AC-COUP-03, AC-STOCK-01/02, AC-PAY-01/05,
 * AC-SEO-01/04, AC-API-01. Selectors use roles/labels; adjust to the final
 * frontend markup when it is wired to the API (Phase 02), keeping the
 * scenario IDs in test titles.
 */
export default defineConfig({
  testDir: '.',
  timeout: 60_000,
  use: {
    baseURL: process.env.SAVERA_BASE_URL ?? 'http://127.0.0.1:8000',
    trace: 'retain-on-failure',
  },
  projects: [
    { name: 'mobile-chromium', use: { ...devices['Pixel 7'] } },
    { name: 'desktop-chromium', use: { ...devices['Desktop Chrome'] } },
  ],
});
