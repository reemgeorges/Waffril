import type { TFunction } from 'i18next';
import { useQueries } from '@tanstack/react-query';
import { useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import mark from '@resources/assets/brand/waffrli_mark.png';
import { http } from '@/app/api';
import type { BranchSummary, Offer, Pagination, ProductSummary } from '@/shared/api/types';
import { percentNumber } from '@/shared/format/format';
import { Icon } from '@/shared/ui/Icon';
import { EmptyState, Img, ListSkeleton, SectionTitle, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState, Skeleton } from '@/shared/ui/states';
import { useCustomerContext } from '../account/api';
import { useUnreadCount } from '../notifications/api';
import { usePlusMembership } from '../plus/api';
import { useBranches, useOffers, useSliders, useStoreCategories } from './api';
import { CheckoutRecoveryNotice } from '../cart/CheckoutRecovery';
import { CategoryWheel, HomeSlider, HomeStoreTile } from './HomeCarousels';
import { PhotoOfferBadge, PriceTag, priceText, storeState } from './components';
import { OfferLink } from './OfferTile';
import { HomeRestaurantOffers } from './packages';

/**
 * F14 Home, in the app's order (home_tab.dart): the location header with search, promotions (+ PLUS),
 * categories, restaurant packages, suggested stores, featured offers, products, explore.
 */
export function HomePage() {
  const context = useCustomerContext();
  const errorMessage = useErrorMessage();

  return (
    <div className="flex flex-col gap-7">
      <HomeHeader />
      <CheckoutRecoveryNotice className="" />
      {context.isPending ? (
        <ListSkeleton rows={5} className="h-28" />
      ) : context.isError ? (
        <ErrorState message={errorMessage(context.error)} onRetry={() => void context.refetch()} />
      ) : context.data.selected_address ? (
        <>
          <Sliders />
          <Categories />
          <HomeRestaurantOffers />
          <SuggestedStores />
          <FeaturedOffers />
          <Discover />
          <ExploreCard />
        </>
      ) : (
        <NoAddress />
      )}
    </div>
  );
}

function NoAddress() {
  const { t } = useTranslation();
  return (
    <div className="flex flex-col items-center gap-2 px-4 py-10 text-center">
      <span className="mb-2 flex size-20 items-center justify-center rounded-full bg-chip text-accent">
        <Icon name="pin" className="size-9" />
      </span>
      <h2 className="text-lg font-bold">{t('noAddressTitle')}</h2>
      <p className="max-w-sm text-muted">{t('noAddressBody')}</p>
      <Link to="/account/addresses" className="btn-primary mt-3 min-w-56">
        {t('addressAdd')}
      </Link>
    </div>
  );
}

/**
 * The app's pinned emerald header: where the order goes, favorites and notifications, and the search
 * bar straddling its rounded lower edge. On wide screens the site header already has those two keys.
 */
function HomeHeader() {
  const { t } = useTranslation();
  const context = useCustomerContext();
  const unread = useUnreadCount();
  const count = unread.data ?? 0;
  const address = context.data?.selected_address;
  const city = context.data?.delivery_city?.name;
  const round =
    'relative flex size-[42px] items-center justify-center rounded-full border border-white/20 bg-white/10 text-on-hero hover:bg-white/20';
  return (
    <section className="sticky top-0 z-30 -mx-4 -mt-6 pb-[25px] lg:relative lg:z-0 lg:mx-0 lg:mt-0">
      <div className="relative overflow-hidden rounded-b-[28px] bg-gradient-to-br from-hero to-[color-mix(in_srgb,var(--wf-hero)_72%,var(--wf-primary))] px-4 pt-4 pb-10 text-on-hero lg:rounded-[28px] lg:px-7 lg:pt-6">
        <svg
          aria-hidden="true"
          viewBox="0 0 400 120"
          preserveAspectRatio="none"
          className="pointer-events-none absolute inset-0 size-full"
          fill="none"
          stroke="var(--wf-gold)"
        >
          <path d="M120 -6C176 52 312 8 408 56" strokeOpacity="0.28" vectorEffect="non-scaling-stroke" />
          <path d="M-8 78C120 26 248 98 408 28" strokeOpacity="0.16" vectorEffect="non-scaling-stroke" />
        </svg>
        <div className="relative flex items-center gap-3">
          <Link to="/account/addresses" className="flex min-w-0 flex-1 items-center gap-3 rounded-chip">
            <span className="flex size-10 shrink-0 items-center justify-center rounded-[13px] border border-white/20 bg-white/10 text-gold">
              <Icon name="pin" />
            </span>
            <span className="min-w-0">
              <h1 className="text-xs font-semibold text-gold">{t('homeDeliverTo')}</h1>
              <span className="flex items-center gap-1">
                <span className="truncate text-base leading-snug font-bold">
                  {address
                    ? [address.label || t('addressUntitled'), city].filter(Boolean).join(' · ')
                    : t('homeNoAddress')}
                </span>
                <Icon name="chevron" className="size-4 rotate-90 text-on-hero/75 rtl:-rotate-90" />
              </span>
              {!address && context.isSuccess ? (
                <span className="block truncate text-xs text-on-hero/80">{t('homeNoAddressBody')}</span>
              ) : null}
            </span>
          </Link>
          <div className="flex shrink-0 gap-2 lg:hidden">
            <Link to="/favorites" className={round} aria-label={t('favoritesTitle')}>
              <Icon name="heart" />
            </Link>
            <Link to="/notifications" className={round}>
              <Icon name="bell" />
              <span className="sr-only">{count ? t('notificationsUnreadCount', { count }) : t('notifications')}</span>
              {count ? (
                <span
                  aria-hidden="true"
                  className="absolute -end-1 -top-1 min-w-[18px] rounded-full bg-gold px-1 text-center text-[10.5px] leading-[18px] font-bold text-on-gold"
                >
                  {count > 99 ? '99+' : count}
                </span>
              ) : null}
            </Link>
          </div>
        </div>
      </div>
      <SearchBox />
    </section>
  );
}

function SearchBox() {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const [q, setQ] = useState('');
  function submit(e: FormEvent) {
    e.preventDefault();
    void navigate(`/search?q=${encodeURIComponent(q.trim())}`);
  }
  return (
    <form
      role="search"
      onSubmit={submit}
      className="absolute inset-x-4 bottom-0 flex h-[50px] items-center rounded-[18px] border-[0.8px] border-line bg-surface ps-4 text-ink shadow-[0_8px_22px_-8px_rgba(11,42,28,0.22)] focus-within:ring-2 focus-within:ring-gold lg:inset-x-7"
    >
      <Icon name="search" className="size-5 text-muted" />
      <input
        type="search"
        enterKeyHint="search"
        aria-label={t('searchTitle')}
        placeholder={t('searchHint')}
        value={q}
        maxLength={60}
        onChange={(e) => setQ(e.target.value)}
        className="h-full min-w-0 flex-1 bg-transparent px-3 text-sm outline-none placeholder:text-muted"
      />
      <span aria-hidden="true" className="h-[22px] w-px bg-line" />
      <Link
        to="/categories"
        aria-label={t('navCategories')}
        className="m-[7px] flex size-9 items-center justify-center rounded-[10px] text-accent hover:bg-chip"
      >
        <Icon name="tune" />
      </Link>
    </form>
  );
}

function Sliders() {
  const sliders = useSliders();
  const membership = usePlusMembership();
  const list = sliders.data ?? [];
  // As in the app: the PLUS card joins the carousel only for customers known to have no
  // membership (an unknown subscription hides it rather than promote PLUS to a member).
  const promotePlus = membership.isSuccess && membership.data === null;
  if (sliders.isPending || membership.isPending)
    return <Skeleton className="aspect-[2.15/1] max-h-[380px] rounded-[22px]" />;
  return <HomeSlider slides={list} extras={promotePlus ? [{ id: 'plus', node: <PlusBanner /> }] : []} />;
}

/** The app's PLUS card: the mark's own deep green, its image on the left, a gold rim and action. */
function PlusBanner() {
  const { t } = useTranslation();
  return (
    <Link
      to="/plus"
      draggable={false}
      className="relative flex size-full overflow-hidden rounded-[22px] border border-gold/45 bg-[#051a0e] text-white"
    >
      <span
        aria-hidden="true"
        className="absolute top-1/2 left-1/4 aspect-square h-[190%] -translate-1/2 rounded-full border border-gold/20 shadow-[0_0_0_34px_rgba(216,172,85,0.05)]"
      />
      <span dir="ltr" className="relative flex size-full items-center gap-2 p-3 sm:gap-6 sm:p-7">
        <img src={mark} alt="" draggable={false} className="h-[78%] w-auto max-w-[36%] shrink-0 object-contain" />
        <span dir="auto" className="flex min-w-0 flex-1 flex-col items-start rtl:text-right">
          <span dir="ltr" className="flex items-center gap-1 text-[11px] font-bold tracking-wide text-gold sm:text-sm">
            <Icon name="sparkle" className="size-3.5" filled />
            WAFFRLI PLUS
          </span>
          <h3 className="mt-0.5 line-clamp-2 text-[17px] leading-snug font-bold sm:text-2xl">{t('plusTitle')}</h3>
          <span className="line-clamp-2 text-xs text-white/75 sm:text-base">{t('plusBody')}</span>
          <span className="mt-2 inline-flex items-center gap-1 rounded-full bg-gold px-3 py-1 text-[13px] font-bold text-[#0a3d29] sm:mt-4 sm:px-5 sm:py-2 sm:text-base">
            {t('plusCta')}
            <Icon name="chevron" className="size-3.5" />
          </span>
        </span>
      </span>
    </Link>
  );
}

function Categories() {
  const { t } = useTranslation();
  const categories = useStoreCategories();
  if (categories.isError || (categories.data && !categories.data.length)) return null;
  return (
    <section>
      <SectionTitle title={t('navCategories')} action={{ to: '/categories', label: t('seeAll') }} />
      {categories.isPending ? (
        <Skeleton className="h-28 rounded-[26px]" />
      ) : (
        <CategoryWheel categories={categories.data} />
      )}
    </section>
  );
}

function SuggestedStores() {
  const { t } = useTranslation();
  const branches = useBranches({});
  const list = branches.data?.pages[0]?.branches ?? [];
  const errorMessage = useErrorMessage();
  if (branches.isError)
    return <ErrorState message={errorMessage(branches.error)} onRetry={() => void branches.refetch()} />;
  return (
    <>
      <section>
        <SectionTitle title={t('suggestedStores')} action={{ to: '/stores', label: t('seeAll') }} />
        {branches.isPending ? (
          <Skeleton className="h-24" />
        ) : list.length ? (
          <div className="scrollbar-none -mx-4 flex snap-x scroll-px-4 gap-3 overflow-x-auto px-4 pt-1 pb-3">
            {list.slice(0, 8).map((b) => (
              <HomeStoreTile key={b.id} branch={b} />
            ))}
          </div>
        ) : (
          <EmptyState title={t('storesEmptyTitle')} body={t('storesEmptyBody')} />
        )}
      </section>
    </>
  );
}

function FeaturedOffers() {
  const { t } = useTranslation();
  const offers = useOffers();
  const list = offers.data ?? [];
  if (!list.length) return null; // hidden when none or failed (as in the app)
  return (
    <section>
      <SectionTitle title={t('offersTitle')} action={{ to: '/offers', label: t('offersViewAll') }} />
      <div className="scrollbar-none -mx-4 flex gap-3 overflow-x-auto px-4 pb-1">
        {list.slice(0, 8).map((offer, i) => (
          <OfferCard key={offer.id} offer={offer} index={i} />
        ))}
      </div>
    </section>
  );
}

/** The offer's stub text: the real percent or fixed amount, else "special offer". Nothing is computed. */
function offerStub(offer: Offer, t: TFunction): string {
  const value = offer.discount_value;
  if (offer.discount_type === 'percent' && typeof value === 'string' && value)
    return `\u2066${percentNumber(value)}%\u2069 ${t('offerStubOff')}`;
  if (offer.discount_type === 'fixed' && typeof value === 'object') {
    const amount = priceText(value);
    if (amount) return `${amount} ${t('offerStubOff')}`;
  }
  return t('offerBadge');
}

/**
 * Featured offer as in the app (2026-12-06 redesign): a deep emerald coupon with the product photo on
 * the end side, a perforated gold edge, a champagne-gold discount stub, the product, the store and a
 * quiet "Order now" cue. No prices or savings are shown: the offers API has none.
 */
function OfferCard({ offer, index }: { offer: Offer; index: number }) {
  const { t } = useTranslation();
  return (
    <OfferLink
      offer={offer}
      className="relative flex min-h-32 overflow-hidden rounded-card bg-gradient-to-br from-[#0a3b29] to-[#05241a] text-white shadow-md transition-shadow hover:shadow-lg w-64 shrink-0 sm:w-72"
    >
      <div className="flex min-w-0 flex-1 flex-col p-3 pe-4">
        <span
          className="stub-sweep w-fit rounded-chip bg-gradient-to-br from-[#e6cf94] to-[#d8ac55] px-2 py-0.5 text-sm font-extrabold text-[#1f1405]"
          style={{ ['--sweep-delay' as string]: `${index * 0.9}s` }}
        >
          {offerStub(offer, t)}
        </span>
        <h3 className="mt-1.5 line-clamp-2 text-sm font-bold">
          {offer.product?.name ?? offer.name ?? offer.store?.name}
        </h3>
        <p className="truncate text-xs font-medium text-[#e6cf94]/90">{offer.store?.name}</p>
        <span className="mt-auto flex items-center gap-0.5 pt-1.5 text-xs font-bold text-gold">
          {t('homeSlideOpenStore')}
          <Icon name="chevron" className="size-3.5" />
        </span>
      </div>
      {/* Perforation: two notches and a dashed gold line between the information and the photo. */}
      <div aria-hidden className="relative w-0 border-s border-dashed border-gold/70">
        <span className="absolute -top-2 -start-2 size-4 rounded-full bg-bg" />
        <span className="absolute -bottom-2 -start-2 size-4 rounded-full bg-bg" />
      </div>
      <Img
        src={offer.product?.image_url}
        thumb={offer.product?.image_thumb_url}
        alt=""
        icon="tag"
        className="w-[38%] shrink-0 self-stretch"
      />
    </OfferLink>
  );
}

/**
 * Up to 6 available products from up to 3 stores (open ones first; with none open, the first
 * stores), photos first, interleaved so that one menu does not fill the section.
 */
function Discover() {
  const { t } = useTranslation();
  const branches = useBranches({});
  const offers = useOffers();
  const all = [
    ...new Map((branches.data?.pages[0]?.branches ?? []).map((b) => [b.store.id, b] as const).reverse()).values(),
  ].reverse();
  const ready = all.filter((b) => storeState(b) === 'open');
  const chosen = (ready.length ? ready : all).slice(0, 3);
  // As in the app: products a featured offer already shows are left out.
  const offered = new Set((offers.data ?? []).map((o) => o.product?.id).filter((id) => id != null));
  const results = useQueries({
    queries: chosen.map((b) => ({
      queryKey: ['catalog', 'branch-products', b.id, null, '', 20, 'discover'],
      queryFn: ({ signal }: { signal: AbortSignal }) =>
        http.get<{ products: ProductSummary[]; pagination: Pagination }>(`branches/${b.id}/products`, {
          signal,
          query: { page: 1, per_page: 20 },
        }),
    })),
  });
  const lists = results.map((r) => {
    const items = (r.data?.products ?? []).filter((p) => p.is_available && !offered.has(p.id));
    return [...items.filter((p) => p.image_url), ...items.filter((p) => !p.image_url)];
  });
  const picks = new Map<number, { product: ProductSummary; branch: BranchSummary }>();
  for (let i = 0; i < Math.max(0, ...lists.map((l) => l.length)); i++)
    lists.forEach((list, s) => {
      const product = list[i];
      const branch = chosen[s];
      if (product && branch && picks.size < 6 && !picks.has(product.id)) picks.set(product.id, { product, branch });
    });
  if (!picks.size) return null;
  return (
    <section>
      <SectionTitle title={t('homeProductsTitle')} />
      <ul className="grid grid-cols-2 gap-3 md:grid-cols-3">
        {[...picks.values()].map(({ product, branch }) => (
          <li key={product.id} className="flex">
            <DiscoverCard product={product} branch={branch} />
          </li>
        ))}
      </ul>
    </section>
  );
}

/** "Worth trying" card: inset photo, a thin gold rim with a spark, and a gold arrow beside the price. */
function DiscoverCard({ product, branch }: { product: ProductSummary; branch: BranchSummary }) {
  return (
    <Link
      to={`/stores/${branch.id}/products/${product.id}`}
      className="card group flex w-full flex-col rounded-[24px] border-gold/45 p-1.5 transition-shadow hover:shadow-lg"
    >
      <span className="relative block aspect-[1.2] overflow-hidden rounded-[18px]">
        <Img
          src={product.image_url}
          thumb={product.image_thumb_url}
          alt=""
          icon="tag"
          className="size-full transition-transform duration-[380ms] group-hover:scale-105"
        />
        <span className="absolute end-2 top-2 flex size-6 items-center justify-center rounded-full bg-gradient-to-br from-[#f0d898] to-[#d8ac55] text-[#1f1405]">
          <Icon name="sparkle" className="size-3.5" filled />
        </span>
        <PhotoOfferBadge offer={product.offer} className="absolute start-2 bottom-2" />
      </span>
      <span className="flex flex-1 flex-col px-1.5 pt-2 pb-1">
        <h3 className="truncate text-[15px] leading-snug font-bold">{product.name}</h3>
        <span className="truncate text-xs text-muted">{branch.store.name}</span>
        <span className="mt-auto flex items-center justify-between gap-1 pt-1.5">
          <PriceTag product={product} className="min-w-0 text-[15px]" />
          <span className="flex size-[26px] shrink-0 items-center justify-center rounded-full bg-gold text-on-gold">
            <Icon name="chevron" className="size-4" />
          </span>
        </span>
      </span>
    </Link>
  );
}

function ExploreCard() {
  const { t } = useTranslation();
  const pill =
    'flex min-h-11 flex-1 items-center justify-center rounded-full px-4 text-center text-sm font-bold sm:min-w-40';
  return (
    <section className="relative overflow-hidden rounded-[24px] bg-gradient-to-br from-[#0a6b47] to-[#053d2e] p-5 text-white shadow-[0_12px_28px_-12px_rgba(5,61,46,0.6)]">
      <span
        aria-hidden="true"
        className="absolute -end-14 -top-16 size-48 rounded-full bg-[radial-gradient(circle,rgba(216,172,85,0.35),transparent_70%)]"
      />
      <div className="relative flex flex-col gap-4 sm:flex-row sm:items-center">
        <div className="flex flex-1 items-center gap-3">
          <span className="flex size-[46px] shrink-0 items-center justify-center rounded-[14px] border border-white/20 bg-white/10 text-[#f0d9a0]">
            <Icon name="fork" className="size-6" />
          </span>
          <div className="min-w-0">
            <h2 className="text-lg leading-snug font-bold">{t('homeExploreTitle')}</h2>
            <p className="text-[13px] text-white/80">{t('homeExploreBody')}</p>
          </div>
        </div>
        <div className="flex gap-2">
          <Link to="/stores" className={`${pill} bg-[#d8ac55] text-[#0a3d29]`}>
            {t('homeExploreStores')}
          </Link>
          <Link to="/categories" className={`${pill} border border-white/25 bg-white/10`}>
            {t('homeExploreCategories')}
          </Link>
        </div>
      </div>
    </section>
  );
}
