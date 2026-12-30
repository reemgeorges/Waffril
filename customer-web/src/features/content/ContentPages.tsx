import { useTranslation } from 'react-i18next';
import { isApiError } from '@/shared/api/errors';
import { EmptyState, ErrorState, Skeleton } from '@/shared/ui/states';
import { useFaqs, useTerms } from './api';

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

/** Text is rendered as plain text (never as HTML). */
export function TermsPage() {
  const { t } = useTranslation();
  const query = useTerms();
  return (
    <article aria-labelledby="page-title" className="mx-auto max-w-3xl">
      <h1 id="page-title" className="text-2xl font-bold">
        {query.data?.title ?? t('contentTermsTitle')}
      </h1>
      {query.isPending ? <Loading /> : null}
      {query.isError ? (
        <ErrorState message={errorMessage(query.error, t)} onRetry={() => void query.refetch()} />
      ) : null}
      {query.isSuccess && query.data === null ? (
        <EmptyState title={t('contentTermsEmptyTitle')} body={t('contentEmptyBody')} />
      ) : null}
      {query.data ? <div className="card mt-6 whitespace-pre-line p-6 leading-relaxed">{query.data.body}</div> : null}
    </article>
  );
}

export function FaqPage() {
  const { t } = useTranslation();
  const query = useFaqs();
  return (
    <section aria-labelledby="page-title" className="mx-auto max-w-3xl">
      <h1 id="page-title" className="text-2xl font-bold">
        {t('contentFaqTitle')}
      </h1>
      {query.isPending ? <Loading /> : null}
      {query.isError ? (
        <ErrorState message={errorMessage(query.error, t)} onRetry={() => void query.refetch()} />
      ) : null}
      {query.isSuccess && query.data.length === 0 ? (
        <EmptyState title={t('contentFaqEmptyTitle')} body={t('contentEmptyBody')} />
      ) : null}
      {query.isSuccess && query.data.length > 0 ? (
        <div className="mt-6 flex flex-col gap-3">
          {query.data.map((faq) => (
            <details key={faq.id} className="card group p-4">
              <summary className="cursor-pointer font-semibold">{faq.question}</summary>
              <p className="mt-2 whitespace-pre-line text-muted">{faq.answer}</p>
            </details>
          ))}
        </div>
      ) : null}
    </section>
  );
}
