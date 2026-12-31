import { useQueryClient } from '@tanstack/react-query';
import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { useAuth } from '@/shared/auth/AuthProvider';
import { formatDate, ltr } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Icon, type IconName } from '@/shared/ui/Icon';
import { useMe } from '../account/api';
import { CARTS_KEY, fetchCarts } from './api';
import { expiredSeen, foundSeen, loadAttempts, recoverAttempts, useCheckoutAttempts } from './attempts';

const RETRY_MS = 30_000;

/** Settles checkouts without an answer while the customer uses the site (mounted once, in the layout). */
export function CheckoutRecovery() {
  const { status } = useAuth();
  const me = useMe();
  const userId = status === 'authenticated' ? me.data?.id : undefined;
  const queryClient = useQueryClient();
  const pending = Object.keys(useCheckoutAttempts().unknown).length > 0;

  useEffect(() => {
    if (userId === undefined) return;
    loadAttempts(userId);
  }, [userId]);

  useEffect(() => {
    if (!pending || userId === undefined) return;
    const run = () =>
      void recoverAttempts(
        () => queryClient.fetchQuery({ queryKey: CARTS_KEY, queryFn: () => fetchCarts(), staleTime: 0 }),
        () => void queryClient.invalidateQueries({ queryKey: ['orders'] }),
      );
    run();
    const timer = setInterval(run, RETRY_MS);
    window.addEventListener('online', run);
    window.addEventListener('focus', run);
    return () => {
      clearInterval(timer);
      window.removeEventListener('online', run);
      window.removeEventListener('focus', run);
    };
  }, [pending, userId, queryClient]);
  return null;
}

/** On the home page and the cart: what became of a checkout whose answer never arrived. */
export function CheckoutRecoveryNotice({ className = 'mb-3' }: { className?: string }) {
  const { t } = useTranslation();
  const { unknown, found, expired } = useCheckoutAttempts();
  const navigate = useNavigate();
  const unknowns = Object.values(unknown);
  if (!unknowns.length && !found.length && !expired.length) return null;
  const action = 'min-h-9 font-bold text-accent underline-offset-4 hover:underline';
  const orders = (
    <Link to="/orders" className={`${action} inline-flex items-center`}>
      {t('ordersTitle')}
    </Link>
  );
  return (
    <div className={`flex flex-col gap-2 ${className}`}>
      {found.map((f) => (
        <Notice
          key={`found-${f.cartId}`}
          icon="check"
          text={t('checkoutFound', { store: f.order.branch.store.name, number: ltr(`#${f.order.order_number}`) })}
        >
          <button
            type="button"
            className={action}
            onClick={() => {
              foundSeen(f.cartId);
              void navigate(`/orders/${f.order.id}`);
            }}
          >
            {t('checkoutFoundOpen')}
          </button>
          <button type="button" className={action} onClick={() => foundSeen(f.cartId)}>
            {t('checkoutFoundDismiss')}
          </button>
        </Notice>
      ))}
      {expired.map((e) => {
        const date = formatDate(new Date(e.at).toISOString(), currentLanguage());
        return (
          <Notice
            key={`expired-${e.cartId}`}
            icon="info"
            text={[
              e.storeName ? t('checkoutExpired', { store: e.storeName, date }) : t('checkoutExpiredNoStore', { date }),
              e.maybe ? t('checkoutExpiredMaybe', { number: ltr(`#${e.maybe.order_number}`) }) : '',
            ].join(' ')}
          >
            {e.maybe ? (
              <Link to={`/orders/${e.maybe.id}`} className={`${action} inline-flex items-center`}>
                {t('checkoutFoundOpen')}
              </Link>
            ) : null}
            {orders}
            <button type="button" className={action} onClick={() => expiredSeen(e.cartId)}>
              {t('checkoutFoundDismiss')}
            </button>
          </Notice>
        );
      })}
      {unknowns.map((a) => (
        <Notice
          key={`unknown-${a.cartId}`}
          icon="info"
          text={a.storeName ? t('checkoutUnknownNotice', { store: a.storeName }) : t('checkoutUnknownBody')}
        >
          <Link to={`/checkout/${a.cartId}`} className={`${action} inline-flex items-center`}>
            {t('checkoutVerify')}
          </Link>
          {orders}
        </Notice>
      ))}
    </div>
  );
}

function Notice({ icon, text, children }: { icon: IconName; text: string; children: React.ReactNode }) {
  return (
    <section role="status" className="card flex items-start gap-3 rounded-[20px] p-3.5">
      <Icon name={icon} className="mt-0.5 size-5 shrink-0 text-accent" />
      <div className="min-w-0 flex-1 text-sm">
        <p className="font-semibold">{text}</p>
        <div className="mt-1 flex flex-wrap gap-x-4">{children}</div>
      </div>
    </section>
  );
}
