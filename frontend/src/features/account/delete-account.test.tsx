import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http } from 'msw';
import { customerHandlers } from '@/test/fixtures';
import { renderApp } from '@/test/render';
import { authenticatedSession, fail, ok, server } from '@/test/server';

describe('public account deletion page (2026-12-24)', () => {
  it('asks an anonymous visitor to sign in with a one-time code first', async () => {
    renderApp('/delete-account');
    const link = await screen.findByRole('link', { name: 'سجّل الدخول للمتابعة' });
    expect(link).toHaveAttribute('href', '/login?next=%2Fdelete-account');
    expect(screen.queryByRole('button', { name: 'احذف حسابي' })).not.toBeInTheDocument();
  });

  it('deletes only after explicit confirmation and shows the recovery date', async () => {
    const user = userEvent.setup();
    let deletes = 0;
    server.use(
      authenticatedSession,
      ...customerHandlers,
      http.delete('*/api/v1/customer/me', () => {
        deletes++;
        return ok({ message: 'تم استلام الطلب.', recovery_until: '2027-01-23T10:00:00+00:00' });
      }),
      http.post('*/bff/auth/logout', () => ok(null)),
    );
    renderApp('/delete-account');
    const button = await screen.findByRole('button', { name: 'احذف حسابي' });
    expect(button).toBeDisabled();
    await user.click(screen.getByRole('checkbox'));
    await user.click(button);
    expect(await screen.findByText('تم استلام طلب حذف حسابك')).toBeVisible();
    await waitFor(() => expect(deletes).toBe(1));
    // Inside the page: the footer shows the current year, which may be the same one.
    expect(within(screen.getByRole('main')).getByText(/2027/)).toBeVisible();
  });

  it('keeps the account and shows the server error when deletion fails', async () => {
    const user = userEvent.setup();
    server.use(
      authenticatedSession,
      ...customerHandlers,
      http.delete('*/api/v1/customer/me', () => fail(409, 'لا يمكن الآن.')),
    );
    renderApp('/delete-account');
    await user.click(await screen.findByRole('checkbox'));
    await user.click(screen.getByRole('button', { name: 'احذف حسابي' }));
    expect(await screen.findByText('لا يمكن الآن.')).toBeVisible();
    expect(screen.getByRole('button', { name: 'احذف حسابي' })).toBeVisible();
  });
});
