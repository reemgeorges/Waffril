import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import { isApiError } from '@/shared/api/errors';
import type { Cart } from '@/shared/api/types';
import { isPositive, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Switch, TextArea } from '@/shared/ui/Field';
import { Icon } from '@/shared/ui/Icon';
import { EmptyState, ListSkeleton, PageHeader, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState, Spinner } from '@/shared/ui/states';
import { useCustomerContext } from '../account/api';
import { useWallets } from '../wallet/api';
import { CARTS_KEY, cartBlocker, fetchCart, quotedTotal, useCarts, useCheckout } from './api';
import { AmountSummary, blockerMessage } from './CartPage';

/** RFC 4122 v4 from the platform CSPRNG. */
// eslint-disable-next-line react-refresh/only-export-components
export function newIdempotencyKey(): string {
  if (typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  const b = crypto.getRandomValues(new Uint8Array(16));
  b[6] = ((b[6] ?? 0) & 0x0f) | 0x40;
  b[8] = ((b[8] ?? 0) & 0x3f) | 0x80;
  const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('');
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}

type Problem = { kind: 'pricesChanged' } | { kind: 'retrySafe' } | { kind: 'failed'; message: string } | null;

/**
 * F28 checkout. Rules (handoff 02 F28 / 04 E38):
 * - one Idempotency-Key per checkout screen, reused on every retry (a replay returns the same order);
 * - the cart is re-read right before submitting; a changed total stops and shows the new prices;
 * - body = what the app sends: address_id, use_free_delivery, wallet_amount "max" (opt-in), notes;
 * - payment = cash on delivery plus an optional wallet part. No online payment exists.
 */
export function CheckoutPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const cartId = Number(useParams().cartId);
  const carts = useCarts();
  const context = useCustomerContext();
  const wallets = useWallets();
  const checkout = useCheckout();
  const queryClient = useQueryClient();
  const navigate = useNavigate();
  const errorMessage = useErrorMessage();
  const [idempotencyKey] = useState(newIdempotencyKey);
  const [useFreeDelivery, setUseFreeDelivery] = useState(true);
  const [useWallet, setUseWallet] = useState(false);
  const [notes, setNotes] = useState('');
  const [problem, setProblem] = useState<Problem>(null);
  const [verifying, setVerifying] = useState(false);

  if (carts.isPending || context.isPending) return <ListSkeleton rows={3} className="h-32" />;
  if (carts.isError) return <ErrorState message={errorMessage(carts.error)} onRetry={() => void carts.refetch()} />;
  if (context.isError)
    return <ErrorState message={errorMessage(context.error)} onRetry={() => void context.refetch()} />;
  const cart = carts.data.find((c) => c.id === cartId);
  if (!cart) {
    return (
      <EmptyState
        headingLevel={1}
        title={t('cartEmptyTitle')}
        body={t('cartEmptyBody')}
        action={
          <Link to="/cart" className="btn-primary">
            {t('viewCart')}
          </Link>
        }
      />
    );
  }

  const address = context.data.selected_address;
  const preview = cart.preview;
  const blocker = cartBlocker(cart);
  const wallet = preview ? wallets.data?.find((w) => w.currency === preview.currency) : undefined;
  const walletUsable = Boolean(wallet && isPositive(wallet.balance));
  const freeAvailable = Boolean(preview?.free_delivery_available);
  const busy = verifying || checkout.isPending;

  async function placeOrder(current: Cart) {
    if (!address) return;
    setProblem(null);
    setVerifying(true);
    let fresh: Cart;
    try {
      fresh = await fetchCart(current.id);
    } catch (e) {
      setVerifying(false);
      setProblem(
        isApiError(e) && e.kind === 'network' ? { kind: 'retrySafe' } : { kind: 'failed', message: errorMessage(e) },
      );
      return;
    }
    setVerifying(false);
    const before = quotedTotal(current, useFreeDelivery);
    const after = quotedTotal(fresh, useFreeDelivery);
    if (before !== after || cartBlocker(fresh)) {
      queryClient.setQueryData<Cart[]>(CARTS_KEY, (list) => (list ?? []).map((c) => (c.id === fresh.id ? fresh : c)));
      setProblem({ kind: 'pricesChanged' });
      return;
    }
    const trimmed = notes.trim();
    checkout.mutate(
      {
        cartId: current.id,
        idempotencyKey,
        input: {
          address_id: address.id,
          use_free_delivery: freeAvailable ? useFreeDelivery : false,
          ...(useWallet && walletUsable ? { wallet_amount: 'max' as const } : {}),
          ...(trimmed ? { notes: trimmed } : {}),
        },
      },
      {
        onSuccess: (result) => void navigate(`/orders/${result.order.id}?placed=1`, { replace: true }),
        onError: (e) => {
          // Same key on retry: if the first attempt reached the server, the replay returns that order.
          if (isApiError(e) && (e.kind === 'network' || e.kind === 'server')) setProblem({ kind: 'retrySafe' });
          else {
            setProblem({ kind: 'failed', message: errorMessage(e) });
            void queryClient.invalidateQueries({ queryKey: CARTS_KEY });
          }
        },
      },
    );
  }

  return (
    <div className="mx-auto max-w-4xl">
      <PageHeader title={t('checkoutTitle')} eyebrow={t('checkoutEyebrow')} back="/cart" />
      <div className="grid gap-5 lg:grid-cols-[1fr_22rem]">
        <div className="flex flex-col gap-4">
          <section className="card p-4" aria-labelledby="co-address">
            <div className="flex items-center justify-between gap-2">
              <h2 id="co-address" className="font-bold">
                {t('deliveryAddressTitle')}
              </h2>
              <Link to="/account/addresses" className="btn-ghost text-accent">
                {t('changeAddress')}
              </Link>
            </div>
            {address ? (
              <div className="mt-2 flex items-start gap-2">
                <Icon name="pin" className="mt-0.5 text-accent" />
                <div>
                  <p className="font-semibold">{address.label || t('addressUntitled')}</p>
                  <p className="text-sm text-muted">
                    {[address.address_line, address.details, address.city?.name].filter(Boolean).join(' · ')}
                  </p>
                </div>
              </div>
            ) : (
              <p role="alert" className="mt-2 font-semibold text-danger">
                {t('checkoutNoAddress')}
              </p>
            )}
            <p className="mt-2 text-xs text-muted">{t('checkoutAddressHint')}</p>
          </section>

          <section className="card p-4" aria-labelledby="co-items">
            <h2 id="co-items" className="mb-2 font-bold">
              {cart.branch.store.name} · {cart.branch.name}
            </h2>
            <ul className="flex flex-col gap-1 text-sm">
              {cart.items.map((item) => (
                <li key={item.id} className="flex justify-between gap-3">
                  <span className="min-w-0 break-words">
                    <span dir="ltr">{item.quantity}×</span> {item.name}
                  </span>
                  {item.line_total && item.currency ? (
                    <span className="shrink-0 font-semibold">{money(item.line_total, item.currency, lang)}</span>
                  ) : null}
                </li>
              ))}
            </ul>
          </section>

          <section className="card flex flex-col gap-4 p-4" aria-labelledby="co-pay">
            <h2 id="co-pay" className="font-bold">
              {t('paymentMethod')}
            </h2>
            <div className="flex items-start gap-3 rounded-chip bg-chip p-3">
              <Icon name="wallet" className="mt-0.5 text-accent" />
              <div>
                <p className="font-semibold">{t('cashOnDelivery')}</p>
                <p className="text-sm text-muted">{t('cashOnDeliveryBody')}</p>
              </div>
            </div>
            {walletUsable && wallet ? (
              <Switch
                checked={useWallet}
                onChange={setUseWallet}
                label={t('walletPay')}
                description={t('walletCovers', {
                  amount: money(wallet.balance, wallet.currency, lang, {
                    code: wallet.currency,
                    symbol: wallet.symbol,
                  }),
                })}
              />
            ) : preview ? (
              <p className="text-sm text-muted">{t('walletNoBalance', { currency: preview.currency })}</p>
            ) : null}
            {freeAvailable ? (
              <Switch
                checked={useFreeDelivery}
                onChange={setUseFreeDelivery}
                label={t('freeDelivery')}
                description={
                  typeof preview?.free_deliveries_remaining === 'number'
                    ? t('plusFreeDeliveriesRemaining', { count: preview.free_deliveries_remaining })
                    : undefined
                }
              />
            ) : null}
          </section>

          <section className="card p-4">
            <TextArea
              label={t('orderNotesHint')}
              value={notes}
              onChange={(e) => setNotes(e.target.value)}
              maxLength={500}
            />
          </section>
        </div>

        <aside className="card h-fit p-4 lg:sticky lg:top-4" aria-labelledby="co-summary">
          <h2 id="co-summary" className="mb-3 font-bold">
            {t('orderSummary')}
          </h2>
          {preview ? <AmountSummary preview={preview} useFreeDelivery={useFreeDelivery} /> : null}
          <p className="mt-2 text-xs text-muted">{t('checkoutServerNote')}</p>
          {blocker ? (
            <p role="alert" className="mt-3 rounded-chip bg-danger/10 p-3 text-sm font-semibold text-danger">
              {blockerMessage(blocker, cart, t)}
            </p>
          ) : null}
          {problem ? (
            <div role="alert" className="mt-3 rounded-chip bg-danger/10 p-3 text-sm text-danger">
              {problem.kind === 'pricesChanged' ? (
                <p className="font-semibold">{t('pricesChanged')}</p>
              ) : problem.kind === 'retrySafe' ? (
                <p className="font-semibold">{t('checkoutRetrySafe')}</p>
              ) : (
                <>
                  <p className="font-bold">{t('checkoutFailedTitle')}</p>
                  <p>{problem.message}</p>
                  <p className="mt-1 text-xs">{t('checkoutFailedBody')}</p>
                </>
              )}
            </div>
          ) : null}
          <button
            type="button"
            className="btn-primary mt-4 w-full"
            disabled={busy || Boolean(blocker) || !address}
            aria-busy={busy}
            onClick={() => void placeOrder(cart)}
          >
            {busy ? <Spinner className="size-4" /> : null}
            {problem?.kind === 'retrySafe' ? t('retry') : t('placeOrder')}
          </button>
        </aside>
      </div>
    </div>
  );
}
