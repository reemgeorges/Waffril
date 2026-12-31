import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import type { BranchSummary, Favorite, PackageContent, ProductOffer, ProductSummary } from '@/shared/api/types';
import { useCarts } from '../cart/api';
import { localized, percentNumber } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { formatMoney, shownPrice, type Price } from '@/shared/money/money';
import { Icon } from '@/shared/ui/Icon';
import { Chip, Img, useErrorMessage } from '@/shared/ui/kit';
import { Spinner } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { useFavorites, useToggleFavorite } from './api';

// eslint-disable-next-line react-refresh/only-export-components
export function priceText(price: Price | null | undefined): string {
  if (!price) return '';
  try {
    return formatMoney(shownPrice(price), currentLanguage());
  } catch {
    return '';
  }
}

/** Catalog price; an offer price is shown with the regular price struck through. */
export function PriceTag({
  product,
  className = '',
}: {
  product: Pick<ProductSummary, 'price' | 'offer'>;
  className?: string;
}) {
  const offer = product.offer?.price_after_offer;
  return (
    <span className={`flex flex-wrap items-baseline gap-x-2 ${className}`}>
      <span className={`font-bold ${offer ? 'text-accent' : 'text-ink'}`}>{priceText(offer ?? product.price)}</span>
      {offer ? <s className="text-sm text-muted">{priceText(product.price)}</s> : null}
    </span>
  );
}

/** The app's "PLUS -10%" badge on a store's photo: soft red, read in full by screen readers. */
export function PlusBadge({
  percent,
  className = '',
}: {
  percent: string | number | null | undefined;
  className?: string;
}) {
  const { t } = useTranslation();
  const value = percentNumber(percent);
  if (!value || value === '0') return null;
  return (
    <span
      role="img"
      aria-label={t('plusStoreBadgeSemantics', { percent: `${value}%` })}
      className={`inline-flex items-center gap-[3px] rounded-[8px] bg-plus-offer px-1.5 py-0.5 text-[11px] leading-tight font-bold text-on-plus-offer ${className}`}
    >
      <Icon name="sparkle" className="size-3" filled />
      <span aria-hidden="true" dir="ltr">
        {t('plusStoreBadge', { percent: `${value}%` })}
      </span>
    </span>
  );
}

type StoreStateBranch = Pick<BranchSummary, 'is_open_now' | 'is_accepting_orders'>;

/** Open, paused (within its hours but taking no orders for now) or closed, in the app's words. */
// eslint-disable-next-line react-refresh/only-export-components
export function storeState(branch: StoreStateBranch): 'open' | 'paused' | 'closed' {
  if (!branch.is_open_now) return 'closed';
  return branch.is_accepting_orders === false ? 'paused' : 'open';
}

// eslint-disable-next-line react-refresh/only-export-components
export function useStoreStateText() {
  const { t } = useTranslation();
  return (branch: StoreStateBranch) =>
    ({ open: t('openNow'), paused: t('storeNotTakingOrders'), closed: t('closedNow') })[storeState(branch)];
}

export function OpenChip({ branch }: { branch: StoreStateBranch }) {
  const text = useStoreStateText();
  return (
    <span
      className={`shrink-0 rounded-[8px] px-2 py-0.5 text-[11.5px] leading-normal font-semibold whitespace-nowrap ${storeState(branch) === 'open' ? 'bg-chip text-accent' : 'bg-bg text-muted'}`}
    >
      {text(branch)}
    </span>
  );
}

/** "Pickup available" / "Pickup only" (hidden for delivery-only branches and older servers). */
export function PickupBadge({ fulfillment }: { fulfillment: BranchSummary['fulfillment'] }) {
  const { t } = useTranslation();
  if (!fulfillment?.pickup) return null;
  return (
    <span className="inline-flex w-fit items-center gap-1.5 rounded-full bg-chip py-0.5 ps-2 pe-2.5 text-[11.5px] font-bold text-accent">
      <Icon name="store" className="size-3.5" />
      {fulfillment.delivery ? t('pickupAvailable') : t('pickupOnly')}
    </span>
  );
}

/**
 * The server's discount on a deep emerald pill with champagne type (app DiscountPill): "15% off", an
 * amount off, or "special offer" when the API gives no value. Never a made-up number.
 */
export function DiscountPill({
  percent,
  amount,
  className = '',
}: {
  percent?: string | number | null | undefined;
  amount?: Price | null | undefined;
  className?: string;
}) {
  const { t } = useTranslation();
  const value = percentNumber(percent);
  const strong = value ? `\u2066${value}%\u2069` : priceText(amount);
  return (
    <span
      className={`inline-flex max-w-[calc(100%-1rem)] items-baseline gap-[3px] rounded-full border-[0.8px] border-[#f0d9a0]/45 bg-[#0b3b2b]/95 px-2 py-1 text-[13px] leading-tight font-bold text-[#f0d9a0] shadow-[0_2px_6px_rgba(0,0,0,0.2)] ${className}`}
    >
      {strong ? (
        <>
          <span>{strong}</span> <span className="text-[11px] font-medium">{t('offerStubOff')}</span>
        </>
      ) : (
        t('offerBadge')
      )}
    </span>
  );
}

/** A product's own offer on its photo, only when the server says how much. */
export function PhotoOfferBadge({ offer, className = '' }: { offer: ProductOffer | null; className?: string }) {
  const value = offer?.discount_value;
  if (!value) return null;
  return typeof value === 'string' ? (
    offer.discount_type === 'percent' ? (
      <DiscountPill percent={value} className={className} />
    ) : null
  ) : (
    <DiscountPill amount={value} className={className} />
  );
}

/** The round emerald cart button with a gold count, on pages the app opens above its tabs. */
export function CartShortcut() {
  const { t } = useTranslation();
  const carts = useCarts();
  const count = (carts.data ?? []).reduce(
    (n, c) => n + c.items.reduce((m, i) => m + i.quantity, 0) + (c.packages ?? []).reduce((m, p) => m + p.quantity, 0),
    0,
  );
  if (!count) return null;
  return (
    <Link
      to="/cart"
      aria-label={`${t('navCart')} ${count > 99 ? '99+' : count}`}
      className="fixed end-4 bottom-[calc(6.5rem+env(safe-area-inset-bottom))] z-30 flex size-14 items-center justify-center rounded-full border-[0.8px] border-white/20 bg-gradient-to-b from-[#1d6b4e] to-[#053d2e] text-white shadow-[0_6px_16px_rgba(5,61,46,0.35)] lg:end-8 lg:bottom-8"
    >
      <Icon name="cart" className="size-6" />
      <span
        aria-hidden="true"
        className="absolute -end-1 -top-1 min-w-5 rounded-full bg-gold px-1 text-center text-[11px] leading-5 font-bold text-on-gold"
      >
        {count > 99 ? '99+' : count}
      </span>
    </Link>
  );
}

/**
 * Branch card, as the app's stores list row: photo at the start (PLUS badge on it), name with the
 * state pill, branch and categories, then the minimum order or "delivery by area" and pickup.
 */
export function BranchCard({ branch, compact = false }: { branch: BranchSummary; compact?: boolean }) {
  const { t } = useTranslation();
  const categories = branch.store.categories?.map((c) => c.name).join(' · ');
  return (
    <Link
      to={`/stores/${branch.id}`}
      className={`card group flex flex-col gap-2 rounded-card p-2.5 transition-shadow hover:shadow-md ${compact ? 'w-72 shrink-0' : ''}`}
    >
      <span className="flex w-full gap-3">
        <span className="relative size-[84px] shrink-0 overflow-hidden rounded-[12px]">
          <Img src={branch.store.logo_url} thumb={branch.store.logo_thumb_url} alt="" className="size-full" />
          <PlusBadge percent={branch.store.plus_discount_percent} className="absolute start-[5px] top-[5px]" />
        </span>
        <span className="flex min-w-0 flex-1 flex-col">
          <span className="flex items-start gap-2">
            <h3 className="min-w-0 flex-1 truncate text-[15px] font-bold group-hover:text-primary">
              {branch.store.name}
            </h3>
            <OpenChip branch={branch} />
          </span>
          <span className="truncate text-[13px] text-muted">
            {[branch.name, categories].filter(Boolean).join(' · ')}
          </span>
          <span className="mt-auto flex items-center gap-1.5 pt-1 text-xs text-muted">
            <Icon name="truck" className="size-4 text-accent" />
            {branch.min_order ? (
              <span>
                {t('minOrder')} <span className="font-bold text-ink">{priceText(branch.min_order)}</span>
              </span>
            ) : (
              t('deliveryByArea')
            )}
          </span>
        </span>
      </span>
      <PickupBadge fulfillment={branch.fulfillment} />
    </Link>
  );
}

export function FavoriteButton({ product, className = '' }: { product: Favorite; className?: string }) {
  const { t } = useTranslation();
  const favorites = useFavorites();
  const toggle = useToggleFavorite();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const active = Boolean(favorites.data?.some((f) => f.id === product.id));
  return (
    <button
      type="button"
      className={`btn-ghost rounded-full bg-surface/90 text-danger shadow-sm ${className}`}
      aria-pressed={active}
      aria-label={active ? t('favoriteRemove') : t('favoriteAdd')}
      disabled={favorites.isPending}
      onClick={(e) => {
        e.preventDefault();
        e.stopPropagation();
        toggle.mutate(
          { product, favorite: !active },
          {
            onSuccess: () => toast.show(active ? t('favoriteRemoved') : t('favoriteAdded')),
            onError: (error) => toast.show(errorMessage(error), 'error'),
          },
        );
      }}
    >
      <Icon name="heart" filled={active} />
    </button>
  );
}

export function ProductCard({
  product,
  branchId,
  storeName,
}: {
  product: ProductSummary;
  branchId: number;
  storeName?: string | undefined;
}) {
  const { t } = useTranslation();
  const favorite: Favorite = {
    id: product.id,
    name: product.name,
    image_url: product.image_url,
    store: product.branch?.store ? { id: product.branch.store.id, name: product.branch.store.name } : null,
  };
  return (
    <Link
      to={`/stores/${branchId}/products/${product.id}`}
      className={`card group relative flex flex-col overflow-hidden transition-shadow hover:shadow-md ${product.is_available ? '' : 'opacity-70'}`}
    >
      <div className="relative">
        <Img
          src={product.image_url}
          thumb={product.image_thumb_url}
          alt=""
          icon="tag"
          className="aspect-[4/3] w-full"
        />
        {product.offer ? <PhotoOfferBadge offer={product.offer} className="absolute start-2 bottom-2" /> : null}
        <FavoriteButton product={favorite} className="absolute end-2 top-2" />
      </div>
      <div className="flex flex-1 flex-col gap-1 p-3">
        <h3 className="line-clamp-2 font-semibold group-hover:text-primary">{product.name}</h3>
        {storeName ? <p className="truncate text-xs text-muted">{storeName}</p> : null}
        <div className="mt-auto flex items-center justify-between gap-2 pt-1">
          <PriceTag product={product} />
          {!product.is_available ? <Chip tone="muted">{t('unavailable')}</Chip> : null}
        </div>
      </div>
    </Link>
  );
}

export function ProductGrid({ children }: { children: ReactNode }) {
  return <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">{children}</div>;
}

/** 2026-12-23: what a package contains ("2 × Wrap (Saj bread · Garlic) · 1 × Fries — free"). */
export function PackageContentsList({ contents }: { contents: PackageContent[] }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  if (!contents.length) return null;
  return (
    <ul className="mt-0.5 flex flex-col gap-0.5 text-[13px] text-muted" aria-label={t('packageContents')}>
      {contents.map((c, i) => {
        const options = c.options
          .map((o) => localized(o.name ?? undefined, lang))
          .filter(Boolean)
          .join(t('listSeparator'));
        return (
          <li key={`${c.product_id ?? 'x'}-${i}`}>
            {t('packageContentLine', { quantity: c.quantity, name: localized(c.name ?? undefined, lang) })}
            {options ? ` (${options})` : ''}
            {c.is_free ? <span className="ms-1 font-semibold text-accent">{t('packageFreeItem')}</span> : null}
          </li>
        );
      })}
    </ul>
  );
}

export function Stepper({
  value,
  onChange,
  min,
  max,
  disabled,
  label,
  onRemove,
}: {
  value: number;
  onChange: (value: number) => void;
  min: number;
  max: number;
  disabled?: boolean;
  label?: string;
  /** When given, the minus key at the lowest quantity removes the line. */
  onRemove?: () => void;
}) {
  const { t } = useTranslation();
  const removes = value <= min && onRemove !== undefined;
  // The app's QuantityStepper: a compact hairline track, a tonal − key, the count, a filled + key.
  return (
    <div
      role="group"
      aria-label={label ?? t('quantity')}
      className="inline-flex h-9 items-center gap-1 rounded-full border-[0.8px] border-line bg-surface p-[3px]"
    >
      <button
        type="button"
        className="flex size-[30px] items-center justify-center rounded-full bg-chip text-accent transition-transform active:scale-90 disabled:opacity-40"
        aria-label={removes ? t('cartRemove') : t('cartDecrease')}
        disabled={disabled || (value <= min && !removes)}
        onClick={() => (removes ? onRemove() : onChange(value - 1))}
      >
        <Icon name="minus" className="size-[18px]" />
      </button>
      <output aria-live="polite" className="min-w-7 text-center text-[15px] font-bold" dir="ltr">
        {value}
      </output>
      <button
        type="button"
        className="flex size-[30px] items-center justify-center rounded-full bg-primary text-on-primary transition-transform active:scale-90 disabled:opacity-40"
        aria-label={t('cartIncrease')}
        disabled={disabled || value >= max}
        onClick={() => onChange(value + 1)}
      >
        <Icon name="plus" className="size-[18px]" />
      </button>
    </div>
  );
}

/** The app's add bar: a tall pill over the page's end, with the cart medallion at its start. */
export function AddToCartBar({
  disabled,
  busy,
  onClick,
  children,
}: {
  disabled: boolean;
  busy: boolean;
  onClick: () => void;
  children: ReactNode;
}) {
  return (
    <div className="sticky bottom-[calc(5.75rem+env(safe-area-inset-bottom))] z-30 pt-1 pb-3 lg:bottom-0">
      <button
        type="button"
        className={`flex h-[58px] w-full items-center gap-2 rounded-[29px] bg-primary px-2.5 text-on-primary shadow-[0_10px_20px_-10px_rgba(7,92,61,0.6)] ${disabled ? 'opacity-55' : ''}`}
        disabled={disabled || busy}
        aria-busy={busy}
        onClick={onClick}
      >
        <span className="flex size-[38px] items-center justify-center rounded-full bg-white/25">
          {busy ? <Spinner className="size-[18px]" /> : <Icon name="cart" className="size-5" />}
        </span>
        <span className="flex-1 truncate text-center text-base font-bold" aria-live="polite">
          {children}
        </span>
        <span className="w-10" />
      </button>
    </div>
  );
}
