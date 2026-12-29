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

type Tab = 'active' | 'completed' | 'cancelled';

/** Whole local days, both included (the app's OrdersRange). */
interface Range {
  from: string; // yyyy-mm-dd
  to: string;
}
const dayStart = (d: string) => new Date(`${d}T00:00:00`).getTime();
const rangeEnd = (r: Range) => dayStart(r.to) + 86_400_000;

/** The app's default Completed view: only the latest delivered orders. */
const LATEST_COMPLETED = 4;

function includes(tab: Tab, o: Order): boolean {
  if (tab === 'active') return isActiveStatus(o.status);
  if (tab === 'completed') return o.status === 'delivered';
  return o.status === 'cancelled';
}

/**
 * Orders of one tab (and an optional date range), read exactly like the app's OrderList: the API
 * has no status or date filter, so Completed and Cancelled share `scope=previous` and are split
 * here; the default Completed view stops at the latest 4 delivered orders; a range reads large
 * pages from the newest and stops at the first order older than it.
 */
function useOrderList(tab: Tab, range: Range | null) {
  const scope = tab === 'active' ? 'current' : 'previous';
  const latestOnly = !range && tab === 'completed';
  const perPage = range ? 50 : latestOnly ? 8 : 20;
  const query = useInfiniteQuery({
    queryKey: ['orders', 'list', scope, perPage, range?.from ?? null, range?.to ?? null],
    initialPageParam: 1,
    queryFn: ({ pageParam, signal }) =>
      http.get<{ orders: Order[]; pagination: Pagination }>('orders', {
        signal,
        query: { scope, page: pageParam, per_page: perPage },
      }),
    getNextPageParam: (last) => {
      if (range) {
        const oldest = last.orders.at(-1);
        if (oldest && new Date(oldest.created_at).getTime() < dayStart(range.from)) return undefined;
      }
      return last.pagination.current_page < last.pagination.last_page ? last.pagination.current_page + 1 : undefined;
    },
  });
  const all = query.data?.pages.flatMap((p) => p.orders) ?? [];
  const seen = new Set<number>();
  let items = all.filter((o) => {
    if (seen.has(o.id) || !includes(tab, o)) return false;
    seen.add(o.id);
    if (!range) return true;
    const at = new Date(o.created_at).getTime();
    return at >= dayStart(range.from) && at < rangeEnd(range);
  });
  if (latestOnly) items = items.slice(0, LATEST_COMPLETED);
  const pages = query.data?.pages.length ?? 0;
  // Keep reading like the app: the latest view until 4 are found, a range until it is complete.
  const wantMore =
    query.hasNextPage &&
    !query.isFetchingNextPage &&
    !query.isFetchNextPageError &&
    ((latestOnly && items.length < LATEST_COMPLETED && pages < 4) || (range !== null && pages < 10));
  useEffect(() => {
    if (wantMore) void query.fetchNextPage();
  }, [wantMore, query]);
  return { query, items, latestOnly, hasMore: !latestOnly && !range && Boolean(query.hasNextPage) };
}

/** F36, as the app's orders tab: header with the date filter, three pill tabs and compact cards. */
export function OrdersPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const [tab, setTab] = useState<Tab>('active');
  const [range, setRange] = useState<Range | null>(null);
  const [picking, setPicking] = useState(false);
  const { query, items, latestOnly, hasMore } = useOrderList(tab, range);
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
  const loading = query.isPending || (items.length === 0 && query.isFetchingNextPage);

  return (
    <div className="mx-auto max-w-4xl">
      <PageHeader
        title={t('ordersTitle')}
        eyebrow={t('ordersEyebrow')}
        actions={
          <button
            type="button"
            onClick={() => setPicking(true)}
            aria-label={range ? `${t('ordersDateFilter')}: ${rangeText}` : t('ordersDateFilter')}
            title={t('ordersDateFilter')}
            className={`relative flex size-[42px] items-center justify-center rounded-full border bg-gradient-to-b ${range ? 'border-gold/70 from-white/25 to-white/10' : 'border-white/25 from-white/20 to-white/5'}`}
          >
            <Icon name="calendar" className="size-[21px]" />
            {range ? (
              <span className="absolute top-0 end-0 size-2.5 rounded-full border-2 border-hero bg-gold" />
            ) : null}
          </button>
        }
      />
      <div
        role="tablist"
        aria-label={t('ordersTitle')}
        className="-mt-10 mb-3 grid grid-cols-3 gap-1 rounded-[16px] border border-line bg-surface p-1 shadow-[0_4px_18px_-6px_rgba(11,42,28,0.12)] relative"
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
            className={`min-h-10 rounded-[14px] px-2 text-sm font-semibold transition-colors ${tab === item.id ? 'bg-primary text-on-primary shadow-sm' : 'text-muted hover:text-ink'}`}
          >
            {item.label}
          </button>
        ))}
      </div>
      {range ? (
        <div className="mb-3 flex items-center gap-2 rounded-chip border border-line bg-surface px-3 py-1.5 text-sm">
          <Icon name="calendar" className="size-4 text-accent" />
          <span className="flex-1 font-semibold">{rangeText}</span>
          <button
            type="button"
            className="btn-ghost min-h-8 min-w-8 p-1"
            aria-label={t('ordersDateClear')}
            onClick={() => setRange(null)}
          >
            <Icon name="close" className="size-[18px] text-muted" />
          </button>
        </div>
      ) : null}
      <div id="orders-panel" role="tabpanel" aria-labelledby={`tab-${tab}`}>
        {loading ? (
          <ListSkeleton rows={3} className="h-28" />
        ) : query.isError ? (
          <ErrorState message={errorMessage(query.error)} onRetry={() => void query.refetch()} />
        ) : items.length === 0 && !query.hasNextPage ? (
          <EmptyState
            title={tabs.find((x) => x.id === tab)?.empty ?? ''}
            body={range ? t('ordersEmptyRangeBody') : t('ordersEmptyBody')}
            action={
              tab === 'active' && !range ? (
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
            {range && query.isFetchingNextPage ? (
              <div className="mt-4 flex justify-center">
                <Spinner className="size-5" />
              </div>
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
      <RangeDialog
        open={picking}
        initial={range}
        onClose={() => setPicking(false)}
        onApply={(r) => {
          setRange(r);
          setPicking(false);
        }}
        onClear={() => {
          setRange(null);
          setPicking(false);
        }}
      />
    </div>
  );
}

/** The app's range sheet: From / To days (both included, by the date the order was placed). */
function RangeDialog({
  open,
  initial,
  onClose,
  onApply,
  onClear,
}: {
  open: boolean;
  initial: Range | null;
  onClose: () => void;
  onApply: (r: Range) => void;
  onClear: () => void;
}) {
  const { t } = useTranslation();
  const today = new Date().toISOString().slice(0, 10);
  const [from, setFrom] = useState(initial?.from ?? '');
  const [to, setTo] = useState(initial?.to ?? '');
  useEffect(() => {
    if (open) {
      setFrom(initial?.from ?? '');
      setTo(initial?.to ?? '');
    }
  }, [open, initial]);
  const valid = Boolean(from && to && from <= to);
  return (
    <Modal
      open={open}
      onOpenChange={(o) => !o && onClose()}
      title={t('ordersDateFilter')}
      description={t('ordersDateBasis')}
    >
      <div className="flex flex-col gap-3">
        <label className="flex flex-col gap-1 text-sm font-semibold">
          {t('ordersDateFrom')}
          <input
            type="date"
            min="2024-01-01"
            max={to || today}
            value={from}
            onChange={(e) => setFrom(e.target.value)}
            className="min-h-12 rounded-input border border-line bg-surface px-3 font-normal"
          />
        </label>
        <label className="flex flex-col gap-1 text-sm font-semibold">
          {t('ordersDateTo')}
          <input
            type="date"
            min={from || '2024-01-01'}
            max={today}
            value={to}
            onChange={(e) => setTo(e.target.value)}
            className="min-h-12 rounded-input border border-line bg-surface px-3 font-normal"
          />
        </label>
        <button type="button" className="btn-primary mt-2" disabled={!valid} onClick={() => onApply({ from, to })}>
          {t('ordersDateApply')}
        </button>
        <div className="flex justify-between">
          <button type="button" className="btn-ghost" onClick={onClose}>
            {t('cancel')}
          </button>
          {initial ? (
            <button type="button" className="btn-ghost text-danger" onClick={onClear}>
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
    driver_arrived: 'orderStatusDriverArrived',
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
              {t('pickupTitle')}
            </p>
          ) : null}
        </div>
        <span className="max-w-[40%]">
          <OrderStatusChip order={o} />
        </span>
      </div>
      <div className="mt-0.5 flex flex-wrap items-center justify-between gap-x-3 gap-y-0.5 text-[11px] text-muted">
        <span dir="ltr" className="font-semibold tracking-wide">{`#${o.order_number}`}</span>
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
