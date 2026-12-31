import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import type { Page, Route } from '@playwright/test';

/**
 * Mocked customer API for the signed-in e2e journey. The JSON was captured
 * from a LOCAL throwaway Laravel (see src/test/fixtures.ts). It proves the UI
 * against real shapes, never integration with a deployed server.
 */
const dir = fileURLToPath(new URL('../../src/test/fixtures/', import.meta.url));
const load = (name: string): unknown => JSON.parse(readFileSync(`${dir}${name}.json`, 'utf8'));
const envelope = (data: unknown) => ({ data, status: true, error: null, statusCode: 200 });
const notFound = { data: null, status: false, error: 'Not found', statusCode: 404 };

const packages = load('packages') as { packages: { branch: { id: number } }[] };
const cart = (load('cart-add') as { cart: unknown }).cart;
const orders: Record<string, unknown> = { '1': load('order-1'), '25': load('order-25'), '32': load('order-32') };

/** 2027-01-02: the same cart at a branch that also offers self-pickup, and a ready pickup order. */
const place = {
  branch_id: 1,
  branch_name: 'فرع المزة',
  store_name: 'مشاوي الشام',
  address: 'المزة، قرب الحديقة',
  lat: 33.5,
  lng: 36.25,
  phone: '+963110000000',
  estimated_preparation_minutes: 20,
};
const quote = {
  currency: 'SYP',
  subtotal: '600.00',
  offer_discount: '0.00',
  plus_discount: '0.00',
  delivery_fee: '0.00',
  total: '600.00',
  meets_min_order: true,
};
const pickupCart = {
  ...(cart as object),
  fulfillment: { methods: ['delivery', 'pickup'], pickup: { ...place, quote } },
};
const steps = ['تم إرسال الطلب', 'تم تأكيد الطلب', 'قيد التحضير', 'جاهز للاستلام من المطعم', 'تم استلام الطلب'];
orders['90'] = {
  order: {
    ...(orders['32'] as { order: object }).order,
    id: 90,
    order_number: 'PICKUP-0090',
    status: 'accepted',
    status_label: 'جاهز للاستلام من المطعم',
    driver: null,
    fulfillment_method: 'pickup',
    pickup: {
      stage: 'ready_for_pickup',
      stage_label: 'جاهز للاستلام من المطعم',
      location: place,
      preparation_minutes: 20,
      expected_ready_at: null,
      is_delayed: false,
      ready_at: '2027-01-02T10:20:00+00:00',
      collected_at: null,
      payment: {
        method: 'cash',
        method_label: 'نقدًا في المطعم',
        currency: 'SYP',
        amount_due: '600.00',
        collect_cash: true,
      },
      timeline: steps.map((label, i) => ({
        key: String(i),
        label,
        done: i < 4,
        at: i < 4 ? '2027-01-02T10:00:00+00:00' : null,
      })),
      server_time: '2027-01-02T10:21:00+00:00',
      code: '482913',
    },
  },
};

const GET: Array<[RegExp, () => unknown]> = [
  [/^me$/, () => load('me')],
  [/^context$/, () => load('context')],
  [/^addresses$/, () => load('addresses')],
  [/^cities$/, () => load('cities')],
  [/^sliders$/, () => load('sliders')],
  [/^store-categories$/, () => load('store-categories')],
  [/^product-categories$/, () => load('product-categories')],
  [/^branches$/, () => load('branches')],
  [/^branches\/\d+$/, () => load('branch')],
  [/^branches\/\d+\/products$/, () => load('branch-products')],
  [/^branches\/\d+\/products\/\d+$/, () => load('product')],
  // 2027-01-01: store packages (synthetic, in the shape of CustomerPackageService).
  [/^packages$/, () => packages],
  [/^branches\/\d+\/packages$/, () => ({ packages: packages.packages.filter((p) => p.branch.id === 1) })],
  [
    /^branches\/\d+\/packages\/\d+$/,
    () => ({ package: { ...packages.packages[0], description: 'تكفي أربعة أشخاص.' } }),
  ],
  [/^search$/, () => load('search')],
  [/^offers$/, () => load('offers')],
  [/^favorites$/, () => load('favorites')],
  [/^carts$/, () => ({ carts: [cart] })],
  [/^carts\/\d+$/, () => ({ cart })],
  [/^orders$/, () => load('orders')],
  [/^wallet$/, () => load('wallet')],
  [/^wallet\/transactions$/, () => load('wallet-tx')],
  [/^payments$/, () => load('payments')],
  [/^refunds$/, () => load('refunds')],
  [/^currencies$/, () => load('currencies')],
  [/^plus\/plans$/, () => load('plus-plans')],
  [/^plus\/membership$/, () => load('plus-membership')],
  [/^plus\/eligible-discounts$/, () => load('plus-eligible')],
  [/^plus\/requests$/, () => load('plus-requests')],
  [/^notifications$/, () => load('notifications')],
  [/^notifications\/unread-count$/, () => load('unread')],
  [/^content\/faqs$/, () => ({ faqs: [] })],
  // 2026-12-20: public support contacts (login and FAQ pages).
  [
    /^auth\/support$/,
    () => ({
      support_phone: '+963944111222',
      support_whatsapp: '+963944111222',
      otp_assistance_enabled: false,
      support_email: null,
      company: { head_office_location: null, commercial_registration_details: null },
      support_phones: [
        { phone: '+963944111222', label: null, is_whatsapp: true, whatsapp_url: 'https://wa.me/963944111222' },
      ],
    }),
  ],
];

export interface Recorded {
  method: string;
  path: string;
  headers: Record<string, string>;
  body: unknown;
}

export async function mockCustomer(page: Page, { pickup = false } = {}) {
  const writes: Recorded[] = [];
  const unexpected: string[] = [];
  const placeholder =
    '<svg xmlns="http://www.w3.org/2000/svg" width="240" height="160"><rect width="100%" height="100%" fill="#dfe9e4"/></svg>';
  await page.route('**/fixtures/**', (route) => route.fulfill({ contentType: 'image/svg+xml', body: placeholder }));
  await page.route('https://tile.openstreetmap.org/**', (route) => route.abort());
  await page.route('**/bff/**', (route: Route) => {
    const { pathname } = new URL(route.request().url());
    if (pathname === '/bff/session')
      return route.fulfill({ json: envelope({ authenticated: true, registrationPending: false, csrfToken: 'e2e' }) });
    if (pathname === '/bff/config') return route.fulfill({ json: envelope({ reverb: null }) });
    unexpected.push(pathname);
    return route.abort();
  });
  await page.route('**/api/**', async (route: Route) => {
    const request = route.request();
    const { pathname } = new URL(request.url());
    const path = pathname.replace(/^\/api\/v1\/customer\//, '');
    if (request.method() === 'GET') {
      const order = /^orders\/(\d+)$/.exec(path);
      if (order) {
        const found = orders[order[1] ?? ''];
        return found ? route.fulfill({ json: envelope(found) }) : route.fulfill({ status: 404, json: notFound });
      }
      if (path === 'content/terms' || path === 'content/privacy') return route.fulfill({ status: 404, json: notFound });
      if (pickup && path === 'carts') return route.fulfill({ json: envelope({ carts: [pickupCart] }) });
      if (pickup && /^carts\/\d+$/.test(path)) return route.fulfill({ json: envelope({ cart: pickupCart }) });
      if (path === 'orders') {
        // The server lists by scope; the mock does the same with the captured orders.
        const scope = new URL(request.url()).searchParams.get('scope');
        const data = load('orders') as { orders: { status: string }[] };
        const finished = (o: { status: string }) => ['delivered', 'cancelled'].includes(o.status);
        const list = data.orders.filter((o) => (scope === 'all' ? true : finished(o) === (scope === 'previous')));
        return route.fulfill({ json: envelope({ ...data, orders: list }) });
      }
      const match = GET.find(([re]) => re.test(path));
      if (match) return route.fulfill({ json: envelope(match[1]()) });
    } else if (request.method() === 'POST' && /^carts\/\d+\/checkout$/.test(path)) {
      writes.push({ method: 'POST', path, headers: request.headers(), body: request.postDataJSON() });
      return route.fulfill({ json: envelope(load('checkout')) });
    } else if (request.method() === 'POST' && path === 'notifications/read') {
      // Opening Notifications marks the loaded unread rows read once, as the app does.
      writes.push({ method: 'POST', path, headers: request.headers(), body: request.postDataJSON() });
      return route.fulfill({ json: envelope({ updated: 0 }) });
    }
    unexpected.push(`${request.method()} ${pathname}`);
    return route.abort();
  });
  return { writes, unexpected };
}
