import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import { isApiError } from '@/shared/api/errors';
import type { Cart, FulfillmentMethod } from '@/shared/api/types';
import { formatPercent, isPositive, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Switch, TextArea } from '@/shared/ui/Field';
import { Icon } from '@/shared/ui/Icon';
import { EmptyState, Img, ListSkeleton, PageHeader, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState, Spinner } from '@/shared/ui/states';
import { useCustomerContext } from '../account/api';
import { PickupLocation } from '../orders/PickupCard';
import {
  CARTS_KEY,
  cartBlocker,
  cartMethods,
  defaultMethod,
  fetchCart,
  quotedTotal,
  useCarts,
  useCheckout,
} from './api';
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
 * - body = what the app sends: address_id, use_free_delivery, notes (no wallet part, as in the app);
 * - self-pickup (2027-01-02), only when the branch offers it: no address, no fee, cash at the restaurant;
 * - payment = cash on delivery covers the whole total (the app offers no wallet part). No online payment.
 */
export function CheckoutPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const cartId = Number(useParams().cartId);
  const carts = useCarts();
  const context = useCustomerContext();
  const checkout = useCheckout();
  const queryClient = useQueryClient();
  const navigate = useNavigate();
  const errorMessage = useErrorMessage();
  const [idempotencyKey] = useState(newIdempotencyKey);
  const [useFreeDelivery, setUseFreeDelivery] = useState(true);
  const [chosen, setChosen] = useState<FulfillmentMethod | null>(null);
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
  const methods = cartMethods(cart);
  const method = chosen && methods.includes(chosen) ? chosen : defaultMethod(cart);
  const isPickup = method === 'pickup';
  const place = cart.fulfillment?.pickup ?? null;
  const blocker = cartBlocker(cart, method);
  const freeAvailable = !isPickup && Boolean(preview?.free_delivery_available);
  const busy = verifying || checkout.isPending;

  async function placeOrder(current: Cart) {
    if (!isPickup && !address) return;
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
    const before = quotedTotal(current, useFreeDelivery, method);
    const after = quotedTotal(fresh, useFreeDelivery, method);
    if (before !== after || cartBlocker(fresh, method)) {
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
          ...(isPickup
            ? { fulfillment_method: 'pickup' as const, pickup_branch_id: current.branch.id }
            : {
                ...(address ? { address_id: address.id } : {}),
                use_free_delivery: freeAvailable ? useFreeDelivery : false,
              }),
          ...(trimmed ? { notes: trimmed } : {}),
        },
      },
      {
        onSuccess: (result) =>
          void navigate(`/order-placed/${result.order.id}`, { replace: true, state: { replayed: result.replayed } }),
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

  const quote = preview ? quotedTotal(cart, useFreeDelivery, method) : null;
  const plusExhaustedPercent =
    !isPickup && !freeAvailable && isPositive(preview?.plus_delivery_discount ?? null)
      ? formatPercent(preview?.plus_delivery_discount_percent ?? null)
      : '';
  const muted = 'text-[13px] text-muted';

  return (
    <div className="mx-auto max-w-3xl">
      <PageHeader title={t('checkoutTitle')} eyebrow={t('checkoutEyebrow')} back="/cart" />
      <div className="relative -mt-10 flex flex-col gap-3 pb-4">
        {methods.includes('pickup') ? (
          <fieldset className="card rounded-[20px] p-4" disabled={busy}>
            <legend className="float-start mb-2 w-full text-[15px] font-bold">{t('fulfillmentTitle')}</legend>
            <div className="clear-both grid gap-2 sm:grid-cols-2">
              {methods.map((m) => (
                <label
                  key={m}
                  className={`flex min-h-12 cursor-pointer items-center gap-2 rounded-chip border p-3 text-sm font-bold ${m === method ? 'border-accent bg-chip' : 'border-line'}`}
                >
                  <input
                    type="radio"
                    name="fulfillment"
                    value={m}
                    checked={m === method}
                    onChange={() => {
                      setChosen(m);
                      setProblem(null);
                    }}
                    className="size-5 accent-[var(--color-accent)]"
                  />
                  <span className="flex-1">{m === 'pickup' ? t('pickupTitle') : t('deliveryTitle')}</span>
                  <Icon name={m === 'pickup' ? 'store' : 'truck'} className="size-5 text-accent" />
                </label>
              ))}
            </div>
          </fieldset>
        ) : null}
        {isPickup ? (
          <section className="card rounded-[20px] p-4" aria-labelledby="co-pickup">
            <h2 id="co-pickup" className="mb-1 text-[15px] font-bold">
              {t('pickupFrom')}
            </h2>
            <PickupLocation location={place} />
            {place?.estimated_preparation_minutes ? (
              <p className={`mt-2 ${muted}`}>{t('pickupEstimate', { count: place.estimated_preparation_minutes })}</p>
            ) : null}
          </section>
        ) : (
          <section className="card rounded-[20px] p-4" aria-labelledby="co-address">
            <div className="flex items-center gap-2">
              <h2 id="co-address" className="flex-1 text-[15px] font-bold">
                {address
                  ? t('deliverTo', { label: address.label || address.city?.name || '' })
                  : t('checkoutNoAddress')}
              </h2>
              <Link
                to="/account/addresses"
                className="rounded-chip bg-chip px-2.5 py-1.5 text-[13px] font-bold text-muted"
              >
                {address ? t('changeAddress') : t('addressAdd')}
              </Link>
              <span className="flex size-9 items-center justify-center rounded-full bg-chip text-accent">
                <Icon name={addressIcon(address?.label)} className="size-[18px]" />
              </span>
            </div>
            {address ? (
              <p className={`mt-1 font-bold ${muted}`}>
                {[address.city?.name, address.address_line, address.details].filter(Boolean).join(' · ')}
              </p>
            ) : null}
          </section>
        )}

        {problem ? (
          <section role="alert" className="card flex items-start gap-3 rounded-[20px] p-4">
            <span className="flex size-10 shrink-0 items-center justify-center rounded-[12px] bg-chip text-lg font-bold text-accent">
              !
            </span>
            <div className="text-sm">
              {problem.kind === 'pricesChanged' ? (
                <p className="font-bold">{t('pricesChanged')}</p>
              ) : (
                <>
                  <p className="font-bold">{t('checkoutFailedTitle')}</p>
                  {problem.kind === 'failed' ? <p className="text-danger">{problem.message}</p> : null}
                  <p className="text-muted">
                    {problem.kind === 'retrySafe' ? t('checkoutRetrySafe') : t('checkoutFailedBody')}
                  </p>
                </>
              )}
            </div>
          </section>
        ) : null}
        {blocker ? (
          <p
            role="alert"
            className="flex items-start gap-2 rounded-chip bg-danger/10 p-3 text-sm font-semibold text-danger"
          >
            <Icon name="info" className="mt-0.5 size-4" />
            {blockerMessage(blocker, cart, t)}
          </p>
        ) : null}

        {preview ? (
          <section className="card rounded-[20px] p-4" aria-labelledby="co-pay">
            <div className="flex items-center gap-2">
              <h2 id="co-pay" className="flex-1 text-[15px] font-bold">
                {t('paymentMethod')}
              </h2>
              <span className="flex size-9 items-center justify-center rounded-full bg-chip text-accent">
                <Icon name="wallet" className="size-[18px]" />
              </span>
            </div>
            <div className="mt-2 flex items-center gap-2 rounded-chip border border-accent p-3">
              <span className="flex size-5 items-center justify-center rounded-full border-2 border-accent">
                <span className="size-2.5 rounded-full bg-accent" />
              </span>
              <div className="flex-1">
                <p className="text-sm font-bold">{isPickup ? t('cashAtRestaurant') : t('cashOnDelivery')}</p>
                <p className={muted}>{isPickup ? t('cashAtRestaurantBody') : t('cashOnDeliveryBody')}</p>
              </div>
              <div className="text-end">
                <p className="text-xs text-muted">{t('amountLabel')}</p>
                <p className="text-sm font-bold text-primary">{quote ? money(quote, preview.currency, lang) : null}</p>
              </div>
            </div>
            {freeAvailable ? (
              <div className="mt-2">
                <Switch
                  checked={useFreeDelivery}
                  onChange={setUseFreeDelivery}
                  label={t('freeDelivery')}
                  description={
                    typeof preview.free_deliveries_remaining === 'number'
                      ? t('plusFreeDeliveriesRemaining', { count: preview.free_deliveries_remaining })
                      : undefined
                  }
                />
              </div>
            ) : plusExhaustedPercent ? (
              <p className="mt-2 text-[13px] text-accent">
                {t('plusFreeExhausted', { percent: plusExhaustedPercent })}
              </p>
            ) : null}
          </section>
        ) : null}

        <section className="card rounded-[20px] p-4" aria-labelledby="co-items">
          <div className="flex items-center gap-2">
            <div className="flex-1">
              <h2 id="co-items" className="text-[15px] font-bold">
                {t('orderSummary')}
              </h2>
              <p className={muted}>
                {cart.branch.store.name} · {cart.branch.name}
              </p>
            </div>
            <span className="flex size-9 items-center justify-center rounded-full bg-chip text-accent">
              <Icon name="bag" className="size-[18px]" />
            </span>
          </div>
          <ul className="flex flex-col">
            {cart.items.map((item) => (
              <li key={item.id} className="mt-2 flex items-center gap-3">
                <Img src={item.image_url} alt="" icon="tag" className="size-12 shrink-0 rounded-[12px]" />
                <div className="min-w-0 flex-1">
                  <p className="text-sm font-bold break-words">{item.name}</p>
                  {item.options.length ? (
                    <p className="text-[13px] text-accent">
                      {item.options.map((o) => o.name).join(t('listSeparator'))}
                    </p>
                  ) : null}
                  {item.quantity > 1 && item.unit_price && item.currency ? (
                    <p dir="ltr" className={`${muted} rtl:text-right`}>
                      {`${item.quantity} × ${money(item.unit_price, item.currency, lang)}`}
                    </p>
                  ) : null}
                </div>
                {item.line_total && item.currency ? (
                  <span className="shrink-0 text-sm font-bold">{money(item.line_total, item.currency, lang)}</span>
                ) : null}
              </li>
            ))}
          </ul>
        </section>

        {preview ? (
          <AmountSummary
            preview={preview}
            pickup={isPickup ? place?.quote : null}
            useFreeDelivery={useFreeDelivery}
            title={t('finalAmount')}
            totalLabel={t('finalTotal')}
            icon="receipt"
          />
        ) : null}

        <TextArea
          label={t('orderNotesHint')}
          value={notes}
          onChange={(e) => setNotes(e.target.value)}
          maxLength={500}
          rows={2}
        />
      </div>
      <div className="sticky bottom-[calc(4.5rem+env(safe-area-inset-bottom))] z-30 -mx-4 rounded-t-[24px] border-t border-line bg-surface px-4 pt-3 pb-2 shadow-[0_-8px_20px_-12px_rgba(11,42,28,0.25)] lg:bottom-0">
        <button
          type="button"
          className="btn-primary min-h-[52px] w-full justify-between text-base"
          disabled={busy || Boolean(blocker) || (!isPickup && !address) || !preview}
          aria-busy={busy}
          onClick={() => void placeOrder(cart)}
        >
          <span className="flex items-center gap-2">
            {busy ? <Spinner className="size-4" /> : null}
            {problem?.kind === 'retrySafe' ? t('retry') : t('placeOrder')}
          </span>
          {quote && preview ? <span>{money(quote, preview.currency, lang)}</span> : null}
        </button>
      </div>
    </div>
  );
}

/** The app's addressLabelIcon: home, work or a pin, chosen from the saved label. */
// eslint-disable-next-line react-refresh/only-export-components
export function addressIcon(label: string | null | undefined): 'home' | 'store' | 'user' | 'pin' {
  const l = (label ?? '').toLowerCase();
  const any = (words: string[]) => words.some((w) => l.includes(w));
  if (any(['المنزل', 'البيت', 'home', 'house'])) return 'home';
  if (any(['العمل', 'المكتب', 'work', 'office'])) return 'store';
  if (any(['العائلة', 'الأهل', 'family'])) return 'user';
  return 'pin';
}
