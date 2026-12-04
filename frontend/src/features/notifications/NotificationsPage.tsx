import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import type { AppNotification } from '@/shared/api/types';
import { formatDate, formatTime } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Icon } from '@/shared/ui/Icon';
import { EmptyState, ListSkeleton, LoadMore, PageHeader, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { notificationTarget, useMarkRead, useNotifications } from './api';

function dayKey(iso: string): string {
  const d = new Date(iso);
  return `${d.getFullYear()}-${d.getMonth()}-${d.getDate()}`;
}

/** F44: grouped by day; marking read is always explicit (opening the page marks nothing). */
export function NotificationsPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const query = useNotifications();
  const { many, one } = useMarkRead();
  const navigate = useNavigate();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const items = query.data?.pages.flatMap((p) => p.notifications) ?? [];
  const unreadLoaded = items.filter((n) => !n.read_at).map((n) => n.id);

  const today = dayKey(new Date().toISOString());
  const yesterday = dayKey(new Date(Date.now() - 86_400_000).toISOString());
  const groups = new Map<string, AppNotification[]>();
  for (const n of items) {
    const k = dayKey(n.created_at);
    groups.set(k, [...(groups.get(k) ?? []), n]);
  }

  function open(n: AppNotification) {
    if (!n.read_at) one.mutate(n.id);
    const target = notificationTarget(n);
    if (target) void navigate(target);
  }

  return (
    <div className="mx-auto max-w-3xl">
      <PageHeader
        title={t('notifications')}
        subtitle={t('notificationsSubtitle')}
        actions={
          unreadLoaded.length ? (
            <button
              type="button"
              className="btn-secondary btn-sm"
              disabled={many.isPending}
              onClick={() =>
                many.mutate(unreadLoaded.slice(0, 100), { onError: (e) => toast.show(errorMessage(e), 'error') })
              }
            >
              <Icon name="check" className="size-4" />
              <span className="sr-only sm:not-sr-only">{t('notificationsMarkAllRead')}</span>
            </button>
          ) : null
        }
      />
      {query.isPending ? (
        <ListSkeleton rows={4} className="h-20" />
      ) : query.isError ? (
        <ErrorState message={errorMessage(query.error)} onRetry={() => void query.refetch()} />
      ) : !items.length ? (
        <EmptyState title={t('notificationsEmptyTitle')} body={t('notificationsEmptyBody')} />
      ) : (
        <>
          {[...groups.entries()].map(([key, list]) => (
            <section
              key={key}
              className="mb-5"
              aria-label={
                key === today
                  ? t('notificationsToday')
                  : key === yesterday
                    ? t('notificationsYesterday')
                    : formatDate(list[0]?.created_at, lang)
              }
            >
              <h2 className="mb-2 text-sm font-bold text-muted">
                {key === today
                  ? t('notificationsToday')
                  : key === yesterday
                    ? t('notificationsYesterday')
                    : formatDate(list[0]?.created_at, lang)}
              </h2>
              <ul className="card divide-y divide-line">
                {list.map((n) => (
                  <li key={n.id}>
                    <button
                      type="button"
                      onClick={() => open(n)}
                      className={`flex w-full items-start gap-3 p-4 text-start hover:bg-chip ${n.read_at ? '' : 'bg-chip/60'}`}
                    >
                      <span
                        className={`mt-1 size-2.5 shrink-0 rounded-full ${n.read_at ? 'bg-transparent' : 'bg-accent'}`}
                        aria-hidden="true"
                      />
                      <span className="min-w-0 flex-1">
                        {n.title ? <span className="block font-bold">{n.title}</span> : null}
                        <span className="block break-words">{n.message}</span>
                        <span className="mt-1 block text-xs text-muted">
                          {formatTime(n.created_at, lang)}
                          {!n.read_at ? (
                            <span className="ms-2 font-semibold text-accent">{t('notificationUnread')}</span>
                          ) : null}
                        </span>
                      </span>
                      {notificationTarget(n) ? <Icon name="chevron" className="mt-1 size-4 text-muted" /> : null}
                    </button>
                  </li>
                ))}
              </ul>
            </section>
          ))}
          <LoadMore query={query} />
        </>
      )}
    </div>
  );
}
