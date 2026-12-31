import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';
import { mockCustomer } from './customer-api';

async function checkPage(page: Page) {
  const overflow = await page.evaluate(
    () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
  );
  expect(overflow, 'horizontal scroll').toBeLessThanOrEqual(0);
  const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
  const serious = results.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical');
  expect(serious.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

const PAGES: Array<[string, RegExp]> = [
  ['/', /.+/],
  ['/categories', /.+/],
  ['/stores', /.+/],
  ['/stores/1', /.+/],
  ['/stores/1/products/1', /.+/],
  ['/search?q=sh', /.+/],
  ['/offers', /.+/],
  ['/restaurant-offers', /.+/],
  ['/stores/1/packages/11', /.+/],
  ['/favorites', /.+/],
  ['/cart', /.+/],
  ['/checkout/1', /.+/],
  ['/orders', /.+/],
  ['/orders/25', /DEMO-0025/],
  ['/orders/1', /DEMO-0001/],
  ['/account', /.+/],
  ['/account/profile', /.+/],
  ['/account/addresses', /.+/],
  ['/account/settings', /.+/],
  ['/wallet', /.+/],
  ['/plus', /.+/],
  ['/notifications', /.+/],
  ['/contact', /963944111222/],
  ['/plus/request', /.+/],
  ['/delete-account', /.+/],
];

for (const language of ['ar', 'en'] as const) {
  test.describe(`signed-in pages (${language})`, () => {
    for (const [path, text] of PAGES) {
      test(`${path} renders without overflow or serious axe issues`, async ({ page }) => {
        const { unexpected } = await mockCustomer(page);
        await page.addInitScript((l) => localStorage.setItem('waffrli.language', l), language);
        await page.goto(path);
        const main = page.getByRole('main');
        await expect(main.getByRole('heading', { level: 1 }).first()).toBeVisible();
        await expect(main).toContainText(text);
        await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
        await expect(main.getByText(/under construction|قيد الإنشاء/i)).toHaveCount(0);
        await checkPage(page);
        expect(unexpected, 'unmocked backend calls').toEqual([]);
      });
    }
  });
}

test('checkout sends one Idempotency-Key with the CSRF header and opens the order', async ({ page }) => {
  const { writes, unexpected } = await mockCustomer(page);
  await page.addInitScript(() => localStorage.setItem('waffrli.language', 'en'));
  await page.goto('/checkout/1');
  await page.getByRole('button', { name: /^Place order/ }).click();
  await expect(page).toHaveURL(/\/order-placed\/\d+$/);
  expect(writes).toHaveLength(1);
  expect(writes[0]?.headers['idempotency-key']).toMatch(/^[0-9a-f-]{36}$/);
  expect(writes[0]?.headers['x-csrf-token']).toBe('e2e');
  expect(writes[0]?.body).toEqual({ address_id: 1, use_free_delivery: true, expected_total: '585.00' });
  expect(unexpected).toEqual([]);
});

for (const language of ['ar', 'en'] as const) {
  test(`self-pickup checkout and order page are accessible (${language})`, async ({ page }) => {
    const { writes, unexpected } = await mockCustomer(page, { pickup: true });
    await page.addInitScript((l) => localStorage.setItem('waffrli.language', l), language);
    await page.goto('/checkout/1');
    await page
      .getByRole('radio', { name: language === 'ar' ? 'استلام من المطعم' : 'Pick up from the restaurant' })
      .check();
    await checkPage(page);
    if (process.env.SHOTS) await page.screenshot({ path: `${process.env.SHOTS}/co-${language}.png`, fullPage: true });
    await page.getByRole('button', { name: language === 'ar' ? /أرسل|تأكيد|اطلب/ : /^Place order/ }).click();
    await expect(page).toHaveURL(/\/order-placed\/\d+$/);
    expect(writes[0]?.body).toEqual({
      fulfillment_method: 'pickup',
      pickup_branch_id: 1,
      expected_total: '600.00',
    });
    await page.goto('/orders/90');
    await expect(page.getByTestId('pickup-code')).toHaveText('482913');
    await checkPage(page);
    if (process.env.SHOTS) await page.screenshot({ path: `${process.env.SHOTS}/od-${language}.png`, fullPage: true });
    expect(unexpected).toEqual([]);
  });
}

test('the dark theme passes axe on the order page', async ({ page }) => {
  await mockCustomer(page);
  await page.addInitScript(() => {
    localStorage.setItem('waffrli.language', 'en');
    localStorage.setItem('waffrli.theme', 'dark');
  });
  await page.goto('/orders/32');
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  await expect(page.getByRole('main')).toContainText('DEMO-0032');
  await checkPage(page);
});
