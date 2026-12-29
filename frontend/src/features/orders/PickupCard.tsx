import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { OrderPickup } from '@/shared/api/types';
import { formatDateTime, isPositive, ltr, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Icon } from '@/shared/ui/Icon';
import { BrandCard, CardTitle } from './shared';

/** Whole minutes until the order is expected to be ready, by the server's clock; null = nothing to count. */
// eslint-disable-next-line react-refresh/only-export-components
export function minutesLeft(pickup: OrderPickup, receivedAt: number, now: number): number | null {
  if (pickup.stage !== 'preparing' || !pickup.expected_ready_at) return null;
  const serverNow = new Date(pickup.server_time).getTime() + (now - receivedAt);
  return Math.max(0, Math.ceil((new Date(pickup.expected_ready_at).getTime() - serverNow) / 60_000));
}

function useMinutesLeft(pickup: OrderPickup): number | null {
  const [received, setReceived] = useState(() => ({ key: pickup.server_time, at: Date.now() }));
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const at = Date.now();
    setReceived({ key: pickup.server_time, at });
    setNow(at);
    const timer = setInterval(() => setNow(Date.now()), 15_000);
    return () => clearInterval(timer);
  }, [pickup.server_time]);
  return minutesLeft(pickup, received.key === pickup.server_time ? received.at : now, now);
}

/** Where to collect: branch, address, map and phone. */
export function PickupLocation({ location }: { location: OrderPickup['location'] }) {
  const { t } = useTranslation();
  if (!location) return null;
  const hasPoint = Boolean(location.lat && location.lng);
  return (
    <div>
      <p className="text-sm font-bold">{[location.store_name, location.branch_name].filter(Boolean).join(' · ')}</p>
      {location.address ? <p className="text-[13px] text-muted">{location.address}</p> : null}
      <div className="mt-1.5 flex flex-wrap gap-2">
        {hasPoint ? (
          <a
            href={`https://www.google.com/maps/search/?api=1&query=${location.lat},${location.lng}`}
            target="_blank"
            rel="noopener noreferrer"
            className="flex min-h-9 items-center gap-1 rounded-chip bg-chip px-3 text-[13px] font-bold text-accent"
          >
            <Icon name="pin" className="size-4" />
            {t('pickupOpenMap')}
          </a>
        ) : null}
        {location.phone ? (
          <a
            href={`tel:${location.phone}`}
            className="flex min-h-9 items-center gap-1 rounded-chip bg-chip px-3 text-[13px] font-bold text-accent"
          >
            <Icon name="phone" className="size-4" />
            {ltr(location.phone)}
          </a>
        ) : null}
      </div>
    </div>
  );
}

/**
 * Self-pickup order: the code for the counter, how long is left, where to go and what is still paid
 * there, then the restaurant's own steps. Nothing about a driver is ever shown.
 */
export function PickupCards({ pickup }: { pickup: OrderPickup }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const left = useMinutesLeft(pickup);
  const ready = pickup.stage === 'ready_for_pickup';
  const open = pickup.stage !== 'collected' && pickup.stage !== 'cancelled';
  const due = isPositive(pickup.payment.amount_due);
  return (
    <>
      {open ? (
        <BrandCard className={ready ? 'border-gold' : ''}>
          <div role="status" aria-live="polite">
            <p className="text-[15px] font-bold">{pickup.stage_label}</p>
            <p className="text-[13px] text-muted">
              {ready
                ? t('pickupReadyBody')
                : pickup.stage === 'submitted'
                  ? t('pickupSubmittedBody')
                  : pickup.is_delayed || left === 0
                    ? t('pickupDelayedBody')
                    : left !== null
                      ? t('pickupReadyIn', { count: left })
                      : t('pickupPreparingBody')}
            </p>
          </div>
          {pickup.code ? (
            <div className="mt-3 rounded-chip bg-chip p-3 text-center">
              <p className="text-[13px] font-semibold text-muted">{t('pickupCode')}</p>
              <p dir="ltr" data-testid="pickup-code" className="text-3xl font-bold tracking-[0.25em] text-primary">
                {pickup.code}
              </p>
              <p className="text-[13px] text-muted">{t('pickupCodeHelp')}</p>
            </div>
          ) : null}
          <p className="mt-2 text-sm font-bold">
            {due
              ? t('pickupPayAtRestaurant', { amount: money(pickup.payment.amount_due, pickup.payment.currency, lang) })
              : t('pickupNothingToPay')}
          </p>
        </BrandCard>
      ) : null}
      <BrandCard>
        <CardTitle icon="store">{t('pickupFrom')}</CardTitle>
        <PickupLocation location={pickup.location} />
      </BrandCard>
      {pickup.stage !== 'cancelled' ? (
        <BrandCard>
          <CardTitle icon="route">{t('orderProgress')}</CardTitle>
          <ol aria-label={t('orderProgress')}>
            {pickup.timeline.map((step) => (
              <li key={step.key} className="mt-1.5 flex items-start gap-2.5">
                <span
                  className={`mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full ${step.done ? 'bg-primary text-on-primary' : 'border border-line bg-bg'}`}
                >
                  {step.done ? <Icon name="check" className="size-3.5" /> : null}
                </span>
                <div>
                  <p className={`text-sm ${step.done ? 'font-bold' : 'text-muted'}`}>{step.label}</p>
                  {step.done && step.at ? (
                    <p className="text-[13px] text-muted">{formatDateTime(step.at, lang)}</p>
                  ) : null}
                </div>
              </li>
            ))}
          </ol>
        </BrandCard>
      ) : null}
    </>
  );
}
