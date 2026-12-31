import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import type { AppNotification } from '@/shared/api/types';
import { relativeTime } from '@/shared/format/format';
import { Icon } from '@/shared/ui/Icon';
import { EmptyState, ListSkeleton, LoadMore, PageHeader, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { notificationKind, notificationTarget, useMarkRead, useNotifications } from './api';

/** F44, as the app: one card per notification with its age; opening the page marks the loaded unread rows read once (no "mark all" button). */
export function NotificationsPage() {
  const { t } = useTranslation();
  const query = useNotifications();
  const { many, one } = useMarkRead();
  const navigate = useNavigate();
  const errorMessage = useErrorMessage();
  const items = query.data?.pages.flatMap((p) => p.notifications) ?? [];
  const unreadLoaded = items.filter((n) => !n.read_at).map((n) => n.id);

  // The ages stay true while the page is open.
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const id = setInterval(() => setNow(Date.now()), 60_000);
    return () => clearInterval(id);
  }, []);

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
      <PageHeader title={t('notifications')} eyebrow={t('notificationsSubtitle')} back />
      {query.isPending ? (
        <ListSkeleton rows={4} className="h-20" />
      ) : query.isError ? (
        <ErrorState message={errorMessage(query.error)} onRetry={() => void query.refetch()} />
      ) : !items.length ? (
        <EmptyState title={t('notificationsEmptyTitle')} body={t('notificationsEmptyBody')} />
      ) : (
        <>
          <ul className="flex flex-col gap-2">
            {items.map((n) => {
              const kind = notificationKind(n);
              const read = Boolean(n.read_at);
              return (
                <li key={n.id}>
                  <button
                    type="button"
                    onClick={() => open(n)}
                    className="card flex w-full items-start gap-2 rounded-[20px] p-3 text-start hover:shadow-md"
                  >
                    <span
                      className={`flex size-9 shrink-0 items-center justify-center ${kind === 'order' ? 'text-accent' : 'text-[#9a7424] dark:text-gold'} ${read ? 'opacity-70' : ''}`}
                    >
                      <Icon
                        name={kind === 'order' ? 'box' : kind === 'plus' ? 'crown' : 'bell'}
                        className={`size-7 ${kind === 'general' ? '-rotate-12' : ''}`}
                      />
                    </span>
                    <span className="min-w-0 flex-1">
                      {n.title ? (
                        <span className={`block text-[15px] leading-snug ${read ? 'font-semibold' : 'font-bold'}`}>
                          {n.title}
                        </span>
                      ) : null}
                      <span className={`mt-0.5 block text-sm break-words ${read ? 'text-muted' : ''}`}>
                        {n.message}
                      </span>
                    </span>
                    <span className="flex shrink-0 flex-col items-end gap-1.5">
                      <time dateTime={n.created_at} className="text-[11px] leading-relaxed text-muted">
                        {relativeTime(t, n.created_at, now)}
                      </time>
                      {!read ? (
                        <span className="size-2 rounded-full bg-gold">
                          <span className="sr-only">{t('notificationUnread')}</span>
                        </span>
                      ) : null}
                    </span>
                  </button>
                </li>
              );
            })}
          </ul>
          <LoadMore query={query} />
        </>
      )}
    </div>
  );
}
