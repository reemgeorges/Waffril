import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { Order, OrderPickup } from '@/shared/api/types';
import { formatDateTime, isPositive, ltr, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Icon, type IconName } from '@/shared/ui/Icon';
import { BrandCard, CardTitle } from './shared';

/** Whole minutes until the order is expected to be ready, by the server's clock; null = nothing to count. */
// eslint-disable-next-line react-refresh/only-export-components
export function minutesLeft(pickup: OrderPickup, receivedAt: number, now: number): number | null {
  if (pickup.stage !== 'preparing' || !pickup.expected_ready_at) return null;
  const serverNow = new Date(pickup.server_time).getTime() + (now - receivedAt);
  return Math.max(0, Math.ceil((new Date(pickup.expected_ready_at).getTime() - serverNow) / 60_000));
}

/** When this copy of the order was read, and the time since (the countdown moves every 5 seconds). */
function useClock(pickup: OrderPickup) {
  const [received, setReceived] = useState(() => ({ key: pickup.server_time, at: Date.now() }));
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const at = Date.now();
    setReceived({ key: pickup.server_time, at });
    setNow(at);
    const timer = setInterval(() => setNow(Date.now()), 5_000);
    return () => clearInterval(timer);
  }, [pickup.server_time]);
  const at = received.key === pickup.server_time ? received.at : now;
  return { receivedAt: at, left: minutesLeft(pickup, at, now) };
}

/** The app's PickupPlaceCard: branch, address, usual preparation time, map and phone. */
export function PickupPlaceCard({
  place,
  showEstimate = false,
}: {
  place: OrderPickup['location'];
  showEstimate?: boolean;
}) {
  const { t } = useTranslation();
  if (!place) return null;
  const action =
    'flex min-h-11 flex-1 items-center justify-center gap-1.5 rounded-chip border border-line px-3 text-[13px] font-bold text-accent hover:bg-chip';
  return (
    <BrandCard>
      <CardTitle icon="pin">{t('pickupPlace')}</CardTitle>
      <p className="text-sm font-bold">{[place.store_name, place.branch_name].filter(Boolean).join(' · ')}</p>
      {place.address ? <p className="text-[13px] text-muted">{place.address}</p> : null}
      {showEstimate && place.estimated_preparation_minutes ? (
        <p className="mt-1.5 flex items-center gap-1.5 text-[13px]">
          <Icon name="history" className="size-4 text-accent" />
          {t('estimatedPreparation', { time: t('pickupMinutes', { minutes: place.estimated_preparation_minutes }) })}
        </p>
      ) : null}
      {(place.lat && place.lng) || place.phone ? (
        <div className="mt-2.5 flex flex-wrap gap-2">
          {place.lat && place.lng ? (
            <a
              href={`https://www.google.com/maps/search/?api=1&query=${place.lat},${place.lng}`}
              target="_blank"
              rel="noopener noreferrer"
              className={action}
            >
              <Icon name="map" className="size-[18px]" />
              {t('openInMaps')}
            </a>
          ) : null}
          {place.phone ? (
            <a href={`tel:${place.phone}`} className={action} title={ltr(place.phone)}>
              <Icon name="phone" className="size-[18px]" />
              {t('callRestaurant')}
            </a>
          ) : null}
        </div>
      ) : null}
    </BrandCard>
  );
}

/** The code for the counter: large and easy to read out, larger still once the order is ready. */
function PickupCodeBox({ code, ready }: { code: string; ready: boolean }) {
  const { t } = useTranslation();
  return (
    <div
      className={`mt-3 rounded-chip border-[1.5px] px-3 py-3 text-center ${ready ? 'border-gold/90 bg-gold/15' : 'border-gold/50 bg-gold/10'}`}
    >
      <p className="text-[13px] font-bold">{t('pickupCode')}</p>
      <p
        dir="ltr"
        className={`leading-tight font-bold tracking-[0.2em] text-primary ${ready ? 'text-[44px]' : 'text-[30px]'}`}
      >
        <span aria-hidden="true" data-testid="pickup-code">
          {code}
        </span>
        <span className="sr-only">{t('pickupCodeSpoken', { digits: [...code].join(' ') })}</span>
      </p>
      <p className="text-[13px] text-muted">{t('codeHint')}</p>
      {!ready ? <p className="text-[13px] font-semibold">{t('codeLater')}</p> : null}
    </div>
  );
}

const STAGE_ICONS: Record<string, IconName> = {
  submitted: 'send',
  confirmed: 'check',
  preparing: 'chef',
  ready_for_pickup: 'bag',
  collected: 'check',
  cancelled: 'cancel',
};

/**
 * Self-pickup order, as the app's PickupOrderCard: the stage, how long is left, the code, what is
 * still paid at the restaurant; then where to go and the restaurant's own steps. Nothing about a
 * driver is ever shown.
 */
export function PickupCards({ order }: { order: Order }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const pickup = order.pickup;
  if (!pickup) return null;
  const cancelled = order.status === 'cancelled' || pickup.stage === 'cancelled';
  return (
    <>
      <PickupStatusCard pickup={pickup} open={!cancelled && pickup.stage !== 'collected'} />
      {!cancelled ? (
        <>
          <PickupPlaceCard place={pickup.location} showEstimate={pickup.stage === 'submitted'} />
          {pickup.timeline.length ? (
            <BrandCard>
              <CardTitle icon="route">{t('orderProgress')}</CardTitle>
              <PickupTimeline pickup={pickup} lang={lang} />
            </BrandCard>
          ) : null}
        </>
      ) : null}
    </>
  );
}

function PickupStatusCard({ pickup, open }: { pickup: OrderPickup; open: boolean }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const { left, receivedAt } = useClock(pickup);
  const ready = pickup.stage === 'ready_for_pickup';
  const delayed = pickup.is_delayed || left === 0;
  const due = isPositive(pickup.payment.amount_due);
  return (
    <BrandCard className={ready ? 'border-gold' : ''}>
      <div role="status" aria-live="polite">
        <CardTitle icon={STAGE_ICONS[pickup.stage] ?? 'store'}>
          {ready ? t('pickupReadyTitle') : pickup.stage_label}
        </CardTitle>
        {pickup.stage === 'submitted' ? <p className="text-[13px] text-muted">{t('pickupWaiting')}</p> : null}
        {pickup.stage === 'collected' && pickup.collected_at ? (
          <p className="text-[13px] text-muted">{formatDateTime(pickup.collected_at, lang)}</p>
        ) : null}
        {pickup.stage === 'preparing' && (delayed || left !== null) ? (
          <p className="mt-1 flex items-center gap-1.5 text-sm font-bold">
            <Icon name="history" className={`size-[18px] ${delayed ? 'text-gold' : 'text-accent'}`} />
            {delayed ? t('pickupDelayed') : t('readyIn', { time: t('pickupMinutes', { minutes: left }) })}
          </p>
        ) : null}
      </div>
      {open && pickup.code ? <PickupCodeBox code={pickup.code} ready={ready} /> : null}
      {open ? (
        <>
          <p className="mt-3 flex items-center gap-2 text-sm font-bold">
            <Icon name={due ? 'cash' : 'check'} className="size-5 text-accent" />
            {due
              ? t('payAtRestaurant', { amount: ltr(money(pickup.payment.amount_due, pickup.payment.currency, lang)) })
              : t('alreadyPaid')}
          </p>
          <p className="mt-2 text-xs text-muted">
            {t('lastUpdate', { time: formatDateTime(new Date(receivedAt).toISOString(), lang) })}
          </p>
        </>
      ) : null}
    </BrandCard>
  );
}

function PickupTimeline({ pickup, lang }: { pickup: OrderPickup; lang: string }) {
  const { t } = useTranslation();
  const steps = pickup.timeline;
  const current = steps.findLastIndex((s) => s.done);
  return (
    <ol aria-label={t('orderProgress')} className="mt-1">
      {steps.map((step, i) => (
        <li key={step.key} className="flex gap-3" aria-current={i === current ? 'step' : undefined}>
          <span className="flex flex-col items-center pt-1">
            <span
              className={`flex size-[22px] shrink-0 items-center justify-center rounded-full ${!step.done ? 'border border-line bg-bg' : i === current ? 'bg-gold text-on-gold' : 'bg-primary text-on-primary'}`}
            >
              {!step.done ? null : i === current ? (
                <span className="size-2 rounded-full bg-current" />
              ) : (
                <Icon name="check" className="size-3.5" />
              )}
            </span>
            {i < steps.length - 1 ? (
              <span className={`w-0.5 flex-1 ${i < current ? 'bg-primary' : 'bg-line'}`} />
            ) : null}
          </span>
          <div className="pt-[3px] pb-3">
            <p className={`text-sm font-bold ${step.done ? '' : 'text-muted'}`}>{step.label}</p>
            {step.done && step.at ? <p className="text-[13px] text-muted">{formatDateTime(step.at, lang)}</p> : null}
          </div>
        </li>
      ))}
    </ol>
  );
}
