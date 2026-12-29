import { useState } from 'react';
import { PackageContentsList } from '../catalog/components';
import { useTranslation } from 'react-i18next';
import { Link, useParams, useSearchParams } from 'react-router';
import type { Order } from '@/shared/api/types';
import { formatDateTime, formatPercent, isPositive, localized, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { ConfirmDialog } from '@/shared/ui/Dialog';
import { TextArea } from '@/shared/ui/Field';
import { Icon } from '@/shared/ui/Icon';
import { ListSkeleton, PageHeader, SummaryRow, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { NotFoundPage } from '@/pages/NotFoundPage';
import { isActiveStatus, useOrderActions } from './api';
import { PickupCards } from './PickupCard';
import { OrderStatusChip } from './OrdersPage';
import {
  BrandCard,
  CardTitle,
  historyText,
  LinePrice,
  LivePill,
  OrderReference,
  QuantityBadge,
  STEPS,
  StatusTimeline,
  useDeliveryRatingPrompt,
  useLiveOrder,
} from './shared';

// eslint-disable-next-line react-refresh/only-export-components
export function useOrderIdParam(): number {
  const raw = useParams().orderId;
  return raw && /^\d+$/.test(raw) ? Number(raw) : 0;
}

/**
 * F37–F42, as the app's order details: store and status, Track order, progress (or cancellation),
 * products, ratings, delivery address, payments, amount summary, cancellation requests, then the
 * actions the server allows.
 */
export function OrderDetailPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const orderId = useOrderIdParam();
  const [params] = useSearchParams();
  const { order, live } = useLiveOrder(orderId);
  const errorMessage = useErrorMessage();
  useDeliveryRatingPrompt(params.get('from') === 'rating' ? undefined : order.data);

  if (!orderId) return <NotFoundPage />;
  if (order.isPending) return <ListSkeleton rows={4} className="h-32" />;
  if (order.isError) return <ErrorState message={errorMessage(order.error)} onRetry={() => void order.refetch()} />;
  const o = order.data;
  const active = isActiveStatus(o.status);
  const step = STEPS.indexOf(o.status as (typeof STEPS)[number]);
  const muted = 'text-[13px] text-muted';

  return (
    <div className="mx-auto max-w-3xl">
      {params.get('placed') ? (
        <div role="status" className="mb-5 flex items-start gap-3 rounded-card bg-hero p-4 text-on-hero">
          <Icon name="check" className="size-7 rounded-full bg-gold p-1 text-on-gold" />
          <div>
            <p className="text-lg font-bold">{t('orderPlacedTitle')}</p>
            <p className="text-on-hero/85">{t('orderPlacedBody')}</p>
          </div>
        </div>
      ) : null}
      <PageHeader title={t('orderDetailTitle')} back="/orders" />
      <div className="relative -mt-10 flex flex-col gap-2">
        <BrandCard>
          <div className="flex items-start gap-2.5">
            <span className="flex size-11 shrink-0 items-center justify-center rounded-[12px] bg-chip text-accent">
              <Icon name="store" />
            </span>
            <div className="min-w-0 flex-1">
              <h2 className="font-bold">
                <Link to={`/stores/${o.branch.id}`} className="hover:text-primary">
                  {o.branch.store.name}
                </Link>
              </h2>
              <p className={muted}>{o.branch.name}</p>
              <OrderReference number={o.order_number} className={`${muted} font-semibold`} />
              {active ? (
                <div className="mt-0.5">
                  <LivePill status={live} />
                </div>
              ) : null}
            </div>
            <span className="max-w-[42%]">
              <OrderStatusChip order={o} />
            </span>
          </div>
        </BrandCard>
        {o.pickup ? <PickupCards pickup={o.pickup} /> : null}
        {active && !o.pickup ? (
          <Link to={`/orders/${o.id}/track`} className="btn-primary min-h-11">
            {t('trackOrder')}
          </Link>
        ) : null}

        {o.status !== 'delivered' && (!o.pickup || o.status === 'cancelled') ? (
          <BrandCard>
            <CardTitle icon={o.status === 'cancelled' ? 'cancel' : 'route'}>
              {o.status === 'cancelled' ? t('cancellationTitle') : t('orderProgress')}
            </CardTitle>
            {step >= 0 ? (
              <div className="mt-1 mb-3">
                <StatusTimeline current={step} />
              </div>
            ) : null}
            {o.cancellation ? (
              <div className="mb-2">
                <p className="text-[13px] font-bold">
                  {[o.cancellation.by_label, o.cancellation.reason_label].filter(Boolean).join(' · ')}
                </p>
                <p className={muted}>{formatDateTime(o.cancellation.at, lang)}</p>
              </div>
            ) : null}
            {(o.status_history ?? []).map((h, i) => (
              <div key={i} className="mt-1.5 flex items-start gap-2.5">
                <span
                  className={`mt-1.5 size-2.5 shrink-0 rounded-full ${h.to === 'cancelled' ? 'bg-danger' : 'bg-primary'}`}
                />
                <div>
                  <p className="text-sm font-bold">
                    {historyText(t, h.to, h.to_label, h.from === h.to && h.to === 'assigned')}
                  </p>
                  <p className={muted}>{formatDateTime(h.at, lang)}</p>
                </div>
              </div>
            ))}
            {o.driver ? <p className="mt-2 text-[13px]">{t('driverLine', { name: o.driver.first_name })}</p> : null}
            {o.scheduled_for ? (
              <p className="mt-2 text-[13px]">{t('scheduledFor', { time: formatDateTime(o.scheduled_for, lang) })}</p>
            ) : null}
          </BrandCard>
        ) : null}

        <BrandCard>
          <CardTitle icon="bag">{t('productsTitle')}</CardTitle>
          <ul className="divide-y divide-line/70">
            {(o.items ?? []).map((item, i) => (
              <li key={`${item.product_id}-${i}`} className="flex gap-2 py-2 first:pt-2">
                <QuantityBadge quantity={item.quantity} />
                <div className="min-w-0 flex-1">
                  <p className="text-sm font-bold break-words text-muted">{localized(item.name, lang)}</p>
                  {item.package ? <PackageContentsList contents={item.package.contents} /> : null}
                  {item.options.length ? (
                    <p className={muted}>
                      {item.options.map((op) => localized(op.option, lang)).join(t('listSeparator'))}
                    </p>
                  ) : null}
                  {item.notes ? <p className={muted}>{item.notes}</p> : null}
                  <LinePrice line={item} order={o} />
                </div>
              </li>
            ))}
          </ul>
        </BrandCard>

        {o.status === 'delivered' && o.ratings && (o.ratings.can_rate_order || o.ratings.can_rate_driver) ? (
          <RatingsCard order={o} />
        ) : null}

        {o.pickup && o.delivery?.notes ? (
          <BrandCard>
            <CardTitle icon="note">{t('orderNotesHint')}</CardTitle>
            <p className={muted}>{o.delivery.notes}</p>
          </BrandCard>
        ) : null}
        {o.delivery && !o.pickup ? (
          <BrandCard>
            <CardTitle icon="pin">{t('deliveryAddressTitle')}</CardTitle>
            <p className="text-[13px] font-bold text-muted">
              {[o.delivery.address.label, o.delivery.address.line, o.delivery.address.details]
                .filter(Boolean)
                .join(' · ')}
            </p>
            {o.delivery.notes ? (
              <p className={`mt-1 flex items-center gap-1.5 ${muted}`}>
                <Icon name="note" className="size-4" />
                {o.delivery.notes}
              </p>
            ) : null}
          </BrandCard>
        ) : null}

        <BrandCard>
          <CardTitle icon="wallet">{t('paymentMethod')}</CardTitle>
          {(o.payments ?? []).map((p, i) => (
            <div key={i} className="mt-1 flex items-center gap-2">
              <Icon name={p.method === 'wallet' ? 'wallet' : 'cash'} className="size-5 text-accent" />
              <div className="flex-1">
                <p className="text-sm font-bold">{localized(p.method_label, lang)}</p>
                <p className={muted}>{p.status_label}</p>
              </div>
              <span className="text-sm font-bold text-primary">
                {money(p.amount, o.currency.code, lang, o.currency)}
              </span>
            </div>
          ))}
          {(o.refunds ?? []).map((r, i) => (
            <div key={`r${i}`} className={`mt-1.5 flex justify-between gap-2 ${muted}`}>
              <span>{`${t('refundsTitle')} · ${r.reason_label ?? r.reason ?? ''}`}</span>
              <span>{money(r.amount, o.currency.code, lang, o.currency)}</span>
            </div>
          ))}
        </BrandCard>

        <BrandCard>
          <CardTitle icon="receipt">{t('amountSummary')}</CardTitle>
          <OrderAmounts order={o} />
        </BrandCard>

        {o.cancellation_requests?.length ? (
          <BrandCard>
            <CardTitle icon="refresh">{t('cancellationRequestsTitle')}</CardTitle>
            {o.cancellation_requests.map((r, i) => (
              <p key={i} className={`mt-1 ${muted}`}>
                {[r.status_label, formatDateTime(r.created_at, lang), r.note, r.admin_note].filter(Boolean).join(' · ')}
              </p>
            ))}
          </BrandCard>
        ) : null}
        <CancelActions order={o} />
      </div>
    </div>
  );
}

/** The app's amount summary: products, delivery (or the PLUS delivery discount), discounts, PLUS, total. */
function OrderAmounts({ order }: { order: Order }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const a = order.amounts;
  const c = order.currency;
  const m = (v: string | null | undefined) => money(v ?? '0', c.code, lang, c);
  if (!a) return <SummaryRow label={t('finalTotal')} value={m(order.total)} strong />;
  const plusPercent = formatPercent(a.plus_discount_percent);
  const deliveryPercent = formatPercent(a.plus_delivery_discount_percent);
  return (
    <dl className="flex flex-col gap-1.5 text-sm">
      <SummaryRow label={t('summaryProducts')} value={m(a.subtotal)} />
      {order.pickup ? null : isPositive(a.plus_delivery_discount) && a.delivery_fee_original ? (
        <>
          <SummaryRow label={t('summaryDelivery')} value={m(a.delivery_fee_original)} />
          <SummaryRow
            label={
              deliveryPercent
                ? t('summaryPlusDeliveryDiscountPercent', { percent: deliveryPercent })
                : t('summaryPlusDeliveryDiscount')
            }
            value={`− ${m(a.plus_delivery_discount)}`}
            tone="success"
          />
        </>
      ) : (
        <SummaryRow
          label={a.free_delivery_applied ? t('freeDeliveryApplied') : t('summaryDelivery')}
          value={m(a.delivery_fee)}
        />
      )}
      <SummaryRow label={t('summaryDiscounts')} value={`− ${m(a.offer_discount)}`} tone="success" />
      {isPositive(a.plus_discount) ? (
        <SummaryRow
          label={plusPercent ? t('summaryPlusPercent', { percent: plusPercent }) : t('summaryPlus')}
          value={`− ${m(a.plus_discount)}`}
          tone="success"
        />
      ) : null}
      <div className="my-1 border-t border-line" />
      <SummaryRow label={t('finalTotal')} value={m(a.total || order.total)} strong />
    </dl>
  );
}

/** "Your ratings": Rate order / Rate driver side by side with their saved stars. */
function RatingsCard({ order }: { order: Order }) {
  const { t } = useTranslation();
  const r = order.ratings;
  if (!r) return null;
  const rows = [
    { target: 'order' as const, can: r.can_rate_order, saved: r.order, action: t('rateOrderAction') },
    { target: 'driver' as const, can: r.can_rate_driver, saved: r.driver, action: t('rateDriverAction') },
  ].filter((row) => row.can);
  return (
    <BrandCard>
      <div className="mb-2 flex items-center gap-2">
        <Icon name="star" filled className="size-5 text-gold" />
        <h2 className="text-[15px] font-bold">{t('ratingsCardTitle')}</h2>
      </div>
      <div className="flex gap-2">
        {rows.map((row) => (
          <Link
            key={row.target}
            to={`/orders/${order.id}/rate?focus=${row.target}${row.saved ? '&edit=1' : ''}`}
            className="flex flex-1 flex-col items-start gap-1 rounded-chip p-2 hover:bg-chip"
          >
            <span className="text-sm font-bold">{row.action}</span>
            {row.saved ? (
              <span
                className="flex"
                dir="ltr"
                role="img"
                aria-label={t('ratingStarSemantics', { count: row.saved.rating })}
              >
                {[1, 2, 3, 4, 5].map((n) => (
                  <Icon
                    key={n}
                    name="star"
                    filled={n <= (row.saved?.rating ?? 0)}
                    className={`size-4 ${n <= (row.saved?.rating ?? 0) ? 'text-gold' : 'text-line'}`}
                  />
                ))}
              </span>
            ) : (
              <span className="text-xs text-muted">{t('ratingNotRated')}</span>
            )}
          </Link>
        ))}
      </div>
    </BrandCard>
  );
}

function CancelActions({ order }: { order: Order }) {
  const { t } = useTranslation();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const { cancel, requestCancellation } = useOrderActions(order.id);
  const [mode, setMode] = useState<'cancel' | 'request' | null>(null);
  const [note, setNote] = useState('');
  const pendingRequest = order.cancellation_requests?.some((r) => r.status === 'pending');
  if (!order.can_cancel && (!order.can_request_cancellation || pendingRequest)) return null;
  const mutation = mode === 'request' ? requestCancellation : cancel;
  return (
    <div className="mt-4">
      {order.can_cancel ? (
        <button type="button" className="btn-primary w-full" onClick={() => setMode('cancel')}>
          {t('cancelOrder')}
        </button>
      ) : (
        <button type="button" className="btn-primary w-full" onClick={() => setMode('request')}>
          {t('requestCancellation')}
        </button>
      )}
      <ConfirmDialog
        open={mode !== null}
        onOpenChange={(open) => !open && setMode(null)}
        title={mode === 'request' ? t('requestCancellationTitle') : t('cancelOrderTitle')}
        body={mode === 'request' ? t('requestCancellationBody') : t('cancelOrderBody')}
        confirmLabel={mode === 'request' ? t('send') : t('cancelOrder')}
        cancelLabel={t('keepOrder')}
        danger
        busy={mutation.isPending}
        onConfirm={() =>
          mutation.mutate(note.trim() || null, {
            onSuccess: () => {
              toast.show(mode === 'request' ? t('cancellationRequested') : t('orderCancelled'));
              setMode(null);
              setNote('');
            },
            onError: (e) => toast.show(errorMessage(e), 'error'),
          })
        }
      >
        <TextArea
          label={t('cancelReasonHint')}
          value={note}
          onChange={(e) => setNote(e.target.value)}
          maxLength={500}
          rows={2}
        />
      </ConfirmDialog>
    </div>
  );
}
