import { fireEvent, screen, waitFor, within } from '@testing-library/react';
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
    await user.click(
      within(screen.getByRole('group', { name: 'Quantity' })).getByRole('button', { name: 'Increase quantity' }),
    );
    await user.click(screen.getByRole('button', { name: /^Add to cart/ }));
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

  it('offers add-ons as plain optional checkboxes: none, some or all, no counter and no quantity', async () => {
    const user = userEvent.setup();
    const bodies: { options?: unknown }[] = [];
    // What an older dashboard may have saved: limits that do not apply to add-ons, and a free one.
    const product = structuredClone(fixtures.product) as unknown as {
      product: {
        option_groups: {
          min_select: number;
          max_select: number;
          options: { price_delta: { amount: string } }[];
        }[];
      };
    };
    const addons = product.product.option_groups[1]!;
    Object.assign(addons, { min_select: 1, max_select: 1 });
    addons.options[2]!.price_delta.amount = '0.00';
    server.use(
      http.get(api('branches/:id/products/:pid'), () => ok(product)),
      http.post(api('cart/items'), async ({ request }) => {
        bodies.push((await request.json()) as { options?: unknown });
        return ok(fixtures.cartAdd);
      }),
    );
    renderApp('/stores/1/products/1', 'en');
    const group = within(await screen.findByRole('group', { name: 'Extras' }));
    expect(group.getByText('Optional')).toBeInTheDocument();
    expect(group.queryByText(/Choose|Required/)).not.toBeInTheDocument();
    expect(group.getByRole('checkbox', { name: /Fries.*Free/ })).toBeInTheDocument();

    const add = screen.getByRole('button', { name: /^Add to cart/ });
    await user.click(add);
    await waitFor(() => expect(bodies).toHaveLength(1));
    expect(bodies[0]?.options).toEqual([{ id: 1, quantity: 1 }]);

    for (const box of group.getAllByRole('checkbox')) await user.click(box);
    expect(group.queryByRole('button')).not.toBeInTheDocument();
    await user.click(add);
    await waitFor(() => expect(bodies).toHaveLength(2));
    expect(bodies[1]?.options).toEqual([1, 3, 4, 5].map((id) => ({ id, quantity: 1 })));
  });

  it('shows the server message when the item cannot be added', async () => {
    const user = userEvent.setup();
    server.use(http.post(api('cart/items'), () => fail(422, 'This product is unavailable.')));
    renderApp('/stores/1/products/1', 'en');
    await user.click(await screen.findByRole('button', { name: /^Add to cart/ }));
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
    expect(await screen.findByRole('button', { name: /^Add to cart/ })).toBeInTheDocument();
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
    // As the app: a radio makes an address the default; delete lives in the edit form.
    await user.click(await screen.findByRole('radio', { name: /^Set as default address: Work/ }));
    await waitFor(() => expect(calls).toEqual(['default:2']));
    await user.click(screen.getByRole('button', { name: /^Edit address: Work/ }));
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' }));
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' }));
    await waitFor(() => expect(calls).toEqual(['default:2', 'delete:2']));
  });
});

describe('store sections', () => {
  it('shows subsections under a parent section and filters by the chosen id', async () => {
    const user = userEvent.setup();
    const seen: Array<string | null> = [];
    server.use(
      http.get(api('branches/:id/products'), ({ request }) => {
        seen.push(new URL(request.url).searchParams.get('category_id'));
        return ok(fixtures.branchProducts);
      }),
    );
    renderApp('/stores/1', 'en');
    const sections = await screen.findByRole('group', { name: 'Menu sections' });
    expect(
      within(sections)
        .getAllByRole('button')
        .map((b) => b.textContent),
    ).toEqual(['All', 'Offers 🔥', 'Food', 'Dairy', 'Beverages']);
    await user.click(within(sections).getByRole('button', { name: 'Food' }));
    const sub = await screen.findByRole('group', { name: 'Subsections: Food' });
    await user.click(within(sub).getByRole('button', { name: 'Grills' }));
    await waitFor(() => expect(seen.at(-1)).toBe('2'));
    expect(within(sections).getByRole('button', { name: 'Food' })).toHaveAttribute('aria-pressed', 'true');
    expect(seen).toContain('1');
  });
});

describe('store pictures (2027-01-05)', () => {
  const withPictures = (pictures: Record<string, string | null>) =>
    server.use(
      http.get(api('branches/:id'), () =>
        ok({ branch: { ...fixtures.branch.branch, store: { ...fixtures.branch.branch.store, ...pictures } } }),
      ),
    );
  const shown = (container: HTMLElement) =>
    [...container.querySelectorAll('main img')].map((img) => img.getAttribute('src'));

  it('shows the cover at the top and the logo next to the name', async () => {
    withPictures({
      image_url: '/cover.webp',
      image_thumb_url: '/cover-400.webp',
      logo_url: '/logo.webp',
      logo_thumb_url: '/logo-400.webp',
    });
    const { container } = renderApp('/stores/1', 'en');
    await screen.findByRole('heading', { level: 1, name: 'Shami Grill' });
    expect(shown(container).slice(0, 2)).toEqual(['/cover.webp', '/logo-400.webp']);
    // A cover that cannot be loaded gives way to the logo.
    fireEvent.error(container.querySelector('main img[src="/cover.webp"]')!);
    expect(shown(container)[0]).toBe('/logo.webp');
  });

  it('keeps the logo at the top, once, for a store without a cover', async () => {
    withPictures({ image_url: null, image_thumb_url: null, logo_url: '/logo.webp', logo_thumb_url: '/logo-400.webp' });
    const { container } = renderApp('/stores/1', 'en');
    await screen.findByRole('heading', { level: 1, name: 'Shami Grill' });
    expect(shown(container).filter((src) => src?.startsWith('/logo'))).toEqual(['/logo.webp']);
  });
});
