import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http } from 'msw';
import { customerHandlers } from '@/test/fixtures';
import { authenticatedSession, fail, ok, server } from '@/test/server';
import { renderApp } from '@/test/render';
import { safeNext } from '@/shared/auth/safe-next';

describe('app shell', () => {
  it('renders the Arabic landing page RTL with the app copy', async () => {
    renderApp('/');
    expect(await screen.findByRole('heading', { level: 1, name: 'كل اللي بتحبه… صار أقرب' })).toBeInTheDocument();
    expect(document.documentElement.dir).toBe('rtl');
    expect(screen.getByRole('link', { name: 'سجّل الدخول لتبدأ الطلب' })).toBeInTheDocument();
  });

  it('switches to English LTR', async () => {
    const user = userEvent.setup();
    renderApp('/');
    await screen.findByRole('heading', { level: 1 });
    await user.click(screen.getByRole('button', { name: 'English' }));
    expect(
      await screen.findByRole('heading', { level: 1, name: 'Everything you love… now closer' }),
    ).toBeInTheDocument();
    expect(document.documentElement.dir).toBe('ltr');
    expect(document.documentElement.lang).toBe('en');
  });

  it('toggles the theme on <html>', async () => {
    const user = userEvent.setup();
    renderApp('/', 'en');
    await screen.findByRole('heading', { level: 1 });
    await user.click(screen.getByRole('button', { name: 'Switch to Dark mode' }));
    expect(document.documentElement.dataset.theme).toBe('dark');
    expect(localStorage.getItem('waffrli.theme')).toBe('dark');
  });

  it('shows a 404 page for unknown routes', async () => {
    renderApp('/nope', 'en');
    expect(await screen.findByText('Page not found')).toBeInTheDocument();
  });
});

describe('route protection', () => {
  it.each(['/orders', '/cart', '/account', '/categories'])(
    'redirects anonymous visitors from %s to login',
    async (path) => {
      const { router } = renderApp(path, 'en');
      await waitFor(() => expect(router.state.location.pathname).toBe('/login'));
      expect(router.state.location.search).toBe(`?next=${encodeURIComponent(path)}`);
    },
  );

  it('lets a signed-in customer in', async () => {
    server.use(authenticatedSession, ...customerHandlers);
    const { router } = renderApp('/orders', 'en');
    const main = await screen.findByRole('main');
    expect(await within(main).findByRole('heading', { name: 'My orders' })).toBeInTheDocument();
    expect(router.state.location.pathname).toBe('/orders');
  });

  it('sends a signed-in customer from login to a safe next path only', async () => {
    server.use(authenticatedSession, ...customerHandlers);
    const { router } = renderApp('/login?next=%2Fcart', 'en');
    await waitFor(() => expect(router.state.location.pathname).toBe('/cart'));
    expect(safeNext('//evil.example')).toBe('/');
    expect(safeNext('https://evil.example')).toBe('/');
    expect(safeNext('/\\evil.example')).toBe('/');
  });

  it('shows the session-ended message after a 401 and drops the session', async () => {
    let revoked = false;
    server.use(
      http.get('*/bff/session', () => ok({ authenticated: !revoked, registrationPending: false, csrfToken: 't' })),
      http.get('*/api/v1/customer/content/faqs', () => {
        revoked = true;
        return fail(401, 'Unauthenticated');
      }),
      ...customerHandlers.filter((h) => !h.info.header.includes('content/faqs')),
    );
    const { router } = renderApp('/', 'en');
    await screen.findAllByRole('link', { name: /Notifications/ }); // session known: signed in
    await router.navigate('/faq');
    // Wait for the FAQ page itself: the home page also has an (empty) alert, and on a busy machine it
    // stays on screen for over a second while the navigation renders.
    await screen.findByRole('heading', { level: 1, name: 'Frequently asked questions' }, { timeout: 4000 });
    await screen.findByRole('alert');
    expect(await screen.findByRole('link', { name: 'Sign in' })).toBeInTheDocument();
    await router.navigate('/login');
    expect(
      await screen.findByText('Your session ended or you signed in on another device. Please sign in again.'),
    ).toBeInTheDocument();
  });
});

describe('content pages (E60/E61, public)', () => {
  it('lists FAQs as plain text', async () => {
    server.use(
      http.get('*/api/v1/customer/content/faqs', ({ request }) => {
        expect(request.headers.get('accept-language')).toBe('en');
        return ok({ faqs: [{ id: 1, question: 'How do I pay?', answer: '<b>Cash</b> on delivery' }] });
      }),
    );
    renderApp('/faq', 'en');
    expect(await screen.findByText('How do I pay?')).toBeInTheDocument();
    expect(screen.getByText('<b>Cash</b> on delivery')).toBeInTheDocument(); // never rendered as HTML
  });

  it('lists photo credits with safe links only', async () => {
    const credit = {
      image_url: '/storage/hama/illustrative/categories/hama-grills.webp',
      kind: 'store_category',
      depiction: 'illustrative',
      subject: 'hama-grills',
      title: 'Grill.jpg',
      author: '<i>Jane</i>',
      license: 'CC BY-SA 4.0',
      license_url: 'https://creativecommons.org/licenses/by-sa/4.0/',
      source_url: 'javascript:alert(1)',
      permission: null,
    };
    server.use(http.get('*/api/v1/customer/content/media-credits', () => ok({ credits: [credit] })));
    renderApp('/credits', 'en');
    expect(await screen.findByText('Grill.jpg')).toBeInTheDocument();
    expect(screen.getByText('Illustrative photo')).toBeInTheDocument();
    expect(screen.getByText('By <i>Jane</i>')).toBeInTheDocument(); // plain text
    expect(screen.getByRole('link', { name: 'CC BY-SA 4.0' })).toHaveAttribute(
      'href',
      'https://creativecommons.org/licenses/by-sa/4.0/',
    );
    expect(screen.queryByRole('link', { name: 'Original and source' })).not.toBeInTheDocument(); // not http(s)
    expect(screen.getAllByRole('link', { name: 'Photo credits' }).length).toBeGreaterThan(0); // footer link
  });

  it('shows the empty state when no photo is credited yet', async () => {
    server.use(http.get('*/api/v1/customer/content/media-credits', () => ok({ credits: [] })));
    renderApp('/credits', 'en');
    expect(await screen.findByText('No photo credits yet')).toBeInTheDocument();
  });

  it('shows the empty state when no FAQ is published', async () => {
    server.use(http.get('*/api/v1/customer/content/faqs', () => ok({ faqs: [] })));
    renderApp('/faq', 'en');
    expect(await screen.findByText('No questions published yet')).toBeInTheDocument();
  });

  it('treats terms 404 as "not published yet"', async () => {
    server.use(http.get('*/api/v1/customer/content/terms', () => fail(404, 'Not found')));
    renderApp('/terms', 'en');
    expect(await screen.findByText('The terms are not published yet')).toBeInTheDocument();
  });

  it('shows the server message and retries on failure', async () => {
    let calls = 0;
    server.use(
      http.get('*/api/v1/customer/content/terms', () => {
        calls += 1;
        return calls === 1
          ? fail(503, 'الخدمة متوقفة مؤقتاً')
          : ok({ page: { key: 'terms', title: 'Terms', body: 'Body text', version: 1, published_at: null } });
      }),
    );
    const user = userEvent.setup();
    renderApp('/terms', 'en');
    expect(await screen.findByText('الخدمة متوقفة مؤقتاً')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Try again' }));
    expect(await screen.findByText('Body text')).toBeInTheDocument();
  });
});
