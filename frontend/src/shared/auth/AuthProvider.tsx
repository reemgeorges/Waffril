import { useQuery, useQueryClient } from '@tanstack/react-query';
import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import type { AuthClient, SessionState } from './auth-client';

type AuthStatus = 'loading' | 'authenticated' | 'anonymous' | 'error';

interface AuthContextValue {
  status: AuthStatus;
  session: SessionState | null;
  /** True after the server ended the session (401): show `sessionEnded` on the login page. */
  sessionEnded: boolean;
  acknowledgeSessionEnded: () => void;
  refresh: () => Promise<unknown>;
  logout: () => Promise<void>;
}

const AuthContext = createContext<AuthContextValue | null>(null);

interface Props {
  client: AuthClient;
  queryKey: readonly unknown[];
  subscribeUnauthorized: (listener: () => void) => () => void;
  /** The customer signed out themselves: erase what only this account may use. */
  onLogout?: () => void;
  children: ReactNode;
}

export function AuthProvider({ client, queryKey, subscribeUnauthorized, onLogout, children }: Props) {
  const queryClient = useQueryClient();
  const [sessionEnded, setSessionEnded] = useState(false);
  const query = useQuery({ queryKey, queryFn: () => client.getSession(), staleTime: 5 * 60_000, retry: 1 });

  useEffect(
    () =>
      subscribeUnauthorized(() => {
        const current = queryClient.getQueryData<SessionState>(queryKey);
        if (current?.authenticated) setSessionEnded(true);
        queryClient.setQueryData<SessionState>(queryKey, { authenticated: false, registrationPending: false });
        // Drop every cached customer response from the ended session (public content stays).
        queryClient.removeQueries({
          predicate: (q) => q.queryKey[0] !== queryKey[0] && q.queryKey[0] !== 'public',
        });
      }),
    [subscribeUnauthorized, queryClient, queryKey],
  );

  const logout = useCallback(async () => {
    try {
      await client.logout();
    } finally {
      onLogout?.();
      queryClient.clear();
      await queryClient.fetchQuery({ queryKey, queryFn: () => client.getSession() });
    }
  }, [client, queryClient, queryKey, onLogout]);

  const status: AuthStatus = query.isPending
    ? 'loading'
    : query.isError
      ? 'error'
      : query.data?.authenticated
        ? 'authenticated'
        : 'anonymous';

  const value = useMemo<AuthContextValue>(
    () => ({
      status,
      session: query.data ?? null,
      sessionEnded,
      acknowledgeSessionEnded: () => setSessionEnded(false),
      refresh: () => query.refetch(),
      logout,
    }),
    [status, query, sessionEnded, logout],
  );
  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

// eslint-disable-next-line react-refresh/only-export-components
export function useAuth(): AuthContextValue {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error('useAuth must be used inside AuthProvider');
  return ctx;
}
