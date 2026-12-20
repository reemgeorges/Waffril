import { useEffect, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import type { Order, OrderItem } from '@/shared/api/types';
import Big from 'big.js';
import { formatPercent, isPositive, ltr, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { parseCoordinate } from '@/shared/realtime/events';
import { useRealtime, type LiveStatus } from '@/shared/realtime/RealtimeProvider';
import { Icon, type IconName } from '@/shared/ui/Icon';
import { useToast } from '@/shared/ui/Toast';
import { isActiveStatus, useOrder } from './api';

export const STEPS = ['pending', 'accepted', 'assigned', 'picked_up', 'driver_arrived', 'delivered'] as const;

/**
 * One order kept live: Reverb `private-order.{id}` while active (REST re-read after each status
 * event, 10 s polling when realtime is down) plus the driver's real reported position.
 */
// eslint-disable-next-line react-refresh/only-export-components
export function useLiveOrder(orderId: number) {
  const realtime = useRealtime();
  const order = useOrder(orderId, { pollMs: realtime.status === 'live' ? 60_000 : 10_000 });
  const [driverPos, setDriverPos] = useState<{ lat: number; lng: number; at: string } | null>(null);
  const [lastEvent, setLastEvent] = useState<string | null>(null);
  const active = order.data ? isActiveStatus(order.data.status) : false;
  const refetch = order.refetch;
  useEffect(() => {
    if (!orderId || !active) return;
    return realtime.watchOrder(orderId, {
      onStatus: () => {
        setLastEvent(new Date().toISOString());
        void refetch();
      },
      onLocation: (e) => {
        const lat = parseCoordinate(e.lat);
        const lng = parseCoordinate(e.lng);
        if (lat !== null && lng !== null) setDriverPos({ lat, lng, at: e.at });
      },
    });
  }, [orderId, active, realtime, refetch]);
  return { order, driverPos, lastEvent, live: realtime.status };
}

/**
 * The app's DeliveryRatingPrompt (simplified for the web): when this page saw the order active and
 * it turns delivered with something left to rate, the rating page opens by itself, once per order.
 */
// eslint-disable-next-line react-refresh/only-export-components
export function useDeliveryRatingPrompt(order: Order | undefined) {
  const navigate = useNavigate();
  const sawActive = useRef(false);
  useEffect(() => {
    if (!order) return;
    if (isActiveStatus(order.status)) sawActive.current = true;
    const r = order.ratings;
    const outstanding = r && ((r.can_rate_order && !r.order) || (r.can_rate_driver && !r.driver));
    if (order.status !== 'delivered' || !sawActive.current || !outstanding) return;
    const key = `waffrli.rating-prompted.${order.id}`;
    try {
      if (sessionStorage.getItem(key)) return;
      sessionStorage.setItem(key, '1');
    } catch {
      return; // storage blocked: skip the automatic prompt
    }
    void navigate(`/orders/${order.id}/rate`);
  }, [order, navigate]);
}

/** The app's history wording ("Placed", "Accepted"...), server label for an unknown status. */
// eslint-disable-next-line react-refresh/only-export-components
export function historyText(t: (k: string) => string, status: string, label: string, reassigned = false): string {
  if (reassigned) return t('statusDriverChanged');
  const keys: Record<string, string> = {
    pending: 'statusPending',
    accepted: 'statusAccepted',
    assigned: 'statusAssigned',
    picked_up: 'statusPickedUp',
    driver_arrived: 'statusDriverArrived',
    delivered: 'statusDelivered',
    cancelled: 'orderStatusCancelled',
  };
  return keys[status] ? t(keys[status]) : label;
}

/** Tinted circle that marks a card's topic (app SectionIcon). */
export function SectionIcon({ name }: { name: IconName }) {
  return (
    <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-chip text-accent">
      <Icon name={name} className="size-[18px]" />
    </span>
  );
}

/** A card title with its topic icon at the end edge (app CardTitle). */
export function CardTitle({ children, icon, id }: { children: ReactNode; icon?: IconName; id?: string }) {
  return (
    <div className="mb-1 flex items-center gap-2">
      <h2 id={id} className="flex-1 text-[15px] font-bold">
        {children}
      </h2>
      {icon ? <SectionIcon name={icon} /> : null}
    </div>
  );
}

/** The app's white rounded card. */
export function BrandCard({
  children,
  className = '',
  ...rest
}: { children: ReactNode; className?: string } & Record<string, unknown>) {
  return (
    <section className={`card rounded-[20px] p-3 ${className}`} {...rest}>
      {children}
    </section>
  );
}

/** Round quantity badge in front of an order line. */
export function QuantityBadge({ quantity }: { quantity: number }) {
  return (
    <span
      dir="ltr"
      className="flex size-[30px] shrink-0 items-center justify-center rounded-[9px] bg-chip text-sm font-bold text-accent"
    >
      {quantity}
    </span>
  );
}

/** One order line's price, as the app's OrderLinePrice: the equation, then the offer and the result. */
export function LinePrice({ line, order }: { line: OrderItem; order: Order }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const m = (v: string | null | undefined) => money(v ?? null, order.currency.code, lang, order.currency);
  // The app's lineSubtotal: the server's line_subtotal, else quantity × unit price (exact decimals).
  const subtotal =
    line.line_subtotal ??
    (line.unit_price ? new Big(line.unit_price).times(line.quantity).toFixed(2) : line.line_total);
  const discount =
    line.offer_discount ?? (subtotal && line.line_total ? new Big(subtotal).minus(line.line_total).toFixed(2) : null);
  const discounted = isPositive(discount);
  return (
    <div className="text-sm text-primary">
      <p dir="ltr" className="rtl:text-right">
        {t('lineEquation', {
          quantity: line.quantity,
          unit: m(line.unit_price),
          total: m(discounted ? subtotal : line.line_total),
        })}
      </p>
      {discounted ? (
        <>
          <p className="text-accent">
            {line.offer?.percent
              ? t('lineOfferDiscountPercent', {
                  percent: formatPercent(line.offer.percent),
                  amount: `−${m(discount)}`,
                })
              : t('lineOfferDiscount', { amount: `−${m(discount)}` })}
          </p>
          <p className="font-bold">{t('lineAfterDiscount', { amount: ltr(m(line.line_total)) })}</p>
        </>
      ) : null}
    </div>
  );
}

/** The order reference, LTR, with a copy button (app OrderReference). */
export function OrderReference({ number, className = '' }: { number: string; className?: string }) {
  const { t } = useTranslation();
  const toast = useToast();
  return (
    <span className={`inline-flex items-center gap-1 ${className}`}>
      <span dir="ltr">{`#${number}`}</span>
      <button
        type="button"
        className="relative z-10 rounded-[6px] p-1 opacity-80 hover:opacity-100"
        aria-label={t('orderNumberCopy')}
        title={t('orderNumberCopy')}
        onClick={(e) => {
          e.preventDefault();
          void navigator.clipboard?.writeText(number).then(() => toast.show(t('orderNumberCopied')));
        }}
      >
        <Icon name="copy" className="size-3.5" />
      </button>
    </span>
  );
}

export function LivePill({ status }: { status: LiveStatus }) {
  const { t } = useTranslation();
  const map = {
    live: { text: t('liveConnected'), dot: 'bg-accent', cls: 'bg-chip text-accent' },
    connecting: { text: t('liveConnecting'), dot: 'bg-gold', cls: 'bg-gold/20 text-ink' },
    reconnecting: { text: t('liveReconnecting'), dot: 'bg-gold', cls: 'bg-gold/20 text-ink' },
    off: { text: t('liveOff'), dot: 'bg-muted', cls: 'bg-chip text-muted' },
  }[status];
  return (
    <span
      role="status"
      aria-live="polite"
      className={`inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-semibold ${map.cls}`}
    >
      <span
        className={`size-2 rounded-full ${map.dot} ${status === 'live' ? 'animate-pulse' : ''}`}
        aria-hidden="true"
      />
      {map.text}
    </span>
  );
}

/** Horizontal numbered steps (app StatusTimeline): done = brand green, current = gold. */
export function StatusTimeline({ current }: { current: number }) {
  const { t } = useTranslation();
  const steps = [
    t('statusPending'),
    t('statusAccepted'),
    t('statusAssigned'),
    t('statusPickedUp'),
    t('statusDriverArrived'),
    t('statusDelivered'),
  ];
  return (
    <ol className="flex items-start" aria-label={t('orderProgress')}>
      {steps.map((label, i) => (
        <li
          key={label}
          className="flex flex-1 flex-col items-center gap-1.5 text-center"
          aria-current={i === current ? 'step' : undefined}
        >
          <span
            className={`flex size-6 items-center justify-center rounded-full text-[13px] font-bold ${i < current ? 'bg-primary text-on-primary' : i === current ? 'bg-gold text-on-gold' : 'bg-bg text-muted'}`}
          >
            {i < current ? <Icon name="check" className="size-4" /> : <span dir="ltr">{i + 1}</span>}
          </span>
          <span className={`text-xs leading-tight ${i <= current ? 'font-bold' : 'text-muted'}`}>{label}</span>
        </li>
      ))}
    </ol>
  );
}

// eslint-disable-next-line react-refresh/only-export-components
export function vehicleLabel(type: string | null | undefined, t: (k: string) => string): string | null {
  const key = (type ?? '').toLowerCase();
  if (key === 'motorcycle' || key === 'motorbike') return t('vehicleMotorcycle');
  if (key === 'car') return t('vehicleCar');
  if (key === 'bicycle' || key === 'bike') return t('vehicleBicycle');
  return type || null;
}
