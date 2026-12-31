import { useQuery } from '@tanstack/react-query';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { http } from '@/app/api';
import type { BranchSummary, Offer, Pagination } from '@/shared/api/types';
import { Icon } from '@/shared/ui/Icon';
import { Img } from '@/shared/ui/kit';
import { Skeleton } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { STORE_ORDER_SEED, useProduct } from './api';
import { DiscountPill, PriceTag } from './components';

/**
 * The branch an offer opens: its own, or for a store-wide offer a branch of that store in the
 * delivery city. `null` = the store has none here; `undefined` = not known yet.
 */
function useOfferBranch(offer: Offer): number | null | undefined {
  const own = offer.branch?.id;
  const store = offer.store;
  const found = useQuery({
    queryKey: ['catalog', 'offer-branch', store?.id],
    enabled: !own && Boolean(store),
    queryFn: async ({ signal }) => {
      const page = await http.get<{ branches: BranchSummary[]; pagination: Pagination }>('branches', {
        signal,
        query: { page: 1, per_page: 50, search: store?.name.slice(0, 60), sort_seed: STORE_ORDER_SEED },
      });
      return page.branches.find((b) => b.store.id === store?.id)?.id ?? null;
    },
  });
  if (own) return own;
  return store && !found.isError ? found.data : null;
}

/** Opens the offer's product (or its store); says so when the store does not serve this area. */
export function OfferLink({ offer, className, children }: { offer: Offer; className: string; children: ReactNode }) {
  const { t } = useTranslation();
  const toast = useToast();
  const branch = useOfferBranch(offer);
  if (branch)
    return (
      <Link
        to={offer.product ? `/stores/${branch}/products/${offer.product.id}` : `/stores/${branch}`}
        className={className}
      >
        {children}
      </Link>
    );
  return (
    <button
      type="button"
      className={`${className} text-start`}
      aria-busy={branch === undefined}
      onClick={() => (branch === null ? toast.show(t('offerUnavailable'), 'info') : undefined)}
    >
      {children}
    </button>
  );
}

/** The value for the app's discount pill; the API states a percent or a fixed amount. */
export function OfferPill({ offer, className }: { offer: Offer; className?: string }) {
  const value = offer.discount_value;
  return (
    <DiscountPill
      {...(className ? { className } : {})}
      percent={offer.discount_type === 'percent' && typeof value === 'string' ? value : null}
      amount={offer.discount_type === 'fixed' && typeof value === 'object' ? value : null}
    />
  );
}

/** "All offers" tile, as in the app: champagne rim, photo with the discount, names and server prices. */
export function OfferTile({ offer }: { offer: Offer }) {
  return (
    <OfferLink
      offer={offer}
      className="card flex h-full w-full flex-col border-gold/55 transition-shadow hover:shadow-lg dark:border-gold/45"
    >
      <span className="relative m-[5px] mb-0 block aspect-[1/0.74] overflow-hidden rounded-[12px]">
        <Img
          src={offer.product?.image_url}
          thumb={offer.product?.image_thumb_url}
          alt=""
          icon="tag"
          className="size-full"
        />
        <OfferPill offer={offer} className="absolute start-[7px] top-[7px]" />
      </span>
      <span className="flex flex-1 flex-col p-2.5">
        <span className="line-clamp-2 text-sm leading-snug font-semibold">
          {offer.product?.name ?? offer.name ?? offer.store?.name}
        </span>
        <span className="mt-0.5 flex items-center gap-1 text-xs text-muted">
          <Icon name="store" className="size-[13px]" />
          <span className="truncate">{offer.store?.name}</span>
        </span>
        {offer.product ? <OfferPrice offer={offer} productId={offer.product.id} /> : null}
      </span>
    </OfferLink>
  );
}

/** The product's own prices at its branch, read from the product (the offers API has none). */
function OfferPrice({ offer, productId }: { offer: Offer; productId: number }) {
  const branch = useOfferBranch(offer);
  const product = useProduct(branch ?? 0, productId);
  if (branch === null || product.isError) return null;
  return (
    <span className="mt-auto pt-1.5 text-sm">
      {product.data ? <PriceTag product={product.data} /> : <Skeleton className="h-4 w-[72px]" />}
    </span>
  );
}
