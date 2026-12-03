import type { HttpClient } from '../api/http';

/**
 * Auth through the BFF (option B). The browser never receives a Sanctum or
 * registration token: `/bff/auth/*` keeps them server-side and only returns
 * the outcome. The CSRF token is held in memory (and mirrored in the
 * non-HttpOnly CSRF cookie the BFF sets for double-submit).
 */
export interface SessionState {
  authenticated: boolean;
  registrationPending: boolean;
}

export interface OtpRequestResult {
  expires_in: number;
  resend_in: number;
  channel?: string;
  message?: string;
}

export type VerifyResult =
  { status: 'logged_in'; user: unknown } | { status: 'registration_required'; expires_in: number };

let csrfToken: string | null = null;

export function getCsrfToken(): string | null {
  return csrfToken;
}

/** Test helper / reset on sign-out. */
export function setCsrfToken(token: string | null): void {
  csrfToken = token;
}

export function createAuthClient(http: HttpClient) {
  return {
    async getSession(): Promise<SessionState> {
      const data = await http.bff<{ authenticated: boolean; registrationPending: boolean; csrfToken: string }>(
        'GET',
        'session',
      );
      csrfToken = data.csrfToken;
      return {
        authenticated: Boolean(data.authenticated),
        registrationPending: Boolean(data.registrationPending),
      };
    },
    /** E01 — public; no token involved, so it goes through the plain proxy. */
    requestOtp(phone: string) {
      return http.post<OtpRequestResult>('auth/otp/request', { phone });
    },
    /** E04 — account recovery (pending deletion). */
    requestRecovery(phone: string) {
      return http.post<OtpRequestResult>('auth/recovery/request', { phone });
    },
    /** E02 via the BFF. */
    verifyOtp(phone: string, code: string) {
      return http.bff<VerifyResult>('POST', 'auth/otp/verify', { phone, code });
    },
    /** E05 via the BFF. */
    verifyRecovery(phone: string, code: string) {
      return http.bff<VerifyResult>('POST', 'auth/recovery/verify', { phone, code });
    },
    /** E03 via the BFF (registration token injected server-side). */
    register(input: { first_name: string; last_name: string; language: 'ar' | 'en' }) {
      return http.bff<VerifyResult>('POST', 'auth/register', input);
    },
    /** E06 via the BFF; always clears the browser session. */
    logout() {
      return http.bff<null>('POST', 'auth/logout');
    },
  };
}

export type AuthClient = ReturnType<typeof createAuthClient>;
