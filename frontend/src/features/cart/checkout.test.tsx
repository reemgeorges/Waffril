import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import type { Cart } from '@/shared/api/types';
import { customerHandlers, fixtures } from '@/test/fixtures';
import { renderApp } from '@/test/render';
import { authenticatedSession, fail, ok, server } from '@/test/server';
import { cartBlocker, quotedTotal } from './api';
import { eraseAttempts } from './attempts';
import { plusPotential } from './plus-potential';

const baseCart = fixtures.cartAdd.cart as unknown as Cart;
const clone = (): Cart => structuredClone(baseCart);

interface Captured {
  key: string | null;
  csrf: string | null;
  body: Record<string, unknown>;
}

function captureCheckout(responses: Array<() => Response>) {
  const calls: Captured[] = [];
  server.use(
    http.post('*/api/v1/customer/carts/:id/checkout', async ({ request }) => {
      calls.push({
        key: request.headers.get('Idempotency-Key'),
        csrf: request.headers.get('X-CSRF-Token'),
        body: (await request.json()) as Record<string, unknown>,
      });
      const next = responses[Math.min(calls.length - 1, responses.length - 1)];
      return next ? next() : ok(fixtures.checkout);
    }),
  );
  return calls;
}

beforeEach(() => {
  eraseAttempts();
  server.use(authenticatedSession, ...customerHandlers);
});

describe('checkout', () => {
  it('sends the app body with one Idempotency-Key and opens the order-received page', async () => {
    const user = userEvent.setup();
    const calls = captureCheckout([() => ok(fixtures.checkout)]);
    const { router } = renderApp('/checkout/1', 'en');
    await user.type(await screen.findByLabelText(/notes/i), '  ring twice  ');
    await user.click(screen.getByRole('button', { name: /^Place order/ }));
    await waitFor(() => expect(router.state.location.pathname).toBe(`/order-placed/${fixtures.checkout.order.id}`));
    expect(calls).toHaveLength(1);
    expect(calls[0]?.key).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
    expect(calls[0]?.csrf).toBe('test-csrf');
    expect(calls[0]?.body).toEqual({
      address_id: 1,
      use_free_delivery: true,
      expected_total: '585.00',
      notes: 'ring twice',
    });
  });

  it('reuses the same key when retrying after a dropped connection', async () => {
    const user = userEvent.setup();
    const calls = captureCheckout([() => HttpResponse.error(), () => ok({ ...fixtures.checkout, replayed: true })]);
    const { router } = renderApp('/checkout/1', 'en');
    await user.click(await screen.findByRole('button', { name: /^Place order/ }));
    expect(await screen.findByText("We couldn't confirm your order")).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: /^Try again/ }));
    await waitFor(() => expect(router.state.location.pathname).toBe(`/order-placed/${fixtures.checkout.order.id}`));
    expect(calls).toHaveLength(2);
    expect(calls[1]?.key).toBe(calls[0]?.key);
    expect(calls[1]?.body).toEqual(calls[0]?.body);
    expect(localStorage.getItem('waffrli.checkoutAttempts')).toBeNull();
  });

  it('stops before submitting when the re-read cart has a new total', async () => {
    const user = userEvent.setup();
    const changed = clone();
    if (changed.preview?.with_free_delivery) changed.preview.with_free_delivery.total = '600.00';
    server.use(http.get('*/api/v1/customer/carts/:id', () => ok({ cart: changed })));
    const calls = captureCheckout([() => ok(fixtures.checkout)]);
    renderApp('/checkout/1', 'en');
    await user.click(await screen.findByRole('button', { name: /^Place order/ }));
    expect(await screen.findByText(/Prices were updated/)).toBeInTheDocument();
    expect(calls).toHaveLength(0);
  });

  it('pays cash on delivery only, as the app: no wallet option and no wallet_amount, even with a balance', async () => {
    const user = userEvent.setup();
    server.use(
      http.get('*/api/v1/customer/wallet', () =>
        ok({ wallets: [{ currency: 'SYP', symbol: 'ل.س', balance: '100.00' }] }),
      ),
    );
    const calls = captureCheckout([() => ok(fixtures.checkout)]);
    renderApp('/checkout/1', 'en');
    await user.click(await screen.findByRole('switch', { name: /free PLUS delivery/ }));
    expect(screen.queryByRole('switch', { name: /wallet/i })).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: /^Place order/ }));
    await waitFor(() => expect(calls).toHaveLength(1));
    expect(calls[0]?.body).toEqual({ address_id: 1, use_free_delivery: false, expected_total: '693.64' });
  });

  it('shows the server message on a validation failure without retrying', async () => {
    const user = userEvent.setup();
    const calls = captureCheckout([() => fail(422, 'The store is closed.')]);
    renderApp('/checkout/1', 'en');
    await user.click(await screen.findByRole('button', { name: /^Place order/ }));
    expect(await screen.findByText('The store is closed.')).toBeInTheDocument();
    expect(calls).toHaveLength(1);
  });
});

describe('a checkout without an answer', () => {
  const saved = (over = {}) => ({
    cartId: 1,
    key: '11111111-1111-4111-8111-111111111111',
    input: { address_id: 1, use_free_delivery: true, expected_total: '585.00' },
    storeName: 'Shami Grill',
    sentAt: Date.now() - 60_000,
    firstSentAt: Date.now() - 60_000,
    ...over,
  });
  const store = (owner: number, attempt: object) =>
    localStorage.setItem('waffrli.checkoutAttempts', JSON.stringify({ owner, attempts: [attempt] }));
  const me = fixtures.me.user.id;
  const cartGone = () => server.use(http.get('*/api/v1/customer/carts', () => ok({ carts: [] })));

  it('is repeated with its own key and body when the cart is gone, and the order is shown', async () => {
    store(me, saved());
    cartGone();
    const calls = captureCheckout([() => ok({ ...fixtures.checkout, replayed: true })]);
    renderApp('/cart', 'en');
    expect(await screen.findByText(/Your order from .* was placed/)).toBeInTheDocument();
    expect(calls).toHaveLength(1);
    expect(calls[0]?.key).toBe(saved().key);
    expect(calls[0]?.body).toEqual(saved().input);
  });

  it('is never sent for another account', async () => {
    store(me + 1, saved());
    cartGone();
    const calls = captureCheckout([() => ok(fixtures.checkout)]);
    renderApp('/cart', 'en');
    await screen.findByText('Your cart is empty');
    await waitFor(() => expect(localStorage.getItem('waffrli.checkoutAttempts')).toBeNull());
    expect(calls).toHaveLength(0);
  });

  it('is not repeated after 7 days: the customer is told to check the orders', async () => {
    const old = Date.now() - 8 * 24 * 60 * 60_000;
    store(me, saved({ sentAt: old, firstSentAt: old }));
    cartGone();
    const calls = captureCheckout([() => ok(fixtures.checkout)]);
    renderApp('/cart', 'en');
    expect(await screen.findByText(/An order attempt from Shami Grill/)).toBeInTheDocument();
    expect(calls).toHaveLength(0);
  });

  it('is dropped when the cart is still open later: nothing was ordered', async () => {
    const early = Date.now() - 3 * 60_000;
    store(me, saved({ sentAt: early, firstSentAt: early }));
    const calls = captureCheckout([() => ok(fixtures.checkout)]);
    renderApp('/cart', 'en');
    await waitFor(() => expect(localStorage.getItem('waffrli.checkoutAttempts')).toBeNull());
    expect(calls).toHaveLength(0);
  });
});

describe('refusals by error code', () => {
  it('shows the server price notice on 409 price_changed', async () => {
    const user = userEvent.setup();
    captureCheckout([() => fail(409, 'The total is now 600 SYP.', 'price_changed')]);
    renderApp('/checkout/1', 'en');
    await user.click(await screen.findByRole('button', { name: /^Place order/ }));
    expect(await screen.findByText('Prices changed')).toBeInTheDocument();
    expect(screen.getByText('The total is now 600 SYP.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Review cart' })).toHaveAttribute('href', '/cart');
  });

  it('blocks ordering while the management has stopped it for the account', async () => {
    server.use(http.get('*/api/v1/customer/me', () => ok({ user: { ...fixtures.me.user, can_place_orders: false } })));
    renderApp('/checkout/1', 'en');
    expect(await screen.findByText('Ordering unavailable')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /^Place order/ })).toBeDisabled();
  });
});

describe('PLUS hint in the cart', () => {
  const at = (percent: string, over = {}) => plusPotential({ ...clone(), ...over }, percent, null, 2);
  it('uses the store rate on the server subtotal, and never with a package', () => {
    const subtotal = Number(clone().preview?.subtotal);
    expect(at('10')).toEqual({ amount: String(subtotal / 10), percent: expect.any(String) as string });
    expect(at('0')).toBeNull();
    expect(at('10', { packages: [{}] })).toBeNull();
  });
});

describe('cart rules', () => {
  it('reports blockers in the backend order', () => {
    const empty = clone();
    empty.items = [];
    expect(cartBlocker(empty)).toBe('empty');

    const unavailable = clone();
    const first = unavailable.items[0];
    if (first) first.is_available = false;
    unavailable.preview = null;
    expect(cartBlocker(unavailable)).toBe('unavailable');

    const noPreview = clone();
    noPreview.preview = null;
    expect(cartBlocker(noPreview)).toBe('issue');

    const outside = clone();
    if (outside.preview) {
      outside.preview.delivery_covered = false;
      outside.preview.meets_min_order = false;
    }
    expect(cartBlocker(outside)).toBe('notCovered');

    const small = clone();
    if (small.preview) small.preview.meets_min_order = false;
    expect(cartBlocker(small)).toBe('minOrder');

    expect(cartBlocker(clone())).toBeNull();
  });

  it('quotes only server totals for each free-delivery choice', () => {
    expect(quotedTotal(clone(), true)).toBe('585.00');
    expect(quotedTotal(clone(), false)).toBe('693.64');
  });

  it('disables checkout and explains why when a blocker exists', async () => {
    const blocked = clone();
    if (blocked.preview) blocked.preview.delivery_covered = false;
    server.use(http.get('*/api/v1/customer/carts', () => ok({ carts: [blocked] })));
    renderApp('/checkout/1', 'en');
    expect(await screen.findByRole('button', { name: /^Place order/ })).toBeDisabled();
    expect(screen.getAllByRole('alert').length).toBeGreaterThan(0);
  });
});
