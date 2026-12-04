import { useQueries } from '@tanstack/react-query';
import { useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { http } from '@/app/api';
import type { BranchSummary, Pagination, ProductSummary } from '@/shared/api/types';
import { percentNumber } from '@/shared/format/format';
import { Icon } from '@/shared/ui/Icon';
import { EmptyState, Img, ListSkeleton, SectionTitle, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState, Skeleton } from '@/shared/ui/states';
import { useCustomerContext, useMe } from '../account/api';
import { useBranches, useOffers, useSliders, useStoreCategories } from './api';
import { BranchCard, ProductCard, ProductGrid } from './components';

/** F14 Home: location, search, promotions, categories, suggested stores, offers, discover, more stores. */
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
  const list = sliders.data ?? [];
  if (!list.length) return null;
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
              aria-label={t('homeSlidePosition', { index: i + 1, count: list.length })}
              className="w-[85%] shrink-0 snap-start sm:w-[60%] lg:w-[45%]"
            >
              {target ? <Link to={target}>{body}</Link> : body}
            </div>
          );
        })}
      </div>
    </section>
  );
}

function Categories() {
  const { t } = useTranslation();
  const categories = useStoreCategories();
  if (categories.isError || (categories.data && !categories.data.length)) return null;
  return (
    <section>
      <SectionTitle title={t('shopByCategory')} action={{ to: '/categories', label: t('categoriesMore') }} />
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
      {list.length > 6 ? (
        <section>
          <SectionTitle title={t('homeMoreStoresTitle')} />
          <div className="grid gap-3 md:grid-cols-2">
            {list.slice(6, 12).map((b) => (
              <BranchCard key={b.id} branch={b} />
            ))}
          </div>
        </section>
      ) : null}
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
      <SectionTitle title={t('offersTitle')} action={{ to: '/offers', label: t('seeAll') }} />
      <div className="scrollbar-none -mx-4 flex gap-3 overflow-x-auto px-4 pb-1">
        {list.slice(0, 8).map((offer) => (
          <OfferCard key={offer.id} offer={offer} />
        ))}
      </div>
    </section>
  );
}

export function OfferCard({ offer, wide = false }: { offer: import('@/shared/api/types').Offer; wide?: boolean }) {
  const { t } = useTranslation();
  const label =
    offer.discount_type === 'percent' && typeof offer.discount_value === 'string'
      ? t('offerPercent', { percent: percentNumber(offer.discount_value) })
      : t('offerBadge');
  const target = offer.branch?.id
    ? offer.product
      ? `/stores/${offer.branch.id}/products/${offer.product.id}`
      : `/stores/${offer.branch.id}`
    : offer.store
      ? `/search?q=${encodeURIComponent(offer.store.name)}`
      : '/offers';
  return (
    <Link to={target} className={`card flex items-center gap-3 p-3 hover:shadow-md ${wide ? '' : 'w-72 shrink-0'}`}>
      <Img src={offer.product?.image_url} alt="" icon="tag" className="size-16 shrink-0 rounded-chip" />
      <div className="min-w-0 flex-1">
        <span className="inline-block rounded-chip bg-gold px-2 py-0.5 text-xs font-bold text-on-gold">{label}</span>
        <h3 className="mt-1 truncate font-bold">{offer.product?.name ?? offer.name}</h3>
        <p className="truncate text-sm text-muted">{offer.store?.name}</p>
      </div>
    </Link>
  );
}

/** Up to 6 available products with photos from up to 3 open stores (handoff 02 F14). */
function Discover() {
  const { t } = useTranslation();
  const branches = useBranches({});
  const open = (branches.data?.pages[0]?.branches ?? []).filter((b) => b.is_open_now).slice(0, 3);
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
      if (product.is_available && product.image_url) picks.push({ product, branch });
    }
  });
  if (!picks.length) return null;
  return (
    <section>
      <SectionTitle title={t('homeDiscoverTitle')} />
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
