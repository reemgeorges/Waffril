import Big from 'big.js';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import type { Cart, CartItem, CartPackageLine, CartPreview, PickupQuote } from '@/shared/api/types';
import { formatPercent, isPositive, ltr, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { ConfirmDialog } from '@/shared/ui/Dialog';
import { Icon, type IconName } from '@/shared/ui/Icon';
import { Img, ListSkeleton, PageHeader, PlusTag, SummaryRow, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { PackageContentsList } from '../catalog/components';
import { Stepper } from '../catalog/pages';
import {
  cartBlocker,
  cartMethods,
  cartUnits,
  defaultMethod,
  useCartMutations,
  useCarts,
  type CartBlocker,
} from './api';

/**
 * F26/F27, as the app's cart tab: one server cart per branch, grouped by store in expandable cards
 * (one store opens expanded); each cart is its own order with its lines, server summary and
 * checkout. With a single cart the checkout is a sticky bar above the navigation.
 */
export function CartPage() {
  const { t } = useTranslation();
  const carts = useCarts();
  const errorMessage = useErrorMessage();
  const list = carts.data ?? [];
  const items = list.reduce((n, c) => n + cartUnits(c), 0);
  const first = list[0];
  const groups = groupByStore(list);
  const sole = list.length === 1 ? first : undefined;
  return (
    <div className="mx-auto max-w-3xl">
      <PageHeader
        title={t('cartTitle')}
        eyebrow={
          list.length === 1 && first
            ? t('cartEyebrowSingle', { store: first.branch.store.name, branch: first.branch.name })
            : list.length > 1
              ? t('cartEyebrowMany', { count: list.length })
              : undefined
        }
        subtitle={items > 0 ? t('cartItemsCount', { count: items }) : undefined}
        actions={
          items > 0 ? (
            <span className="relative flex size-11 items-center justify-center rounded-full border border-white/25 bg-white/10">
              <Icon name="cart" />
              <span className="absolute -top-1 -end-1 flex min-w-5 items-center justify-center rounded-full bg-gold px-1 text-[11px] leading-5 font-bold text-on-gold">
                {groups.length}
              </span>
            </span>
          ) : null
        }
      />
      <div className="relative -mt-10">
        {carts.isPending ? (
          <ListSkeleton rows={3} className="h-28" />
        ) : carts.isError ? (
          <ErrorState message={errorMessage(carts.error)} onRetry={() => void carts.refetch()} />
        ) : !list.length ? (
          <EmptyCart />
        ) : (
          <>
            <div className="flex flex-col gap-4">
              {groups.map((group) => (
                <StoreGroupCard
                  key={group.storeId}
                  group={group}
                  initiallyOpen={groups.length === 1}
                  sole={Boolean(sole)}
                />
              ))}
            </div>
            {sole ? (
              <div className="sticky bottom-[calc(4.5rem+env(safe-area-inset-bottom))] z-30 -mx-4 mt-4 border-t border-line bg-bg px-4 py-3 lg:bottom-0">
                <CheckoutButton cart={sole} />
              </div>
            ) : null}
          </>
        )}
      </div>
    </div>
  );
}

/** The app's empty cart: an icon tile card, the message card and two actions. */
function EmptyCart() {
  const { t } = useTranslation();
  return (
    <div className="flex flex-col gap-3">
      <section className="card flex justify-center rounded-[20px] p-6">
        <span className="flex size-20 items-center justify-center rounded-[22px] bg-chip text-accent">
          <Icon name="cart" className="size-10" />
        </span>
      </section>
      <section className="card rounded-[20px] p-5 text-center">
        <h2 className="text-lg font-bold">{t('cartEmptyTitle')}</h2>
        <p className="mt-1 text-muted">{t('cartEmptyBody')}</p>
      </section>
      <Link to="/categories" className="btn-primary">
        {t('cartBrowse')}
      </Link>
      <Link to="/favorites" className="btn-secondary">
        {t('favoritesTitle')}
      </Link>
    </div>
  );
}

function groupByStore(carts: Cart[]) {
  const map = new Map<number, { storeId: number; storeName: string; carts: Cart[] }>();
  for (const cart of carts) {
    const key = cart.branch.store.id;
    const entry = map.get(key) ?? { storeId: key, storeName: cart.branch.store.name, carts: [] };
    entry.carts.push(cart);
    map.set(key, entry);
  }
  return [...map.values()];
}

// eslint-disable-next-line react-refresh/only-export-components
export function blockerMessage(blocker: CartBlocker, cart: Cart, t: (k: string) => string): string | null {
  switch (blocker) {
    case 'unavailable':
      return t('blockerUnavailable');
    case 'issue':
      return cart.issue ?? t('blockerIssue');
    case 'notCovered':
      return t('blockerNotCovered');
    case 'minOrder':
      return t('blockerMinOrder');
    default:
      return null;
  }
}

function CheckoutButton({ cart }: { cart: Cart }) {
  const { t } = useTranslation();
  const blocked = cartBlocker(cart, defaultMethod(cart)) !== null;
  const body = (
    <>
      <span className="flex-1 text-center">{t('cartCheckoutCta')}</span>
      <span className="flex size-8 items-center justify-center rounded-full bg-white/20">
        <Icon name="chevron" className="size-5" />
      </span>
    </>
  );
  const cls =
    'flex min-h-[54px] w-full items-center gap-2 rounded-full bg-gradient-to-r from-primary to-accent px-3 ps-10 text-base font-bold text-on-primary shadow-[0_8px_18px_-8px_rgba(7,92,61,0.6)]';
  return blocked ? (
    <button type="button" disabled className={`${cls} opacity-50`}>
      {body}
    </button>
  ) : (
    <Link to={`/checkout/${cart.id}`} className={cls}>
      {body}
    </Link>
  );
}

/** One store: a compact summary card (icon, name, products, server subtotal, chevron) that expands. */
function StoreGroupCard({
  group,
  initiallyOpen,
  sole,
}: {
  group: { storeId: number; storeName: string; carts: Cart[] };
  initiallyOpen: boolean;
  sole: boolean;
}) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const [open, setOpen] = useState(initiallyOpen);
  const single = group.carts.length === 1 ? group.carts[0] : undefined;
  const count = group.carts.reduce((n, c) => n + cartUnits(c), 0);
  const currency = group.carts[0]?.preview?.currency;
  const subtotal =
    currency && group.carts.every((c) => c.preview && c.preview.currency === currency)
      ? group.carts.reduce((sum, c) => sum.plus(c.preview?.subtotal ?? '0'), new Big(0)).toFixed(2)
      : null;
  return (
    <section className="card overflow-hidden" aria-label={group.storeName}>
      <div className="flex items-center gap-2 p-3">
        <button
          type="button"
          className="flex min-w-0 flex-1 items-center gap-3 text-start"
          aria-expanded={open}
          title={open ? t('cartGroupHide', { store: group.storeName }) : t('cartGroupShow', { store: group.storeName })}
          onClick={() => setOpen((o) => !o)}
        >
          <span className="flex size-12 shrink-0 items-center justify-center rounded-[12px] bg-chip text-accent">
            <Icon name="store" className="size-6" />
          </span>
          <span className="min-w-0 flex-1">
            <span className="block truncate font-bold">{group.storeName}</span>
            {single ? <span className="block truncate text-[13px] text-muted">{single.branch.name}</span> : null}
            <span className="mt-0.5 flex flex-wrap items-center gap-1 text-[13px] text-muted">
              {t('cartGroupItems', { count })}
              {subtotal && currency ? (
                <>
                  <span>·</span>
                  <span className="font-semibold text-ink">{money(subtotal, currency, lang)}</span>
                </>
              ) : null}
            </span>
          </span>
          <Icon name="chevron" className={`size-5 text-muted transition-transform ${open ? 'rotate-90' : ''}`} />
        </button>
        {single ? <ClearButton cart={single} /> : null}
      </div>
      {open ? (
        <div className="border-t border-line/70 p-3 pt-3">
          {group.carts.map((cart, i) => (
            <div key={cart.id} className={i > 0 ? 'mt-5' : ''}>
              {!single ? (
                <div className="mb-2 flex items-center gap-1 text-sm text-muted">
                  <Icon name="pin" className="size-[18px] text-accent" />
                  <span className="flex-1 truncate">{cart.branch.name}</span>
                  <ClearButton cart={cart} />
                </div>
              ) : null}
              <CartBody cart={cart} sole={sole} />
            </div>
          ))}
        </div>
      ) : null}
    </section>
  );
}

function ClearButton({ cart }: { cart: Cart }) {
  const { t } = useTranslation();
  const [clearing, setClearing] = useState(false);
  const { clear } = useCartMutations();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  return (
    <>
      <button
        type="button"
        className="flex size-11 shrink-0 items-center justify-center rounded-[12px] border border-[#c2413b]/30 bg-[#c2413b]/10 text-[#c2413b]"
        aria-label={t('cartClearAction', { store: cart.branch.store.name })}
        title={t('cartClearAction', { store: cart.branch.store.name })}
        onClick={() => setClearing(true)}
      >
        <Icon name="trash" className="size-[21px]" />
      </button>
      <ConfirmDialog
        open={clearing}
        onOpenChange={setClearing}
        title={t('cartClearTitle')}
        body={t('cartClearBody', { store: cart.branch.store.name })}
        confirmLabel={t('cartClear')}
        danger
        busy={clear.isPending}
        onConfirm={() =>
          clear.mutate(cart.id, {
            onSuccess: () => setClearing(false),
            onError: (e) => toast.show(errorMessage(e), 'error'),
          })
        }
      />
    </>
  );
}

/** The lines, blocker, server summary and (with several carts) the checkout of one cart. */
function CartBody({ cart, sole }: { cart: Cart; sole: boolean }) {
  const { t } = useTranslation();
  const method = defaultMethod(cart);
  const blocker = cartBlocker(cart, method);
  const message = blockerMessage(blocker, cart, t);
  return (
    <div className="flex flex-col gap-3">
      <ul className="flex flex-col gap-3">
        {cart.items.map((item) => (
          <CartLine key={item.id} item={item} />
        ))}
        {(cart.packages ?? []).map((line) => (
          <CartPackageRow key={`package-${line.id}`} line={line} />
        ))}
      </ul>
      {message ? (
        <p
          role="alert"
          className="flex items-start gap-2 rounded-chip bg-danger/10 p-3 text-sm font-semibold text-danger"
        >
          <Icon name="info" className="mt-0.5 size-4" />
          {message}
        </p>
      ) : null}
      {cart.preview ? (
        <AmountSummary
          preview={cart.preview}
          pickup={method === 'pickup' ? cart.fulfillment?.pickup?.quote : null}
          title={t('orderSummary')}
          totalLabel={t('summaryExpectedTotal')}
        />
      ) : null}
      {cartMethods(cart).includes('pickup') ? (
        <p className="flex items-start gap-2 rounded-chip bg-chip p-3 text-[13px] font-semibold">
          <Icon name="bag" className="mt-0.5 size-4 text-accent" />
          {method === 'pickup'
            ? t('pickupOnlyNote', { branch: cart.branch.name })
            : t('pickupAvailableNote', { branch: cart.branch.name })}
        </p>
      ) : null}
      {!sole ? <CheckoutButton cart={cart} /> : null}
    </div>
  );
}

/** Cart line, as the app's "Cart item": photo at the start, name, options, price, stepper and remove. */
function CartLine({ item }: { item: CartItem }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const { setQuantity, removeItem } = useCartMutations();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const busy = setQuantity.isPending || removeItem.isPending;
  const currency = item.currency ?? null;
  const options = item.options.map((o) => o.name).join(t('listSeparator'));
  const discounted = isPositive(item.offer_discount);
  return (
    <li className={`rounded-[22px] border border-line bg-surface p-2.5 ${item.is_available ? '' : 'opacity-80'}`}>
      <div className="flex gap-3">
        <Img src={item.image_url} alt="" icon="tag" className="size-[84px] shrink-0 rounded-[17px]" />
        <div className="flex min-w-0 flex-1 flex-col">
          <h3 className="leading-snug font-bold break-words">{item.name}</h3>
          {options ? <p className="truncate text-[13px] text-muted">{options}</p> : null}
          {item.notes ? <p className="text-[13px] text-muted">{item.notes}</p> : null}
          {item.unit_price && currency ? (
            <div className="mt-0.5 text-[13px]">
              <p dir="ltr" className="text-primary rtl:text-right">
                {t('lineEquation', {
                  quantity: item.quantity,
                  unit: money(item.unit_price, currency, lang),
                  total: money(
                    discounted ? (item.line_subtotal ?? null) : (item.line_total ?? item.line_subtotal ?? null),
                    currency,
                    lang,
                  ),
                })}
              </p>
              {discounted ? (
                <>
                  <p className="text-accent">
                    {t('lineOfferDiscount', { amount: `−${money(item.offer_discount ?? null, currency, lang)}` })}
                  </p>
                  <p className="font-bold">
                    {t('lineAfterDiscount', { amount: ltr(money(item.line_total ?? null, currency, lang)) })}
                  </p>
                </>
              ) : null}
            </div>
          ) : null}
          {!item.is_available ? (
            <p className="text-[13px] font-semibold text-danger">{t('cartUnavailableItem')}</p>
          ) : null}
          <div className="mt-2 flex items-center justify-between gap-2">
            <Stepper
              value={item.quantity}
              min={1}
              max={99}
              disabled={busy}
              label={`${t('quantity')}: ${item.name}`}
              onChange={(quantity) =>
                setQuantity.mutate(
                  { itemId: item.id, quantity },
                  {
                    onSuccess: () => toast.show(t('cartQuantityUpdated')),
                    onError: (e) => toast.show(errorMessage(e) || t('cartUpdateFailed'), 'error'),
                  },
                )
              }
            />
            <button
              type="button"
              className="flex size-9 items-center justify-center rounded-full border border-[#c2413b]/25 bg-[#c2413b]/10 text-[#c2413b] disabled:opacity-50"
              aria-label={`${t('cartRemove')}: ${item.name}`}
              disabled={busy}
              onClick={() =>
                removeItem.mutate(item.id, {
                  onSuccess: () => toast.show(t('cartLineRemoved')),
                  onError: (e) => toast.show(errorMessage(e), 'error'),
                })
              }
            >
              <Icon name="trash" className="size-5" />
            </button>
          </div>
        </div>
      </div>
    </li>
  );
}

/**
 * The app's CartSummaryCard: server amounts only (never computed client-side). `useFreeDelivery`
 * picks the server's alternative quote when the customer declines free delivery.
 */
export function AmountSummary({
  preview,
  useFreeDelivery,
  title,
  totalLabel,
  icon = 'receipt',
  pickup,
}: {
  preview: CartPreview;
  /** Self-pickup: the server's quote for it; no delivery line is shown. */
  pickup?: PickupQuote | null;
  useFreeDelivery?: boolean;
  title?: string;
  totalLabel?: string;
  icon?: IconName;
}) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const c = preview.currency;
  const declined = preview.free_delivery_available && useFreeDelivery === false && preview.without_free_delivery;
  const quote = declined && preview.without_free_delivery ? preview.without_free_delivery : preview;
  const freeApplied = !declined && preview.free_delivery_applied;
  const plusDeliveryDiscount = isPositive(quote.plus_delivery_discount ?? null);
  const hasPlusDelivery = freeApplied || plusDeliveryDiscount;
  const saving = freeApplied
    ? new Big(quote.delivery_fee_original ?? '0').minus(quote.delivery_fee ?? '0').toFixed(2)
    : (quote.plus_delivery_discount ?? '0');
  const percent = formatPercent(preview.plus_discount_percent);
  const deliveryPercent = formatPercent(quote.plus_delivery_discount_percent ?? null);
  const m = (v: string | null | undefined) => money(v ?? '0', c, lang);
  return (
    <section className="card rounded-[20px] px-3.5 pt-3 pb-3.5">
      <div className="mb-1 flex items-center gap-2">
        <h2 className="flex-1 text-[15px] font-bold">{title ?? t('orderSummary')}</h2>
        <span className="flex size-9 items-center justify-center rounded-full bg-chip text-accent">
          <Icon name={icon} className="size-[18px]" />
        </span>
      </div>
      <dl className="flex flex-col gap-1.5 text-sm">
        <SummaryRow label={t('summaryProducts')} value={m(preview.subtotal)} />
        {pickup ? (
          <SummaryRow label={t('pickupTitle')} value={t('pickupNoFee')} tone="success" />
        ) : hasPlusDelivery ? (
          <>
            <SummaryRow label={t('summaryDeliveryOriginal')} value={m(quote.delivery_fee_original)} strike />
            {freeApplied ? (
              <SummaryRow
                label={t('summaryPlusFreeDelivery')}
                value={`− ${m(saving)}`}
                tone="success"
                suffix={<PlusTag />}
              />
            ) : (
              <SummaryRow
                label={
                  deliveryPercent
                    ? t('summaryPlusDeliveryDiscountPercent', { percent: deliveryPercent })
                    : t('summaryPlusDeliveryDiscount')
                }
                value={`− ${m(quote.plus_delivery_discount)}`}
                tone="success"
                suffix={<PlusTag />}
              />
            )}
            <SummaryRow label={t('summaryDeliveryFinal')} value={m(quote.delivery_fee)} />
          </>
        ) : (
          <SummaryRow label={t('summaryDelivery')} value={m(quote.delivery_fee)} />
        )}
        <SummaryRow label={t('summaryDiscounts')} value={`− ${m(preview.offer_discount)}`} tone="success" />
        <SummaryRow
          label={percent ? t('summaryPlusPercent', { percent }) : t('summaryPlusStore')}
          value={isPositive(preview.plus_discount) ? `− ${m(preview.plus_discount)}` : m('0')}
          {...(isPositive(preview.plus_discount) ? { tone: 'success' as const } : {})}
          suffix={<PlusTag />}
        />
        <div className="my-2 border-t-[0.6px] border-line" />
        <SummaryRow label={totalLabel ?? t('summaryExpectedTotal')} value={m(pickup?.total ?? quote.total)} strong />
      </dl>
      {hasPlusDelivery && !pickup ? (
        <div className="mt-2 flex items-start gap-1.5 rounded-chip bg-chip p-2.5 text-[13px] font-semibold">
          <Icon name="crown" className="mt-0.5 size-3.5 text-gold" />
          <div>
            <p>
              {t('plusDeliverySaved')} {m(saving)}
            </p>
            {preview.free_delivery_available && typeof preview.free_deliveries_remaining === 'number' ? (
              <p className="text-muted">
                {t('plusFreeDeliveriesLeftCount', { count: preview.free_deliveries_remaining })}
              </p>
            ) : null}
          </div>
        </div>
      ) : null}
    </section>
  );
}

/** 2026-12-23: a package line — one item at the package price, its contents listed, stepper and remove. */
function CartPackageRow({ line }: { line: CartPackageLine }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const { setPackageQuantity, removePackage } = useCartMutations();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const busy = setPackageQuantity.isPending || removePackage.isPending;
  const name = line.name ?? t('packageTitle');
  return (
    <li className={`rounded-[22px] border border-line bg-surface p-2.5 ${line.is_available ? '' : 'opacity-80'}`}>
      <div className="flex gap-3">
        <Img src={line.image_url} alt="" icon="bag" className="size-[84px] shrink-0 rounded-[17px]" />
        <div className="flex min-w-0 flex-1 flex-col">
          <p className="text-[12px] font-bold text-accent">{t('packageBadge')}</p>
          <h3 className="leading-snug font-bold break-words">{name}</h3>
          <PackageContentsList contents={line.contents} />
          {line.unit_price && line.currency ? (
            <p dir="ltr" className="mt-0.5 text-[13px] text-primary rtl:text-right">
              {t('lineEquation', {
                quantity: line.quantity,
                unit: money(line.unit_price, line.currency, lang),
                total: money(line.line_total ?? null, line.currency, lang),
              })}
            </p>
          ) : null}
          {!line.is_available ? (
            <p className="text-[13px] font-semibold text-danger">{t('packageUnavailable')}</p>
          ) : null}
          <div className="mt-2 flex items-center justify-between gap-2">
            <Stepper
              value={line.quantity}
              min={1}
              max={99}
              disabled={busy}
              label={`${t('quantity')}: ${name}`}
              onChange={(quantity) =>
                setPackageQuantity.mutate(
                  { lineId: line.id, quantity },
                  {
                    onSuccess: () => toast.show(t('cartQuantityUpdated')),
                    onError: (e) => toast.show(errorMessage(e) || t('cartUpdateFailed'), 'error'),
                  },
                )
              }
            />
            <button
              type="button"
              className="flex size-9 items-center justify-center rounded-full border border-[#c2413b]/25 bg-[#c2413b]/10 text-[#c2413b] disabled:opacity-50"
              aria-label={`${t('cartRemove')}: ${name}`}
              disabled={busy}
              onClick={() =>
                removePackage.mutate(line.id, {
                  onSuccess: () => toast.show(t('cartLineRemoved')),
                  onError: (e) => toast.show(errorMessage(e), 'error'),
                })
              }
            >
              <Icon name="trash" className="size-5" />
            </button>
          </div>
        </div>
      </div>
    </li>
  );
}
