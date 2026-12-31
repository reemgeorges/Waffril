import Big from 'big.js';
import { useState, type ReactNode } from 'react';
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
import { useCurrencies } from '../account/api';
import { useBranch } from '../catalog/api';
import { PackageContentsList, Stepper } from '../catalog/components';
import { usePlusMembership, usePlusPlans } from '../plus/api';
import { CheckoutRecoveryNotice } from './CheckoutRecovery';
import { plusPotential } from './plus-potential';
import {
  anyMethodBlocker,
  cartMethods,
  cartUnits,
  defaultMethod,
  onlyPickupPossible,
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
        <CheckoutRecoveryNotice />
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
    case 'noMethod':
      return t('noMethod');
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
  const blocked = anyMethodBlocker(cart) !== null;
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
  const hasPackages = group.carts.some((c) => c.packages?.length);
  const store = group.carts[0]?.branch.store;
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
          <span className="relative -my-3 -ms-3 w-[92px] shrink-0 self-stretch [mask-image:linear-gradient(to_left,#000_45%,transparent)] ltr:[mask-image:linear-gradient(to_right,#000_45%,transparent)]">
            <Img
              src={store?.logo_url}
              thumb={store?.logo_thumb_url ?? null}
              alt=""
              icon="store"
              className="absolute inset-0 size-full"
            />
          </span>
          <span className="min-w-0 flex-1">
            <span className="block truncate font-bold">{group.storeName}</span>
            {single ? <span className="block truncate text-[13px] text-muted">{single.branch.name}</span> : null}
            <span className="mt-0.5 flex flex-wrap items-center gap-1 text-[13px] text-muted">
              {t(hasPackages ? 'menuItemCount' : 'cartGroupItems', { count })}
              {subtotal && currency ? (
                <>
                  <span>·</span>
                  <span className="font-semibold text-ink">{money(subtotal, currency, lang)}</span>
                </>
              ) : null}
            </span>
          </span>
          <Icon
            name="chevron"
            className={`size-5 text-muted transition-transform ${open ? '-rotate-90' : 'rotate-90'}`}
          />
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

/** For a customer without PLUS: what the store's PLUS rate would take off this cart (display only). */
function usePlusPotential(cart: Cart) {
  const membership = usePlusMembership();
  const plans = usePlusPlans();
  const branch = useBranch(cart.branch.id);
  const currencies = useCurrencies();
  if (!membership.isSuccess || membership.data || !branch.data) return null;
  const decimals = currencies.data?.find((c) => c.code === cart.preview?.currency)?.decimals ?? 2;
  return plusPotential(cart, branch.data.store.plus_discount_percent ?? null, plans.data?.plans[0] ?? null, decimals);
}

/** The lines, blocker, server summary and (with several carts) the checkout of one cart. */
function CartBody({ cart, sole }: { cart: Cart; sole: boolean }) {
  const { t } = useTranslation();
  const method = defaultMethod(cart);
  const blocker = anyMethodBlocker(cart);
  const potential = usePlusPotential(cart);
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
      {blocker ? <BlockerNote blocker={blocker} cart={cart} /> : null}
      {cart.preview ? (
        <AmountSummary
          preview={cart.preview}
          pickup={method === 'pickup' ? cart.fulfillment?.pickup?.quote : null}
          title={t('orderSummary')}
          totalLabel={t('summaryExpectedTotal')}
          plusPotential={potential}
        />
      ) : null}
      {cartMethods(cart).includes('pickup') ? (
        <p className="flex items-start gap-2 rounded-chip bg-chip p-3 text-[13px] font-semibold">
          <Icon name="bag" className="mt-0.5 size-4 text-accent" />
          {method === 'pickup'
            ? t('pickupOnlyNote')
            : onlyPickupPossible(cart)
              ? t('pickupSuggestion')
              : t('pickupAvailable')}
        </p>
      ) : null}
      {!sole ? <CheckoutButton cart={cart} /> : null}
    </div>
  );
}

/**
 * One line, as the app's cart line: photo, name, options, notes and the server's price, with the
 * quantity keys centred at the far end. The minus key at 1 removes the line; something that cannot
 * be bought again can only be removed.
 */
function LineCard({
  name,
  imageUrl,
  thumbUrl,
  icon,
  quantity,
  available,
  unavailableText,
  mayLower = false,
  busy,
  onQuantity,
  onRemove,
  children,
  below,
}: {
  name: string;
  imageUrl: string | null;
  thumbUrl?: string | null | undefined;
  icon: IconName;
  quantity: number;
  available: boolean;
  unavailableText: string;
  mayLower?: boolean;
  busy: boolean;
  onQuantity: (quantity: number) => void;
  onRemove: () => void;
  children?: ReactNode;
  below?: ReactNode;
}) {
  const { t } = useTranslation();
  const onlyRemove = !available && !mayLower;
  return (
    <li className="rounded-[20px] border border-line bg-surface p-2">
      <div className="flex items-center gap-2.5">
        <Img
          src={imageUrl}
          thumb={thumbUrl ?? null}
          alt=""
          icon={icon}
          className={`size-[72px] shrink-0 self-start rounded-[14px] max-[340px]:size-[60px] ${available ? '' : 'opacity-40'}`}
        />
        <div className="min-w-0 flex-1">
          <h3 className="text-[15px] leading-snug font-bold break-words">{name}</h3>
          {children}
          {!available ? <p className="mt-1 text-[13px] font-bold text-danger">{unavailableText}</p> : null}
        </div>
        <Stepper
          value={quantity}
          min={onlyRemove ? quantity : 1}
          max={available ? 99 : quantity}
          disabled={busy}
          label={`${t('quantity')}: ${name}`}
          onChange={onQuantity}
          onRemove={onRemove}
        />
      </div>
      {below}
    </li>
  );
}

function useLineFeedback() {
  const { t } = useTranslation();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const onError = (e: unknown) => toast.show(errorMessage(e) || t('cartUpdateFailed'), 'error');
  return {
    changed: { onSuccess: () => toast.show(t('cartQuantityUpdated')), onError },
    removed: (text: string) => ({ onSuccess: () => toast.show(text), onError }),
  };
}

function CartLine({ item }: { item: CartItem }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const { setQuantity, removeItem } = useCartMutations();
  const feedback = useLineFeedback();
  const currency = item.currency ?? null;
  const options = item.options
    .map((o) => ((o.quantity ?? 1) > 1 ? `${o.name} ×${o.quantity}` : o.name))
    .join(t('listSeparator'));
  const discounted = isPositive(item.offer_discount);
  return (
    <LineCard
      name={item.name}
      imageUrl={item.image_url}
      thumbUrl={item.image_thumb_url}
      icon="fork"
      quantity={item.quantity}
      available={item.is_available}
      unavailableText={t('cartUnavailableItem')}
      busy={setQuantity.isPending || removeItem.isPending}
      onQuantity={(quantity) => setQuantity.mutate({ itemId: item.id, quantity }, feedback.changed)}
      onRemove={() => removeItem.mutate(item.id, feedback.removed(t('cartLineRemoved')))}
    >
      {options ? <p className="text-xs text-muted">{options}</p> : null}
      {item.notes ? <p className="line-clamp-2 text-xs text-muted italic">{item.notes}</p> : null}
      {item.unit_price && currency ? (
        <div className="mt-1 text-[13px]">
          <LineEquation
            quantity={item.quantity}
            unit={money(item.unit_price, currency, lang)}
            total={money(
              discounted ? (item.line_subtotal ?? null) : (item.line_total ?? item.line_subtotal ?? null),
              currency,
              lang,
            )}
          />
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
    </LineCard>
  );
}

/** "2 × 500 = 1,000", or the unit price alone for a single one. */
function LineEquation({ quantity, unit, total }: { quantity: number; unit: string; total: string }) {
  const { t } = useTranslation();
  return (
    <p dir="ltr" className="font-semibold text-primary rtl:text-right">
      {quantity > 1 ? t('lineEquation', { quantity, unit, total }) : unit}
    </p>
  );
}

/** What is wrong with the cart, with the way to an address when that is what is missing. */
export function BlockerNote({ blocker, cart }: { blocker: CartBlocker; cart: Cart }) {
  const { t } = useTranslation();
  const reason = blocker === 'notCovered' ? cart.preview?.delivery_unavailable_reason : null;
  const nowhere = reason === 'delivery_address_required';
  const message = nowhere ? t('checkoutNoAddress') : blockerMessage(blocker, cart, t);
  if (!message) return null;
  return (
    <div role="alert" className="flex items-start gap-2 rounded-chip bg-danger/10 p-3 text-sm font-bold">
      <Icon name="info" className="mt-0.5 size-4 shrink-0 text-danger" />
      <span className="flex-1">{message}</span>
      {blocker === 'notCovered' ? (
        <Link to="/account/addresses" className="shrink-0 text-accent underline">
          {nowhere ? t('addressAdd') : t('changeAddress')}
        </Link>
      ) : null}
    </div>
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
  plusPotential,
}: {
  preview: CartPreview;
  /** Self-pickup: the server's quote for it; no delivery line is shown. */
  pickup?: PickupQuote | null;
  useFreeDelivery?: boolean;
  title?: string;
  totalLabel?: string;
  icon?: IconName;
  /** Not a member: what PLUS would take off here. A struck-through hint, never part of the total. */
  plusPotential?: { amount: string; percent: string } | null;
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
  const percent = formatPercent(preview.plus_discount_percent) || (plusPotential?.percent ?? '');
  const hint = isPositive(preview.plus_discount) ? null : (plusPotential?.amount ?? null);
  // Everything this quote saves with PLUS: server amounts, each counted once.
  const saved = new Big(!pickup && hasPlusDelivery ? saving : '0').plus(preview.plus_discount ?? '0').toFixed(2);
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
          <SummaryRow label={t('methodPickup')} value={t('pickupNoFee')} tone="success" />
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
          value={hint ? `− ${m(hint)}` : isPositive(preview.plus_discount) ? `− ${m(preview.plus_discount)}` : m('0')}
          strike={hint !== null}
          {...(isPositive(preview.plus_discount) ? { tone: 'success' as const } : {})}
          suffix={<PlusTag />}
        />
        <div className="my-2 border-t-[0.6px] border-line" />
        <SummaryRow label={totalLabel ?? t('summaryExpectedTotal')} value={m(pickup?.total ?? quote.total)} strong />
      </dl>
      {isPositive(saved) ? (
        <div className="mt-2 flex items-start gap-1.5 rounded-chip bg-chip p-2.5 text-[13px] font-semibold">
          <Icon name="crown" className="mt-0.5 size-3.5 text-gold" />
          <div>
            <p>
              {t('cartSavedWithUs')} {m(saved)}
            </p>
            {!pickup && preview.free_delivery_available && typeof preview.free_deliveries_remaining === 'number' ? (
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

/** 2026-12-23: a package line — one item at the package price, its contents over the card's width. */
function CartPackageRow({ line }: { line: CartPackageLine }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const { setPackageQuantity, removePackage } = useCartMutations();
  const feedback = useLineFeedback();
  const mayLower = line.unavailable_reason === 'out_of_stock' && line.quantity > 1;
  return (
    <LineCard
      name={line.name ?? t('unavailable')}
      imageUrl={line.image_url}
      thumbUrl={line.image_thumb_url}
      icon="bag"
      quantity={line.quantity}
      available={line.is_available}
      unavailableText={mayLower ? t('packageQuantityUnavailable') : t('packageUnavailable')}
      mayLower={mayLower}
      busy={setPackageQuantity.isPending || removePackage.isPending}
      onQuantity={(quantity) => setPackageQuantity.mutate({ lineId: line.id, quantity }, feedback.changed)}
      onRemove={() => removePackage.mutate(line.id, feedback.removed(t('packageRemoved')))}
      below={<PackageContentsList contents={line.contents} />}
    >
      <p className="my-0.5 w-fit rounded-full bg-chip px-2 text-[11px] font-bold text-accent">{t('packageBadge')}</p>
      {line.notes ? <p className="line-clamp-2 text-xs text-muted italic">{line.notes}</p> : null}
      {line.unit_price && line.currency ? (
        <div className="mt-1 text-[13px]">
          <LineEquation
            quantity={line.quantity}
            unit={money(line.unit_price, line.currency, lang)}
            total={money(line.line_total ?? null, line.currency, lang)}
          />
        </div>
      ) : null}
    </LineCard>
  );
}
