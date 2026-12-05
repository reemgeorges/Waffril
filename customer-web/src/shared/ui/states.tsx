import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

export function Spinner({ className = '' }: { className?: string }) {
  return (
    <span
      aria-hidden="true"
      className={`inline-block size-6 animate-spin rounded-full border-[3px] border-line border-t-primary ${className}`}
    />
  );
}

export function PageSpinner({ label }: { label: string }) {
  return (
    <div
      role="status"
      aria-live="polite"
      className="flex min-h-[40vh] flex-col items-center justify-center gap-3 text-muted"
    >
      <Spinner />
      <span className="text-sm">{label}</span>
    </div>
  );
}

export function Skeleton({ className = '' }: { className?: string }) {
  return <div aria-hidden="true" className={`animate-pulse rounded-card bg-chip ${className}`} />;
}

export function EmptyState({
  title,
  body,
  action,
  headingLevel = 2,
}: {
  title: string;
  body?: string;
  action?: ReactNode;
  headingLevel?: 1 | 2;
}) {
  const Heading = headingLevel === 1 ? 'h1' : 'h2';
  return (
    <div className="mx-auto flex max-w-md flex-col items-center gap-2 px-4 py-12 text-center">
      <Heading className="text-lg font-bold text-ink">{title}</Heading>
      {body ? <p className="text-muted">{body}</p> : null}
      {action ? <div className="mt-3">{action}</div> : null}
    </div>
  );
}

export function ErrorState({ message, onRetry }: { message: string; onRetry?: () => void }) {
  const { t } = useTranslation();
  return (
    <div role="alert" className="mx-auto flex max-w-md flex-col items-center gap-3 px-4 py-12 text-center">
      <p className="text-ink">{message}</p>
      {onRetry ? (
        <button type="button" onClick={onRetry} className="btn-primary">
          {t('retry')}
        </button>
      ) : null}
    </div>
  );
}
