import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http } from 'msw';
import { relativeTime } from '@/shared/format/format';
import { customerHandlers } from '@/test/fixtures';
import { renderApp } from '@/test/render';
import { authenticatedSession, ok, server } from '@/test/server';

const support = (over: object) =>
  http.get('*/api/v1/customer/auth/support', () =>
    ok({
      support_phone: null,
      support_whatsapp: null,
      support_email: null,
      company: { head_office_location: null, commercial_registration_details: null },
      support_phones: [],
      ...over,
    }),
  );

describe('contact information', () => {
  it('shows only what is configured, each row opening its app or copying', async () => {
    server.use(
      support({
        support_email: 'help@example.test',
        company: { head_office_location: 'Damascus', commercial_registration_details: null },
        support_phones: [
          {
            phone: '+963900000001',
            label: 'Support',
            is_whatsapp: true,
            whatsapp_url: 'https://wa.me/963900000001',
          },
        ],
      }),
    );
    renderApp('/contact', 'en');
    const links = await screen.findAllByRole('link', { name: /963900000001/ });
    expect(links.map((l) => l.getAttribute('href'))).toEqual(['tel:+963900000001', 'https://wa.me/963900000001']);
    expect(screen.getByRole('link', { name: /help@example.test/ })).toHaveAttribute('href', 'mailto:help@example.test');
    expect(screen.getByRole('button', { name: 'Copy: Head office' })).toHaveTextContent('Damascus');
    expect(screen.queryByText('Commercial Registration')).not.toBeInTheDocument();
  });

  it('says so when nothing is configured', async () => {
    server.use(support({}));
    renderApp('/contact', 'en');
    expect(await screen.findByText('No contact information yet')).toBeInTheDocument();
  });
});

describe('settings', () => {
  it('saves the chosen display currency and leads to the account deletion', async () => {
    const user = userEvent.setup();
    const sent: unknown[] = [];
    server.use(
      authenticatedSession,
      http.get('*/api/v1/customer/currencies', () =>
        ok({
          currencies: [
            { id: 1, code: 'USD', name: 'US Dollar', symbol: '$', decimals: 2, is_default: true },
            { id: 2, code: 'SYP', name: 'Syrian Pound', symbol: null, decimals: 2, is_default: false },
          ],
        }),
      ),
      http.patch('*/api/v1/customer/me', async ({ request }) => {
        sent.push(await request.json());
        return ok({ user: {} });
      }),
      ...customerHandlers,
    );
    renderApp('/account/settings', 'en');
    await user.click(await screen.findByRole('radio', { name: 'Default (USD)' }));
    await waitFor(() => expect(sent).toEqual([{ display_currency_id: 1 }]));
    expect(screen.getByRole('link', { name: 'Delete account' })).toHaveAttribute('href', '/delete-account');
  });
});

describe('relativeTime', () => {
  const t = ((key: string, o?: { count: number }) => (o ? `${key}:${o.count}` : key)) as never;
  const now = Date.parse('2026-12-31T12:00:00Z');
  it.each([
    ['2026-12-31T12:05:00Z', 'timeJustNow'],
    ['2026-12-31T11:59:30Z', 'timeJustNow'],
    ['2026-12-31T11:01:00Z', 'timeMinutesAgo:59'],
    ['2026-12-31T10:00:00Z', 'timeHoursAgo:2'],
    ['2026-12-25T11:00:00Z', 'timeDaysAgo:6'],
    ['2026-12-17T12:00:00Z', 'timeWeeksAgo:2'],
    ['2026-11-01T12:00:00Z', 'timeMonthsAgo:2'],
    ['2025-12-01T12:00:00Z', 'timeYearsAgo:1'],
  ])('%s reads %s', (at, expected) => expect(relativeTime(t, at, now)).toBe(expected));
});
