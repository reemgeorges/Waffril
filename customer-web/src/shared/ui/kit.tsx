import type { UseInfiniteQueryResult, UseQueryResult } from '@tanstack/react-query';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { isApiError } from '../api/errors';
import { Icon, type IconName } from './Icon';
import { EmptyState, ErrorState, Skeleton, Spinner } from './states';

/** The message to show for a failed request: the server's localized text when it gave one. */
// eslint-disable-next-line react-refresh/only-export-components
export function useErrorMessage() {
  const { t } = useTranslation();
  return (error: unknown): string => {
    if (isApiError(error)) {
      if (error.kind === 'network') return t('errorNetwork');
      if (error.kind === 'rateLimited') return error.serverMessage ?? t('errorRateLimited');
      if (error.kind === 'server') return t('errorGeneric');
      if (error.kind === 'validation' && error.fieldErrors) {
        const first = Object.values(error.fieldErrors)[0]?.[0];
        if (first) return first;
      }
      return error.serverMessage ?? t('errorGeneric');
    }
    return t('errorGeneric');
  };
}

export function PageHeader({
  title,
  eyebrow,
  subtitle,
  back,
  actions,
}: {
  title: string;
  eyebrow?: string | undefined;
  subtitle?: string | undefined;
  back?: string | true | undefined;
  actions?: ReactNode;
}) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  return (
    <div className="mb-5 flex items-start gap-2">
      {back ? (
        <button
          type="button"
          className="btn-ghost -ms-2 mt-0.5"
          aria-label={t('back')}
          onClick={() => (back === true ? void navigate(-1) : void navigate(back))}
        >
          <Icon name="back" />
        </button>
      ) : null}
      <div className="min-w-0 flex-1">
        {eyebrow ? <p className="text-sm font-semibold text-accent">{eyebrow}</p> : null}
        <h1 className="text-2xl font-bold break-words">{title}</h1>
        {subtitle ? <p className="mt-1 text-muted">{subtitle}</p> : null}
      </div>
      {actions ? <div className="flex shrink-0 items-center gap-1">{actions}</div> : null}
    </div>
  );
}

/** Standard loading / error / empty / data rendering for one query. */
export function QueryView<T>({
  query,
  loading,
  empty,
  isEmpty,
  children,
}: {
  query: UseQueryResult<T>;
  loading?: ReactNode;
  empty?: ReactNode;
  isEmpty?: (data: T) => boolean;
  children: (data: T) => ReactNode;
}) {
  const message = useErrorMessage();
  if (query.isPending) return <>{loading ?? <ListSkeleton />}</>;
  if (query.isError) return <ErrorState message={message(query.error)} onRetry={() => void query.refetch()} />;
  if (empty && isEmpty?.(query.data)) return <>{empty}</>;
  return <>{children(query.data)}</>;
}

export function ListSkeleton({ rows = 4, className = 'h-20' }: { rows?: number; className?: string }) {
  return (
    <div className="flex flex-col gap-3" aria-hidden="true">
      {Array.from({ length: rows }, (_, i) => (
        <Skeleton key={i} className={className} />
      ))}
    </div>
  );
}

export function LoadMore({ query }: { query: UseInfiniteQueryResult<unknown> }) {
  const { t } = useTranslation();
  if (!query.hasNextPage && !query.isFetchNextPageError) return null;
  return (
    <div className="mt-4 flex flex-col items-center gap-2">
      {query.isFetchNextPageError ? (
        <p role="alert" className="text-sm text-danger">
          {t('loadMoreFailed')}
        </p>
      ) : null}
      <button
        type="button"
        className="btn-secondary"
        disabled={query.isFetchingNextPage}
        onClick={() => void query.fetchNextPage()}
      >
        {query.isFetchingNextPage ? <Spinner className="size-4" /> : null}
        {query.isFetchNextPageError ? t('retry') : t('loadMore')}
      </button>
    </div>
  );
}

/** Image with a branded placeholder (no broken-image icon). */
export function Img({
  src,
  alt,
  className = '',
  icon = 'store',
}: {
  src: string | null | undefined;
  alt: string;
  className?: string;
  icon?: IconName;
}) {
  const [failed, setFailed] = useState(false);
  if (!src || failed) {
    return (
      <div
        className={`flex items-center justify-center bg-chip text-accent ${className}`}
        role={alt ? 'img' : undefined}
        aria-label={alt || undefined}
      >
        <Icon name={icon} className="size-1/3 max-h-10 max-w-10" />
      </div>
    );
  }
  return (
    <img
      src={src}
      alt={alt}
      loading="lazy"
      decoding="async"
      onError={() => setFailed(true)}
      className={`object-cover ${className}`}
    />
  );
}

export function Chip({
  children,
  tone = 'default',
}: {
  children: ReactNode;
  tone?: 'default' | 'gold' | 'danger' | 'muted' | 'success';
}) {
  const tones = {
    default: 'bg-chip text-accent',
    gold: 'bg-gold text-on-gold',
    danger: 'bg-danger/12 text-danger',
    muted: 'bg-line text-muted',
    success: 'bg-accent/15 text-accent',
  } as const;
  return (
    <span
      className={`inline-flex items-center gap-1 rounded-chip px-2 py-0.5 text-xs font-semibold whitespace-nowrap ${tones[tone]}`}
    >
      {children}
    </span>
  );
}

export function SectionTitle({ title, action }: { title: string; action?: { to: string; label: string } }) {
  return (
    <div className="mb-3 flex items-center justify-between gap-2">
      <h2 className="text-lg font-bold">{title}</h2>
      {action ? (
        <Link to={action.to} className="flex items-center gap-1 text-sm font-semibold text-accent">
          {action.label}
          <Icon name="chevron" className="size-4" />
        </Link>
      ) : null}
    </div>
  );
}

export function SummaryRow({
  label,
  value,
  strong = false,
  tone,
}: {
  label: string;
  value: string;
  strong?: boolean;
  tone?: 'success';
}) {
  if (!value) return null;
  return (
    <div className={`flex items-baseline justify-between gap-3 ${strong ? 'text-lg font-bold' : ''}`}>
      <dt className={strong ? '' : 'text-muted'}>{label}</dt>
      <dd className={tone === 'success' ? 'font-semibold text-accent' : 'font-semibold'}>{value}</dd>
    </div>
  );
}

export { EmptyState };
