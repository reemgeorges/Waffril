import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import type { Cart } from '@/shared/api/types';
import { customerHandlers, fixtures } from '@/test/fixtures';
import { renderApp } from '@/test/render';
import { authenticatedSession, fail, ok, server } from '@/test/server';
import { cartBlocker, quotedTotal } from './api';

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

beforeEach(() => server.use(authenticatedSession, ...customerHandlers));

describe('checkout', () => {
  it('sends the app body with one Idempotency-Key and opens the placed order', async () => {
    const user = userEvent.setup();
    const calls = captureCheckout([() => ok(fixtures.checkout)]);
    const { router } = renderApp('/checkout/1', 'en');
    await user.type(await screen.findByLabelText(/notes/i), '  ring twice  ');
    await user.click(screen.getByRole('button', { name: 'Place order' }));
    await waitFor(() => expect(router.state.location.pathname).toBe(`/orders/${fixtures.checkout.order.id}`));
    expect(router.state.location.search).toBe('?placed=1');
    expect(calls).toHaveLength(1);
    expect(calls[0]?.key).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
    expect(calls[0]?.csrf).toBe('test-csrf');
    expect(calls[0]?.body).toEqual({ address_id: 1, use_free_delivery: true, notes: 'ring twice' });
  });

  it('reuses the same key when retrying after a dropped connection', async () => {
    const user = userEvent.setup();
    const calls = captureCheckout([() => HttpResponse.error(), () => ok({ ...fixtures.checkout, replayed: true })]);
    const { router } = renderApp('/checkout/1', 'en');
    await user.click(await screen.findByRole('button', { name: 'Place order' }));
    expect(await screen.findByText(/Retrying is safe/)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Try again' }));
    await waitFor(() => expect(router.state.location.pathname).toBe(`/orders/${fixtures.checkout.order.id}`));
    expect(calls).toHaveLength(2);
    expect(calls[1]?.key).toBe(calls[0]?.key);
  });

  it('stops before submitting when the re-read cart has a new total', async () => {
    const user = userEvent.setup();
    const changed = clone();
    if (changed.preview?.with_free_delivery) changed.preview.with_free_delivery.total = '600.00';
    server.use(http.get('*/api/v1/customer/carts/:id', () => ok({ cart: changed })));
    const calls = captureCheckout([() => ok(fixtures.checkout)]);
    renderApp('/checkout/1', 'en');
    await user.click(await screen.findByRole('button', { name: 'Place order' }));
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
    await user.click(screen.getByRole('button', { name: 'Place order' }));
    await waitFor(() => expect(calls).toHaveLength(1));
    expect(calls[0]?.body).toEqual({ address_id: 1, use_free_delivery: false });
  });

  it('shows the server message on a validation failure without retrying', async () => {
    const user = userEvent.setup();
    const calls = captureCheckout([() => fail(422, 'The store is closed.')]);
    renderApp('/checkout/1', 'en');
    await user.click(await screen.findByRole('button', { name: 'Place order' }));
    expect(await screen.findByText('The store is closed.')).toBeInTheDocument();
    expect(calls).toHaveLength(1);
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
    expect(await screen.findByRole('button', { name: 'Place order' })).toBeDisabled();
    expect(screen.getAllByRole('alert').length).toBeGreaterThan(0);
  });
});
