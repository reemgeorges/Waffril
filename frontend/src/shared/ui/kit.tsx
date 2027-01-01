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

/**
 * The app's inner-page header (BrandHeaderScaffold + BrandHeaderPainter): deep emerald with a soft
 * lighter glow, thin flowing gold curves and a gold-edged wave into the page; a gold eyebrow over a
 * large white title, an optional caption under it and actions at the end edge.
 */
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
    <div className="relative -mx-4 -mt-6 mb-5 overflow-hidden px-4 pt-5 pb-12 text-on-hero sm:mx-0 sm:mt-0 sm:rounded-t-[22px] sm:px-6">
      <BrandHeaderArt />
      <div className={`relative flex gap-2 ${subtitle ? 'items-start' : 'items-center'}`}>
        {back ? (
          <button
            type="button"
            className={`btn-ghost -ms-2 text-on-hero hover:bg-white/10 ${subtitle ? 'mt-3' : ''}`}
            aria-label={t('back')}
            onClick={() => (back === true ? void navigate(-1) : void navigate(back))}
          >
            <Icon name="back" />
          </button>
        ) : null}
        <div className="min-w-0 flex-1 pt-1">
          {eyebrow ? <p className="truncate text-sm font-semibold text-gold">{eyebrow}</p> : null}
          <h1 className="text-[22px] leading-tight font-bold break-words sm:text-2xl">{title}</h1>
          {subtitle ? <p className="mt-1 text-sm text-on-hero/80">{subtitle}</p> : null}
        </div>
        {actions ? <div className="header-actions flex shrink-0 items-center gap-1 text-on-hero">{actions}</div> : null}
      </div>
    </div>
  );
}

/** The app's small gold "PLUS" tag next to a PLUS line. */
export function PlusTag() {
  return (
    <span
      aria-hidden="true"
      dir="ltr"
      className="inline-flex items-center gap-0.5 rounded-[6px] bg-gold px-1.5 text-[9.5px] leading-[1.4] font-bold text-on-gold"
    >
      <Icon name="crown" className="size-2.5" />
      PLUS
    </span>
  );
}

/** Decorative header art (not mirrored in RTL, as in the app). */
function BrandHeaderArt() {
  return (
    <svg
      aria-hidden="true"
      className="pointer-events-none absolute inset-0 size-full"
      viewBox="0 0 400 140"
      preserveAspectRatio="none"
    >
      <defs>
        <clipPath id="wf-header-shape">
          <path d="M0 0H400V110C280 142 136 88 0 120Z" />
        </clipPath>
      </defs>
      <path d="M0 0H400V110C280 142 136 88 0 120Z" fill="var(--wf-hero)" />
      <g clipPath="url(#wf-header-shape)">
        <circle cx="48" cy="7" r="192" fill="color-mix(in srgb, var(--wf-hero) 68%, var(--wf-primary))" opacity="0.4" />
        <path
          d="M112 -6C168 59 312 11 408 64"
          fill="none"
          stroke="var(--wf-gold)"
          strokeOpacity="0.32"
          strokeWidth="1.1"
          vectorEffect="non-scaling-stroke"
        />
        <path
          d="M-8 87C120 31 248 109 408 34"
          fill="none"
          stroke="var(--wf-gold)"
          strokeOpacity="0.2"
          strokeWidth="1.1"
          vectorEffect="non-scaling-stroke"
        />
      </g>
      <path
        d="M400 110C280 142 136 88 0 120"
        fill="none"
        stroke="var(--wf-gold)"
        strokeOpacity="0.45"
        strokeWidth="1.2"
        vectorEffect="non-scaling-stroke"
      />
    </svg>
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
  src: full,
  thumb,
  fallback,
  alt,
  className = '',
  icon = 'store',
}: {
  src: string | null | undefined;
  /** The server's small copy, tried first in lists; the full image is the fallback. */
  thumb?: string | null | undefined;
  /** Another picture, when this one is missing or fails to load. */
  fallback?: string | null | undefined;
  alt: string;
  className?: string;
  icon?: IconName;
}) {
  const [failed, setFailed] = useState<readonly string[]>([]);
  const src = [thumb, full, fallback].find((url) => url && !failed.includes(url));
  if (!src) {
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
      onError={() => setFailed((list) => [...list, src])}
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
  strike = false,
  suffix,
}: {
  label: string;
  value: string;
  strong?: boolean;
  tone?: 'success';
  strike?: boolean;
  suffix?: ReactNode;
}) {
  if (!value) return null;
  return (
    <div className={`flex items-baseline justify-between gap-3 ${strong ? 'text-lg font-bold' : ''}`}>
      <dt className={`flex items-center gap-1.5 ${strong ? '' : 'text-muted'}`}>
        {label}
        {suffix}
      </dt>
      <dd
        className={`shrink-0 whitespace-nowrap ${tone === 'success' ? 'font-semibold text-accent' : 'font-semibold'} ${strike ? 'text-muted line-through' : ''}`}
      >
        {value}
      </dd>
    </div>
  );
}

export { EmptyState };
