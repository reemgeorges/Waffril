import { useTranslation } from 'react-i18next';
import { Link, Navigate } from 'react-router';
import trackClock from '@resources/assets/icons/track_clock.svg';
import trackConfirmed from '@resources/assets/icons/track_confirmed.svg';
import trackDelivered from '@resources/assets/icons/track_delivered.svg';
import trackOnTheWay from '@resources/assets/icons/track_on_the_way.svg';
import trackPickedUp from '@resources/assets/icons/track_picked_up.svg';
import trackPreparation from '@resources/assets/icons/track_preparation.svg';
import type { Order } from '@/shared/api/types';
import { formatDate, formatDateTime, localized, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Icon } from '@/shared/ui/Icon';
import { ListSkeleton, PageHeader, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { NotFoundPage } from '@/pages/NotFoundPage';
import { PackageContentsList } from '../catalog/components';
import { isActiveStatus } from './api';
import { useOrderIdParam } from './OrderDetailPage';
import { OrderStatusChip } from './OrdersPage';
import {
  BrandCard,
  CardTitle,
  historyText,
  LivePill,
  QuantityBadge,
  OrderReference,
  STEPS,
  useDeliveryRatingPrompt,
  useLiveOrder,
  vehicleLabel,
} from './shared';

const STEP_ICONS = [trackConfirmed, trackPreparation, trackPickedUp, trackOnTheWay, trackOnTheWay, trackDelivered];

function Svg({ src, className }: { src: string; className: string }) {
  return (
    <span
      aria-hidden="true"
      className={`block bg-current ${className}`}
      style={{
        mask: `url("${src}") center / contain no-repeat`,
        WebkitMask: `url("${src}") center / contain no-repeat`,
      }}
    />
  );
}

/**
 * F40 live tracking, as the app's tracking screen: summary with info tiles, the live connection
 * card (or "finished" + the rating prompt), the step timeline, the packages and the driver card.
 * The driver's position is never shown, and nothing is simulated: no ETA, phone or plate.
 */
export function TrackingPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const orderId = useOrderIdParam();
  const { order, lastEvent, live } = useLiveOrder(orderId);
  const errorMessage = useErrorMessage();
  useDeliveryRatingPrompt(order.data);
  if (!orderId) return <NotFoundPage />;
  if (order.isPending) return <ListSkeleton rows={4} className="h-32" />;
  if (order.isError) return <ErrorState message={errorMessage(order.error)} onRetry={() => void order.refetch()} />;
  const o = order.data;
  // A self-pickup order has no driver to follow: its details page is the live page.
  if (o.pickup) return <Navigate to={`/orders/${o.id}`} replace />;
  const items = (o.items ?? []).reduce((n, l) => n + l.quantity, 0);
  const methods = (o.payments ?? []).map((p) => localized(p.method_label, lang)).join(t('listSeparator'));
  const historyLast = o.status_history?.at(-1)?.at ?? null;
  const last = [lastEvent, historyLast].filter(Boolean).sort().at(-1) ?? null;
  const r = o.ratings;
  const rated = Boolean(r && (!r.can_rate_order || r.order) && (!r.can_rate_driver || r.driver));

  return (
    <div className="mx-auto max-w-3xl">
      <PageHeader title={t('trackOrder')} eyebrow={t('trackingEyebrow')} back={`/orders/${o.id}`} />
      <div className="relative -mt-10 flex flex-col gap-2">
        <BrandCard>
          <div className="flex items-center gap-3">
            <span className="flex size-14 shrink-0 items-center justify-center rounded-[12px] bg-chip text-accent">
              <Icon name="store" className="size-7" />
            </span>
            <div className="min-w-0 flex-1">
              <h2 className="truncate font-bold">{o.branch.store.name}</h2>
              <OrderReference number={o.order_number} className="text-[13px] text-muted" />
              <p className="text-[13px] text-muted">{formatDate(o.created_at, lang)}</p>
            </div>
          </div>
          <div className="mt-3 grid auto-cols-fr grid-flow-col gap-2">
            <InfoTile icon="wallet">
              <span className="font-bold text-primary">{money(o.total, o.currency.code, lang, o.currency)}</span>
            </InfoTile>
            <InfoTile icon="bag">{t('orderItemsCount', { count: items })}</InfoTile>
            {methods ? <InfoTile icon="cash">{methods}</InfoTile> : null}
          </div>
        </BrandCard>

        {isActiveStatus(o.status) ? (
          <BrandCard className="flex items-center gap-3">
            <span className="flex size-12 shrink-0 items-center justify-center rounded-full bg-primary text-on-primary">
              <Svg src={trackClock} className="size-[22px]" />
            </span>
            <div>
              <LivePill status={live} />
              {last ? (
                <p className="mt-1 text-[13px] text-muted">{t('lastUpdate', { time: formatDateTime(last, lang) })}</p>
              ) : null}
            </div>
          </BrandCard>
        ) : (
          <>
            <BrandCard className="flex items-center gap-2">
              <OrderStatusChip order={o} />
              <p className="flex-1 text-[13px] text-muted">{t('orderFinished')}</p>
            </BrandCard>
            {o.status === 'delivered' && r && (r.can_rate_order || r.can_rate_driver) ? (
              <section className="flex items-center gap-3 rounded-[20px] border border-[#e3cb8e]/80 bg-gradient-to-br from-[#0f4a39] to-[#083528] p-4 text-white">
                <Icon name="star" filled className="size-[30px] text-gold" />
                <p className="flex-1 text-sm font-bold">{t('trackingRatePrompt')}</p>
                <Link to={`/orders/${o.id}/rate`} className="btn-sm rounded-button bg-gold px-4 font-bold text-on-gold">
                  {rated ? t('ratingEdit') : t('trackingRateAction')}
                </Link>
              </section>
            ) : null}
          </>
        )}

        <Timeline order={o} />

        {(o.items ?? []).some((i) => i.package) ? (
          <BrandCard>
            <CardTitle icon="bag">{t('packagesTitle')}</CardTitle>
            <ul>
              {(o.items ?? []).map((i, n) =>
                i.package ? (
                  <li key={n} className="flex gap-2 pt-1">
                    <QuantityBadge quantity={i.quantity} />
                    <div>
                      <p className="text-sm font-bold">{localized(i.name, lang)}</p>
                      <PackageContentsList contents={i.package.contents} />
                    </div>
                  </li>
                ) : null,
              )}
            </ul>
          </BrandCard>
        ) : null}

        {o.driver ? (
          <BrandCard className="flex items-center gap-3">
            <span className="flex size-14 shrink-0 items-center justify-center rounded-full bg-chip text-xl font-bold">
              {[...o.driver.first_name][0] ?? ''}
            </span>
            <div>
              <p className="text-[13px] text-muted">{t('driverTitle')}</p>
              <p className="font-bold">{o.driver.first_name}</p>
              {vehicleLabel(o.driver.vehicle_type, t) ? (
                <p className="text-[13px] text-muted">{vehicleLabel(o.driver.vehicle_type, t)}</p>
              ) : null}
            </div>
          </BrandCard>
        ) : null}
      </div>
    </div>
  );
}

function InfoTile({ icon, children }: { icon: 'wallet' | 'bag' | 'cash'; children: React.ReactNode }) {
  return (
    <div className="flex flex-col items-center justify-center gap-1 rounded-chip border border-line px-1.5 py-2 text-center text-[13px] font-bold text-muted">
      <Icon name={icon} className="size-[18px]" />
      <span className="line-clamp-2">{children}</span>
    </div>
  );
}

/** The app's vertical timeline: inset tiles, done = brand, current = gold (tinted), upcoming = subtle. */
function Timeline({ order: o }: { order: Order }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  if (o.status === 'cancelled') {
    return (
      <BrandCard>
        <CardTitle icon="cancel">{t('cancellationTitle')}</CardTitle>
        {(o.status_history ?? []).map((h, i) => (
          <p key={i} className="text-[13px]">
            {[
              historyText(t, h.to, h.to_label, h.from === h.to && h.to === 'assigned'),
              formatDateTime(h.at, lang),
            ].join(' · ')}
          </p>
        ))}
      </BrandCard>
    );
  }
  const current = o.status === 'delivered' ? STEPS.length : STEPS.indexOf(o.status as (typeof STEPS)[number]);
  const bodies = [
    t('stepPendingBody'),
    t('stepAcceptedBody'),
    t('stepAssignedBody'),
    t('stepPickedUpBody'),
    t('stepDriverArrivedBody'),
    t('stepDeliveredBody'),
  ];
  return (
    <BrandCard>
      <ol aria-label={t('orderProgress')}>
        {STEPS.map((step, i) => {
          const skipped = step === 'driver_arrived' && !o.status_history?.some((h) => h.to === step);
          const state = i === current ? 'current' : i < current && !skipped ? 'done' : 'upcoming';
          // As the app: the first time for the two opening steps, the latest one for the others (an
          // order can be reassigned); an arrival nobody recorded is not shown as done.
          const times = (o.status_history ?? []).filter((h) => h.to === step);
          const at = (i < 2 ? times[0] : times.at(-1))?.at;
          const subtitle = [
            state === 'done' && at ? formatDateTime(at, lang) : null,
            state === 'upcoming' && i > current ? t('stepLater') : null,
            state === 'done' && step === 'pending' ? t('orderPlacedTitle') : bodies[i],
          ]
            .filter(Boolean)
            .join(' · ');
          return (
            <li key={step} aria-current={state === 'current' ? 'step' : undefined}>
              {i > 0 ? (
                <span className={`ms-[31px] block h-2.5 w-0.5 ${i <= current ? 'bg-primary' : 'bg-line'}`} />
              ) : null}
              <div
                className={`flex items-center gap-3 rounded-chip border p-2 ${state === 'current' ? 'border-gold/60 bg-gold/10' : 'border-line bg-surface'}`}
              >
                <span
                  className={`flex size-10 shrink-0 items-center justify-center rounded-full ${state === 'done' ? 'bg-primary text-on-primary' : state === 'current' ? 'bg-gold text-on-gold' : 'border-[1.5px] border-line bg-surface text-muted'}`}
                >
                  <Svg src={STEP_ICONS[i] ?? trackConfirmed} className="size-[21px]" />
                </span>
                <div className="min-w-0 flex-1">
                  <p className={`text-sm font-bold ${state === 'upcoming' ? 'text-muted' : ''}`}>
                    {historyText(t, step, '')}
                  </p>
                  <p className="text-[13px] text-muted">{subtitle}</p>
                </div>
                {state === 'done' ? <Icon name="check" className="size-5 text-accent" /> : null}
              </div>
            </li>
          );
        })}
      </ol>
    </BrandCard>
  );
}
