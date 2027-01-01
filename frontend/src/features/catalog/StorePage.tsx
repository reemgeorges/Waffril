import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import type { Favorite, ProductSummary, StorePackage } from '@/shared/api/types';
import { ltr, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Icon } from '@/shared/ui/Icon';
import { EmptyState, Img, ListSkeleton, LoadMore, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState, Spinner } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { NotFoundPage } from '@/pages/NotFoundPage';
import { cartUnits, useCartMutations, useCarts } from '../cart/api';
import { useBranch, useBranchPackages, useBranchProducts, useProductCategories } from './api';
import { nestSections, rootOf, type SectionNode } from './categories';
import {
  FavoriteButton,
  PhotoOfferBadge,
  PickupBadge,
  PlusBadge,
  PriceTag,
  priceText,
  storeState,
  useStoreStateText,
} from './components';
import { PackageGrid, PackageRow } from './packages';

/** The packages' own tab, first after "All". */
const OFFERS = 'offers';
const NO_PACKAGES: StorePackage[] = [];

/**
 * F20, as the app's store screen: the store photo with an emerald scrim and a glass back key, an
 * info panel overlapping it (name, branch and categories, address, one quiet line of facts), the
 * menu tabs (All = packages, then the whole menu grouped under its sections, marking the one in
 * view; a tab = only that section),
 * product rows with the quick-add control, and the "view cart" bar while this branch has a cart.
 */
export function StorePage() {
  const { t } = useTranslation();
  const raw = useParams().branchId;
  const branchId = raw && /^\d+$/.test(raw) ? Number(raw) : 0;
  const navigate = useNavigate();
  const branch = useBranch(branchId);
  const [section, setSection] = useState<number | typeof OFFERS | null>(null);
  const categoryId = section === OFFERS ? null : section;
  const bar = useRef<HTMLDivElement>(null);
  const packagesQuery = useBranchPackages(branchId);
  const packages = packagesQuery.data ?? NO_PACKAGES;
  const products = useBranchProducts(branchId, { categoryId, perPage: 50 });
  const categoryTree = useProductCategories();
  const errorMessage = useErrorMessage();
  const stateText = useStoreStateText();
  // All mode shows the whole menu: keep reading pages until it is complete.
  const { hasNextPage, isFetchingNextPage, fetchNextPage } = products;
  useEffect(() => {
    if (categoryId === null && hasNextPage && !isFetchingNextPage) void fetchNextPage();
  }, [categoryId, hasNextPage, isFetchingNextPage, fetchNextPage]);
  const inView = useSectionInView(section === null, `${products.dataUpdatedAt}|${packages.length}`);
  // The packages may be gone after a refresh: back to the whole menu.
  useEffect(() => {
    if (section === OFFERS && packagesQuery.isSuccess && !packages.length) setSection(null);
  }, [section, packages.length, packagesQuery.isSuccess]);
  function choose(next: number | typeof OFFERS | null) {
    setSection(next);
    // From deep in the menu, start the chosen section at its top.
    const el = bar.current;
    if (el && el.getBoundingClientRect().top <= 1) el.scrollIntoView?.({ block: 'start' });
  }
  if (!branchId) return <NotFoundPage />;
  if (branch.isPending) return <ListSkeleton rows={4} className="h-32" />;
  if (branch.isError) return <ErrorState message={errorMessage(branch.error)} onRetry={() => void branch.refetch()} />;
  const b = branch.data;
  const list = products.data?.pages.flatMap((p) => p.products) ?? [];
  const sections = nestSections(b.product_categories ?? [], categoryTree.data);
  const activeRoot = rootOf(sections, categoryId);
  const open = storeState(b) === 'open';
  const cats = (b.store.categories ?? []).map((c) => c.name).join(' · ');

  return (
    <div className="pb-24">
      <div className="relative -mx-4 -mt-6 h-56 overflow-hidden sm:mx-0 sm:mt-0 sm:rounded-[22px]">
        <Img
          src={b.store.image_url}
          fallback={b.store.logo_url}
          alt=""
          icon="store"
          className="absolute inset-0 size-full"
        />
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
        <div className="flex items-center gap-3">
          {b.store.image_url && b.store.logo_url ? (
            <Img
              src={b.store.logo_url}
              thumb={b.store.logo_thumb_url}
              alt=""
              icon="store"
              className="size-14 shrink-0 rounded-[14px] border border-line bg-surface"
            />
          ) : null}
          <div className="min-w-0 flex-1">
            <h1 className="text-xl leading-tight font-bold">{b.store.name}</h1>
            <p className="mt-0.5 text-sm text-muted">{[b.name, cats].filter(Boolean).join(' · ')}</p>
          </div>
        </div>
        {b.address ? (
          <p className="mt-0.5 flex items-center gap-1 text-[13px] text-muted">
            <Icon name="pin" className="size-4" />
            <span className="truncate">{b.address}</span>
          </p>
        ) : null}
        <div className="my-3 border-t-[0.8px] border-line" />
        <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-[13px] font-semibold">
          <span className={`flex items-center gap-1.5 font-bold ${open ? 'text-accent' : 'text-muted'}`}>
            <span className={`size-[7px] rounded-full ${open ? 'bg-accent' : 'bg-muted'}`} />
            {stateText(b)}
          </span>
          <PlusBadge percent={b.store.plus_discount_percent} />
          <PickupBadge fulfillment={b.fulfillment} />
          {b.fulfillment?.pickup && b.fulfillment.estimated_preparation_minutes ? (
            <span className="flex items-center gap-1 text-muted">
              <Icon name="clock" className="size-4" />
              {t('estimatedPreparation', {
                time: t('pickupMinutes', { minutes: b.fulfillment.estimated_preparation_minutes }),
              })}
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

      {sections.length || packages.length ? (
        <div ref={bar} className="sticky top-0 z-20 -mx-4 mt-3 border-b border-line bg-bg/95 px-2 backdrop-blur">
          <div role="group" aria-label={t('menuSections')} className="scrollbar-none flex overflow-x-auto">
            <MenuTab
              label={t('allFilter')}
              selected={section === null}
              indicator={false}
              onSelect={() => choose(null)}
            />
            {packages.length ? (
              <MenuTab
                label={t('storeOffersTitle')}
                selected={section === OFFERS}
                tracked={section === null && inView === OFFERS}
                onSelect={() => choose(OFFERS)}
              />
            ) : null}
            {sections.map((c) => (
              <MenuTab
                key={c.id}
                label={c.name}
                selected={activeRoot?.id === c.id}
                tracked={section === null && inView === String(c.id)}
                onSelect={() => choose(c.id)}
              />
            ))}
          </div>
          {activeRoot?.children.length ? (
            <div
              role="group"
              aria-label={`${t('menuSubsections')}: ${activeRoot.name}`}
              className="scrollbar-none flex gap-2 overflow-x-auto px-2 pb-2"
            >
              <button
                type="button"
                aria-pressed={categoryId === activeRoot.id}
                className={`filter-chip ${categoryId === activeRoot.id ? 'filter-chip-on' : ''}`}
                onClick={() => choose(activeRoot.id)}
              >
                {t('allFilter')}
              </button>
              {activeRoot.children.map((c) => (
                <button
                  key={c.id}
                  type="button"
                  aria-pressed={categoryId === c.id}
                  className={`filter-chip ${categoryId === c.id ? 'filter-chip-on' : ''}`}
                  onClick={() => choose(c.id)}
                >
                  {c.name}
                </button>
              ))}
            </div>
          ) : null}
        </div>
      ) : null}

      <div className="mt-4">
        {section === OFFERS ? (
          <section>
            <MenuTitle title={t('storeOffersTitle')} />
            <PackageGrid packages={packages} branchId={b.id} withRestaurant={false} />
          </section>
        ) : (
          <>
            {section === null && packages.length ? (
              <section data-menu-section={OFFERS} className="mb-4">
                <MenuTitle title={t('storeOffersTitle')} />
                <PackageRow packages={packages} branchId={b.id} withRestaurant={false} />
              </section>
            ) : null}
            {products.isPending ? (
              <ListSkeleton rows={4} className="h-28" />
            ) : products.isError ? (
              <ErrorState message={errorMessage(products.error)} onRetry={() => void products.refetch()} />
            ) : list.length === 0 ? (
              <EmptyState title={t('productsEmptyTitle')} body={t('productsEmptyBody')} />
            ) : categoryId === null && sections.length ? (
              groupBySection(list, sections).map((group) => (
                <section key={group.id} data-menu-section={group.id} className="mb-6">
                  <MenuTitle title={group.name ?? t('menuOtherItems')} />
                  <ProductRows products={group.products} branchId={b.id} />
                </section>
              ))
            ) : (
              <section>
                <MenuTitle title={activeRoot?.name ?? t('productsTitle')} />
                <ProductRows products={list} branchId={b.id} />
                {categoryId !== null ? <LoadMore query={products} /> : null}
              </section>
            )}
            {categoryId === null && products.isFetchingNextPage ? (
              <div className="flex justify-center py-3">
                <Spinner className="size-5" />
              </div>
            ) : null}
          </>
        )}
      </div>
      <StoreCartBar branchId={b.id} />
    </div>
  );
}

/** The menu section under the tabs while the whole menu scrolls (`data-menu-section`). */
function useSectionInView(active: boolean, content: unknown): string | null {
  const [id, setId] = useState<string | null>(null);
  useEffect(() => {
    if (!active) return;
    let frame = 0;
    const read = () => {
      frame = 0;
      const all = [...document.querySelectorAll<HTMLElement>('[data-menu-section]')];
      const passed = all.filter((el) => el.getBoundingClientRect().top <= 90);
      setId((passed.at(-1) ?? all[0])?.dataset.menuSection ?? null);
    };
    const onScroll = () => {
      if (!frame) frame = requestAnimationFrame(read);
    };
    read();
    window.addEventListener('scroll', onScroll, { passive: true });
    return () => {
      window.removeEventListener('scroll', onScroll);
      cancelAnimationFrame(frame);
    };
  }, [active, content]);
  return id;
}

/** One text tab of the menu: the chosen one is bold and green; a short line marks the section in view. */
function MenuTab({
  label,
  selected,
  tracked = false,
  indicator = true,
  onSelect,
}: {
  label: string;
  selected: boolean;
  tracked?: boolean;
  indicator?: boolean;
  onSelect: () => void;
}) {
  const ref = useRef<HTMLButtonElement>(null);
  const line = selected || tracked;
  // Keep the marked tab visible in the row (without moving the page).
  useEffect(() => {
    const tab = ref.current;
    const row = tab?.parentElement;
    if (!line || !tab || !row || typeof row.scrollBy !== 'function') return;
    const a = tab.getBoundingClientRect();
    const r = row.getBoundingClientRect();
    if (a.left < r.left || a.right > r.right)
      row.scrollBy({ left: a.left + a.width / 2 - (r.left + r.width / 2), behavior: 'smooth' });
  }, [line]);
  return (
    <button
      ref={ref}
      type="button"
      aria-pressed={selected}
      className={`relative h-12 shrink-0 px-3 text-[14.5px] whitespace-nowrap transition-colors duration-200 ${line ? 'font-bold text-accent' : 'font-medium text-muted'}`}
      onClick={onSelect}
    >
      {label}
      <span
        aria-hidden="true"
        className={`absolute inset-x-3 bottom-1 h-[2.5px] rounded-full bg-accent transition-all duration-200 ${line && indicator ? '' : 'scale-x-40 opacity-0'}`}
      />
    </button>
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

/** Menu group title: the name alone (app MenuSectionTitle). */
function MenuTitle({ title }: { title: string }) {
  return <h2 className="mb-3 truncate text-[17px] leading-snug font-bold">{title}</h2>;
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
          <Img src={p.image_url} thumb={p.image_thumb_url} alt="" icon="tag" className="size-full" />
        </Link>
        <PhotoOfferBadge offer={p.offer} className="pointer-events-none absolute start-[5px] bottom-[5px]" />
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
