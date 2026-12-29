import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import type { Favorite, ProductSummary, StorePackage } from '@/shared/api/types';
import { ltr, money, percentNumber } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Icon } from '@/shared/ui/Icon';
import { EmptyState, Img, ListSkeleton, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState, Spinner } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { NotFoundPage } from '@/pages/NotFoundPage';
import { cartUnits, useCartMutations, useCarts } from '../cart/api';
import { useBranch, useBranchPackages, useBranchProducts, useProductCategories } from './api';
import { nestSections, rootOf, type SectionNode } from './categories';
import { FavoriteButton, PackageContentsList, PriceTag, priceText } from './components';

/**
 * F20, as the app's store screen: the store photo with an emerald scrim and a glass back key, an
 * info panel overlapping it (name, branch and categories, address, one quiet line of facts), the
 * menu chips (All = the whole menu grouped under its sections; a chip = only that section),
 * product rows with the quick-add control, and the "view cart" bar while this branch has a cart.
 */
export function StorePage() {
  const { t } = useTranslation();
  const raw = useParams().branchId;
  const branchId = raw && /^\d+$/.test(raw) ? Number(raw) : 0;
  const navigate = useNavigate();
  const branch = useBranch(branchId);
  const [categoryId, setCategoryId] = useState<number | null>(null);
  const products = useBranchProducts(branchId, { categoryId, perPage: 50 });
  const categoryTree = useProductCategories();
  const errorMessage = useErrorMessage();
  // All mode shows the whole menu: keep reading pages until it is complete.
  const { hasNextPage, isFetchingNextPage, fetchNextPage } = products;
  useEffect(() => {
    if (categoryId === null && hasNextPage && !isFetchingNextPage) void fetchNextPage();
  }, [categoryId, hasNextPage, isFetchingNextPage, fetchNextPage]);
  if (!branchId) return <NotFoundPage />;
  if (branch.isPending) return <ListSkeleton rows={4} className="h-32" />;
  if (branch.isError) return <ErrorState message={errorMessage(branch.error)} onRetry={() => void branch.refetch()} />;
  const b = branch.data;
  const list = products.data?.pages.flatMap((p) => p.products) ?? [];
  const sections = nestSections(b.product_categories ?? [], categoryTree.data);
  const activeRoot = rootOf(sections, categoryId);
  const cats = (b.store.categories ?? []).map((c) => c.name).join(' · ');
  const plus = percentNumber(b.store.plus_discount_percent);
  const chip = (selected: boolean) =>
    `shrink-0 rounded-[17px] border px-4 py-1.5 text-sm font-semibold transition-colors ${selected ? 'border-primary bg-primary text-on-primary' : 'border-line bg-surface text-ink'}`;

  return (
    <div className="pb-24">
      <div className="relative -mx-4 -mt-6 h-56 overflow-hidden sm:mx-0 sm:mt-0 sm:rounded-[22px]">
        <Img src={b.store.logo_url} alt="" icon="store" className="absolute inset-0 size-full" />
        <span className="absolute inset-0 bg-gradient-to-b from-[#053d2e]/55 via-[#053d2e]/20 to-[#053d2e]/70" />
        <button
          type="button"
          aria-label={t('back')}
          onClick={() => void navigate(-1)}
          className="absolute top-3 start-3 flex size-10 items-center justify-center rounded-full border border-white/30 bg-white/15 text-white backdrop-blur"
        >
          <Icon name="back" />
        </button>
      </div>
      <section className="card relative -mt-12 mx-1 rounded-[20px] p-4 sm:mx-6">
        <h1 className="text-xl leading-tight font-bold">{b.store.name}</h1>
        <p className="mt-0.5 text-sm text-muted">{[b.name, cats].filter(Boolean).join(' · ')}</p>
        {b.address ? (
          <p className="mt-0.5 flex items-center gap-1 text-[13px] text-muted">
            <Icon name="pin" className="size-4" />
            <span className="truncate">{b.address}</span>
          </p>
        ) : null}
        <div className="my-3 border-t-[0.8px] border-line" />
        <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-[13px] font-semibold">
          <span className={`flex items-center gap-1.5 ${b.is_open_now ? 'text-accent' : 'text-muted'}`}>
            <span className={`size-[7px] rounded-full ${b.is_open_now ? 'bg-accent' : 'bg-muted'}`} />
            {b.is_open_now ? t('openNow') : t('closedNow')}
          </span>
          {plus && plus !== '0' ? (
            <span className="flex items-center gap-1 text-[#9a7424] dark:text-gold">
              <Icon name="crown" className="size-4" />
              {t('plusStoreDiscountLine', { percent: `⁦${plus}%⁩` })}
            </span>
          ) : null}
          {b.fulfillment?.pickup ? (
            <span className="flex items-center gap-1 text-accent">
              <Icon name="store" className="size-4" />
              {b.fulfillment.delivery ? t('pickupOffered') : t('pickupOnly')}
            </span>
          ) : null}
          {b.min_order ? (
            <span className="flex items-center gap-1 text-muted">
              <Icon name="bag" className="size-4" />
              {t('minOrder')} {priceText(b.min_order)}
            </span>
          ) : null}
          {b.phone ? (
            <a href={`tel:${b.phone}`} className="flex items-center gap-1 text-muted">
              <Icon name="phone" className="size-4" />
              {ltr(b.phone)}
            </a>
          ) : null}
        </div>
      </section>

      {sections.length ? (
        <div className="sticky top-0 z-20 -mx-4 mt-4 bg-bg/95 px-4 py-2 backdrop-blur">
          <div role="group" aria-label={t('menuSections')} className="scrollbar-none flex gap-2 overflow-x-auto pb-1">
            <button
              type="button"
              aria-pressed={categoryId === null}
              className={chip(categoryId === null)}
              onClick={() => setCategoryId(null)}
            >
              {t('allFilter')}
            </button>
            {sections.map((c) => (
              <button
                key={c.id}
                type="button"
                aria-pressed={activeRoot?.id === c.id}
                className={chip(activeRoot?.id === c.id)}
                onClick={() => setCategoryId(c.id)}
              >
                {c.name}
              </button>
            ))}
          </div>
          {activeRoot?.children.length ? (
            <div
              role="group"
              aria-label={`${t('menuSubsections')}: ${activeRoot.name}`}
              className="scrollbar-none mt-1 flex gap-2 overflow-x-auto pb-1"
            >
              <button
                type="button"
                aria-pressed={categoryId === activeRoot.id}
                className={chip(categoryId === activeRoot.id)}
                onClick={() => setCategoryId(activeRoot.id)}
              >
                {t('allFilter')}
              </button>
              {activeRoot.children.map((c) => (
                <button
                  key={c.id}
                  type="button"
                  aria-pressed={categoryId === c.id}
                  className={chip(categoryId === c.id)}
                  onClick={() => setCategoryId(c.id)}
                >
                  {c.name}
                </button>
              ))}
            </div>
          ) : null}
        </div>
      ) : null}

      <StorePackages branchId={b.id} />

      <div className="mt-3">
        {products.isPending ? (
          <ListSkeleton rows={4} className="h-28" />
        ) : products.isError ? (
          <ErrorState message={errorMessage(products.error)} onRetry={() => void products.refetch()} />
        ) : list.length === 0 ? (
          <EmptyState title={t('productsEmptyTitle')} body={t('productsEmptyBody')} />
        ) : categoryId === null && sections.length ? (
          groupBySection(list, sections).map((group) => (
            <section key={group.id} className="mb-5">
              <MenuTitle title={group.name ?? t('menuOtherItems')} />
              <ProductRows products={group.products} branchId={b.id} />
            </section>
          ))
        ) : (
          <section>
            <MenuTitle title={activeRoot?.name ?? t('productsTitle')} />
            <ProductRows products={list} branchId={b.id} />
            {products.hasNextPage ? (
              <div className="mt-4 flex justify-center">
                <button
                  type="button"
                  className="btn-secondary"
                  disabled={products.isFetchingNextPage}
                  onClick={() => void products.fetchNextPage()}
                >
                  {products.isFetchingNextPage ? <Spinner className="size-4" /> : null}
                  {t('loadMore')}
                </button>
              </div>
            ) : null}
          </section>
        )}
        {categoryId === null && products.isFetchingNextPage ? (
          <div className="flex justify-center py-3">
            <Spinner className="size-5" />
          </div>
        ) : null}
      </div>
      <StoreCartBar branchId={b.id} />
    </div>
  );
}

function groupBySection(list: ProductSummary[], sections: SectionNode[]) {
  const groups = sections.map((s) => ({
    id: String(s.id),
    name: s.name as string | null,
    products: [] as ProductSummary[],
  }));
  const other = { id: 'other', name: null as string | null, products: [] as ProductSummary[] };
  for (const p of list) {
    const ids = (p.categories ?? []).map((c) => c.id);
    const index = sections.findIndex((s) => ids.includes(s.id) || s.children.some((c) => ids.includes(c.id)));
    (index >= 0 ? groups[index] : other)?.products.push(p);
  }
  return [...groups, other].filter((g) => g.products.length);
}

/** Section header with the gold underline (app MenuSectionTitle). */
function MenuTitle({ title }: { title: string }) {
  return <h2 className="mb-3 inline-block border-b-2 border-gold pb-0.5 text-[17px] font-bold">{title}</h2>;
}

function ProductRows({ products, branchId }: { products: ProductSummary[]; branchId: number }) {
  return (
    <ul className="grid gap-3 md:grid-cols-2">
      {products.map((p) => (
        <li key={p.id}>
          <MenuProductRow product={p} branchId={branchId} />
        </li>
      ))}
    </ul>
  );
}

/** Product row (app ProductCard): photo with the heart at the start, name, categories, price, add. */
export function MenuProductRow({
  product: p,
  branchId,
  subtitle,
}: {
  product: ProductSummary;
  branchId: number;
  subtitle?: string;
}) {
  const { t } = useTranslation();
  const line =
    subtitle ??
    (p.categories ?? [])
      .map((c) => c.name)
      .slice(0, 2)
      .join(' · ');
  const favorite: Favorite = {
    id: p.id,
    name: p.name,
    image_url: p.image_url,
    store: p.branch?.store ? { id: p.branch.store.id, name: p.branch.store.name } : null,
  };
  const href = `/stores/${branchId}/products/${p.id}`;
  return (
    <article className={`card relative flex gap-3 rounded-card p-2.5 ${p.is_available ? '' : 'opacity-60'}`}>
      <div className="relative size-[92px] shrink-0 overflow-hidden rounded-[12px]">
        <Link to={href} tabIndex={-1} aria-hidden="true">
          <Img src={p.image_url} alt="" icon="tag" className="size-full" />
        </Link>
        <FavoriteButton product={favorite} className="absolute top-1.5 start-1.5 min-h-8 min-w-8 p-1" />
      </div>
      <div className="flex min-w-0 flex-1 flex-col">
        <h3 className="truncate text-[15px] leading-snug font-bold">
          <Link to={href} className="hover:text-primary">
            {p.name}
          </Link>
        </h3>
        {line ? <p className="truncate text-[13px] text-muted">{line}</p> : null}
        <div className="mt-auto flex items-center justify-between gap-2 pt-1">
          {p.is_available ? (
            <PriceTag product={p} />
          ) : (
            <span className="text-[13px] text-muted">{t('unavailable')}</span>
          )}
          {p.is_available ? <QuickAdd product={p} branchId={branchId} href={href} /> : null}
        </div>
      </div>
    </article>
  );
}

/**
 * The app's quick add: a product with required options (or an unknown need) opens the product;
 * otherwise + adds one plain unit and turns into − n + (the plain line of this branch's cart).
 */
function QuickAdd({ product, branchId, href }: { product: ProductSummary; branchId: number; href: string }) {
  const { t } = useTranslation();
  const carts = useCarts();
  const { add, setQuantity, removeItem } = useCartMutations();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  if (product.requires_options !== false) {
    return (
      <Link to={href} className="flex h-8 items-center rounded-[10px] bg-chip px-3 text-[13px] font-bold text-accent">
        {t('addPlus')}
      </Link>
    );
  }
  const cart = carts.data?.find((c) => c.branch.id === branchId);
  const line = cart?.items.find((i) => i.product_id === product.id && i.options.length === 0 && !i.notes);
  const busy = add.isPending || setQuantity.isPending || removeItem.isPending;
  const fail = (e: unknown) => toast.show(errorMessage(e), 'error');
  if (!line) {
    return (
      <button
        type="button"
        disabled={busy}
        aria-label={`${t('addToCart')}: ${product.name}`}
        className="flex size-9 items-center justify-center rounded-full text-accent hover:bg-chip disabled:opacity-50"
        onClick={() => add.mutate({ branch_id: branchId, product_id: product.id, quantity: 1 }, { onError: fail })}
      >
        {busy ? <Spinner className="size-4" /> : <Icon name="plus" className="size-6" />}
      </button>
    );
  }
  return (
    <div
      role="group"
      aria-label={`${t('quantity')}: ${product.name}`}
      className="flex items-center gap-1 rounded-full bg-chip/60 px-1"
    >
      <button
        type="button"
        disabled={busy}
        aria-label={line.quantity === 1 ? t('cartRemove') : t('cartDecrease')}
        className="flex size-8 items-center justify-center rounded-full text-muted"
        onClick={() =>
          line.quantity === 1
            ? removeItem.mutate(line.id, { onError: fail })
            : setQuantity.mutate({ itemId: line.id, quantity: line.quantity - 1 }, { onError: fail })
        }
      >
        <Icon name={line.quantity === 1 ? 'trash' : 'minus'} className="size-[18px]" />
      </button>
      <output dir="ltr" aria-live="polite" className="min-w-5 text-center text-sm font-bold">
        {line.quantity}
      </output>
      <button
        type="button"
        disabled={busy || line.quantity >= 99}
        aria-label={t('cartIncrease')}
        className="flex size-8 items-center justify-center rounded-full text-accent"
        onClick={() => setQuantity.mutate({ itemId: line.id, quantity: line.quantity + 1 }, { onError: fail })}
      >
        <Icon name="plus" className="size-[18px]" />
      </button>
    </div>
  );
}

/** The store page footer while this branch's cart has items: count, "View cart", total, arrow. */
function StoreCartBar({ branchId }: { branchId: number }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const carts = useCarts();
  const cart = carts.data?.find((c) => c.branch.id === branchId);
  const count = cart ? cartUnits(cart) : 0;
  if (!cart || !count) return null;
  return (
    <Link
      to="/cart"
      className="fixed inset-x-4 bottom-[calc(5.5rem+env(safe-area-inset-bottom))] z-30 mx-auto flex max-w-xl items-center gap-3 rounded-[18px] bg-hero px-4 py-3 text-on-hero shadow-[0_12px_24px_-10px_rgba(5,61,46,0.6)] lg:bottom-6"
    >
      <span className="rounded-[10px] bg-gold px-2 py-0.5 text-sm font-bold text-on-gold">
        {t('menuItemCount', { count })}
      </span>
      <span className="flex-1 font-bold">{t('viewCart')}</span>
      {cart.preview ? (
        <span className="font-bold">{money(cart.preview.total, cart.preview.currency, lang)}</span>
      ) : null}
      <Icon name="chevron" className="size-5" />
    </Link>
  );
}

/** 2026-12-23: the branch's packages (bundles) above the menu; hidden when there are none. */
function StorePackages({ branchId }: { branchId: number }) {
  const { t } = useTranslation();
  const packages = useBranchPackages(branchId);
  const list = packages.data ?? [];
  if (!list.length) return null;
  return (
    <section className="mt-4" aria-labelledby="store-packages-title">
      <h2 id="store-packages-title" className="mb-3 inline-block border-b-2 border-gold pb-0.5 text-[17px] font-bold">
        {t('packagesTitle')}
      </h2>
      <ul className="grid gap-3 md:grid-cols-2">
        {list.map((p) => (
          <li key={p.id}>
            <PackageRow pkg={p} branchId={branchId} />
          </li>
        ))}
      </ul>
    </section>
  );
}

function PackageRow({ pkg, branchId }: { pkg: StorePackage; branchId: number }) {
  const { t } = useTranslation();
  const { addPackage } = useCartMutations();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  return (
    <article className={`card flex gap-3 rounded-card p-2.5 ${pkg.is_available ? '' : 'opacity-60'}`}>
      <Img src={pkg.image_url} alt="" icon="bag" className="size-[92px] shrink-0 rounded-[12px]" />
      <div className="flex min-w-0 flex-1 flex-col">
        <p className="text-[12px] font-bold text-accent">{t('packageBadge')}</p>
        <h3 className="text-[15px] leading-snug font-bold break-words">{pkg.name}</h3>
        <PackageContentsList contents={pkg.contents} />
        <div className="mt-auto flex items-center justify-between gap-2 pt-1">
          {pkg.is_available ? (
            <span className="font-bold text-primary">{priceText(pkg.price)}</span>
          ) : (
            <span className="text-[13px] text-muted">{t('packageUnavailable')}</span>
          )}
          {pkg.is_available ? (
            <button
              type="button"
              disabled={addPackage.isPending}
              aria-label={`${t('addToCart')}: ${pkg.name}`}
              className="flex size-9 items-center justify-center rounded-full text-accent hover:bg-chip disabled:opacity-50"
              onClick={() =>
                addPackage.mutate(
                  { branch_id: branchId, package_id: pkg.id, quantity: 1 },
                  {
                    onSuccess: () => toast.show(t('packageAdded')),
                    onError: (e) => toast.show(errorMessage(e), 'error'),
                  },
                )
              }
            >
              {addPackage.isPending ? <Spinner className="size-4" /> : <Icon name="plus" className="size-6" />}
            </button>
          ) : null}
        </div>
      </div>
    </article>
  );
}
