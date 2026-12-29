import { useTranslation } from 'react-i18next';
import { PackageContentsList } from '../catalog/components';
import { Link, useLocation } from 'react-router';
import { isPositive, localized, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Icon } from '@/shared/ui/Icon';
import { ListSkeleton, PageHeader, SummaryRow, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { NotFoundPage } from '@/pages/NotFoundPage';
import Big from 'big.js';
import { useOrderIdParam } from '../orders/OrderDetailPage';
import { PickupCards } from '../orders/PickupCard';
import { statusText } from '../orders/OrdersPage';
import { LinePrice, OrderReference, STEPS, StatusTimeline, useLiveOrder } from '../orders/shared';
import { addressIcon } from './CheckoutPage';

/**
 * Order received, as the app's orderSuccess screen: the order number in the header, the status with
 * its timeline, the receipt from the server's order snapshot, the address, then Order details and
 * Back to home.
 */
export function OrderPlacedPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const orderId = useOrderIdParam();
  const replayed = Boolean((useLocation().state as { replayed?: boolean } | null)?.replayed);
  const { order } = useLiveOrder(orderId);
  const errorMessage = useErrorMessage();
  if (!orderId) return <NotFoundPage />;
  if (order.isPending) return <ListSkeleton rows={3} className="h-32" />;
  if (order.isError) return <ErrorState message={errorMessage(order.error)} onRetry={() => void order.refetch()} />;
  const o = order.data;
  const c = o.currency;
  const m = (v: string | null | undefined) => money(v ?? '0', c.code, lang, c);
  const a = o.amounts;
  const discounts = a ? new Big(a.offer_discount ?? '0').plus(a.plus_discount ?? '0').toFixed(2) : '0';
  const muted = 'text-[13px] text-muted';
  return (
    <div className="mx-auto max-w-2xl">
      <PageHeader title={t('orderPlacedTitle')} eyebrow={`⁦#${o.order_number}⁩`} />
      <div className="relative -mt-10 flex flex-col gap-3">
        <section className="card rounded-[20px] p-3" role="status">
          <div className="flex items-center gap-2">
            <h2 className="flex-1 text-[15px] font-bold">{t('orderStatusTitle')}</h2>
            <span className="text-[13px] font-bold text-muted">{statusText(t, o)}</span>
          </div>
          <OrderReference number={o.order_number} className={`${muted} font-semibold`} />
          {replayed || o.status === 'pending' ? (
            <p className={muted}>{replayed ? t('orderAlreadyPlaced') : t('orderPlacedBody')}</p>
          ) : null}
          {o.pickup ? null : (
            <div className="mt-3">
              <StatusTimeline current={STEPS.indexOf(o.status as (typeof STEPS)[number])} />
            </div>
          )}
        </section>
        {o.pickup ? <PickupCards pickup={o.pickup} /> : null}

        <section className="card rounded-[20px] p-3">
          <div className="mb-1 flex items-center gap-2">
            <h2 className="flex-1 text-[15px] font-bold">{t('receiptTitle')}</h2>
            <span className="flex size-[38px] items-center justify-center rounded-full bg-chip text-accent">
              <Icon name="receipt" className="size-[18px]" />
            </span>
          </div>
          <ul>
            {(o.items ?? []).map((item, i) => (
              <li key={`${item.product_id}-${i}`} className="py-1.5">
                <p className="text-sm font-bold">
                  {localized(item.name, lang)}
                  {item.options.length ? (
                    <span className="font-normal text-muted">
                      {' '}
                      · {item.options.map((op) => localized(op.option, lang)).join(t('listSeparator'))}
                    </span>
                  ) : null}
                </p>
                {item.package ? <PackageContentsList contents={item.package.contents} /> : null}
                <LinePrice line={item} order={o} />
              </li>
            ))}
          </ul>
          <dl className="mt-1 flex flex-col gap-1.5 border-t border-line pt-2 text-sm">
            <SummaryRow label={t('subtotalLabel')} value={m(a?.subtotal ?? o.total)} />
            {o.pickup ? null : <SummaryRow label={t('deliveryLabel')} value={m(a?.delivery_fee)} />}
            <SummaryRow
              label={t('discountsLabel')}
              value={`− ${m(discounts)}`}
              {...(isPositive(discounts) ? { tone: 'success' as const } : {})}
            />
            <div className="my-1 border-t border-line" />
            <SummaryRow label={t('finalTotal')} value={m(o.total)} strong />
            {(o.payments ?? []).map((p, i) => (
              <SummaryRow
                key={i}
                label={`${t('paymentLabel')} · ${localized(p.method_label, lang)}`}
                value={m(p.amount)}
              />
            ))}
          </dl>
        </section>

        {!o.pickup && (o.delivery?.address.line || o.delivery?.address.label || o.delivery?.address.details) ? (
          <section className="card flex items-center gap-3 rounded-[20px] p-3">
            <span className="flex size-[38px] shrink-0 items-center justify-center rounded-full bg-chip text-accent">
              <Icon name={addressIcon(o.delivery.address.label)} className="size-[18px]" />
            </span>
            <div className={muted}>
              <p>
                {[o.delivery.address.label, o.delivery.address.line, o.delivery.address.details]
                  .filter(Boolean)
                  .join(' · ')}
              </p>
              {o.delivery.notes ? <p>{o.delivery.notes}</p> : null}
            </div>
          </section>
        ) : null}

        <Link to={`/orders/${o.id}`} className="btn-primary mt-2">
          <Icon name="receipt" className="size-5" />
          {t('orderDetailsCta')}
        </Link>
        <Link to="/" className="btn-secondary border-primary bg-transparent text-primary">
          <Icon name="home" className="size-5" />
          {t('backHome')}
        </Link>
      </div>
    </div>
  );
}
