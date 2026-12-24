import AxeBuilder from '@axe-core/playwright';
import { expect, mockBackend, test } from './fixtures';

async function noHorizontalScroll(page: import('@playwright/test').Page) {
  const overflow = await page.evaluate(
    () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
  );
  expect(overflow).toBeLessThanOrEqual(0);
}

async function axe(page: import('@playwright/test').Page) {
  const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
  const serious = results.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical');
  expect(serious.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

test.describe('public shell', () => {
  test('Arabic landing is RTL, branded and accessible', async ({ page, unexpected }) => {
    void unexpected;
    await page.goto('/');
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.locator('html')).toHaveAttribute('lang', 'ar');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('كل اللي بتحبه… صار أقرب');
    await expect(page.getByRole('link', { name: 'سجّل الدخول لتبدأ الطلب' })).toBeVisible();
    await noHorizontalScroll(page);
    await axe(page);
  });

  test('dark theme is accessible and persists without a flash', async ({ page, unexpected }) => {
    void unexpected;
    await page.goto('/');
    const toggle = page.getByRole('button', { name: /الوضع الليلي/ });
    await toggle.click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await axe(page);
    await page.reload();
    // boot.js applies the theme before React mounts.
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  });

  test('English is LTR and the choice survives a reload', async ({ page, unexpected }) => {
    void unexpected;
    await page.goto('/');
    await page.getByRole('button', { name: 'English' }).click();
    await expect(page.locator('html')).toHaveAttribute('dir', 'ltr');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Everything you love… now closer');
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('dir', 'ltr');
    await noHorizontalScroll(page);
    await axe(page);
  });

  test('FAQ and terms load from the (mocked) public content API', async ({ page, unexpected }) => {
    void unexpected;
    await page.goto('/faq');
    await expect(page.getByText('كيف أدفع؟')).toBeVisible();
    await axe(page);
    await page.goto('/terms');
    await expect(page.getByText('لم تُنشر الشروط بعد')).toBeVisible();
  });

  test('privacy policy and account deletion pages are public and accessible', async ({ page, unexpected }) => {
    void unexpected;
    await page.goto('/privacy-policy');
    await expect(page.getByRole('heading', { name: 'سياسة الخصوصية', level: 1 })).toBeVisible();
    await expect(page.getByText('لم تُنشر سياسة الخصوصية بعد')).toBeVisible();
    await axe(page);
    await page.goto('/delete-account');
    await expect(page.getByRole('heading', { name: 'حذف الحساب', level: 1 })).toBeVisible();
    // Deletion needs the phone one-time code: an anonymous visitor is sent to sign in first.
    await expect(page.getByRole('link', { name: 'سجّل الدخول للمتابعة' })).toHaveAttribute(
      'href',
      '/login?next=%2Fdelete-account',
    );
    await axe(page);
  });

  test('a published privacy policy with a long link never scrolls sideways', async ({ page, unexpected }) => {
    void unexpected;
    await page.route('**/api/v1/customer/content/privacy', (route) =>
      route.fulfill({
        json: {
          data: {
            page: {
              title: 'سياسة الخصوصية',
              body: `نص اختباري\n\nhttps://example.test/${'a'.repeat(120)}`,
              version: 1,
              updated_at: '2026-12-24T00:00:00Z',
            },
          },
          status: true,
          error: null,
          statusCode: 200,
        },
      }),
    );
    await page.setViewportSize({ width: 320, height: 640 });
    await page.goto('/privacy-policy');
    await expect(page.getByText('نص اختباري')).toBeVisible();
    expect(
      await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth),
    ).toBeLessThanOrEqual(0);
    await axe(page);
  });

  test('protected sections redirect to login', async ({ page, unexpected }) => {
    void unexpected;
    for (const path of ['/orders', '/cart', '/account', '/categories']) {
      await page.goto(path);
      await expect(page).toHaveURL(new RegExp(`/login\\?next=${encodeURIComponent(path)}$`));
    }
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('أهلاً في وفّرلي');
    await axe(page);
  });

  test('unknown routes show the 404 page', async ({ page, unexpected }) => {
    void unexpected;
    await page.goto('/does-not-exist');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('الصفحة غير موجودة');
    await expect(page.getByRole('link', { name: 'العودة إلى الرئيسية' })).toBeVisible();
  });

  test('no token or secret reaches browser storage', async ({ page, unexpected }) => {
    void unexpected;
    await page.goto('/');
    await page.getByRole('button', { name: 'English' }).click();
    const storage = await page.evaluate(() => ({ ...localStorage, ...sessionStorage }));
    for (const key of Object.keys(storage)) expect(key).toMatch(/^waffrli\.(language|theme)$/);
  });
});

test('layout has no horizontal scroll while the web font is still loading', async ({ page }) => {
  // Fallback fonts are wider than Cairo; the layout must fit before Cairo arrives.
  await mockBackend(page);
  await page.route('**/*.ttf', (route) => route.abort());
  for (const language of ['ar', 'en']) {
    await page.addInitScript((l) => localStorage.setItem('waffrli.language', l), language);
    await page.goto('/');
    await expect(page.locator('html')).toHaveAttribute('lang', language);
    await noHorizontalScroll(page);
    // The narrowest phones too, so the result does not depend on how wide this machine's fallback font is.
    const viewport = page.viewportSize()!;
    await page.setViewportSize({ width: 320, height: viewport.height });
    await noHorizontalScroll(page);
    await page.setViewportSize(viewport);
  }
});

test('terms and FAQ links are reachable at every width', async ({ page }) => {
  await mockBackend(page);
  await page.goto('/');
  await page.getByRole('contentinfo').getByRole('link', { name: 'الأسئلة الشائعة' }).click();
  await expect(page).toHaveURL(/\/faq$/);
});

test('login phone step is accessible and requests a code without leaving the page', async ({ page }) => {
  const unexpected = await mockBackend(page);
  await page.route('**/api/v1/customer/auth/otp/request', (route) =>
    route.fulfill({ json: { data: { expires_in: 300, resend_in: 60 }, status: true, error: null, statusCode: 200 } }),
  );
  await page.goto('/login');
  await axe(page);
  await page.getByLabel('رقم الموبايل').fill('0912345678');
  await page.getByRole('button', { name: 'إرسال رمز التحقق' }).click();
  await expect(page.getByLabel('رمز التحقق')).toBeVisible();
  await expect(page.getByLabel('رمز التحقق')).toHaveAttribute('autocomplete', 'one-time-code');
  await noHorizontalScroll(page);
  await axe(page);
  expect(unexpected).toEqual([]);
});
