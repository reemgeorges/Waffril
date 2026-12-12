import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import type { AppNotification } from '@/shared/api/types';
import { formatDate, formatTime } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Icon } from '@/shared/ui/Icon';
import { EmptyState, ListSkeleton, LoadMore, PageHeader, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { notificationTarget, useMarkRead, useNotifications } from './api';

function dayKey(iso: string): string {
  const d = new Date(iso);
  return `${d.getFullYear()}-${d.getMonth()}-${d.getDate()}`;
}

/** F44, as the app: grouped by day; opening the page marks the loaded unread rows read once (no "mark all" button). */
export function NotificationsPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const query = useNotifications();
  const { many, one } = useMarkRead();
  const navigate = useNavigate();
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

  // Once per visit, like the app's markSeen: later refreshes never re-send it.
  const seen = useRef(false);
  useEffect(() => {
    if (seen.current || !query.isSuccess) return;
    seen.current = true;
    if (unreadLoaded.length) many.mutate(unreadLoaded.slice(0, 100));
  }, [query.isSuccess, unreadLoaded, many]);

  function open(n: AppNotification) {
    if (!n.read_at) one.mutate(n.id);
    const target = notificationTarget(n);
    if (target) void navigate(target);
  }

  return (
    <div className="mx-auto max-w-3xl">
      <PageHeader title={t('notifications')} eyebrow={t('notificationsSubtitle')} />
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
              <h2 className="mb-2 text-sm font-bold">
                {key === today
                  ? t('notificationsToday')
                  : key === yesterday
                    ? t('notificationsYesterday')
                    : formatDate(list[0]?.created_at, lang)}
              </h2>
              {/* As the app: one card per notification (r20) with a topic tile, bold title, message, time
                  and a gold unread dot; read rows are muted. */}
              <ul className="flex flex-col gap-2">
                {list.map((n) => {
                  const order = Boolean(n.references?.order_id);
                  const plus = (n.type ?? '').includes('plus') || (n.event ?? '').startsWith('plus');
                  return (
                    <li key={n.id}>
                      <button
                        type="button"
                        onClick={() => open(n)}
                        className="card flex w-full items-start gap-3 rounded-[20px] p-3.5 text-start hover:shadow-md"
                      >
                        <span
                          className={`flex size-9 shrink-0 items-center justify-center rounded-[12px] border ${n.read_at ? 'border-line bg-bg text-muted' : 'border-accent/15 bg-accent/10 text-accent'}`}
                        >
                          <Icon name={order ? 'receipt' : plus ? 'crown' : 'bell'} className="size-5" />
                        </span>
                        <span className="min-w-0 flex-1">
                          {n.title ? <span className="block text-[15px] leading-snug font-bold">{n.title}</span> : null}
                          <span className={`block break-words ${n.read_at ? 'text-sm text-muted' : ''}`}>
                            {n.message}
                          </span>
                          <span className="mt-1 block text-xs text-muted">{formatTime(n.created_at, lang)}</span>
                        </span>
                        {!n.read_at ? (
                          <span aria-hidden="true" className="mt-1.5 size-2 shrink-0 rounded-full bg-gold" />
                        ) : null}
                      </button>
                    </li>
                  );
                })}
              </ul>
            </section>
          ))}
          <LoadMore query={query} />
        </>
      )}
    </div>
  );
}
