import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import { isApiError } from '@/shared/api/errors';
import type { Cart, CheckoutInput, FulfillmentMethod } from '@/shared/api/types';
import { formatPercent, isPositive, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Switch, TextArea } from '@/shared/ui/Field';
import { Icon, type IconName } from '@/shared/ui/Icon';
import { EmptyState, Img, ListSkeleton, PageHeader, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState, Spinner } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { ME_KEY, useCustomerContext, useMe } from '../account/api';
import { PackageContentsList } from '../catalog/components';
import { SupportContactsCard } from '../content/SupportContacts';
import { PickupLocation } from '../orders/PickupCard';
import { foundSeen, isResultUnknown, useCheckoutAttempts } from './attempts';
import {
  CARTS_KEY,
  cartBlocker,
  cartMethods,
  defaultMethod,
  fetchCart,
  onlyPickupPossible,
  quotedTotal,
  useCarts,
  useCheckout,
} from './api';
import { AmountSummary, BlockerNote } from './CartPage';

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

type Problem =
  { kind: 'pricesChanged'; message: string | null } | { kind: 'failed'; message: string; addAddress?: boolean } | null;

/**
 * F28 checkout. Rules (handoff 02 F28 / 04 E38):
 * - one Idempotency-Key per checkout screen; a request without an answer is kept and repeated exactly as it
 *   was, also after the page is closed (attempts.ts), so nothing is ever ordered twice;
 * - the cart is re-read right before submitting; a changed total stops and shows the new prices;
 * - body = what the app sends: address_id, use_free_delivery, expected_total (the total on the screen, which
 *   the server compares with its own) and notes; no wallet part, as in the app;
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
  const toast = useToast();
  const me = useMe();
  const attempts = useCheckoutAttempts();
  const unknown = attempts.unknown[cartId];
  const found = attempts.found.find((f) => f.cartId === cartId);
  const [idempotencyKey] = useState(newIdempotencyKey);
  const [useFreeDelivery, setUseFreeDelivery] = useState(true);
  const [chosen, setChosen] = useState<FulfillmentMethod | null>(null);
  const [notes, setNotes] = useState('');
  const [problem, setProblem] = useState<Problem>(null);
  const [verifying, setVerifying] = useState(false);

  // The order turned out to be placed (found while this page was open).
  const foundOrderId = found?.order.id;
  useEffect(() => {
    if (foundOrderId === undefined) return;
    foundSeen(cartId);
    void navigate(`/order-placed/${foundOrderId}`, { replace: true, state: { replayed: true } });
  }, [foundOrderId, cartId, navigate]);

  const busy = verifying || checkout.isPending;
  function send(input: CheckoutInput, storeName: string, branchId?: number) {
    checkout.mutate(
      { cartId, idempotencyKey, storeName, input },
      {
        onSuccess: (result) =>
          void navigate(`/order-placed/${result.order.id}`, { replace: true, state: { replayed: result.replayed } }),
        onError: (e) => void refused(e, branchId),
      },
    );
  }

  /** Every refusal, by the server's error code (docs/api: error codes); prices are only ever re-read. */
  async function refused(e: unknown, branchId?: number) {
    if (isResultUnknown(e)) return; // The page now shows the "could not confirm" card.
    const code = isApiError(e) ? e.code : null;
    const text = errorMessage(e);
    await queryClient.invalidateQueries({ queryKey: CARTS_KEY });
    if (code === 'price_changed') {
      setProblem({ kind: 'pricesChanged', message: text });
    } else if (code === 'store_closed' || code === 'store_not_accepting') {
      toast.show(code === 'store_not_accepting' && text ? text : t('checkoutStoreClosedNotice'), 'error');
      if (branchId) void queryClient.invalidateQueries({ queryKey: ['catalog', 'branch', branchId] });
    } else {
      setProblem({ kind: 'failed', message: text, addAddress: code === 'delivery_address_required' });
    }
    if (isApiError(e) && (e.status === 403 || code === 'ordering_blocked' || code === 'account_suspended')) {
      void queryClient.invalidateQueries({ queryKey: ME_KEY });
    }
  }

  if (carts.isPending || context.isPending) return <ListSkeleton rows={3} className="h-32" />;
  if (carts.isError) return <ErrorState message={errorMessage(carts.error)} onRetry={() => void carts.refetch()} />;
  if (context.isError)
    return <ErrorState message={errorMessage(context.error)} onRetry={() => void context.refetch()} />;
  const cart = carts.data.find((c) => c.id === cartId);
  if (!cart && unknown) {
    return (
      <div className="mx-auto max-w-3xl">
        <PageHeader title={t('checkoutTitle')} eyebrow={t('checkoutEyebrow')} back="/cart" />
        <div className="relative -mt-10 pb-4">
          <UnknownCard />
        </div>
        <Footer
          busy={busy}
          label={t('checkoutVerify')}
          unknown
          onSubmit={() => send(unknown.input, unknown.storeName)}
        />
      </div>
    );
  }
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
  const method = unknown
    ? (unknown.input.fulfillment_method ?? 'delivery')
    : chosen && methods.includes(chosen)
      ? chosen
      : defaultMethod(cart);
  const isPickup = method === 'pickup';
  const place = cart.fulfillment?.pickup ?? null;
  const blocker = cartBlocker(cart, method);
  const freeAvailable = !isPickup && Boolean(preview?.free_delivery_available);
  const blocked = me.data?.can_place_orders === false;
  const suggestPickup = !isPickup && !unknown && onlyPickupPossible(cart);

  async function placeOrder(current: Cart) {
    if (!isPickup && !address) return;
    setProblem(null);
    setVerifying(true);
    let fresh: Cart;
    try {
      fresh = await fetchCart(current.id);
    } catch (e) {
      setVerifying(false);
      setProblem({ kind: 'failed', message: errorMessage(e) }); // Nothing was sent.
      return;
    }
    setVerifying(false);
    const before = quotedTotal(current, useFreeDelivery, method);
    const after = quotedTotal(fresh, useFreeDelivery, method);
    if (before !== after || cartBlocker(fresh, method)) {
      queryClient.setQueryData<Cart[]>(CARTS_KEY, (list) => (list ?? []).map((c) => (c.id === fresh.id ? fresh : c)));
      setProblem({ kind: 'pricesChanged', message: null });
      return;
    }
    const trimmed = notes.trim();
    send(
      {
        ...(isPickup
          ? { fulfillment_method: 'pickup' as const, pickup_branch_id: current.branch.id }
          : {
              ...(address ? { address_id: address.id } : {}),
              use_free_delivery: freeAvailable ? useFreeDelivery : false,
            }),
        ...(after ? { expected_total: after } : {}),
        ...(trimmed && !isPickup ? { notes: trimmed } : {}),
      },
      current.branch.store.name,
      current.branch.id,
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
        {blocked ? <OrderingBlockedBanner /> : null}
        {unknown ? <UnknownCard /> : null}
        {methods.includes('pickup') ? (
          <fieldset className="card rounded-[20px] p-4" disabled={busy || Boolean(unknown)}>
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
                  <span className="flex-1">{m === 'pickup' ? t('methodPickup') : t('methodDelivery')}</span>
                  <Icon name={m === 'pickup' ? 'store' : 'truck'} className="size-5 text-accent" />
                </label>
              ))}
            </div>
            {methods.length === 1 ? <p className="mt-2 text-[13px] text-muted">{t('pickupOnlyNote')}</p> : null}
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

        {suggestPickup ? (
          <section className="card flex flex-col gap-3 rounded-[20px] p-4">
            <p className="flex items-start gap-2 text-sm font-semibold">
              <Icon name="bag" className="mt-0.5 size-5 shrink-0 text-accent" />
              {t('pickupSuggestion')}
            </p>
            <button
              type="button"
              className="btn-secondary"
              disabled={busy}
              onClick={() => {
                setChosen('pickup');
                setProblem(null);
              }}
            >
              {t('methodPickup')}
            </button>
          </section>
        ) : null}
        {problem && !unknown ? (
          problem.kind === 'pricesChanged' ? (
            <NoticeCard icon="info" title={t('pricesChangedTitle')} body={problem.message ?? t('pricesChanged')}>
              <Link to="/cart" className="mt-1 inline-flex min-h-9 items-center font-bold text-accent underline">
                {t('pricesChangedAction')}
              </Link>
            </NoticeCard>
          ) : (
            <NoticeCard
              icon="info"
              title={t('checkoutFailedTitle')}
              body={t('checkoutFailedBody')}
              error={problem.message}
            >
              {problem.addAddress ? (
                <Link
                  to="/account/addresses"
                  className="mt-1 inline-flex min-h-9 items-center font-bold text-accent underline"
                >
                  {t('addressAdd')}
                </Link>
              ) : null}
            </NoticeCard>
          )
        ) : null}
        {blocker && !unknown && !(suggestPickup && !address) ? <BlockerNote blocker={blocker} cart={cart} /> : null}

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
                  disabled={busy || Boolean(unknown)}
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
              <ReviewLine
                key={item.id}
                name={item.name}
                imageUrl={item.image_url}
                thumbUrl={item.image_thumb_url}
                icon="fork"
                options={item.options
                  .map((o) => (o.quantity > 1 ? `${o.name} ×${o.quantity}` : o.name))
                  .join(t('listSeparator'))}
                quantity={item.quantity}
                unit={item.unit_price && item.currency ? money(item.unit_price, item.currency, lang) : null}
                total={item.line_total && item.currency ? money(item.line_total, item.currency, lang) : null}
              />
            ))}
            {(cart.packages ?? []).map((line) => (
              <ReviewLine
                key={`package-${line.id}`}
                name={line.name ?? t('unavailable')}
                imageUrl={line.image_url}
                thumbUrl={line.image_thumb_url}
                icon="bag"
                quantity={line.quantity}
                unit={line.unit_price && line.currency ? money(line.unit_price, line.currency, lang) : null}
                total={line.line_total && line.currency ? money(line.line_total, line.currency, lang) : null}
              >
                <PackageContentsList contents={line.contents} />
              </ReviewLine>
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

        {!isPickup && !unknown ? (
          <TextArea
            label={t('orderNotesHint')}
            value={notes}
            onChange={(e) => setNotes(e.target.value)}
            maxLength={500}
            rows={2}
          />
        ) : null}
      </div>
      <Footer
        busy={busy}
        label={unknown || problem?.kind === 'failed' ? t('retry') : t('placeOrder')}
        amount={quote && preview ? money(quote, preview.currency, lang) : null}
        unknown={Boolean(unknown)}
        disabled={!unknown && (blocked || Boolean(blocker) || (!isPickup && !address) || !preview)}
        onSubmit={() => (unknown ? send(unknown.input, unknown.storeName, cart.branch.id) : void placeOrder(cart))}
      />
    </div>
  );
}

function Footer({
  busy,
  label,
  amount = null,
  unknown,
  disabled = false,
  onSubmit,
}: {
  busy: boolean;
  label: string;
  amount?: string | null;
  unknown: boolean;
  disabled?: boolean;
  onSubmit: () => void;
}) {
  const { t } = useTranslation();
  return (
    <div className="sticky bottom-[calc(4.5rem+env(safe-area-inset-bottom))] z-30 -mx-4 rounded-t-[24px] border-t border-line bg-surface px-4 pt-3 pb-3 shadow-[0_-8px_20px_-12px_rgba(11,42,28,0.25)] max-lg:pb-7 lg:bottom-0">
      <button
        type="button"
        className="btn-primary min-h-[52px] w-full text-base"
        disabled={busy || disabled}
        aria-busy={busy}
        onClick={onSubmit}
      >
        {busy ? <Spinner className="size-4" /> : null}
        <span>{label}</span>
        {amount ? <span>{amount}</span> : null}
      </button>
      {unknown ? (
        <Link to="/orders" className="btn-secondary mt-2 w-full">
          {t('ordersTitle')}
        </Link>
      ) : null}
    </div>
  );
}

function NoticeCard({
  icon,
  title,
  body,
  error,
  children,
}: {
  icon: IconName;
  title: string;
  body: string;
  error?: string;
  children?: ReactNode;
}) {
  return (
    <section role="alert" className="card flex items-start gap-3 rounded-[20px] p-4">
      <span className="flex size-10 shrink-0 items-center justify-center rounded-[12px] bg-gold/15 text-gold">
        <Icon name={icon} className="size-5" />
      </span>
      <div className="text-sm">
        <p className="font-bold">{title}</p>
        {error ? <p className="text-danger">{error}</p> : null}
        <p className="text-muted">{body}</p>
        {children}
      </div>
    </section>
  );
}

/** The answer never arrived: the order may exist. The same request is repeated, never a new one. */
function UnknownCard() {
  const { t } = useTranslation();
  return <NoticeCard icon="info" title={t('checkoutUnknownTitle')} body={t('checkoutUnknownBody')} />;
}

/** The management has blocked new orders for this account (`me.can_place_orders`). */
function OrderingBlockedBanner() {
  const { t } = useTranslation();
  return (
    <section role="alert" className="rounded-[20px] border border-danger/35 bg-danger/10 p-4">
      <h2 className="flex items-center gap-2 text-[15px] font-bold">
        <Icon name="info" className="size-5 text-danger" />
        {t('orderingBlockedTitle')}
      </h2>
      <p className="mt-1 text-[13px] text-muted">{t('orderingBlockedBody')}</p>
      <SupportContactsCard compact />
    </section>
  );
}

function ReviewLine({
  name,
  imageUrl,
  thumbUrl,
  icon,
  options = '',
  quantity,
  unit,
  total,
  children,
}: {
  name: string;
  imageUrl: string | null;
  thumbUrl?: string | null | undefined;
  icon: IconName;
  options?: string;
  quantity: number;
  unit: string | null;
  total: string | null;
  children?: ReactNode;
}) {
  return (
    <li className="mt-2 flex items-center gap-3">
      <Img src={imageUrl} thumb={thumbUrl ?? null} alt="" icon={icon} className="size-12 shrink-0 rounded-[12px]" />
      <div className="min-w-0 flex-1">
        <p className="text-sm font-bold break-words">{name}</p>
        {options ? <p className="text-[13px] text-accent">{options}</p> : null}
        {quantity > 1 ? (
          <p dir="ltr" className="text-[13px] text-muted rtl:text-right">
            {unit ? `${quantity} × ${unit}` : `×${quantity}`}
          </p>
        ) : null}
        {children}
      </div>
      {total ? <span className="shrink-0 text-sm font-bold">{total}</span> : null}
    </li>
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
