import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http } from 'msw';
import { customerHandlers } from '@/test/fixtures';
import { renderApp } from '@/test/render';
import { fail, ok, server } from '@/test/server';

/**
 * Login flow against MSW only. The code values are arbitrary test input to a
 * mocked BFF; the website has no OTP bypass and never calls a dev endpoint.
 */
interface Session {
  authenticated: boolean;
  registrationPending: boolean;
}

function authBackend(verify: (body: { phone: string; code: string }) => Response, session: Session) {
  const calls = {
    otpRequest: [] as unknown[],
    verify: [] as unknown[],
    recovery: [] as unknown[],
    register: [] as unknown[],
  };
  server.use(
    http.get('*/bff/session', () => ok({ ...session, csrfToken: 'test-csrf' })),
    http.post('*/api/v1/customer/auth/otp/request', async ({ request }) => {
      calls.otpRequest.push(await request.json());
      return ok({ expires_in: 300, resend_in: 60, channel: 'sms' });
    }),
    http.post('*/api/v1/customer/auth/recovery/request', async ({ request }) => {
      calls.recovery.push(await request.json());
      return ok({ expires_in: 300, resend_in: 60 });
    }),
    http.post('*/bff/auth/otp/verify', async ({ request }) => {
      const body = (await request.json()) as { phone: string; code: string };
      calls.verify.push(body);
      return verify(body);
    }),
    http.post('*/bff/auth/recovery/verify', async ({ request }) => {
      calls.verify.push(await request.json());
      session.authenticated = true;
      return ok({ status: 'logged_in', user: {} });
    }),
    http.post('*/bff/auth/register', async ({ request }) => {
      calls.register.push(await request.json());
      session.authenticated = true;
      session.registrationPending = false;
      return ok({ status: 'logged_in', user: {} });
    }),
    ...customerHandlers,
  );
  return calls;
}

async function requestCode(user: ReturnType<typeof userEvent.setup>) {
  await user.type(await screen.findByLabelText('Mobile number'), '0912 345 678');
  await user.click(screen.getByRole('button', { name: 'Send verification code' }));
  return screen.findByLabelText('Verification code');
}

describe('login', () => {
  it('normalizes the phone, auto-submits six digits and returns to next', async () => {
    const user = userEvent.setup();
    const session = { authenticated: false, registrationPending: false };
    const calls = authBackend(() => {
      session.authenticated = true;
      return ok({ status: 'logged_in', user: {} });
    }, session);
    const { router } = renderApp('/login?next=%2Forders', 'en');
    const code = await requestCode(user);
    expect(calls.otpRequest).toEqual([{ phone: '+963912345678' }]);
    expect(screen.getByText(/Resend in/)).toBeInTheDocument();
    await user.type(code, '123456');
    await waitFor(() => expect(router.state.location.pathname).toBe('/orders'));
    expect(calls.verify).toEqual([{ phone: '+963912345678', code: '123456' }]);
    // Nothing auth-related is stored in the browser: only UI preferences.
    const keys = Object.keys(localStorage).concat(Object.keys(sessionStorage));
    expect(keys.filter((k) => /token|auth|session/i.test(k))).toEqual([]);
  });

  it('keeps the customer on the code step with the server message on a wrong code', async () => {
    const user = userEvent.setup();
    authBackend(() => fail(422, 'The code is invalid.'), { authenticated: false, registrationPending: false });
    renderApp('/login', 'en');
    const code = await requestCode(user);
    await user.type(code, '000000');
    expect(await screen.findByText('The code is invalid.')).toBeInTheDocument();
    expect(code).toHaveValue('');
  });

  it('offers recovery on 409 and signs in through the recovery endpoints', async () => {
    const user = userEvent.setup();
    const calls = authBackend(() => fail(409, 'Account pending deletion.'), {
      authenticated: false,
      registrationPending: false,
    });
    const { router } = renderApp('/login', 'en');
    await user.type(await requestCode(user), '111111');
    await user.click(await screen.findByRole('button', { name: 'Recover account' }));
    expect(calls.recovery).toEqual([{ phone: '+963912345678' }]);
    await user.type(await screen.findByLabelText('Verification code'), '222222');
    await waitFor(() => expect(router.state.location.pathname).toBe('/'));
  });

  it('shows the server message instead of recovery when the account is closed for good', async () => {
    const user = userEvent.setup();
    const calls = authBackend(() => fail(409, 'This account is closed. Contact support.', 'account_closed'), {
      authenticated: false,
      registrationPending: false,
    });
    renderApp('/login', 'en');
    await user.type(await requestCode(user), '111111');
    expect(await screen.findByText('This account is closed. Contact support.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Recover account' })).not.toBeInTheDocument();
    expect(calls.recovery).toEqual([]);
  });

  it('asks for names when registration is required and registers through the BFF', async () => {
    const user = userEvent.setup();
    const session = { authenticated: false, registrationPending: false };
    const calls = authBackend(() => {
      session.registrationPending = true;
      return ok({ status: 'registration_required', expires_in: 600 });
    }, session);
    const { router } = renderApp('/login?next=%2Fcart', 'en');
    await user.type(await requestCode(user), '333333');
    await user.type(await screen.findByLabelText('First name'), 'Rana');
    await user.type(screen.getByLabelText('Last name'), 'Haddad');
    await user.click(screen.getByRole('button', { name: 'Save and continue' }));
    await waitFor(() => expect(router.state.location.pathname).toBe('/cart'));
    expect(calls.register).toEqual([{ first_name: 'Rana', last_name: 'Haddad', language: 'en' }]);
  });

  it('rejects an invalid phone without calling the API', async () => {
    const user = userEvent.setup();
    const calls = authBackend(() => ok({}), { authenticated: false, registrationPending: false });
    renderApp('/login', 'en');
    await user.type(await screen.findByLabelText('Mobile number'), '12');
    await user.click(screen.getByRole('button', { name: 'Send verification code' }));
    expect(await screen.findByText(/Syrian mobile number/i)).toBeInTheDocument();
    expect(calls.otpRequest).toHaveLength(0);
  });

  it('accepts Syrian mobiles only: foreign numbers and landlines never reach the API', async () => {
    const user = userEvent.setup();
    const calls = authBackend(() => ok({}), { authenticated: false, registrationPending: false });
    renderApp('/login', 'en');
    const input = await screen.findByLabelText('Mobile number');
    for (const number of ['+44 20 7946 0958', '011 234 5678']) {
      await user.clear(input);
      await user.type(input, number);
      await user.click(screen.getByRole('button', { name: 'Send verification code' }));
      expect(await screen.findByText(/Syrian mobile number/i)).toBeInTheDocument();
    }
    expect(calls.otpRequest).toHaveLength(0);
    expect(screen.queryByRole('combobox', { name: /country/i })).not.toBeInTheDocument();
  });
});
