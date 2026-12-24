import { test as base, expect, type Page } from '@playwright/test';

const envelope = (data: unknown) => ({ data, status: true, error: null, statusCode: 200 });

/**
 * Every /bff and /api request is answered by a mock; anything unmocked is
 * aborted and fails the test. No real backend, order, payment or OTP is ever touched.
 */
export async function mockBackend(page: Page, opts: { authenticated?: boolean } = {}) {
  const unexpected: string[] = [];
  await page.route('**/bff/**', async (route) => {
    const url = new URL(route.request().url());
    if (url.pathname === '/bff/session') {
      return route.fulfill({
        json: envelope({
          authenticated: Boolean(opts.authenticated),
          registrationPending: false,
          csrfToken: 'e2e',
        }),
      });
    }
    if (url.pathname === '/bff/config') return route.fulfill({ json: envelope({ reverb: null }) });
    unexpected.push(url.pathname);
    return route.abort();
  });
  await page.route('**/api/**', async (route) => {
    const url = new URL(route.request().url());
    if (url.pathname === '/api/v1/customer/content/faqs') {
      const ar = route.request().headers()['accept-language'] === 'ar';
      return route.fulfill({
        json: envelope({
          faqs: [
            {
              id: 1,
              question: ar ? 'كيف أدفع؟' : 'How do I pay?',
              answer: ar ? 'نقداً عند الاستلام.' : 'Cash on delivery.',
            },
          ],
        }),
      });
    }
    // 2026-12-20: public support contacts shown on the login and FAQ pages.
    if (url.pathname === '/api/v1/customer/auth/support') {
      const ar = route.request().headers()['accept-language'] === 'ar';
      return route.fulfill({
        json: envelope({
          support_phone: '+963944111222',
          support_whatsapp: '+963944111222',
          otp_assistance_enabled: false,
          support_email: null,
          company: { head_office_location: null, commercial_registration_details: null },
          support_phones: [
            {
              phone: '+963944111222',
              label: ar ? 'خدمة العملاء' : 'Customer care',
              is_whatsapp: true,
              whatsapp_url: 'https://wa.me/963944111222',
            },
          ],
        }),
      });
    }
    if (url.pathname === '/api/v1/customer/content/terms' || url.pathname === '/api/v1/customer/content/privacy') {
      return route.fulfill({
        status: 404,
        json: { data: null, status: false, error: 'Not found', statusCode: 404 },
      });
    }
    unexpected.push(url.pathname);
    return route.abort();
  });
  return unexpected;
}

export const test = base.extend<{ unexpected: string[] }>({
  unexpected: async ({ page }, use) => {
    const unexpected = await mockBackend(page);
    await use(unexpected);
    expect(unexpected, 'unmocked backend calls').toEqual([]);
  },
});

export { expect };
