import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http } from 'msw';
import type { AppNotification } from '@/shared/api/types';
import { customerHandlers, fixtures } from '@/test/fixtures';
import { renderApp } from '@/test/render';
import { authenticatedSession, ok, server } from '@/test/server';
import { notificationTarget } from '../notifications/api';
import { safeWhatsappUrl } from '../plus/api';
import { commentLength } from './RatingDialog';

beforeEach(() => server.use(authenticatedSession, ...customerHandlers));

const api = (p: string) => `*/api/v1/customer/${p}`;

function unratedDelivered() {
  const order = structuredClone(fixtures.order1.order);
  order.ratings = { can_rate_order: true, can_rate_driver: true, order: null, driver: null } as never;
  return { order };
}

describe('order detail', () => {
  it('rates the order with PUT orders/{id}/rating (not the removed product rating)', async () => {
    const user = userEvent.setup();
    const bodies: unknown[] = [];
    server.use(
      http.get(api('orders/1'), () => ok(unratedDelivered())),
      http.put(api('orders/1/rating'), async ({ request }) => {
        bodies.push(await request.json());
        return ok({
          rating: { rating: 4, comment: 'Great', is_hidden: false, updated_at: '2026-12-04T10:00:00+00:00' },
        });
      }),
      http.post(api('products/:id/rating'), () => {
        throw new Error('product rating must not be called');
      }),
    );
    renderApp('/orders/1', 'en');
    // As in the app: "Rate Order" on the details opens the rating page.
    await user.click(await screen.findByRole('link', { name: /Rate Order/ }));
    const form = await screen.findByRole('region', { name: 'Order rating' });
    await user.click(within(form).getByLabelText(/^4 of 5 stars/));
    await user.type(within(form).getByLabelText('Add a comment (optional)'), '  Great  ');
    await user.click(within(form).getByRole('button', { name: 'Submit order rating' }));
    await waitFor(() => expect(bodies).toEqual([{ rating: 4, comment: 'Great' }]));
  });

  it('rates the driver with PUT orders/{id}/driver-rating', async () => {
    const user = userEvent.setup();
    const bodies: unknown[] = [];
    server.use(
      http.get(api('orders/1'), () => ok(unratedDelivered())),
      http.put(api('orders/1/driver-rating'), async ({ request }) => {
        bodies.push(await request.json());
        return ok({ rating: { rating: 5, comment: null, is_hidden: false, updated_at: '2026-12-04T10:00:00+00:00' } });
      }),
    );
    renderApp('/orders/1', 'en');
    await user.click(await screen.findByRole('link', { name: /Rate Driver/ }));
    const form = await screen.findByRole('region', { name: 'Driver rating' });
    await user.click(within(form).getByLabelText(/^5 of 5 stars/));
    await user.click(within(form).getByRole('button', { name: 'Submit driver rating' }));
    await waitFor(() => expect(bodies).toEqual([{ rating: 5, comment: null }]));
  });

  it('cancels a pending order after confirmation', async () => {
    const user = userEvent.setup();
    const bodies: unknown[] = [];
    server.use(
      http.post(api('orders/25/cancel'), async ({ request }) => {
        bodies.push(await request.json());
        return ok({ order: { ...fixtures.order25.order, status: 'cancelled', can_cancel: false } });
      }),
    );
    renderApp('/orders/25', 'en');
    await user.click(await screen.findByRole('button', { name: 'Cancel order' }));
    const dialog = await screen.findByRole('dialog');
    await user.type(within(dialog).getByLabelText('Reason (optional)'), 'Ordered by mistake');
    await user.click(within(dialog).getByRole('button', { name: 'Cancel order' }));
    await waitFor(() => expect(bodies).toEqual([{ note: 'Ordered by mistake' }]));
  });

  it('sends a cancellation request once the store accepted', async () => {
    const user = userEvent.setup();
    const calls: unknown[] = [];
    server.use(
      http.post(api('orders/32/cancellation-request'), async ({ request }) => {
        calls.push(await request.json());
        return ok({ message: 'Request sent.' });
      }),
    );
    renderApp('/orders/32', 'en');
    expect(screen.queryByRole('button', { name: 'Cancel order' })).not.toBeInTheDocument();
    await user.click(await screen.findByRole('button', { name: 'Request cancellation' }));
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Send' }));
    await waitFor(() => expect(calls).toEqual([{}]));
  });
});

describe('small rules', () => {
  it('counts comment length in code points like the server', () => {
    expect(commentLength('👍👍')).toBe(2);
    expect(commentLength('مرحبا')).toBe(5);
  });

  it('opens only server-built https://wa.me links', () => {
    expect(safeWhatsappUrl('https://wa.me/963900000000?text=hi')).toBe('https://wa.me/963900000000?text=hi');
    expect(safeWhatsappUrl('http://wa.me/1')).toBeNull();
    expect(safeWhatsappUrl('https://wa.me.evil.example/1')).toBeNull();
    expect(safeWhatsappUrl('javascript:alert(1)')).toBeNull();
    expect(safeWhatsappUrl(null)).toBeNull();
  });

  it('routes notifications by event', () => {
    const n = (event: string, references: Record<string, unknown> | null = null) =>
      ({ event, references }) as unknown as AppNotification;
    expect(notificationTarget(n('order.status_changed', { order_id: 7 }))).toBe('/orders/7');
    expect(notificationTarget(n('order.status_changed'))).toBe('/orders');
    expect(notificationTarget(n('plus.request_approved'))).toBe('/plus');
    expect(notificationTarget(n('marketing'))).toBeNull();
  });
});

describe('orders filter', () => {
  it('asks the server for the chosen statuses and days, and clears each on its own', async () => {
    const user = userEvent.setup();
    const asked: string[] = [];
    server.use(
      http.get('*/api/v1/customer/orders', ({ request }) => {
        asked.push(new URL(request.url).search);
        return ok({ ...fixtures.orders, orders: [] });
      }),
    );
    renderApp('/orders', 'en');
    await user.click(await screen.findByRole('button', { name: 'Filter orders' }));
    await user.click(screen.getByRole('button', { name: 'Delivered' }));
    await user.click(screen.getByRole('button', { name: 'Cancelled' }));
    fireEvent.change(screen.getByLabelText('From date'), { target: { value: '2026-12-01' } });
    expect(screen.getByRole('button', { name: 'Apply' })).toBeDisabled();
    fireEvent.change(screen.getByLabelText('To date'), { target: { value: '2026-12-05' } });
    await user.click(screen.getByRole('button', { name: 'Apply' }));
    expect(await screen.findByText('No matching orders')).toBeInTheDocument();
    expect(decodeURIComponent(asked.at(-1) ?? '')).toBe(
      '?scope=all&page=1&per_page=20&status=delivered,cancelled&from=2026-12-01&to=2026-12-05',
    );
    await user.click(screen.getByRole('button', { name: 'Clear filter: By status' }));
    await waitFor(() => expect(asked.at(-1)).toBe('?scope=current&page=1&per_page=20&from=2026-12-01&to=2026-12-05'));
  });
});
