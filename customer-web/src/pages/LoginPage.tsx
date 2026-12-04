import { Navigate, useSearchParams } from 'react-router';
import { useTranslation } from 'react-i18next';
import { useAuth } from '@/shared/auth/AuthProvider';
import { safeNext } from '@/shared/auth/safe-next';

/**
 * M0 placeholder. The phone + OTP flow (E01/E02/E03 through the BFF) is built
 * in M2, after M1 verifies backend connectivity, BFF, session and origin settings on the
 * shared backend. The auth client and BFF endpoints already exist.
 */
export function LoginPage() {
  const { t } = useTranslation();
  const { status, sessionEnded } = useAuth();
  const [params] = useSearchParams();
  if (status === 'authenticated') return <Navigate to={safeNext(params.get('next'))} replace />;

  return (
    <section className="card mx-auto max-w-md p-6" aria-labelledby="login-title">
      <h1 id="login-title" className="text-2xl font-bold">
        {t('loginTitle')}
      </h1>
      {sessionEnded ? (
        <p role="alert" className="mt-3 rounded-chip bg-chip p-3 text-sm">
          {t('sessionEnded')}
        </p>
      ) : null}
      <p className="mt-4 font-semibold">{t('placeholderTitle')}</p>
      <p className="mt-1 text-muted">{t('placeholderBody')}</p>
    </section>
  );
}
