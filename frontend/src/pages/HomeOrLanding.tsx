import { useTranslation } from 'react-i18next';
import { HomePage } from '@/features/catalog/HomePage';
import { useAuth } from '@/shared/auth/AuthProvider';
import { PageSpinner } from '@/shared/ui/states';
import { LandingPage } from './LandingPage';

/** `/`: the public landing page for visitors, Home for signed-in customers. */
export function HomeOrLanding() {
  const { status } = useAuth();
  const { t } = useTranslation();
  if (status === 'loading') return <PageSpinner label={t('startupLoading')} />;
  return status === 'authenticated' ? <HomePage /> : <LandingPage />;
}
