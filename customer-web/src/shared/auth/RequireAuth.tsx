import type { ReactNode } from 'react';
import { Navigate, useLocation } from 'react-router';
import { useTranslation } from 'react-i18next';
import { ErrorState, PageSpinner } from '../ui/states';
import { useAuth } from './AuthProvider';

export function RequireAuth({ children }: { children: ReactNode }) {
  const { status, refresh } = useAuth();
  const location = useLocation();
  const { t } = useTranslation();

  if (status === 'loading') return <PageSpinner label={t('startupLoading')} />;
  if (status === 'error') return <ErrorState message={t('errorNetwork')} onRetry={() => void refresh()} />;
  if (status === 'anonymous') {
    const next = `${location.pathname}${location.search}`;
    return <Navigate to={`/login?next=${encodeURIComponent(next)}`} replace />;
  }
  return <>{children}</>;
}
