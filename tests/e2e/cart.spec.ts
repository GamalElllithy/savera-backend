import { test, expect } from '@playwright/test';

/** Cart persistence/recovery + drawer accessibility. Defined, not run here. */

test('test_AC_CART_01_cart_survives_refresh', async ({ page }) => {
  await page.goto('/');
  const addButtons = page.getByRole('button', { name: /أضف|add/i });
  await addButtons.first().click();
  await addButtons.nth(1).click();
  await page.getByRole('button', { name: /السلة|cart/i }).click();
  const drawer = page.getByRole('dialog');
  const before = await drawer.innerText();
  await page.reload();
  await page.getByRole('button', { name: /السلة|cart/i }).click();
  await expect(page.getByRole('dialog')).toContainText(before.split('\n')[0]);
});

test('test_AC_CART_04_corrupt_localstorage_recovers', async ({ page }) => {
  await page.goto('/');
  await page.evaluate(() => localStorage.setItem('savera-cart', '{not-json!!'));
  const errors: string[] = [];
  page.on('pageerror', (e) => errors.push(e.message));
  await page.reload();
  await page.getByRole('button', { name: /السلة|cart/i }).click();
  await expect(page.getByRole('dialog')).toBeVisible();
  expect(errors).toEqual([]);
});

test('test_AC_A11Y_01_cart_keyboard_focus_trap', async ({ page }) => {
  await page.goto('/');
  const cartButton = page.getByRole('button', { name: /السلة|cart/i });
  await cartButton.focus();
  await page.keyboard.press('Enter');
  const drawer = page.getByRole('dialog');
  await expect(drawer).toBeVisible();
  // Tab cycles inside the drawer only.
  for (let i = 0; i < 12; i++) {
    await page.keyboard.press('Tab');
    const inside = await page.evaluate(() => {
      const dialog = document.querySelector('[role="dialog"]');
      return dialog?.contains(document.activeElement) ?? false;
    });
    expect(inside).toBe(true);
  }
  await page.keyboard.press('Escape');
  await expect(drawer).toBeHidden();
  await expect(cartButton).toBeFocused();
});

test('test_AC_A11Y_03_aria_live_announcements', async ({ page }) => {
  await page.goto('/');
  await page.getByRole('button', { name: /أضف|add/i }).first().click();
  const live = page.locator('[aria-live="polite"]');
  await expect(live.first()).not.toHaveText('');
});
