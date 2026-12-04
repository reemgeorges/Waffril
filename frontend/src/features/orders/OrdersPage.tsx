import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import type { Order } from '@/shared/api/types';
import { formatDateTime, ltr, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Icon } from '@/shared/ui/Icon';
import { Chip, EmptyState, Img, ListSkeleton, LoadMore, PageHeader, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { useOrders } from './api';

type Tab = 'active' | 'completed' | 'cancelled';

/** F36: Active = scope current; Completed and Cancelled both come from scope previous, split by status. */
export function OrdersPage() {
  const { t } = useTranslation();
  const [tab, setTab] = useState<Tab>('active');
  const query = useOrders(tab === 'active' ? 'current' : 'previous');
  const errorMessage = useErrorMessage();
  const all = query.data?.pages.flatMap((p) => p.orders) ?? [];
  const list =
    tab === 'active'
      ? all
      : all.filter((o) => (tab === 'cancelled' ? o.status === 'cancelled' : o.status !== 'cancelled'));
  const tabs: { id: Tab; label: string; empty: string }[] = [
    { id: 'active', label: t('tabActive'), empty: t('ordersEmptyActiveTitle') },
    { id: 'completed', label: t('tabCompleted'), empty: t('ordersEmptyCompletedTitle') },
    { id: 'cancelled', label: t('tabCancelled'), empty: t('ordersEmptyCancelledTitle') },
  ];

  return (
    <div className="mx-auto max-w-4xl">
      <PageHeader title={t('ordersTitle')} eyebrow={t('ordersEyebrow')} />
      <div
        role="tablist"
        aria-label={t('ordersTitle')}
        className="mb-4 grid grid-cols-3 gap-1 rounded-button bg-chip p-1"
      >
        {tabs.map((item) => (
          <button
            key={item.id}
            role="tab"
            type="button"
            id={`tab-${item.id}`}
            aria-selected={tab === item.id}
            aria-controls="orders-panel"
            onClick={() => setTab(item.id)}
            className={`min-h-11 rounded-chip px-2 text-sm font-semibold ${tab === item.id ? 'bg-surface text-primary shadow-sm' : 'text-muted'}`}
          >
            {item.label}
          </button>
        ))}
      </div>
      <div id="orders-panel" role="tabpanel" aria-labelledby={`tab-${tab}`}>
        {query.isPending ? (
          <ListSkeleton rows={4} className="h-24" />
        ) : query.isError ? (
          <ErrorState message={errorMessage(query.error)} onRetry={() => void query.refetch()} />
        ) : list.length === 0 && !query.hasNextPage ? (
          <EmptyState
            title={tabs.find((x) => x.id === tab)?.empty ?? ''}
            body={t('ordersEmptyBody')}
            action={
              <Link to="/stores" className="btn-primary">
                {t('cartBrowse')}
              </Link>
            }
          />
        ) : (
          <>
            <ul className="flex flex-col gap-3">
              {list.map((order) => (
                <li key={order.id}>
                  <OrderRow order={order} />
                </li>
              ))}
            </ul>
            <LoadMore query={query} />
          </>
        )}
      </div>
    </div>
  );
}

// eslint-disable-next-line react-refresh/only-export-components
export function statusTone(status: string): 'success' | 'danger' | 'gold' | 'default' {
  if (status === 'delivered') return 'success';
  if (status === 'cancelled') return 'danger';
  if (status === 'pending') return 'gold';
  return 'default';
}

function OrderRow({ order }: { order: Order }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  return (
    <Link to={`/orders/${order.id}`} className="card flex items-center gap-3 p-4 hover:shadow-md">
      <Img src={order.branch.store.logo_url} alt="" className="size-14 shrink-0 rounded-chip" />
      <div className="min-w-0 flex-1">
        <div className="flex flex-wrap items-center gap-2">
          <h2 className="truncate font-bold">{order.branch.store.name}</h2>
          <Chip tone={statusTone(order.status)}>{order.status_label}</Chip>
        </div>
        <p className="truncate text-sm text-muted">
          {t('orderNumberDate', { number: ltr(order.order_number), date: formatDateTime(order.created_at, lang) })}
        </p>
        {order.scheduled_for ? (
          <p className="text-xs text-muted">{t('scheduledFor', { time: formatDateTime(order.scheduled_for, lang) })}</p>
        ) : null}
      </div>
      <div className="flex flex-col items-end gap-1">
        <span className="font-bold">{money(order.total, order.currency.code, lang, order.currency)}</span>
        <Icon name="chevron" className="size-4 text-muted" />
      </div>
    </Link>
  );
}
