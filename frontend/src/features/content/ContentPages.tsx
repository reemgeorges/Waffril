import { SupportContactsCard } from './SupportContacts';
import { useTranslation } from 'react-i18next';
import { isApiError } from '@/shared/api/errors';
import { useAuth } from '@/shared/auth/AuthProvider';
import { formatDate } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Icon } from '@/shared/ui/Icon';
import { Img, PageHeader } from '@/shared/ui/kit';
import { EmptyState, ErrorState, Skeleton } from '@/shared/ui/states';
import { type MediaCredit, type Terms, useFaqs, useMediaCredits, usePrivacy, useTerms } from './api';

function errorMessage(error: unknown, t: (k: string) => string): string {
  if (isApiError(error) && error.kind === 'network') return t('errorNetwork');
  if (isApiError(error) && error.serverMessage) return error.serverMessage;
  return t('errorGeneric');
}

function Loading() {
  return (
    <div className="mt-6 flex flex-col gap-3" aria-hidden="true">
      <Skeleton className="h-6 w-2/3" />
      <Skeleton className="h-24" />
      <Skeleton className="h-24" />
    </div>
  );
}

/** The app's green header; signed in, the arrow goes back to the account. */
export function ContentHeader({ title, eyebrow }: { title: string; eyebrow?: string }) {
  const { status } = useAuth();
  return <PageHeader title={title} eyebrow={eyebrow} back={status === 'authenticated' ? '/account' : undefined} />;
}

/** One published text: its title, its date and the text itself (always plain text, never HTML). */
function PublishedText({ page }: { page: Terms }) {
  const { t } = useTranslation();
  return (
    <div className="card relative -mt-10 rounded-[20px] p-5">
      <h2 className="text-lg font-bold">{page.title}</h2>
      {page.published_at ? (
        <p className="mt-0.5 text-xs text-muted">
          {t('contentUpdatedOn', { date: formatDate(page.published_at, currentLanguage()) })}
        </p>
      ) : null}
      <div className="mt-3 leading-relaxed break-words whitespace-pre-line">{page.body}</div>
    </div>
  );
}

/** Text is rendered as plain text (never as HTML). */
export function TermsPage() {
  const { t } = useTranslation();
  const query = useTerms();
  return (
    <article className="mx-auto max-w-3xl">
      <ContentHeader title={t('contentTermsTitle')} />
      {query.isPending ? <Loading /> : null}
      {query.isError ? (
        <ErrorState message={errorMessage(query.error, t)} onRetry={() => void query.refetch()} />
      ) : null}
      {query.isSuccess && query.data === null ? (
        <EmptyState title={t('contentTermsEmptyTitle')} body={t('contentEmptyBody')} />
      ) : null}
      {query.data ? <PublishedText page={query.data} /> : null}
    </article>
  );
}

/** 2026-12-24 (phase 5): the published privacy policy (admin-managed content page `privacy`). */
export function PrivacyPolicyPage() {
  const { t } = useTranslation();
  const query = usePrivacy();
  return (
    <article className="mx-auto max-w-3xl">
      <ContentHeader title={t('privacyTitle')} />
      {query.isPending ? <Loading /> : null}
      {query.isError ? (
        <ErrorState message={errorMessage(query.error, t)} onRetry={() => void query.refetch()} />
      ) : null}
      {query.isSuccess && query.data === null ? (
        <EmptyState title={t('privacyEmptyTitle')} body={t('contentEmptyBody')} />
      ) : null}
      {query.data ? <PublishedText page={query.data} /> : null}
    </article>
  );
}

export function FaqPage() {
  const { t } = useTranslation();
  const query = useFaqs();
  return (
    <section className="mx-auto max-w-3xl">
      <ContentHeader title={t('contentFaqTitle')} />
      {query.isPending ? <Loading /> : null}
      {query.isError ? (
        <ErrorState message={errorMessage(query.error, t)} onRetry={() => void query.refetch()} />
      ) : null}
      {query.isSuccess && query.data.length === 0 ? (
        <EmptyState title={t('contentFaqEmptyTitle')} body={t('contentEmptyBody')} />
      ) : null}
      {query.isSuccess && query.data.length > 0 ? (
        <div className="relative -mt-10 flex flex-col gap-2">
          {query.data.map((faq) => (
            <details key={faq.id} className="card group rounded-[20px] p-4">
              <summary className="flex cursor-pointer list-none items-center gap-3 font-semibold [&::-webkit-details-marker]:hidden">
                <span className="flex-1">{faq.question}</span>
                <Icon
                  name="chevron"
                  className="size-4 text-muted rotate-90 group-open:-rotate-90 rtl:-rotate-90 rtl:group-open:rotate-90"
                />
              </summary>
              <p className="mt-2 whitespace-pre-line text-muted">{faq.answer}</p>
            </details>
          ))}
        </div>
      ) : null}
      <SupportContactsCard />
    </section>
  );
}

/** Only http(s) links are rendered as links; anything else stays plain text. */
function safeUrl(url: string | null): string | null {
  return url && /^https?:\/\//i.test(url) ? url : null;
}

function CreditCard({ credit }: { credit: MediaCredit }) {
  const { t } = useTranslation();
  const source = safeUrl(credit.source_url);
  const license = safeUrl(credit.license_url);
  return (
    <li className="card flex gap-4 p-4">
      <Img src={credit.image_url} alt="" icon="tag" className="size-20 shrink-0 rounded-chip" />
      <div className="min-w-0 text-sm leading-relaxed">
        <p className="font-semibold break-words">{credit.title ?? credit.subject ?? ''}</p>
        <p className="text-muted">{credit.depiction === 'actual' ? t('creditsActual') : t('creditsIllustrative')}</p>
        {credit.author ? <p>{t('creditsAuthor', { author: credit.author })}</p> : null}
        {credit.license ? (
          <p>
            {t('creditsLicense')}{' '}
            {license ? (
              <a href={license} target="_blank" rel="noopener noreferrer" className="underline">
                {credit.license}
              </a>
            ) : (
              credit.license
            )}
          </p>
        ) : null}
        {credit.permission ? <p>{t('creditsPermission', { permission: credit.permission })}</p> : null}
        {source ? (
          <a href={source} target="_blank" rel="noopener noreferrer" className="underline break-all">
            {t('creditsSource')}
          </a>
        ) : null}
      </div>
    </li>
  );
}

/** Attribution of catalogue photos, as their licences (CC BY / CC BY-SA) require. */
export function CreditsPage() {
  const { t } = useTranslation();
  const query = useMediaCredits();
  return (
    <section className="mx-auto max-w-3xl">
      <ContentHeader title={t('creditsTitle')} />
      <p className="mt-2 text-muted">{t('creditsIntro')}</p>
      {query.isPending ? <Loading /> : null}
      {query.isError ? (
        <ErrorState message={errorMessage(query.error, t)} onRetry={() => void query.refetch()} />
      ) : null}
      {query.isSuccess && query.data.length === 0 ? (
        <EmptyState title={t('creditsEmptyTitle')} body={t('contentEmptyBody')} />
      ) : null}
      {query.isSuccess && query.data.length > 0 ? (
        <ul className="mt-6 flex flex-col gap-3">
          {query.data.map((credit) => (
            <CreditCard key={credit.image_url} credit={credit} />
          ))}
        </ul>
      ) : null}
    </section>
  );
}
