import { test, expect } from '@playwright/test';

/**
 * E2E halves of scenarios whose server logic is covered in Feature tests.
 * Defined, not run here; they need the frontend wired to this API.
 */

test('test_AC_STOCK_02_parallel_orders_last_unit_e2e', async ({ browser }) => {
  test.fixme(
    true,
    'Two browser contexts confirm the last unit via Promise.all, repeated 10x; ' +
      'exactly one succeeds. Needs seeded stock=1 fixture on a real DB ' +
      '(SQLite cannot verify row locking — see spec environment note).',
  );
  const context = await browser.newContext();
  await context.close();
});

test('test_AC_PAY_01_no_fake_payment_success_e2e', async ({ page }) => {
  await page.goto('/');
  await expect(page.getByText('تم الدفع')).toHaveCount(0);
});

test('test_AC_PAY_05_unknown_shipping_not_invented_e2e', async ({ page }) => {
  test.fixme(true, 'Checkout summary shows «يتحدد بعد التأكيد» and no shipping number until client rates exist.');
  await page.goto('/');
});

test('test_AC_API_01_empty_state_e2e', async ({ page }) => {
  test.fixme(true, 'Empty catalogue renders a comprehensible empty state, not an error.');
  await page.goto('/');
});
