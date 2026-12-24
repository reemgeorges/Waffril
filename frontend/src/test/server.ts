import { http, HttpResponse } from 'msw';
import { setupServer } from 'msw/node';

export const ok = (data: unknown) => HttpResponse.json({ data, status: true, error: null, statusCode: 200 });
export const fail = (status: number, error: string, errorCode?: string) =>
  HttpResponse.json(
    { data: null, status: false, error, statusCode: status, ...(errorCode ? { error_code: errorCode } : {}) },
    { status },
  );

export const anonymousSession = http.get('*/bff/session', () =>
  ok({ authenticated: false, registrationPending: false, csrfToken: 'test-csrf' }),
);
export const authenticatedSession = http.get('*/bff/session', () =>
  ok({ authenticated: true, registrationPending: false, csrfToken: 'test-csrf' }),
);

/** Realtime is not configured in tests: pages fall back to polling. */
export const noRealtime = http.get('*/bff/config', () => ok({ reverb: null }));

export const server = setupServer(anonymousSession, noRealtime);
