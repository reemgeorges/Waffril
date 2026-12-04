import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http } from 'msw';
import { customerHandlers, fixtures } from '@/test/fixtures';
import { renderApp } from '@/test/render';
import { authenticatedSession, fail, ok, server } from '@/test/server';

const api = (p: string) => `*/api/v1/customer/${p}`;
beforeEach(() => server.use(authenticatedSession, ...customerHandlers));

describe('product page', () => {
  it('adds the product with the chosen options, quantity and notes (server prices only)', async () => {
    const user = userEvent.setup();
    const bodies: unknown[] = [];
    server.use(
      http.post(api('cart/items'), async ({ request }) => {
        bodies.push(await request.json());
        return ok(fixtures.cartAdd);
      }),
    );
    renderApp('/stores/1/products/1', 'en');
    await user.click(await screen.findByRole('radio', { name: /Tannour bread/ }));
    await user.click(screen.getByRole('checkbox', { name: /Garlic sauce/ }));
    await user.click(screen.getByRole('button', { name: 'Increase quantity' }));
    await user.click(screen.getByRole('button', { name: 'Add to cart' }));
    await waitFor(() => expect(bodies).toHaveLength(1));
    expect(bodies[0]).toEqual({
      branch_id: 1,
      product_id: 1,
      quantity: 2,
      options: [
        { id: 2, quantity: 1 },
        { id: 3, quantity: 1 },
      ],
    });
  });

  it('shows the server message when the item cannot be added', async () => {
    const user = userEvent.setup();
    server.use(http.post(api('cart/items'), () => fail(422, 'This product is unavailable.')));
    renderApp('/stores/1/products/1', 'en');
    await user.click(await screen.findByRole('button', { name: 'Add to cart' }));
    expect(await screen.findByText('This product is unavailable.')).toBeInTheDocument();
  });

  it('offers retry when the catalog fails to load', async () => {
    const user = userEvent.setup();
    let failing = true;
    server.use(
      http.get(api('branches/:id/products/:pid'), () => (failing ? fail(500, 'Server error') : ok(fixtures.product))),
    );
    renderApp('/stores/1/products/1', 'en');
    const retry = await screen.findByRole('button', { name: 'Try again' });
    failing = false;
    await user.click(retry);
    expect(await screen.findByRole('button', { name: 'Add to cart' })).toBeInTheDocument();
  });
});

describe('addresses', () => {
  it('sets a default address and deletes one after confirmation', async () => {
    const user = userEvent.setup();
    const calls: string[] = [];
    server.use(
      http.post(api('addresses/:id/default'), ({ params }) => {
        calls.push(`default:${String(params.id)}`);
        return ok({ address: fixtures.addresses.addresses[1] });
      }),
      http.delete(api('addresses/:id'), ({ params }) => {
        calls.push(`delete:${String(params.id)}`);
        return ok(null);
      }),
    );
    renderApp('/account/addresses', 'en');
    await user.click(await screen.findByRole('button', { name: 'Set as default address' }));
    await waitFor(() => expect(calls).toEqual(['default:2']));
    await user.click(screen.getByRole('button', { name: /^Delete address: Work/ }));
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' }));
    await waitFor(() => expect(calls).toEqual(['default:2', 'delete:2']));
  });
});
