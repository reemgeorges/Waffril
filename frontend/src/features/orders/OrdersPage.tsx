import { useInfiniteQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { http } from '@/app/api';
import type { Order, Pagination } from '@/shared/api/types';
import { formatDate, formatDateTime, ltr, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Modal } from '@/shared/ui/Dialog';
import { Icon } from '@/shared/ui/Icon';
import { EmptyState, ListSkeleton, PageHeader, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState, Spinner } from '@/shared/ui/states';
import { isActiveStatus } from './api';
import { historyText, OrderReference, STEPS } from './shared';

type Tab = 'active' | 'completed' | 'cancelled';

/** Whole calendar days in Syria time, both included; the server filters. */
interface Range {
  from: string; // yyyy-mm-dd
  to: string;
}
interface Filter {
  range: Range | null;
  /** Empty = no status chosen: the tab decides. */
  statuses: string[];
}
const NO_FILTER: Filter = { range: null, statuses: [] };

/** The app's default Completed view: only the latest delivered orders. */
const LATEST_COMPLETED = 4;

const FILTER_STATUSES = [...STEPS, 'cancelled'] as const;
const TAB_STATUS: Record<Tab, string | null> = { active: null, completed: 'delivered', cancelled: 'cancelled' };

/**
 * Orders of one tab, or of the statuses chosen in the filter, optionally within a date range. The
 * server filters (`scope`, `status`, `from`, `to`) and pages; Completed alone shows the latest 4.
 */
function useOrderList(tab: Tab, { range, statuses }: Filter) {
  const chosen = statuses.length > 0;
  const scope = chosen ? 'all' : tab === 'active' ? 'current' : 'previous';
  const status = chosen ? statuses.join(',') : TAB_STATUS[tab];
  const latestOnly = !chosen && !range && tab === 'completed';
  const perPage = latestOnly ? LATEST_COMPLETED : 20;
  const query = useInfiniteQuery({
    queryKey: ['orders', 'list', scope, status, perPage, range?.from ?? null, range?.to ?? null],
    initialPageParam: 1,
    queryFn: ({ pageParam, signal }) =>
      http.get<{ orders: Order[]; pagination: Pagination }>('orders', {
        signal,
        query: {
          scope,
          page: pageParam,
          per_page: perPage,
          ...(status ? { status } : {}),
          ...(range ? { from: range.from, to: range.to } : {}),
        },
      }),
    getNextPageParam: (last) =>
      last.pagination.current_page < last.pagination.last_page ? last.pagination.current_page + 1 : undefined,
  });
  // A new order moves the pages while they are read: the same one is listed once.
  const items = [...new Map((query.data?.pages.flatMap((p) => p.orders) ?? []).map((o) => [o.id, o])).values()];
  return { query, items, latestOnly, hasMore: !latestOnly && query.hasNextPage };
}

/** F36, as the app's orders tab: header with the status and date filter, three pill tabs and compact cards. */
export function OrdersPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const [tab, setTab] = useState<Tab>('active');
  const [filter, setFilter] = useState<Filter>(NO_FILTER);
  const { range, statuses } = filter;
  const [picking, setPicking] = useState(false);
  const { query, items, latestOnly, hasMore } = useOrderList(tab, filter);
  const errorMessage = useErrorMessage();
  const tabs: { id: Tab; label: string; empty: string }[] = [
    { id: 'active', label: t('tabActive'), empty: t('ordersEmptyActiveTitle') },
    { id: 'completed', label: t('tabCompleted'), empty: t('ordersEmptyCompletedTitle') },
    { id: 'cancelled', label: t('tabCancelled'), empty: t('ordersEmptyCancelledTitle') },
  ];
  const rangeText = range
    ? t('ordersRange', {
        from: formatDate(`${range.from}T00:00:00`, lang),
        to: formatDate(`${range.to}T00:00:00`, lang),
      })
    : '';
  const filtered = range !== null || statuses.length > 0;
  const byStatus = statuses.length > 0;
  const statusesText = FILTER_STATUSES.filter((s) => statuses.includes(s))
    .map((s) => historyText(t, s, s))
    .join(t('listSeparator'));
  const filterText = [statusesText, rangeText].filter(Boolean).join(t('listSeparator'));

  return (
    <div className="mx-auto max-w-4xl">
      <PageHeader
        title={t('ordersTitle')}
        eyebrow={t('ordersEyebrow')}
        actions={
          <button
            type="button"
            onClick={() => setPicking(true)}
            aria-label={filtered ? `${t('ordersFilterTitle')}: ${filterText}` : t('ordersFilterTitle')}
            title={t('ordersFilterTitle')}
            className={`relative flex size-[42px] items-center justify-center rounded-full border bg-gradient-to-b ${filtered ? 'border-gold/70 from-white/25 to-white/10' : 'border-white/25 from-white/20 to-white/5'}`}
          >
            <Icon name="calendar" className="size-[21px]" />
            {filtered ? (
              <span className="absolute top-0 end-0 size-2.5 rounded-full border-2 border-hero bg-gold" />
            ) : null}
          </button>
        }
      />
      <div
        role="tablist"
        aria-label={t('ordersTitle')}
        className="-mt-10 mb-3 grid grid-cols-3 gap-1 rounded-[16px] border border-line bg-chip p-1 shadow-[0_4px_18px_-6px_rgba(11,42,28,0.12)] relative"
      >
        {tabs.map((item) => (
          <button
            key={item.id}
            role="tab"
            type="button"
            id={`tab-${item.id}`}
            aria-selected={!byStatus && tab === item.id}
            aria-controls="orders-panel"
            onClick={() => {
              setTab(item.id);
              setFilter((f) => ({ ...f, statuses: [] }));
            }}
            className={`min-h-10 rounded-[14px] px-2 text-sm font-semibold transition-colors ${!byStatus && tab === item.id ? 'bg-surface text-ink shadow-[0_2px_8px_-2px_rgba(11,42,28,0.18)]' : 'text-muted hover:text-ink'}`}
          >
            {item.label}
          </button>
        ))}
      </div>
      {filtered ? (
        <div className="mb-3 flex flex-wrap gap-2">
          {byStatus ? (
            <FilterTag
              icon="tune"
              text={statusesText}
              clearLabel={`${t('ordersDateClear')}: ${t('ordersFilterStatus')}`}
              onClear={() => setFilter((f) => ({ ...f, statuses: [] }))}
            />
          ) : null}
          {range ? (
            <FilterTag
              icon="calendar"
              text={rangeText}
              clearLabel={`${t('ordersDateClear')}: ${t('ordersDateFilter')}`}
              onClear={() => setFilter((f) => ({ ...f, range: null }))}
            />
          ) : null}
        </div>
      ) : null}
      <div id="orders-panel" role="tabpanel" aria-label={t('ordersTitle')}>
        {query.isPending ? (
          <ListSkeleton rows={3} className="h-28" />
        ) : query.isError ? (
          <ErrorState message={errorMessage(query.error)} onRetry={() => void query.refetch()} />
        ) : items.length === 0 ? (
          <EmptyState
            title={byStatus ? t('ordersEmptyFilterTitle') : (tabs.find((x) => x.id === tab)?.empty ?? '')}
            body={byStatus ? t('ordersEmptyFilterBody') : range ? t('ordersEmptyRangeBody') : t('ordersEmptyBody')}
            action={
              tab === 'active' && !filtered ? (
                <Link to="/categories" className="btn-primary">
                  {t('cartBrowse')}
                </Link>
              ) : undefined
            }
          />
        ) : (
          <>
            <ul className="flex flex-col gap-3">
              {items.map((order) => (
                <li key={order.id}>
                  <OrderCard order={order} />
                </li>
              ))}
            </ul>
            {latestOnly ? (
              <p className="mt-3 flex items-start gap-2 px-1 text-sm text-muted">
                <Icon name="history" className="mt-0.5 size-4" />
                {t('ordersLatestNote')}
              </p>
            ) : null}
            {hasMore ? (
              <div className="mt-4 flex justify-center">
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
            ) : null}
          </>
        )}
      </div>
      <FilterDialog
        open={picking}
        initial={filter}
        onClose={() => setPicking(false)}
        onApply={(f) => {
          setFilter(f);
          setPicking(false);
        }}
      />
    </div>
  );
}

function FilterTag({
  icon,
  text,
  clearLabel,
  onClear,
}: {
  icon: 'tune' | 'calendar';
  text: string;
  clearLabel: string;
  onClear: () => void;
}) {
  return (
    <div className="flex max-w-full items-center gap-2 rounded-chip border border-accent/25 bg-chip ps-3 text-[13px]">
      <Icon name={icon} className="size-4 shrink-0 text-accent" />
      <span className="min-w-0 font-semibold break-words">{text}</span>
      <button type="button" className="btn-ghost min-h-10 min-w-10 p-1" aria-label={clearLabel} onClick={onClear}>
        <Icon name="close" className="size-4 text-muted" />
      </button>
    </div>
  );
}

/** The app's filter sheet: any statuses, and from / to days (both included). */
function FilterDialog({
  open,
  initial,
  onClose,
  onApply,
}: {
  open: boolean;
  initial: Filter;
  onClose: () => void;
  onApply: (f: Filter) => void;
}) {
  const { t } = useTranslation();
  const today = new Date().toISOString().slice(0, 10);
  const [statuses, setStatuses] = useState(initial.statuses);
  const [from, setFrom] = useState(initial.range?.from ?? '');
  const [to, setTo] = useState(initial.range?.to ?? '');
  useEffect(() => {
    if (!open) return;
    setStatuses(initial.statuses);
    setFrom(initial.range?.from ?? '');
    setTo(initial.range?.to ?? '');
  }, [open, initial]);
  const rangeOk = (!from && !to) || Boolean(from && to && from <= to);
  const input = 'min-h-12 rounded-input border border-line bg-surface px-3 font-normal';
  return (
    <Modal open={open} onOpenChange={(o) => !o && onClose()} title={t('ordersFilterTitle')}>
      <div className="flex flex-col gap-3">
        <h3 className="text-sm font-bold">{t('ordersFilterStatus')}</h3>
        <div className="flex flex-wrap gap-2">
          {FILTER_STATUSES.map((s) => {
            const on = statuses.includes(s);
            return (
              <button
                key={s}
                type="button"
                aria-pressed={on}
                className={`filter-chip ${on ? 'filter-chip-on' : ''}`}
                onClick={() => setStatuses(on ? statuses.filter((x) => x !== s) : [...statuses, s])}
              >
                {historyText(t, s, s)}
              </button>
            );
          })}
        </div>
        <div className="mt-2">
          <h3 className="text-sm font-bold">{t('ordersDateFilter')}</h3>
          <p className="text-xs text-muted">{t('ordersDateBasis')}</p>
        </div>
        <label className="flex flex-col gap-1 text-[13px] text-muted">
          {t('ordersDateFrom')}
          <input
            type="date"
            min="2024-01-01"
            max={to || today}
            value={from}
            onChange={(e) => setFrom(e.target.value)}
            className={`${input} text-ink`}
          />
        </label>
        <label className="flex flex-col gap-1 text-[13px] text-muted">
          {t('ordersDateTo')}
          <input
            type="date"
            min={from || '2024-01-01'}
            max={today}
            value={to}
            onChange={(e) => setTo(e.target.value)}
            className={`${input} text-ink`}
          />
        </label>
        <button
          type="button"
          className="btn-primary mt-2"
          disabled={!rangeOk}
          onClick={() => onApply({ statuses, range: from && to ? { from, to } : null })}
        >
          {t('ordersDateApply')}
        </button>
        <div className="flex justify-between">
          <button type="button" className="btn-ghost" onClick={onClose}>
            {t('cancel')}
          </button>
          {initial.range || initial.statuses.length ? (
            <button type="button" className="btn-ghost text-accent" onClick={() => onApply(NO_FILTER)}>
              {t('ordersDateClear')}
            </button>
          ) : null}
        </div>
      </div>
    </Modal>
  );
}

// eslint-disable-next-line react-refresh/only-export-components
export function statusTone(status: string): 'success' | 'danger' | 'gold' | 'default' {
  if (status === 'delivered') return 'success';
  if (status === 'cancelled') return 'danger';
  if (status === 'pending') return 'gold';
  return 'default';
}

/** The app's wording for a status (server label for an unknown one). */
// eslint-disable-next-line react-refresh/only-export-components
export function statusText(
  t: (k: string) => string,
  order: Pick<Order, 'status' | 'status_label' | 'fulfillment_method'>,
): string {
  // Self-pickup has the restaurant's own steps, worded by the server.
  if (order.fulfillment_method === 'pickup') return order.status_label;
  const keys: Record<string, string> = {
    pending: 'orderStatusPending',
    accepted: 'orderStatusAccepted',
    assigned: 'orderStatusAssigned',
    picked_up: 'orderStatusPickedUp',
    driver_arrived: 'statusDriverArrived',
    delivered: 'orderStatusDelivered',
    cancelled: 'orderStatusCancelled',
  };
  const key = keys[order.status];
  return key ? t(key) : order.status_label;
}

/** Status chip (app OrderStatusChip): a dot and the status, tinted by state. */
export function OrderStatusChip({ order }: { order: Pick<Order, 'status' | 'status_label' | 'fulfillment_method'> }) {
  const { t } = useTranslation();
  const tone =
    order.status === 'cancelled'
      ? 'bg-danger/10 text-danger'
      : order.status === 'delivered'
        ? 'bg-chip text-accent'
        : isActiveStatus(order.status)
          ? 'bg-gold/20 text-ink'
          : 'bg-chip text-muted';
  return (
    <span
      className={`inline-flex max-w-full items-center gap-1.5 rounded-[8px] px-2 py-0.5 text-[11px] leading-tight font-semibold ${tone}`}
    >
      <span className="size-1.5 shrink-0 rounded-full bg-current" />
      <span>{statusText(t, order)}</span>
    </span>
  );
}

/** Small stars of a saved rating. */
function MiniStars({ value }: { value: number }) {
  return (
    <span className="inline-flex" dir="ltr" aria-hidden="true">
      {[1, 2, 3, 4, 5].map((n) => (
        <Icon
          key={n}
          name="star"
          filled={n <= value}
          className={`size-[13px] ${n <= value ? 'text-gold' : 'text-line'}`}
        />
      ))}
    </span>
  );
}

/**
 * Order card, as the app (2026-12-11): store tile, name and date with the status badge, the order
 * number (and saved ratings) in one small line, then the total with Rate / Track.
 */
function OrderCard({ order: o }: { order: Order }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const r = o.ratings;
  const canRate = o.status === 'delivered' && Boolean(r && (r.can_rate_order || r.can_rate_driver));
  const allRated = Boolean(r && (!r.can_rate_order || r.order) && (!r.can_rate_driver || r.driver));
  const rateTarget = r && r.can_rate_order && !r.order ? 'order' : 'driver';
  return (
    <article className="card relative px-3 pt-2.5 pb-1 transition-shadow hover:shadow-md">
      <Link
        to={`/orders/${o.id}`}
        className="absolute inset-0 rounded-card"
        aria-label={`${o.branch.store.name} ${ltr(`#${o.order_number}`)}`}
      />
      <div className="flex items-start gap-2.5">
        <span className="flex size-[38px] shrink-0 items-center justify-center rounded-[11px] border border-accent/15 bg-accent/10 text-accent">
          <Icon name="store" className="size-5" />
        </span>
        <div className="min-w-0 flex-1">
          <h2 className="truncate text-[15px] leading-tight font-semibold">{o.branch.store.name}</h2>
          <p className="mt-1.5 text-[11px] text-muted">{formatDateTime(o.created_at, lang)}</p>
          {o.pickup ? (
            <p className="mt-1 flex items-center gap-1 text-[11px] font-semibold text-accent">
              <Icon name="bag" className="size-3.5" />
              {o.fulfillment_method_label ?? t('methodPickup')}
            </p>
          ) : null}
        </div>
        <span className="max-w-[40%]">
          <OrderStatusChip order={o} />
        </span>
      </div>
      <div className="mt-0.5 flex flex-wrap items-center justify-between gap-x-3 gap-y-0.5 text-[11px] text-muted">
        <span className="relative">
          <OrderReference number={o.order_number} className="font-semibold" />
        </span>
        {canRate && r ? (
          <span className="flex flex-wrap items-center gap-3">
            {r.order ? (
              <span className="flex items-center gap-1">
                {t('ratingOrderLabel')} <MiniStars value={r.order.rating} />
              </span>
            ) : null}
            {r.driver ? (
              <span className="flex items-center gap-1">
                {t('ratingDriverLabel')} <MiniStars value={r.driver.rating} />
              </span>
            ) : null}
          </span>
        ) : null}
      </div>
      {o.scheduled_for ? (
        <p className="mt-0.5 text-[11px] text-muted">
          {t('scheduledFor', { time: formatDateTime(o.scheduled_for, lang) })}
        </p>
      ) : null}
      <div className="flex flex-wrap items-center justify-between gap-2 py-1">
        <span className="text-base font-bold">{money(o.total, o.currency.code, lang, o.currency)}</span>
        <span className="relative flex flex-wrap items-center justify-end gap-1">
          {canRate ? (
            <Link
              to={allRated ? `/orders/${o.id}/rate` : `/orders/${o.id}/rate?focus=${rateTarget}`}
              className={`flex min-h-8 items-center gap-1 rounded-[6px] px-1 text-[12.5px] font-semibold ${allRated ? 'text-muted' : 'text-ink'}`}
            >
              {!allRated ? <Icon name="star" filled className="size-[15px] text-gold" /> : null}
              {allRated ? t('ratingEdit') : t('rateOrderAction')}
            </Link>
          ) : null}
          {isActiveStatus(o.status) ? (
            <Link
              to={o.pickup ? `/orders/${o.id}` : `/orders/${o.id}/track`}
              className="btn-primary btn-sm min-h-8 rounded-full px-3.5 text-[12.5px] font-bold"
            >
              {o.pickup ? t('pickupShow') : t('trackOrder')}
            </Link>
          ) : null}
        </span>
      </div>
    </article>
  );
}
