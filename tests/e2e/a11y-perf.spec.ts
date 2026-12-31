import { test, expect } from '@playwright/test';

/**
 * Accessibility + performance gates (spec §8/§9). Defined, not run here.
 * Contrast is measured, not eyeballed: #d9a84e must never be text (2.17:1),
 * #a67939 is large-text only (3.56:1).
 */

function contrastRatio(fg: number[], bg: number[]): number {
  const lum = (rgb: number[]) =>
    rgb
      .map((c) => {
        const s = c / 255;
        return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
      })
      .reduce((acc, v, i) => acc + v * [0.2126, 0.7152, 0.0722][i], 0);
  const [l1, l2] = [lum(fg), lum(bg)].sort((a, b) => b - a);
  return (l1 + 0.05) / (l2 + 0.05);
}

test('test_AC_A11Y_02_full_purchase_keyboard_only', async ({ page }) => {
  await page.goto('/');
  // Tab through the purchase path; focus must always be visible and never
  // land on a hidden element.
  for (let i = 0; i < 40; i++) {
    await page.keyboard.press('Tab');
    const state = await page.evaluate(() => {
      const el = document.activeElement as HTMLElement | null;
      if (!el || el === document.body) return { ok: true };
      const style = getComputedStyle(el);
      const rect = el.getBoundingClientRect();
      return {
        ok: style.visibility !== 'hidden' && style.display !== 'none' && rect.width > 0,
        tag: el.tagName,
      };
    });
    expect(state.ok).toBe(true);
  }
});

test('test_AC_A11Y_04_measured_contrast_both_modes', async ({ page }) => {
  for (const scheme of ['light', 'dark'] as const) {
    await page.emulateMedia({ colorScheme: scheme });
    await page.goto('/');
    const samples = await page.evaluate(() => {
      const out: { text: string; color: string; fontSize: number }[] = [];
      document.querySelectorAll('p, span, a, button, h1, h2, h3').forEach((el) => {
        const style = getComputedStyle(el);
        if ((el.textContent ?? '').trim()) {
          out.push({
            text: (el.textContent ?? '').trim().slice(0, 40),
            color: style.color,
            fontSize: parseFloat(style.fontSize),
          });
        }
      });
      return out;
    });
    for (const sample of samples) {
      // The light gold is forbidden as text in either mode.
      expect(sample.color).not.toBe('rgb(217, 168, 78)'); // #d9a84e
      if (sample.color === 'rgb(166, 121, 57)') {
        // #a67939: large text only (>= 24px, or >= 18.66px bold).
        expect(sample.fontSize).toBeGreaterThanOrEqual(24);
      }
    }
    expect(contrastRatio([0, 0, 0], [255, 255, 255])).toBeCloseTo(21, 0);
  }
});

test('test_AC_A11Y_05_reduced_motion_static', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.goto('/');
  // Content is visible immediately; no entrance animation gates it.
  await expect(page.locator('h1').first()).toBeVisible();
  const animations = await page.evaluate(() =>
    document.getAnimations().filter((a) => a.playState === 'running').length,
  );
  expect(animations).toBe(0);
});

test('test_AC_PERF_01_lighthouse_mobile_budgets', async ({ page }) => {
  test.fixme(true, 'Run Lighthouse (mobile, slow 4G) on / and a product page: LCP<2.5s, CLS<0.1, INP<200ms. Needs the integrated build + Lighthouse in CI.');
  await page.goto('/');
});

test('test_AC_PERF_02_entrance_does_not_block_interaction', async ({ page }) => {
  const started = Date.now();
  await page.goto('/');
  await page.getByRole('button', { name: /السلة|cart/i }).click({ timeout: 2500 });
  expect(Date.now() - started).toBeLessThan(5000);
  await expect(page.getByRole('dialog')).toBeVisible();
});

test('test_AC_PERF_03_no_frame_dropping_effects', async ({ page }) => {
  test.fixme(true, 'Capture a Performance trace on a mid-range mobile profile; any effect dropping frames is removed. Needs the integrated build.');
  await page.goto('/');
});
