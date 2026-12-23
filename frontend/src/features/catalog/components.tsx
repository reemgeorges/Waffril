import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import type { BranchSummary, Favorite, PackageContent, ProductSummary } from '@/shared/api/types';
import { localized, percentNumber } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { formatMoney, shownPrice, type Price } from '@/shared/money/money';
import { Icon } from '@/shared/ui/Icon';
import { Chip, Img, useErrorMessage } from '@/shared/ui/kit';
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
      <span className="font-bold text-primary">{priceText(offer ?? product.price)}</span>
      {offer ? <s className="text-sm text-muted">{priceText(product.price)}</s> : null}
    </span>
  );
}

export function PlusBadge({ percent }: { percent: string | number | null | undefined }) {
  const { t } = useTranslation();
  const value = percentNumber(percent);
  if (!value || value === '0') return null;
  return (
    <span aria-label={t('plusStoreBadgeSemantics', { percent: `${value}%` })}>
      <Chip tone="gold">
        <Icon name="crown" className="size-3.5" />
        <span aria-hidden="true">{t('plusStoreBadge', { percent: `${value}%` })}</span>
      </Chip>
    </span>
  );
}

export function OpenChip({ branch }: { branch: Pick<BranchSummary, 'is_open_now' | 'is_accepting_orders'> }) {
  const { t } = useTranslation();
  return branch.is_open_now && branch.is_accepting_orders ? (
    <Chip tone="success">{t('storeCardOpen')}</Chip>
  ) : (
    <Chip tone="muted">{t('closedNow')}</Chip>
  );
}

/**
 * Branch card, as the app's stores list row: photo at the start (PLUS badge on it), name with the
 * open / closed pill, the store categories, then the minimum order or "delivery by area".
 */
export function BranchCard({ branch, compact = false }: { branch: BranchSummary; compact?: boolean }) {
  const { t } = useTranslation();
  const categories = branch.store.categories?.map((c) => c.name).join(' · ');
  const plus = percentNumber(branch.store.plus_discount_percent);
  return (
    <Link
      to={`/stores/${branch.id}`}
      className={`card group flex gap-3 rounded-card p-2.5 transition-shadow hover:shadow-md ${compact ? 'w-72 shrink-0' : ''}`}
    >
      <span className="relative size-[84px] shrink-0 overflow-hidden rounded-[12px]">
        <Img src={branch.store.logo_url} alt="" className="size-full" />
        {plus && plus !== '0' ? (
          <span
            className="absolute start-1 bottom-1 inline-flex items-center gap-0.5 rounded-[8px] bg-gold px-1.5 text-[11px] font-bold text-on-gold"
            aria-label={t('plusStoreBadgeSemantics', { percent: `${plus}%` })}
          >
            <Icon name="crown" className="size-3" />
            <span dir="ltr">{`${plus}%`}</span>
          </span>
        ) : null}
      </span>
      <span className="flex min-w-0 flex-1 flex-col">
        <span className="flex items-start gap-2">
          <h3 className="min-w-0 flex-1 truncate text-[15px] font-bold group-hover:text-primary">
            {branch.store.name}
          </h3>
          <OpenChip branch={branch} />
        </span>
        <span className="truncate text-[13px] text-muted">{[branch.name, categories].filter(Boolean).join(' · ')}</span>
        <span className="mt-auto flex items-center gap-1 pt-1 text-[13px] text-muted">
          <Icon name="truck" className="size-4 text-accent" />
          {branch.min_order ? `${t('minOrder')} ${priceText(branch.min_order)}` : t('deliveryByArea')}
        </span>
      </span>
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
        <Img src={product.image_url} alt="" icon="tag" className="aspect-[4/3] w-full" />
        {product.offer ? (
          <span className="absolute start-2 top-2">
            <Chip tone="gold">{t('offerBadge')}</Chip>
          </span>
        ) : null}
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

export function ProductGrid({ children }: { children: React.ReactNode }) {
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
            <span dir="ltr">{c.quantity} ×</span> {localized(c.name ?? undefined, lang)}
            {options ? ` (${options})` : ''}
            {c.is_free ? <span className="ms-1 font-semibold text-accent">{t('packageFreeItem')}</span> : null}
          </li>
        );
      })}
    </ul>
  );
}
