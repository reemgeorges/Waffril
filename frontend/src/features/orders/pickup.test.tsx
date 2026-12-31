import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http } from 'msw';
import type { Cart, Order, OrderPickup } from '@/shared/api/types';
import { customerHandlers, fixtures } from '@/test/fixtures';
import { renderApp } from '@/test/render';
import { authenticatedSession, ok, server } from '@/test/server';
import { cartBlocker, defaultMethod, onlyPickupPossible, quotedTotal } from '../cart/api';
import { minutesLeft } from './PickupCard';

beforeEach(() => server.use(authenticatedSession, ...customerHandlers));

const api = (p: string) => `*/api/v1/customer/${p}`;
const place = {
  branch_id: 1,
  branch_name: 'Midan',
  store_name: 'Shawarma House',
  address: 'Midan square',
  lat: 33.49,
  lng: 36.29,
  phone: '+963110000000',
  estimated_preparation_minutes: 20,
};

function pickupCart(methods: ('delivery' | 'pickup')[] = ['delivery', 'pickup']): Cart {
  const cart = structuredClone(fixtures.cartAdd.cart) as unknown as Cart;
  cart.fulfillment = {
    methods,
    pickup: {
      ...place,
      branch_id: cart.branch.id,
      quote: {
        currency: 'SYP',
        subtotal: '600.00',
        offer_discount: '0.00',
        plus_discount: '0.00',
        delivery_fee: '0.00',
        total: '600.00',
        meets_min_order: true,
      },
    },
  };
  return cart;
}

function pickup(over: Partial<OrderPickup> = {}): OrderPickup {
  return {
    stage: 'ready_for_pickup',
    stage_label: 'Ready for pickup at the restaurant',
    location: place,
    preparation_minutes: 20,
    expected_ready_at: null,
    is_delayed: false,
    ready_at: '2027-01-02T10:20:00+00:00',
    collected_at: null,
    payment: {
      method: 'cash',
      method_label: 'Cash at the restaurant',
      currency: 'SYP',
      amount_due: '600.00',
      collect_cash: true,
    },
    timeline: [
      { key: 'submitted', label: 'Order sent', done: true, at: '2027-01-02T10:00:00+00:00' },
      { key: 'collected', label: 'Order collected', done: false, at: null },
    ],
    server_time: '2027-01-02T10:21:00+00:00',
    code: '482913',
    ...over,
  };
}

const pickupOrder = (over: Partial<OrderPickup> = {}): Order => ({
  ...(structuredClone(fixtures.order32.order) as unknown as Order),
  status: 'accepted',
  status_label: 'Ready for pickup at the restaurant',
  driver: null,
  fulfillment_method: 'pickup',
  pickup: pickup(over),
});

describe('self-pickup checkout', () => {
  function serve(cart: Cart) {
    const bodies: unknown[] = [];
    server.use(
      http.get(api('carts'), () => ok({ carts: [cart] })),
      http.get(api('carts/:id'), () => ok({ cart })),
      http.post(api('carts/:id/checkout'), async ({ request }) => {
        bodies.push(await request.json());
        return ok(fixtures.checkout);
      }),
    );
    return bodies;
  }

  it('sends the method and the confirmed branch, no address, and shows no delivery fee', async () => {
    const user = userEvent.setup();
    const cart = pickupCart();
    const bodies = serve(cart);
    renderApp('/checkout/1', 'en');
    await user.click(await screen.findByRole('radio', { name: 'Pick up from the restaurant' }));
    expect(screen.getByText('Midan square')).toBeInTheDocument();
    expect(screen.getByText('No delivery fee')).toBeInTheDocument();
    expect(screen.getByText('Cash at the restaurant')).toBeInTheDocument();
    expect(screen.queryByText('Delivery fee')).not.toBeInTheDocument();
    expect(screen.queryByRole('switch')).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: /^Place order/ }));
    await waitFor(() =>
      expect(bodies).toEqual([
        { fulfillment_method: 'pickup', pickup_branch_id: cart.branch.id, expected_total: '600.00' },
      ]),
    );
  });

  it('suggests it without any address and outside the delivery area, and never switches silently', async () => {
    const user = userEvent.setup();
    const cart = pickupCart();
    if (cart.preview) cart.preview.delivery_covered = false;
    serve(cart);
    server.use(http.get(api('context'), () => ok({ ...fixtures.context, selected_address: null })));
    renderApp('/checkout/1', 'en');
    expect(await screen.findByRole('radio', { name: 'Deliver to my address' })).toBeChecked();
    expect(screen.getByRole('button', { name: /^Place order/ })).toBeDisabled();
    await user.click(screen.getByRole('button', { name: 'Pick up from the restaurant' }));
    expect(screen.getByRole('radio', { name: 'Pick up from the restaurant' })).toBeChecked();
    expect(screen.getByRole('button', { name: /^Place order/ })).toBeEnabled();
  });

  it('offers no choice when the branch only delivers or the server is older', async () => {
    renderApp('/checkout/1', 'en');
    expect(await screen.findByRole('button', { name: /^Place order/ })).toBeEnabled();
    expect(screen.queryByRole('radio')).not.toBeInTheDocument();
  });

  it('judges each way on its own', () => {
    const cart = pickupCart();
    expect([defaultMethod(cart), quotedTotal(cart, true, 'pickup')]).toEqual(['delivery', '600.00']);
    if (cart.preview) cart.preview.delivery_covered = false;
    expect([cartBlocker(cart), cartBlocker(cart, 'pickup'), onlyPickupPossible(cart)]).toEqual([
      'notCovered',
      null,
      true,
    ]);
    const deliveryOnly = pickupCart(['delivery']);
    expect(cartBlocker(deliveryOnly, 'pickup')).toBe('issue');
  });
});

describe('self-pickup order', () => {
  it('shows the code, the amount and the branch, and nothing about a driver', async () => {
    server.use(http.get(api('orders/32'), () => ok({ order: pickupOrder() })));
    renderApp('/orders/32', 'en');
    expect(await screen.findByTestId('pickup-code')).toHaveTextContent('482913');
    expect(screen.getByText(/^Pay .* at the restaurant$/)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Open in maps' })).toHaveAttribute(
      'href',
      'https://www.google.com/maps/search/?api=1&query=33.49,36.29',
    );
    expect(screen.queryByRole('link', { name: /Track/ })).not.toBeInTheDocument();
    expect(screen.queryByText(/driver|on the way/i)).not.toBeInTheDocument();
  });

  it('sends the tracking address to the details', async () => {
    server.use(http.get(api('orders/32'), () => ok({ order: pickupOrder() })));
    const { router } = renderApp('/orders/32/track', 'en');
    await waitFor(() => expect(router.state.location.pathname).toBe('/orders/32'));
  });

  it('says nothing is left to pay for a wallet order and hides the code after collection', async () => {
    const paid = pickup().payment;
    server.use(
      http.get(api('orders/32'), () => ok({ order: pickupOrder({ payment: { ...paid, amount_due: '0.00' } }) })),
    );
    const first = renderApp('/orders/32', 'en');
    expect(await screen.findByText(/Nothing to pay at the restaurant/)).toBeInTheDocument();
    first.unmount();
    server.use(
      http.get(api('orders/32'), () =>
        ok({ order: { ...pickupOrder({ stage: 'collected', code: null }), status: 'delivered' } }),
      ),
    );
    renderApp('/orders/32', 'en');
    expect(await screen.findByText('Pickup place')).toBeInTheDocument();
    expect(screen.queryByTestId('pickup-code')).not.toBeInTheDocument();
  });

  it('counts down by the server clock', () => {
    const p = pickup({ stage: 'preparing', expected_ready_at: '2027-01-02T10:31:00+00:00' });
    expect(minutesLeft(p, 1_000, 1_000)).toBe(10);
    expect(minutesLeft(p, 1_000, 1_000 + 4 * 60_000)).toBe(6);
    expect(minutesLeft(p, 1_000, 1_000 + 60 * 60_000)).toBe(0);
    expect(minutesLeft(pickup(), 0, 0)).toBeNull();
  });
});
