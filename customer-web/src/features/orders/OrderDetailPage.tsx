import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useParams, useSearchParams } from 'react-router';
import type { Order } from '@/shared/api/types';
import { formatDateTime, formatPercent, formatTime, isPositive, localized, ltr, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { parseCoordinate } from '@/shared/realtime/events';
import { useRealtime, type LiveStatus } from '@/shared/realtime/RealtimeProvider';
import { ConfirmDialog } from '@/shared/ui/Dialog';
import { TextArea } from '@/shared/ui/Field';
import { Icon } from '@/shared/ui/Icon';
import { Chip, ListSkeleton, PageHeader, SummaryRow, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { NotFoundPage } from '@/pages/NotFoundPage';
import { isActiveStatus, useOrder, useOrderActions } from './api';
import { statusTone } from './OrdersPage';
import { RatingDialog } from './RatingDialog';
import { TrackingMap } from './TrackingMap';

const STEPS = ['pending', 'accepted', 'assigned', 'picked_up', 'delivered'] as const;

/** F37–F43: details, live tracking (Reverb + 20 s polling fallback), cancel/request, ratings. */
export function OrderDetailPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const raw = useParams().orderId;
  const orderId = raw && /^\d+$/.test(raw) ? Number(raw) : 0;
  const [params] = useSearchParams();
  const realtime = useRealtime();
  // Poll faster only when realtime is not live.
  const order = useOrder(orderId, { pollMs: realtime.status === 'live' ? 60_000 : 20_000 });
  const errorMessage = useErrorMessage();
  const toast = useToast();
  const [driverPos, setDriverPos] = useState<{ lat: number; lng: number; at: string } | null>(null);
  const [rating, setRating] = useState<'order' | 'driver' | null>(null);
  const sawActive = useRef(false);

  const status = order.data?.status;
  const active = status ? isActiveStatus(status) : false;
  const refetch = order.refetch;

  // Join private-order.{id} while active; re-read REST after each status event; leave when finished.
  useEffect(() => {
    if (!orderId || !active) return;
    return realtime.watchOrder(orderId, {
      onStatus: () => void refetch(),
      onLocation: (e) => {
        const lat = parseCoordinate(e.lat);
        const lng = parseCoordinate(e.lng);
        if (lat !== null && lng !== null) setDriverPos({ lat, lng, at: e.at });
      },
    });
  }, [orderId, active, realtime, refetch]);

  // Show the rating dialog once automatically after a live delivery (F43).
  useEffect(() => {
    if (!order.data) return;
    if (isActiveStatus(order.data.status)) sawActive.current = true;
    const r = order.data.ratings;
    if (order.data.status === 'delivered' && sawActive.current && r && (r.can_rate_order || r.can_rate_driver)) {
      const key = `waffrli.rating-prompted.${order.data.id}`;
      try {
        if (!sessionStorage.getItem(key)) {
          sessionStorage.setItem(key, '1');
          setRating('order');
        }
      } catch {
        // storage blocked: skip the automatic prompt
      }
    }
  }, [order.data]);

  if (!orderId) return <NotFoundPage />;
  if (order.isPending) return <ListSkeleton rows={4} className="h-32" />;
  if (order.isError) return <ErrorState message={errorMessage(order.error)} onRetry={() => void order.refetch()} />;
  const o = order.data;
  const destination =
    o.delivery?.lat != null && o.delivery?.lng != null
      ? { lat: Number(o.delivery.lat), lng: Number(o.delivery.lng) }
      : null;
  const tracking = o.status === 'assigned' || o.status === 'picked_up';

  return (
    <div className="mx-auto max-w-4xl">
      {params.get('placed') ? (
        <div role="status" className="mb-5 flex items-start gap-3 rounded-card bg-hero p-4 text-on-hero">
          <Icon name="check" className="size-7 rounded-full bg-gold p-1 text-on-gold" />
          <div>
            <p className="text-lg font-bold">{t('orderPlacedTitle')}</p>
            <p className="text-on-hero/85">{t('orderPlacedBody')}</p>
          </div>
        </div>
      ) : null}
      <PageHeader
        title={active ? t('trackingTitle', { number: ltr(o.order_number) }) : t('orderDetailTitle')}
        eyebrow={active ? t('trackingEyebrow') : undefined}
        back="/orders"
        actions={
          <button
            type="button"
            className="btn-ghost"
            aria-label={t('orderNumberCopy')}
            onClick={() => {
              void navigator.clipboard?.writeText(o.order_number).then(() => toast.show(t('orderNumberCopied')));
            }}
          >
            <Icon name="copy" />
          </button>
        }
      />

      <div className="grid gap-5 lg:grid-cols-[1fr_22rem]">
        <div className="flex flex-col gap-4">
          <section className="card p-4" aria-labelledby="od-status">
            <div className="mb-3 flex flex-wrap items-center gap-2">
              <h2 id="od-status" className="flex-1 font-bold">
                {t('orderStatusTitle')}
              </h2>
              <Chip tone={statusTone(o.status)}>{o.status_label}</Chip>
              {active ? <LivePill status={realtime.configured ? realtime.status : 'off'} /> : null}
            </div>
            <p className="mb-3 text-sm text-muted">
              {t('orderNumberDate', { number: ltr(o.order_number), date: formatDateTime(o.created_at, lang) })}
            </p>
            {o.status === 'cancelled' ? (
              <div className="rounded-chip bg-danger/10 p-3 text-danger">
                <p className="font-bold">{t('cancellationTitle')}</p>
                {o.cancellation ? (
                  <p className="text-sm">
                    {[
                      o.cancellation.by_label,
                      o.cancellation.reason_label ?? o.cancellation.reason,
                      formatDateTime(o.cancellation.at, lang),
                    ]
                      .filter(Boolean)
                      .join(' · ')}
                  </p>
                ) : null}
              </div>
            ) : (
              <Progress order={o} />
            )}
            {o.status === 'delivered' ? <p className="mt-3 text-sm text-muted">{t('orderFinished')}</p> : null}
          </section>

          {tracking || (active && destination) ? (
            <section className="card flex flex-col gap-3 p-4" aria-labelledby="od-map">
              <h2 id="od-map" className="font-bold">
                {t('trackingMapTitle')}
              </h2>
              {tracking ? (
                <TrackingMap destination={destination} driver={driverPos} />
              ) : (
                <p className="text-sm text-muted">{t('trackingNoMapYet')}</p>
              )}
              {tracking ? (
                <p className="text-sm text-muted" aria-live="polite">
                  {driverPos
                    ? t('driverLocationAt', { time: formatTime(driverPos.at, lang) })
                    : t('waitingDriverLocation')}
                </p>
              ) : null}
            </section>
          ) : null}

          {o.driver ? (
            <section className="card flex items-center gap-3 p-4" aria-label={t('driverTitle')}>
              <span className="rounded-full bg-chip p-3 text-accent">
                <Icon name="truck" />
              </span>
              <div>
                <p className="text-sm text-muted">{t('driverTitle')}</p>
                <p className="font-bold">{t('driverLine', { name: o.driver.first_name })}</p>
                {o.driver.vehicle_type ? (
                  <p className="text-sm text-muted">{vehicleLabel(o.driver.vehicle_type, t)}</p>
                ) : null}
              </div>
            </section>
          ) : null}

          <RatingsCard order={o} onRate={setRating} />

          <section className="card p-4" aria-labelledby="od-items">
            <h2 id="od-items" className="mb-1 font-bold">
              <Link to={`/stores/${o.branch.id}`} className="hover:text-primary">
                {o.branch.store.name}
              </Link>{' '}
              <span className="font-normal text-muted">· {o.branch.name}</span>
            </h2>
            <ul className="divide-y divide-line">
              {(o.items ?? []).map((item, i) => (
                <li key={`${item.product_id}-${i}`} className="flex gap-3 py-3">
                  <span dir="ltr" className="font-bold text-accent">
                    {item.quantity}×
                  </span>
                  <div className="min-w-0 flex-1">
                    <p className="font-semibold break-words">{localized(item.name, lang)}</p>
                    {item.options.length ? (
                      <p className="text-sm text-muted">
                        {item.options
                          .map((op) => `${localized(op.group, lang)}: ${localized(op.option, lang)}`)
                          .join(t('listSeparator'))}
                      </p>
                    ) : null}
                    {item.notes ? <p className="text-sm text-muted italic">“{item.notes}”</p> : null}
                    {isPositive(item.offer_discount) ? (
                      <p className="text-sm text-accent">
                        {item.offer?.percent
                          ? t('lineOfferDiscountPercent', {
                              percent: formatPercent(item.offer.percent),
                              amount: money(item.offer_discount, o.currency.code, lang, o.currency),
                            })
                          : t('lineOfferDiscount', {
                              amount: money(item.offer_discount, o.currency.code, lang, o.currency),
                            })}
                      </p>
                    ) : null}
                  </div>
                  {item.line_total ? (
                    <span className="shrink-0 font-semibold">
                      {money(item.line_total, o.currency.code, lang, o.currency)}
                    </span>
                  ) : null}
                </li>
              ))}
            </ul>
          </section>

          {o.delivery ? (
            <section className="card p-4" aria-labelledby="od-addr">
              <h2 id="od-addr" className="mb-1 font-bold">
                {t('deliveryAddressTitle')}
              </h2>
              <p className="font-semibold">{o.delivery.address.label}</p>
              <p className="text-sm text-muted">
                {[o.delivery.address.line, o.delivery.address.details].filter(Boolean).join(' · ')}
              </p>
              {o.delivery.notes ? <p className="mt-2 text-sm">“{o.delivery.notes}”</p> : null}
            </section>
          ) : null}

          {o.status_history?.length ? (
            <section className="card p-4" aria-labelledby="od-hist">
              <h2 id="od-hist" className="mb-2 font-bold">
                {t('orderProgress')}
              </h2>
              <ol className="flex flex-col gap-2 text-sm">
                {o.status_history.map((h, i) => (
                  <li key={i} className="flex justify-between gap-3">
                    <span>{h.from === h.to && h.to === 'assigned' ? t('statusDriverChanged') : h.to_label}</span>
                    <time className="text-muted" dateTime={h.at}>
                      {formatDateTime(h.at, lang)}
                    </time>
                  </li>
                ))}
              </ol>
            </section>
          ) : null}

          {o.cancellation_requests?.length ? (
            <section className="card p-4" aria-labelledby="od-creq">
              <h2 id="od-creq" className="mb-2 font-bold">
                {t('cancellationRequestsTitle')}
              </h2>
              <ul className="flex flex-col gap-2 text-sm">
                {o.cancellation_requests.map((r, i) => (
                  <li key={i} className="rounded-chip bg-chip p-3">
                    <div className="flex justify-between gap-2">
                      <Chip>{r.status_label}</Chip>
                      <span className="text-muted">{formatDateTime(r.created_at, lang)}</span>
                    </div>
                    {r.note ? <p className="mt-1">{r.note}</p> : null}
                    {r.admin_note ? <p className="mt-1 text-muted">{r.admin_note}</p> : null}
                  </li>
                ))}
              </ul>
            </section>
          ) : null}
        </div>

        <aside className="flex flex-col gap-4">
          <section className="card p-4" aria-labelledby="od-sum">
            <h2 id="od-sum" className="mb-3 font-bold">
              {t('receiptTitle')}
            </h2>
            <OrderAmounts order={o} />
          </section>
          {o.payments?.length ? (
            <section className="card p-4" aria-labelledby="od-pay">
              <h2 id="od-pay" className="mb-2 font-bold">
                {t('paymentLabel')}
              </h2>
              <ul className="flex flex-col gap-2 text-sm">
                {o.payments.map((p, i) => (
                  <li key={i} className="flex justify-between gap-2">
                    <span>
                      {localized(p.method_label, lang)} · <span className="text-muted">{p.status_label}</span>
                    </span>
                    <span className="font-semibold">{money(p.amount, o.currency.code, lang, o.currency)}</span>
                  </li>
                ))}
              </ul>
            </section>
          ) : null}
          {o.refunds?.length ? (
            <section className="card p-4" aria-labelledby="od-ref">
              <h2 id="od-ref" className="mb-2 font-bold">
                {t('refundsTitle')}
              </h2>
              <ul className="flex flex-col gap-2 text-sm">
                {o.refunds.map((r, i) => (
                  <li key={i} className="flex justify-between gap-2">
                    <span>{r.reason_label ?? r.reason}</span>
                    <span className="font-semibold">{money(r.amount, o.currency.code, lang, o.currency)}</span>
                  </li>
                ))}
              </ul>
            </section>
          ) : null}
          <CancelActions order={o} />
        </aside>
      </div>
      {rating ? (
        <RatingDialog order={o} open onOpenChange={(open) => !open && setRating(null)} initialTarget={rating} />
      ) : null}
    </div>
  );
}

function vehicleLabel(type: string, t: (k: string) => string): string {
  const map: Record<string, string> = { car: 'vehicleCar', motorcycle: 'vehicleMotorcycle', bicycle: 'vehicleBicycle' };
  return map[type] ? t(map[type]) : type;
}

export function LivePill({ status }: { status: LiveStatus }) {
  const { t } = useTranslation();
  const map = {
    live: { text: t('liveConnected'), dot: 'bg-accent', tone: 'success' as const },
    connecting: { text: t('liveConnecting'), dot: 'bg-gold', tone: 'gold' as const },
    reconnecting: { text: t('liveReconnecting'), dot: 'bg-gold', tone: 'gold' as const },
    off: { text: t('liveOff'), dot: 'bg-muted', tone: 'muted' as const },
  }[status];
  return (
    <span role="status" aria-live="polite">
      <Chip tone={map.tone}>
        <span
          className={`size-2 rounded-full ${map.dot} ${status === 'live' ? 'animate-pulse' : ''}`}
          aria-hidden="true"
        />
        {map.text}
      </Chip>
    </span>
  );
}

function Progress({ order }: { order: Order }) {
  const { t } = useTranslation();
  const current = STEPS.indexOf(order.status as (typeof STEPS)[number]);
  const labels: Record<(typeof STEPS)[number], [string, string]> = {
    pending: [t('statusPending'), t('stepPendingBody')],
    accepted: [t('statusAccepted'), t('stepAcceptedBody')],
    assigned: [t('statusAssigned'), t('stepAssignedBody')],
    picked_up: [t('statusPickedUp'), t('stepPickedUpBody')],
    delivered: [t('statusDelivered'), t('stepDeliveredBody')],
  };
  return (
    <ol className="flex flex-col gap-0" aria-label={t('orderProgress')}>
      {STEPS.map((step, i) => {
        const done = current >= 0 && i <= current;
        const isCurrent = i === current;
        const at = order.status_history?.filter((h) => h.to === step).at(-1)?.at;
        return (
          <li key={step} className="relative flex gap-3 pb-4 last:pb-0" aria-current={isCurrent ? 'step' : undefined}>
            {i < STEPS.length - 1 ? (
              <span
                aria-hidden="true"
                className={`absolute start-[11px] top-6 h-[calc(100%-1rem)] w-0.5 ${i < current ? 'bg-accent' : 'bg-line'}`}
              />
            ) : null}
            <span
              aria-hidden="true"
              className={`z-10 flex size-6 shrink-0 items-center justify-center rounded-full ${done ? 'bg-accent text-white' : 'border-2 border-line bg-surface'}`}
            >
              {done ? <Icon name="check" className="size-4" /> : null}
            </span>
            <div className="min-w-0 flex-1">
              <p className={`font-semibold ${done ? '' : 'text-muted'}`}>
                {labels[step][0]}
                <span className="sr-only">{done ? ' ✓' : ''}</span>
              </p>
              <p className="text-sm text-muted">{isCurrent || done ? labels[step][1] : t('stepLater')}</p>
              {at ? <p className="text-xs text-muted">{formatTime(at, currentLanguage())}</p> : null}
            </div>
          </li>
        );
      })}
    </ol>
  );
}

function OrderAmounts({ order }: { order: Order }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const a = order.amounts;
  const c = order.currency;
  const m = (v: string | null | undefined) => money(v ?? null, c.code, lang, c);
  if (!a) return <SummaryRow label={t('finalTotal')} value={m(order.total)} strong />;
  const plusPercent = formatPercent(a.plus_discount_percent);
  const deliveryPercent = formatPercent(a.plus_delivery_discount_percent);
  return (
    <dl className="flex flex-col gap-1.5 text-sm">
      <SummaryRow label={t('subtotalLabel')} value={m(a.subtotal)} />
      {isPositive(a.offer_discount) ? (
        <SummaryRow label={t('summaryDiscounts')} value={`− ${m(a.offer_discount)}`} tone="success" />
      ) : null}
      {isPositive(a.plus_discount) ? (
        <SummaryRow
          label={plusPercent ? t('summaryPlusPercent', { percent: plusPercent }) : t('summaryPlusStore')}
          value={`− ${m(a.plus_discount)}`}
          tone="success"
        />
      ) : null}
      {isPositive(a.delivery_fee_original) && a.delivery_fee_original !== a.delivery_fee ? (
        <SummaryRow label={t('summaryDeliveryOriginal')} value={m(a.delivery_fee_original)} />
      ) : null}
      {isPositive(a.plus_delivery_discount) ? (
        <SummaryRow
          label={
            deliveryPercent
              ? t('summaryPlusDeliveryDiscountPercent', { percent: deliveryPercent })
              : t('summaryPlusDeliveryDiscount')
          }
          value={`− ${m(a.plus_delivery_discount)}`}
          tone="success"
        />
      ) : null}
      {a.free_delivery_applied ? (
        <SummaryRow label={t('summaryPlusFreeDelivery')} value={t('plusFreeDelivery')} tone="success" />
      ) : null}
      <SummaryRow label={t('summaryDeliveryFinal')} value={m(a.delivery_fee)} />
      <div className="my-1 border-t border-line" />
      <SummaryRow label={t('finalTotal')} value={m(a.total || order.total)} strong />
    </dl>
  );
}

function RatingsCard({ order, onRate }: { order: Order; onRate: (target: 'order' | 'driver') => void }) {
  const { t } = useTranslation();
  const r = order.ratings;
  if (!r) return null; // backend without ratings: hide the UI
  if (order.status !== 'delivered') {
    return order.status === 'cancelled' ? null : (
      <section className="card p-4 text-sm text-muted" aria-label={t('ratingsCardTitle')}>
        {t('ratingNotYetDelivered')}
      </section>
    );
  }
  if (!r.can_rate_order && !r.can_rate_driver && !r.order && !r.driver) return null;
  const rows: { target: 'order' | 'driver'; label: string; saved: typeof r.order; can: boolean; action: string }[] = [
    {
      target: 'order',
      label: t('ratingOrderLabel'),
      saved: r.order,
      can: r.can_rate_order,
      action: t('rateOrderAction'),
    },
    {
      target: 'driver',
      label: t('ratingDriverLabel'),
      saved: r.driver,
      can: r.can_rate_driver,
      action: t('rateDriverAction'),
    },
  ];
  return (
    <section className="card p-4" aria-labelledby="od-rate">
      <h2 id="od-rate" className="mb-1 font-bold">
        {t('ratingsCardTitle')}
      </h2>
      {r.can_rate_order && !r.order ? <p className="mb-2 text-sm text-muted">{t('trackingRatePrompt')}</p> : null}
      <ul className="flex flex-col gap-2">
        {rows
          .filter((row) => row.can || row.saved)
          .map((row) => (
            <li key={row.target} className="flex items-center justify-between gap-3">
              <div>
                <p className="font-semibold">{row.label}</p>
                {row.saved ? (
                  <p
                    className="flex items-center gap-1 text-sm"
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
                  </p>
                ) : (
                  <p className="text-sm text-muted">{t('ratingNotRated')}</p>
                )}
              </div>
              {row.can ? (
                <button type="button" className="btn-secondary btn-sm" onClick={() => onRate(row.target)}>
                  {row.saved ? t('ratingEdit') : row.action}
                </button>
              ) : null}
            </li>
          ))}
      </ul>
    </section>
  );
}

function CancelActions({ order }: { order: Order }) {
  const { t } = useTranslation();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const { cancel, requestCancellation } = useOrderActions(order.id);
  const [mode, setMode] = useState<'cancel' | 'request' | null>(null);
  const [note, setNote] = useState('');
  if (!order.can_cancel && !order.can_request_cancellation) return null;
  const mutation = mode === 'request' ? requestCancellation : cancel;
  return (
    <section className="card p-4">
      {order.can_cancel ? (
        <button type="button" className="btn-danger w-full" onClick={() => setMode('cancel')}>
          {t('cancelOrder')}
        </button>
      ) : (
        <button type="button" className="btn-secondary w-full text-danger" onClick={() => setMode('request')}>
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
    </section>
  );
}
