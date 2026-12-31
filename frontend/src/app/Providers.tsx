import { DirectionProvider } from '@radix-ui/react-direction';
import { QueryClientProvider, type QueryClient } from '@tanstack/react-query';
import type { ReactNode } from 'react';
import { I18nextProvider, useTranslation } from 'react-i18next';
import { eraseAttempts } from '@/features/cart/attempts';
import { AuthProvider } from '@/shared/auth/AuthProvider';
import { directionOf, i18n, isLanguage } from '@/shared/i18n';
import { RealtimeProvider } from '@/shared/realtime/RealtimeProvider';
import { ThemeProvider } from '@/shared/theme/ThemeProvider';
import { ToastProvider } from '@/shared/ui/Toast';
import { authClient, onUnauthorized, SESSION_QUERY_KEY } from './api';

function Direction({ children }: { children: ReactNode }) {
  const { i18n: instance } = useTranslation();
  const lang = isLanguage(instance.language) ? instance.language : 'ar';
  return <DirectionProvider dir={directionOf(lang)}>{children}</DirectionProvider>;
}

export function Providers({ queryClient, children }: { queryClient: QueryClient; children: ReactNode }) {
  return (
    <I18nextProvider i18n={i18n}>
      <Direction>
        <ThemeProvider>
          <QueryClientProvider client={queryClient}>
            <AuthProvider
              client={authClient}
              queryKey={SESSION_QUERY_KEY}
              subscribeUnauthorized={onUnauthorized}
              onLogout={eraseAttempts}
            >
              <ToastProvider>
                <RealtimeProvider>{children}</RealtimeProvider>
              </ToastProvider>
            </AuthProvider>
          </QueryClientProvider>
        </ThemeProvider>
      </Direction>
    </I18nextProvider>
  );
}
