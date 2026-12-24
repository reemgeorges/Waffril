import type { FieldErrors } from './envelope';

/** Failure kinds from handoff 04 §1.2 (mapped from the real status). */
export type ApiErrorKind =
  | 'unauthorized' // 401: session ended
  | 'validation' // 400 (first message) or 422 with field errors
  | 'business' // 404/409/422 without errors/503: show `message`
  | 'rateLimited' // 429
  | 'forbidden' // 403 (incl. BFF CSRF refusal)
  | 'server' // >= 500 (not 503)
  | 'network'; // no response / timeout / offline

export class ApiError extends Error {
  override readonly name = 'ApiError';

  constructor(
    readonly kind: ApiErrorKind,
    readonly status: number | null,
    /** Localized server message (safe to show); null when none was given. */
    readonly serverMessage: string | null,
    readonly fieldErrors: FieldErrors | null = null,
    /** Seconds from `Retry-After` on 429. */
    readonly retryAfter: number | null = null,
    /** Optional stable `error_code` of the backend (2026-12-24). */
    readonly code: string | null = null,
  ) {
    super(serverMessage ?? `API ${kind}${status ? ` (${status})` : ''}`);
  }
}

export function kindForStatus(status: number, hasFieldErrors: boolean): ApiErrorKind {
  if (status === 401) return 'unauthorized';
  if (status === 403) return 'forbidden';
  if (status === 429) return 'rateLimited';
  if (status === 400) return 'validation';
  if (status === 422) return hasFieldErrors ? 'validation' : 'business';
  if (status === 503) return 'business';
  if (status >= 500) return 'server';
  return 'business';
}

export function isApiError(error: unknown): error is ApiError {
  return error instanceof ApiError;
}
