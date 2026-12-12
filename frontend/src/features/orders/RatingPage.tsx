import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { Icon } from '@/shared/ui/Icon';
import { ListSkeleton, PageHeader, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { NotFoundPage } from '@/pages/NotFoundPage';
import { useOrderIdParam } from './OrderDetailPage';
import { RatingForm } from './RatingDialog';
import { OrderReference, useLiveOrder } from './shared';

/**
 * F42/F43, as the app's rating screen: the delivered header (or the thanks card once everything is
 * rated), one section per rating the server allows, then Done / Maybe later (or Back to orders).
 * `?focus=order|driver` scrolls to that section; `&edit=1` opens it ready to change.
 */
export function RatingPage() {
  const { t } = useTranslation();
  const orderId = useOrderIdParam();
  const [params] = useSearchParams();
  const navigate = useNavigate();
  const { order } = useLiveOrder(orderId);
  const errorMessage = useErrorMessage();
  const focus = params.get('focus');
  useEffect(() => {
    if (focus && order.data)
      document.getElementById(`rating-${focus}`)?.scrollIntoView?.({ block: 'start', behavior: 'smooth' });
  }, [focus, order.data]);
  if (!orderId) return <NotFoundPage />;
  if (order.isPending) return <ListSkeleton rows={2} className="h-40" />;
  if (order.isError) return <ErrorState message={errorMessage(order.error)} onRetry={() => void order.refetch()} />;
  const o = order.data;
  const r = o.ratings;
  const delivered = o.status === 'delivered';
  const canAny = Boolean(r && (r.can_rate_order || r.can_rate_driver));
  const complete = delivered && r && canAny && (!r.can_rate_order || r.order) && (!r.can_rate_driver || r.driver);
  const leave = () => void navigate(`/orders/${o.id}?from=rating`);

  return (
    <div className="mx-auto max-w-2xl">
      <PageHeader title={t('ratingScreenTitle')} back={`/orders/${o.id}?from=rating`} />
      <div className="relative -mt-10 flex flex-col gap-2.5">
        <section
          aria-live="polite"
          className="rounded-[20px] border border-[#e3cb8e]/80 bg-gradient-to-br from-[#0f4a39] to-[#083528] p-4 text-white"
        >
          {complete ? (
            <div className="flex flex-col items-center gap-1 py-2 text-center">
              <span className="mb-2 flex size-14 items-center justify-center rounded-full border-[1.6px] border-gold bg-gold/15 text-gold">
                <Icon name="heartFilled" filled className="size-7" />
              </span>
              <h2 className="text-lg font-bold text-[#f3e3b5]">{t('ratingThanksTitle')}</h2>
              <p className="text-sm text-white/80">{t('ratingThanksBody')}</p>
            </div>
          ) : (
            <div className="flex items-center gap-3">
              <span className="flex size-12 shrink-0 items-center justify-center rounded-full border-2 border-gold bg-gold/15 text-gold">
                <Icon name="check" className="size-7" />
              </span>
              <div className="min-w-0">
                <p className="font-bold text-gold">{delivered ? t('ratingDeliveredTitle') : o.status_label}</p>
                {delivered ? <p className="text-[13px] text-white/90">{t('ratingDeliveredSubtitle')}</p> : null}
                <p className="mt-1 text-sm font-semibold">{o.branch.store.name}</p>
                <OrderReference number={o.order_number} className="text-[13px] text-white/85" />
              </div>
            </div>
          )}
        </section>

        {!r || !delivered || !canAny ? (
          <section className="card flex items-center gap-3 rounded-[20px] p-4 text-muted">
            <Icon name="info" />
            <p>{!delivered ? t('ratingNotYetDelivered') : t('ratingUnavailable')}</p>
          </section>
        ) : (
          (['order', 'driver'] as const)
            .filter((target) => (target === 'order' ? r.can_rate_order : r.can_rate_driver))
            .map((target) => (
              <div key={target} id={`rating-${target}`} className="card scroll-mt-4 rounded-[20px] p-1">
                <RatingForm
                  orderId={o.id}
                  target={target}
                  saved={target === 'order' ? r.order : r.driver}
                  canRate
                  driverName={target === 'driver' ? o.driver?.first_name : undefined}
                  autoFocus={focus === target}
                  startEditing={params.get('edit') === '1' && focus === target}
                />
              </div>
            ))
        )}

        {complete ? (
          <Link to="/orders" className="btn-primary mt-1">
            {t('ratingBackToOrders')}
          </Link>
        ) : (
          <>
            <button type="button" className="btn-primary mt-1" onClick={leave}>
              {t('ratingDone')}
            </button>
            <button type="button" className="btn-ghost self-center" onClick={leave}>
              {t('ratingLater')}
            </button>
          </>
        )}
      </div>
    </div>
  );
}
