import { useMutation } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { http } from '@/app/api';
import { useMe } from './api';
import { useAuth } from '@/shared/auth/AuthProvider';
import { currentLanguage } from '@/shared/i18n';
import { Icon } from '@/shared/ui/Icon';
import { PageHeader, useErrorMessage } from '@/shared/ui/kit';
import { PageSpinner, Spinner } from '@/shared/ui/states';

interface DeletionResult {
  message?: string;
  recovery_until?: string | null;
}

/**
 * 2026-12-24 (phase 5): public account deletion page (Google Play requirement).
 *
 * Identity is proven with the existing phone one-time code: an anonymous visitor signs in first
 * (`/login?next=/delete-account`), never by typing a phone number alone. The request uses the same
 * `DELETE me` as the app: the account is deactivated at once and can be recovered for 30 days by
 * signing in again; financial records are kept.
 */
export function DeleteAccountPage() {
  const { t } = useTranslation();
  const { status, logout, refresh } = useAuth();
  const errorMessage = useErrorMessage();
  const [confirmed, setConfirmed] = useState(false);
  const [done, setDone] = useState<DeletionResult | null>(null);
  // How long a deleted account can be restored, as the server says it for this customer.
  const me = useMe();
  const recoveryDays = me.data?.recovery_days;
  const remove = useMutation({
    mutationFn: () => http.delete<DeletionResult>('me'),
    onSuccess: async (result) => {
      setDone(result ?? {});
      // The server already revoked every session token: end this browser session too.
      await logout().catch(() => undefined);
    },
  });

  const until = done?.recovery_until
    ? new Intl.DateTimeFormat(currentLanguage() === 'ar' ? 'ar' : 'en', { dateStyle: 'long' }).format(
        new Date(done.recovery_until),
      )
    : null;

  return (
    <article className="mx-auto max-w-2xl">
      <PageHeader title={t('deleteAccount')} back={status === 'authenticated' ? '/account/settings' : undefined} />
      <p className="text-muted">{t('deleteAccountIntro')}</p>

      <section className="card mt-5 p-5" aria-labelledby="what-happens">
        <h2 id="what-happens" className="font-bold">
          {t('deleteAccountWhatHappens')}
        </h2>
        <ul className="mt-2 list-disc space-y-1 ps-5 text-sm leading-relaxed">
          <li>{t('deleteAccountPointDeactivated')}</li>
          <li>{recoveryDays ? t('deleteAccountRecovery', { days: recoveryDays }) : t('deleteAccountPointRecovery')}</li>
          <li>{t('deleteAccountPointDeleted')}</li>
          <li>{t('deleteAccountPointKept')}</li>
          <li>{t('deleteAccountPointWallet')}</li>
        </ul>
        <p className="mt-3 text-sm">
          <Link to="/privacy-policy" className="text-primary underline-offset-4 hover:underline">
            {t('privacyTitle')}
          </Link>
        </p>
      </section>

      {done ? (
        <section role="status" className="card mt-5 flex gap-3 p-5" aria-live="polite">
          <Icon name="check" className="mt-0.5 size-5 shrink-0 text-accent" />
          <div>
            <p className="font-bold">{t('deleteAccountDone')}</p>
            {done.message ? <p className="mt-1 text-sm">{done.message}</p> : null}
            {until ? <p className="mt-1 text-sm">{t('deleteAccountRecoverUntil', { date: until })}</p> : null}
          </div>
        </section>
      ) : status === 'loading' ? (
        <PageSpinner label={t('startupLoading')} />
      ) : status === 'error' ? (
        <section role="alert" className="card mt-5 p-5">
          <p>{t('errorNetwork')}</p>
          <button type="button" className="btn-secondary mt-3" onClick={() => void refresh()}>
            {t('retry')}
          </button>
        </section>
      ) : status === 'anonymous' ? (
        <section className="card mt-5 p-5">
          <p>{t('deleteAccountSignInFirst')}</p>
          <Link to={`/login?next=${encodeURIComponent('/delete-account')}`} className="btn-primary mt-3 inline-flex">
            {t('deleteAccountSignIn')}
          </Link>
        </section>
      ) : (
        <section className="card mt-5 p-5">
          <label className="flex items-start gap-2 text-sm">
            <input
              type="checkbox"
              className="mt-1"
              checked={confirmed}
              onChange={(e) => setConfirmed(e.target.checked)}
            />
            <span>{t('deleteAccountConfirmLabel')}</span>
          </label>
          {remove.isError ? (
            <p role="alert" className="mt-3 text-sm font-semibold text-danger">
              {errorMessage(remove.error)}
            </p>
          ) : null}
          <button
            type="button"
            disabled={!confirmed || remove.isPending}
            className="btn-danger mt-4 inline-flex items-center gap-2"
            onClick={() => remove.mutate()}
          >
            {remove.isPending ? <Spinner className="size-4" /> : <Icon name="trash" className="size-4" />}
            {t('deleteAccountButton')}
          </button>
        </section>
      )}
    </article>
  );
}
