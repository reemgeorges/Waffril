import type { TFunction } from 'i18next';
import { useQueries } from '@tanstack/react-query';
import { useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { http } from '@/app/api';
import type { BranchSummary, Offer, Pagination, ProductSummary } from '@/shared/api/types';
import { percentNumber } from '@/shared/format/format';
import { Icon } from '@/shared/ui/Icon';
import { EmptyState, Img, ListSkeleton, SectionTitle, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState, Skeleton } from '@/shared/ui/states';
import { useCustomerContext, useMe } from '../account/api';
import { usePlusMembership } from '../plus/api';
import { useBranches, useOffers, useSliders, useStoreCategories } from './api';
import { BranchCard, priceText, ProductCard, ProductGrid } from './components';

/** F14 Home, in the app's order: location and search, promotions (+ PLUS), categories, suggested stores, offers, products, explore. */
export function HomePage() {
  const { t } = useTranslation();
  const context = useCustomerContext();
  const me = useMe();
  const errorMessage = useErrorMessage();

  if (context.isPending) return <ListSkeleton rows={5} className="h-28" />;
  if (context.isError)
    return <ErrorState message={errorMessage(context.error)} onRetry={() => void context.refetch()} />;

  const hasAddress = Boolean(context.data.selected_address);
  return (
    <div className="flex flex-col gap-8">
      <section className="rounded-dialog bg-hero p-5 text-on-hero sm:p-7">
        <h1 className="text-sm font-normal text-on-hero/80">
          {me.data?.first_name ? t('accountGreeting', { name: me.data.first_name }) : t('homeDeliverTo')}
        </h1>
        <LocationLine />
        <SearchBox />
      </section>

      {hasAddress ? (
        <>
          <Sliders />
          <Categories />
          <SuggestedStores />
          <FeaturedOffers />
          <Discover />
          <ExploreCard />
        </>
      ) : (
        <EmptyState
          title={t('noAddressTitle')}
          body={t('noAddressBody')}
          action={
            <Link to="/account/addresses" className="btn-primary">
              {t('addressAdd')}
            </Link>
          }
        />
      )}
    </div>
  );
}

function LocationLine() {
  const { t } = useTranslation();
  const context = useCustomerContext();
  const address = context.data?.selected_address;
  return (
    <Link to="/account/addresses" className="mt-1 flex max-w-full items-center gap-2 rounded-chip font-bold">
      <Icon name="pin" className="size-5 text-gold" />
      <span className="truncate text-lg">
        {address
          ? `${address.label || t('addressUntitled')}${context.data?.delivery_city ? ` · ${context.data.delivery_city.name}` : ''}`
          : t('homeNoAddress')}
      </span>
      <Icon name="chevron" className="size-4 text-on-hero/70" />
    </Link>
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
      className="mt-4 flex items-center gap-2 rounded-button bg-surface p-1.5 text-ink"
    >
      <Icon name="search" className="ms-2 size-5 text-muted" />
      <input
        type="search"
        aria-label={t('searchTitle')}
        placeholder={t('searchHint')}
        value={q}
        onChange={(e) => setQ(e.target.value)}
        className="min-h-11 min-w-0 flex-1 bg-transparent px-1 outline-none"
      />
      <button type="submit" className="btn-primary btn-sm">
        {t('searchTitle')}
      </button>
    </form>
  );
}

function Sliders() {
  const { t } = useTranslation();
  const sliders = useSliders();
  const membership = usePlusMembership();
  const list = sliders.data ?? [];
  // As in the app: the PLUS card joins the carousel only for customers known to have no
  // membership (an unknown subscription hides it rather than promote PLUS to a member).
  const promotePlus = membership.isSuccess && membership.data === null;
  const count = list.length + (promotePlus ? 1 : 0);
  if (!count) return null;
  return (
    <section aria-roledescription="carousel" aria-label={t('homeSlidesLabel')}>
      <div className="scrollbar-none -mx-4 flex snap-x snap-mandatory gap-3 overflow-x-auto px-4 pb-1">
        {list.map((slide, i) => {
          const target = slide.action === 'store' && slide.store?.branch_id ? `/stores/${slide.store.branch_id}` : null;
          const body = (
            <div className="relative h-44 overflow-hidden rounded-card sm:h-56">
              <Img src={slide.image_url} alt="" icon="tag" className="absolute inset-0 size-full" />
              <div className="absolute inset-0 bg-gradient-to-t from-black/70 via-black/20 to-transparent" />
              <div className="absolute inset-x-0 bottom-0 p-4 text-white">
                {slide.title ? <h3 className="text-lg font-bold">{slide.title}</h3> : null}
                {slide.subtitle ? <p className="text-sm text-white/85">{slide.subtitle}</p> : null}
                {target ? (
                  <span className="btn-primary btn-sm mt-2 bg-gold text-on-gold">{t('homeSlideOpenStore')}</span>
                ) : null}
              </div>
            </div>
          );
          return (
            <div
              key={slide.id}
              role="group"
              aria-roledescription="slide"
              aria-label={t('homeSlidePosition', { index: i + 1, count })}
              className="w-[85%] shrink-0 snap-start sm:w-[60%] lg:w-[45%]"
            >
              {target ? <Link to={target}>{body}</Link> : body}
            </div>
          );
        })}
        {promotePlus ? (
          <div
            role="group"
            aria-roledescription="slide"
            aria-label={t('homeSlidePosition', { index: count, count })}
            className="w-[85%] shrink-0 snap-start sm:w-[60%] lg:w-[45%]"
          >
            <PlusBanner />
          </div>
        ) : null}
      </div>
    </section>
  );
}

/** The app's PLUS carousel card: deep emerald surface, gold rim and label, the promise and a gold action. */
function PlusBanner() {
  const { t } = useTranslation();
  return (
    <Link
      to="/plus"
      className="relative flex h-44 flex-col justify-between overflow-hidden rounded-card border border-gold/60 bg-[#051a0e] p-5 text-white sm:h-56"
    >
      <div>
        <p dir="ltr" className="flex items-center gap-1.5 text-xs font-bold tracking-wide text-gold">
          <Icon name="crown" className="size-3.5" />
          WAFFRLI PLUS
        </p>
        <h3 className="mt-1 text-lg font-bold sm:text-xl">{t('plusTitle')}</h3>
        <p className="text-sm text-white/75">{t('plusBody')}</p>
      </div>
      <span className="btn-sm inline-flex w-fit items-center gap-1 rounded-chip bg-gold px-3 font-bold text-on-gold">
        {t('plusCta')}
        <Icon name="chevron" className="size-4" />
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
        <Skeleton className="h-28" />
      ) : (
        <ul className="scrollbar-none -mx-4 flex gap-3 overflow-x-auto px-4 pb-1">
          {categories.data.map((c) => (
            <li key={c.id} className="shrink-0">
              <Link to={`/stores?category=${c.id}`} className="flex w-24 flex-col items-center gap-2 text-center">
                <Img src={c.image_url} alt="" icon="grid" className="size-20 rounded-full border border-line" />
                <span className="line-clamp-2 text-sm font-semibold">{c.name}</span>
              </Link>
            </li>
          ))}
        </ul>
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
          <div className="scrollbar-none -mx-4 flex gap-3 overflow-x-auto px-4 pb-1">
            {list.slice(0, 6).map((b) => (
              <BranchCard key={b.id} branch={b} compact />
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
        {list.slice(0, 8).map((offer) => (
          <OfferCard key={offer.id} offer={offer} />
        ))}
      </div>
    </section>
  );
}

/** The offer's stub text: the real percent or fixed amount, else "special offer". Nothing is computed. */
function offerStub(offer: Offer, t: TFunction): string {
  if (offer.discount_type === 'percent' && typeof offer.discount_value === 'string' && offer.discount_value) {
    return `${ltrPercent(offer.discount_value)} ${t('offerStubOff')}`;
  }
  if (offer.discount_type === 'fixed' && typeof offer.discount_value === 'object') {
    const amount = priceText(offer.discount_value);
    if (amount) return `${amount} ${t('offerStubOff')}`;
  }
  return t('offerBadge');
}

function ltrPercent(value: string): string {
  return `\u2066${percentNumber(value)}%\u2069`;
}

/**
 * Featured offer as in the app (2026-12-06 redesign): a deep emerald coupon with the product photo on
 * the end side, a perforated gold edge, a champagne-gold discount stub, the product, the store and a
 * quiet "Order now" cue. No prices or savings are shown: the offers API has none.
 */
export function OfferCard({ offer, wide = false }: { offer: Offer; wide?: boolean }) {
  const { t } = useTranslation();
  const target = offer.branch?.id
    ? offer.product
      ? `/stores/${offer.branch.id}/products/${offer.product.id}`
      : `/stores/${offer.branch.id}`
    : offer.store
      ? `/search?q=${encodeURIComponent(offer.store.name)}`
      : '/offers';
  return (
    <Link
      to={target}
      className={`relative flex min-h-32 overflow-hidden rounded-card bg-gradient-to-br from-[#0a3b29] to-[#05241a] text-white shadow-md transition-shadow hover:shadow-lg ${wide ? '' : 'w-64 shrink-0 sm:w-72'}`}
    >
      <div className="flex min-w-0 flex-1 flex-col p-3 pe-4">
        <span className="w-fit rounded-chip bg-gradient-to-br from-[#e6cf94] to-[#d8ac55] px-2 py-0.5 text-sm font-extrabold text-[#1f1405]">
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
      <Img src={offer.product?.image_url} alt="" icon="tag" className="w-[38%] shrink-0 self-stretch" />
    </Link>
  );
}

/** Up to 6 available products with photos from up to 3 open stores (handoff 02 F14). */
function Discover() {
  const { t } = useTranslation();
  const branches = useBranches({});
  const offers = useOffers();
  const open = (branches.data?.pages[0]?.branches ?? []).filter((b) => b.is_open_now).slice(0, 3);
  // As in the app: products a featured offer already shows are left out.
  const offered = new Set((offers.data ?? []).map((o) => o.product?.id).filter((id) => id != null));
  const results = useQueries({
    queries: open.map((b) => ({
      queryKey: ['catalog', 'branch-products', b.id, null, '', 6, 'discover'],
      queryFn: ({ signal }: { signal: AbortSignal }) =>
        http.get<{ products: ProductSummary[]; pagination: Pagination }>(`branches/${b.id}/products`, {
          signal,
          query: { page: 1, per_page: 6 },
        }),
    })),
  });
  const picks: { product: ProductSummary; branch: BranchSummary }[] = [];
  results.forEach((r, i) => {
    const branch = open[i];
    if (!branch) return;
    for (const product of r.data?.products ?? []) {
      if (product.is_available && product.image_url && !offered.has(product.id)) picks.push({ product, branch });
    }
  });
  if (!picks.length) return null;
  return (
    <section>
      <SectionTitle title={t('homeProductsTitle')} />
      <ProductGrid>
        {picks.slice(0, 6).map(({ product, branch }) => (
          <ProductCard
            key={`${branch.id}-${product.id}`}
            product={product}
            branchId={branch.id}
            storeName={branch.store.name}
          />
        ))}
      </ProductGrid>
    </section>
  );
}

function ExploreCard() {
  const { t } = useTranslation();
  return (
    <section className="card flex flex-col items-start gap-3 p-6 sm:flex-row sm:items-center">
      <div className="flex-1">
        <h2 className="text-lg font-bold">{t('homeExploreTitle')}</h2>
        <p className="text-muted">{t('homeExploreBody')}</p>
      </div>
      <div className="flex flex-wrap gap-2">
        <Link to="/categories" className="btn-secondary">
          {t('homeExploreCategories')}
        </Link>
        <Link to="/stores" className="btn-primary">
          {t('homeExploreStores')}
        </Link>
      </div>
    </section>
  );
}
