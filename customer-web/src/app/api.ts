import { QueryClient } from '@tanstack/react-query';
import { isApiError } from '@/shared/api/errors';
import { createHttpClient } from '@/shared/api/http';
import { createAuthClient, getCsrfToken } from '@/shared/auth/auth-client';
import { currentLanguage } from '@/shared/i18n';

export const SESSION_QUERY_KEY = ['bff', 'session'] as const;
/** First key segment of public (no-session) queries; kept when a session ends. */
export const PUBLIC_QUERY = 'public';

type UnauthorizedListener = () => void;
const unauthorizedListeners = new Set<UnauthorizedListener>();

export function onUnauthorized(listener: UnauthorizedListener): () => void {
  unauthorizedListeners.add(listener);
  return () => unauthorizedListeners.delete(listener);
}

export const http = createHttpClient({
  getLanguage: currentLanguage,
  getCsrfToken,
  onUnauthorized: () => unauthorizedListeners.forEach((l) => l()),
});

export const authClient = createAuthClient(http);

export function createQueryClient(): QueryClient {
  return new QueryClient({
    defaultOptions: {
      queries: {
        staleTime: 30_000,
        refetchOnWindowFocus: false,
        // Retry network/5xx once; never retry 4xx business answers or 401.
        retry: (count, error) =>
          count < 1 && isApiError(error) && (error.kind === 'network' || error.kind === 'server'),
      },
      mutations: { retry: false },
    },
  });
}
