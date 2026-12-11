import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router';
import { formatClock, localized, ltr, weekdayName } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { TextArea } from '@/shared/ui/Field';
import { Icon } from '@/shared/ui/Icon';
import { Chip, EmptyState, Img, ListSkeleton, LoadMore, PageHeader, QueryView, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState, Skeleton, Spinner } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { useCartMutations } from '../cart/api';
import { NotFoundPage } from '@/pages/NotFoundPage';
import { nestSections, rootOf } from './categories';
import { estimateTotal } from './estimate';
import {
  useBranch,
  useBranchProducts,
  useBranches,
  useFavorites,
  useOffers,
  useProductCategories,
  useProduct,
  useSearch,
  useStoreCategories,
} from './api';
import {
  BranchCard,
  FavoriteButton,
  OpenChip,
  PlusBadge,
  PriceTag,
  priceText,
  ProductCard,
  ProductGrid,
} from './components';
import { OfferCard } from './HomePage';
import { firstUnmetGroup, initialSelection, toCartOptions, toggleOption, type Selection } from './options';

function useDebounced<T>(value: T, ms = 350): T {
  const [v, setV] = useState(value);
  useEffect(() => {
    const id = setTimeout(() => setV(value), ms);
    return () => clearTimeout(id);
  }, [value, ms]);
  return v;
}

function positiveId(raw: string | undefined): number | null {
  return raw && /^\d+$/.test(raw) ? Number(raw) : null;
}

/** F15: editorial mosaic of store categories. */
export function CategoriesPage() {
  const { t } = useTranslation();
  const categories = useStoreCategories();
  return (
    <div>
      <PageHeader title={t('navCategories')} eyebrow={t('categoriesEyebrow')} />
      <QueryView
        query={categories}
        loading={<ListSkeleton rows={3} className="h-40" />}
        isEmpty={(l) => l.length === 0}
        empty={<EmptyState title={t('storesEmptyTitle')} body={t('storesEmptyBody')} />}
      >
        {(list) => (
          <ul className="grid grid-cols-2 gap-3 md:grid-cols-3 lg:grid-cols-4">
            {list.map((c, i) => (
              <li key={c.id} className={i === 0 ? 'col-span-2 row-span-2 md:col-span-2' : ''}>
                <Link
                  to={`/stores?category=${c.id}`}
                  className="card group relative block h-full min-h-36 overflow-hidden"
                >
                  <Img
                    src={c.image_url}
                    alt=""
                    icon="grid"
                    className="absolute inset-0 size-full transition-transform group-hover:scale-105"
                  />
                  <div className="absolute inset-0 bg-gradient-to-t from-black/65 to-transparent" />
                  <span className="absolute inset-x-0 bottom-0 p-3 text-lg font-bold text-white">{c.name}</span>
                </Link>
              </li>
            ))}
          </ul>
        )}
      </QueryView>
      <div className="card mt-6 flex flex-col items-start gap-3 p-5 sm:flex-row sm:items-center">
        <p className="flex-1 font-semibold">{t('categoriesNotSure')}</p>
        <Link to="/stores" className="btn-primary">
          {t('categoriesExploreStores')}
        </Link>
      </div>
    </div>
  );
}

/** F17: branch list with category and text filters (the only filters the API has). */
export function StoresPage() {
  const { t } = useTranslation();
  const [params, setParams] = useSearchParams();
  const categoryId = positiveId(params.get('category') ?? undefined);
  const [search, setSearch] = useState(params.get('q') ?? '');
  const debounced = useDebounced(search);
  const categories = useStoreCategories();
  const branches = useBranches({ categoryId, search: debounced });
  const list = branches.data?.pages.flatMap((p) => p.branches) ?? [];
  const total = branches.data?.pages[0]?.pagination.total;
  const errorMessage = useErrorMessage();

  function setCategory(id: number | null) {
    const next = new URLSearchParams(params);
    if (id) next.set('category', String(id));
    else next.delete('category');
    setParams(next, { replace: true });
  }

  return (
    <div>
      <PageHeader
        title={t('storesTitle')}
        eyebrow={t('storesEyebrow')}
        subtitle={total !== undefined ? t('storesCount', { count: total }) : undefined}
      />
      <div className="mb-4 flex flex-col gap-3">
        <label className="flex items-center gap-2 rounded-button border border-line bg-surface px-3">
          <Icon name="search" className="text-muted" />
          <span className="sr-only">{t('storesSearchHint')}</span>
          <input
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder={t('storesSearchHint')}
            className="min-h-12 min-w-0 flex-1 bg-transparent outline-none"
          />
        </label>
        {categories.data?.length ? (
          <div
            role="group"
            aria-label={t('navCategories')}
            className="scrollbar-none -mx-4 flex gap-2 overflow-x-auto px-4 pb-1"
          >
            <button
              type="button"
              aria-pressed={!categoryId}
              className={`btn-secondary btn-sm shrink-0 ${!categoryId ? 'border-primary bg-primary text-on-primary' : ''}`}
              onClick={() => setCategory(null)}
            >
              {t('allFilter')}
            </button>
            {categories.data.map((c) => (
              <button
                key={c.id}
                type="button"
                aria-pressed={categoryId === c.id}
                className={`btn-secondary btn-sm shrink-0 ${categoryId === c.id ? 'border-primary bg-primary text-on-primary' : ''}`}
                onClick={() => setCategory(c.id)}
              >
                {c.name}
              </button>
            ))}
          </div>
        ) : null}
      </div>
      {branches.isPending ? (
        <ListSkeleton rows={6} className="h-24" />
      ) : branches.isError ? (
        <ErrorState message={errorMessage(branches.error)} onRetry={() => void branches.refetch()} />
      ) : list.length === 0 ? (
        <EmptyState title={t('storesEmptyTitle')} body={t('storesEmptyBody')} />
      ) : (
        <>
          <div
            className={`grid gap-3 md:grid-cols-2 ${branches.isPlaceholderData ? 'opacity-60' : ''}`}
            aria-busy={branches.isFetching}
          >
            {list.map((b) => (
              <BranchCard key={b.id} branch={b} />
            ))}
          </div>
          <LoadMore query={branches} />
        </>
      )}
    </div>
  );
}

/** F18/F19/F20: store header, hours, menu sections, products. */
export function StorePage() {
  const { t, i18n } = useTranslation();
  const branchId = positiveId(useParams().branchId);
  const branch = useBranch(branchId ?? 0);
  const [categoryId, setCategoryId] = useState<number | null>(null);
  const [search, setSearch] = useState('');
  const debounced = useDebounced(search);
  const products = useBranchProducts(branchId ?? 0, { categoryId, search: debounced });
  const categoryTree = useProductCategories();
  const errorMessage = useErrorMessage();
  if (!branchId) return <NotFoundPage />;
  if (branch.isPending) return <ListSkeleton rows={4} className="h-32" />;
  if (branch.isError) return <ErrorState message={errorMessage(branch.error)} onRetry={() => void branch.refetch()} />;
  const b = branch.data;
  const list = products.data?.pages.flatMap((p) => p.products) ?? [];
  const sections = nestSections(b.product_categories ?? [], categoryTree.data);
  const activeRoot = rootOf(sections, categoryId);
  const chip = (selected: boolean) =>
    `btn-secondary btn-sm shrink-0 ${selected ? 'border-primary bg-primary text-on-primary' : ''}`;

  return (
    <div>
      <section className="card mb-5 overflow-hidden">
        <div className="flex flex-col gap-4 bg-hero p-5 text-on-hero sm:flex-row sm:items-center">
          <Img src={b.store.logo_url} alt="" className="size-20 shrink-0 rounded-card border-2 border-on-hero/30" />
          <div className="min-w-0 flex-1">
            <h1 className="text-2xl font-bold break-words">{b.store.name}</h1>
            <p className="text-on-hero/80">{[b.name, b.address].filter(Boolean).join(' · ')}</p>
            <div className="mt-2 flex flex-wrap gap-1.5">
              <OpenChip branch={b} />
              <PlusBadge percent={b.store.plus_discount_percent} />
              {b.store.categories?.map((c) => (
                <Chip key={c.id}>{c.name}</Chip>
              ))}
            </div>
          </div>
        </div>
        <div className="flex flex-col gap-3 p-4 sm:flex-row sm:flex-wrap sm:items-start sm:gap-6">
          {b.min_order ? (
            <p className="text-sm">
              <span className="text-muted">{t('minOrder')}: </span>
              <span className="font-semibold">{priceText(b.min_order)}</span>
            </p>
          ) : null}
          {b.phone ? (
            <a href={`tel:${b.phone}`} className="flex items-center gap-1 text-sm font-semibold text-accent">
              <Icon name="phone" className="size-4" />
              {ltr(b.phone)}
            </a>
          ) : null}
          {b.opening_hours?.length ? (
            <details className="text-sm">
              <summary className="cursor-pointer font-semibold">
                <Icon name="clock" className="me-1 inline size-4" />
                {t('openingHours')}
              </summary>
              <dl className="mt-2 grid grid-cols-[auto_auto] gap-x-4 gap-y-1">
                {b.opening_hours.map((h, i) => (
                  <div key={i} className="contents">
                    <dt className="text-muted">{weekdayName(h.day_of_week, i18n.language)}</dt>
                    <dd dir="ltr" className="text-end">{`${formatClock(h.opens_at)} – ${formatClock(h.closes_at)}`}</dd>
                  </div>
                ))}
              </dl>
            </details>
          ) : null}
        </div>
      </section>

      <div className="sticky top-0 z-20 -mx-4 mb-4 flex flex-col gap-2 bg-bg/95 px-4 py-2 backdrop-blur">
        <label className="flex items-center gap-2 rounded-button border border-line bg-surface px-3">
          <Icon name="search" className="text-muted" />
          <span className="sr-only">{t('searchHint')}</span>
          <input
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder={t('searchHint')}
            className="min-h-11 min-w-0 flex-1 bg-transparent outline-none"
          />
        </label>
        {sections.length ? (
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
        ) : null}
        {activeRoot?.children.length ? (
          <div
            role="group"
            aria-label={`${t('menuSubsections')}: ${activeRoot.name}`}
            className="scrollbar-none flex gap-2 overflow-x-auto pb-1"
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

      <h2 className="sr-only">{t('productsTitle')}</h2>
      {products.isPending ? (
        <ProductGrid>
          {Array.from({ length: 8 }, (_, i) => (
            <Skeleton key={i} className="h-56" />
          ))}
        </ProductGrid>
      ) : products.isError ? (
        <ErrorState message={errorMessage(products.error)} onRetry={() => void products.refetch()} />
      ) : list.length === 0 ? (
        <EmptyState title={t('productsEmptyTitle')} body={t('productsEmptyBody')} />
      ) : (
        <>
          <ProductGrid>
            {list.map((p) => (
              <ProductCard key={p.id} product={p} branchId={b.id} />
            ))}
          </ProductGrid>
          <LoadMore query={products} />
        </>
      )}
      <CartShortcut />
    </div>
  );
}

function CartShortcut() {
  const { t } = useTranslation();
  return (
    <div className="mt-6 flex justify-center">
      <Link to="/cart" className="btn-secondary">
        <Icon name="cart" />
        {t('viewCart')}
      </Link>
    </div>
  );
}

/** F21/F22: product details, options, quantity, notes, add to cart (server prices the cart). */
export function ProductPage() {
  const { t } = useTranslation();
  const params = useParams();
  const branchId = positiveId(params.branchId);
  const productId = positiveId(params.productId);
  const product = useProduct(branchId ?? 0, productId ?? 0);
  const branch = useBranch(branchId ?? 0);
  const { add } = useCartMutations();
  const toast = useToast();
  const navigate = useNavigate();
  const errorMessage = useErrorMessage();
  const [selection, setSelection] = useState<Selection | null>(null);
  const [quantity, setQuantity] = useState(1);
  const [notes, setNotes] = useState('');
  const [unmet, setUnmet] = useState<number | null>(null);
  const [error, setError] = useState<string | null>(null);

  if (!branchId || !productId) return <NotFoundPage />;
  if (product.isPending) return <ListSkeleton rows={3} className="h-40" />;
  if (product.isError)
    return <ErrorState message={errorMessage(product.error)} onRetry={() => void product.refetch()} />;
  const p = product.data;
  const groups = p.option_groups ?? [];
  const sel = selection ?? initialSelection(groups);
  const estimate = estimateTotal(p, groups, sel, quantity);
  const branchClosed = branch.data ? !(branch.data.is_open_now && branch.data.is_accepting_orders) : false;

  function submit() {
    const missing = firstUnmetGroup(groups, sel);
    if (missing) {
      setUnmet(missing.id);
      setError(t('optionMissing', { group: missing.name }));
      document.getElementById(`group-${missing.id}`)?.focus();
      return;
    }
    setError(null);
    const trimmed = notes.trim();
    add.mutate(
      {
        branch_id: p.branch.id,
        product_id: p.id,
        quantity,
        ...(groups.length ? { options: toCartOptions(sel) } : {}),
        ...(trimmed ? { notes: trimmed } : {}),
      },
      {
        onSuccess: () =>
          toast.show(t('addedToCart'), 'success', { label: t('viewCart'), onClick: () => void navigate('/cart') }),
        onError: (e) => setError(errorMessage(e)),
      },
    );
  }

  return (
    <div className="mx-auto max-w-4xl">
      <PageHeader title={p.name} eyebrow={t('productEyebrow')} back={`/stores/${branchId}`} />
      <div className="grid gap-6 md:grid-cols-2">
        <div className="relative">
          <Img src={p.image_url} alt={p.name} icon="tag" className="aspect-square w-full rounded-card" />
          <FavoriteButton
            product={{
              id: p.id,
              name: p.name,
              image_url: p.image_url,
              store: p.branch.store ? { id: p.branch.store.id, name: p.branch.store.name } : null,
            }}
            className="absolute end-3 top-3"
          />
        </div>
        <div className="flex flex-col gap-4">
          <div>
            <Link to={`/stores/${branchId}`} className="text-sm font-semibold text-accent">
              {p.branch.store.name} · {p.branch.name}
            </Link>
            <PriceTag product={p} className="mt-1 text-xl" />
            {p.description ? <p className="mt-2 whitespace-pre-line text-muted">{p.description}</p> : null}
            {!p.is_available ? <p className="mt-2 font-semibold text-danger">{t('unavailable')}</p> : null}
            {branchClosed ? <p className="mt-2 text-sm font-semibold text-danger">{t('closedNow')}</p> : null}
          </div>

          {groups.length ? (
            <div className="flex flex-col gap-4">
              <h2 className="font-bold">{t('productOptions')}</h2>
              {groups.map((g) => {
                const chosen = sel[g.id] ?? [];
                const single = g.max_select === 1;
                return (
                  <fieldset
                    key={g.id}
                    id={`group-${g.id}`}
                    tabIndex={-1}
                    className={`rounded-card border p-3 ${unmet === g.id ? 'border-danger' : 'border-line'}`}
                    aria-describedby={`group-${g.id}-rule`}
                  >
                    <legend className="px-1 font-semibold">{g.name}</legend>
                    <p id={`group-${g.id}-rule`} className="mb-2 text-xs text-muted">
                      {g.min_select >= 1 ? `${t('optionRequired')} · ` : ''}
                      {single ? t('optionChooseOne') : t('optionChooseUpTo', { count: g.max_select })}
                    </p>
                    <ul className="flex flex-col gap-1">
                      {g.options.map((o) => {
                        const disabled = o.is_available === false;
                        const delta =
                          o.price_delta && /[1-9]/.test(o.price_delta.amount) ? `+ ${priceText(o.price_delta)}` : '';
                        return (
                          <li key={o.id}>
                            <label
                              className={`flex min-h-11 cursor-pointer items-center gap-3 rounded-chip px-2 hover:bg-chip ${disabled ? 'cursor-not-allowed opacity-50' : ''}`}
                            >
                              <input
                                type={single ? 'radio' : 'checkbox'}
                                name={`group-${g.id}`}
                                className="size-5 accent-[var(--wf-primary)]"
                                checked={chosen.includes(o.id)}
                                disabled={disabled}
                                onChange={() => {
                                  setSelection(toggleOption(sel, g, o.id));
                                  if (unmet === g.id) setUnmet(null);
                                }}
                                onClick={(e) => {
                                  // Let an optional single choice be cleared by clicking it again.
                                  if (single && g.min_select === 0 && chosen.includes(o.id)) {
                                    e.preventDefault();
                                    setSelection(toggleOption(sel, g, o.id));
                                  }
                                }}
                              />
                              <span className="flex-1">{o.name}</span>
                              {disabled ? (
                                <span className="text-xs text-muted">{t('unavailable')}</span>
                              ) : (
                                <span className="text-sm text-muted">{delta}</span>
                              )}
                            </label>
                          </li>
                        );
                      })}
                    </ul>
                  </fieldset>
                );
              })}
            </div>
          ) : null}

          <TextArea
            label={t('itemNotesHint')}
            value={notes}
            onChange={(e) => setNotes(e.target.value)}
            maxLength={255}
            rows={2}
          />

          <div className="flex items-center gap-3">
            <span className="font-semibold">{t('quantity')}</span>
            <Stepper value={quantity} onChange={setQuantity} min={1} max={99} />
          </div>
          {estimate ? (
            <p className="flex items-baseline justify-between gap-3" aria-live="polite">
              <span className="font-semibold">{t('productEstimate')}</span>
              <span className="text-lg font-bold">{priceText(estimate)}</span>
            </p>
          ) : null}
          {error ? (
            <p role="alert" className="text-sm text-danger">
              {error}
            </p>
          ) : null}
          <button
            type="button"
            className="btn-primary"
            disabled={!p.is_available || add.isPending}
            aria-busy={add.isPending}
            onClick={submit}
          >
            {add.isPending ? <Spinner className="size-4" /> : <Icon name="cart" />}
            {t('addToCart')}
          </button>
          <p className="text-xs text-muted">{t('checkoutServerNote')}</p>
        </div>
      </div>
    </div>
  );
}

export function Stepper({
  value,
  onChange,
  min,
  max,
  disabled,
  label,
}: {
  value: number;
  onChange: (value: number) => void;
  min: number;
  max: number;
  disabled?: boolean;
  label?: string;
}) {
  const { t } = useTranslation();
  return (
    <div
      role="group"
      aria-label={label ?? t('quantity')}
      className="inline-flex items-center gap-1 rounded-button border border-line bg-surface p-1"
    >
      <button
        type="button"
        className="btn-ghost"
        aria-label={t('cartDecrease')}
        disabled={disabled || value <= min}
        onClick={() => onChange(value - 1)}
      >
        <Icon name="minus" />
      </button>
      <output aria-live="polite" className="min-w-8 text-center font-bold" dir="ltr">
        {value}
      </output>
      <button
        type="button"
        className="btn-ghost"
        aria-label={t('cartIncrease')}
        disabled={disabled || value >= max}
        onClick={() => onChange(value + 1)}
      >
        <Icon name="plus" />
      </button>
    </div>
  );
}

/** F24: stores and products (2–60 characters). */
export function SearchPage() {
  const { t } = useTranslation();
  const [params, setParams] = useSearchParams();
  const [q, setQ] = useState(params.get('q') ?? '');
  const debounced = useDebounced(q);
  const search = useSearch(debounced);
  const errorMessage = useErrorMessage();
  useEffect(() => {
    const next = new URLSearchParams();
    if (debounced.trim()) next.set('q', debounced.trim());
    setParams(next, { replace: true });
  }, [debounced, setParams]);
  const tooShort = debounced.trim().length < 2;
  return (
    <div>
      <PageHeader title={t('searchTitle')} />
      <label className="mb-5 flex items-center gap-2 rounded-button border border-line bg-surface px-3">
        <Icon name="search" className="text-muted" />
        <span className="sr-only">{t('searchTitle')}</span>
        <input
          type="search"
          autoFocus
          value={q}
          onChange={(e) => setQ(e.target.value)}
          maxLength={60}
          placeholder={t('searchHint')}
          className="min-h-12 min-w-0 flex-1 bg-transparent outline-none"
        />
      </label>
      {tooShort ? (
        <p className="text-center text-muted">{t('searchMinChars')}</p>
      ) : search.isPending ? (
        <ListSkeleton />
      ) : search.isError ? (
        <ErrorState message={errorMessage(search.error)} onRetry={() => void search.refetch()} />
      ) : !search.data.branches.length && !search.data.products.length ? (
        <EmptyState title={t('searchEmptyTitle')} body={t('searchEmptyBody')} />
      ) : (
        <div className="flex flex-col gap-6" aria-busy={search.isFetching}>
          {search.data.branches.length ? (
            <section>
              <h2 className="mb-3 text-lg font-bold">{t('searchStores')}</h2>
              <div className="grid gap-3 md:grid-cols-2">
                {search.data.branches.map((b) => (
                  <BranchCard key={b.id} branch={b} />
                ))}
              </div>
            </section>
          ) : null}
          {search.data.products.length ? (
            <section>
              <h2 className="mb-3 text-lg font-bold">{t('searchProducts')}</h2>
              <ProductGrid>
                {search.data.products.map((p) =>
                  p.branch ? (
                    <ProductCard
                      key={`${p.branch.id}-${p.id}`}
                      product={p}
                      branchId={p.branch.id}
                      storeName={p.branch.store?.name}
                    />
                  ) : null,
                )}
              </ProductGrid>
            </section>
          ) : null}
        </div>
      )}
    </div>
  );
}

/** F23. The favorites API has no branch, so a favorite opens a product search. */
export function FavoritesPage() {
  const { t } = useTranslation();
  const favorites = useFavorites();
  return (
    <div>
      <PageHeader title={t('favoritesTitle')} subtitle={t('favoritesSubtitle')} />
      <QueryView
        query={favorites}
        isEmpty={(l) => l.length === 0}
        empty={
          <EmptyState
            title={t('favoritesEmptyTitle')}
            body={t('favoritesEmptyBody')}
            action={
              <Link to="/stores" className="btn-primary">
                {t('cartBrowse')}
              </Link>
            }
          />
        }
      >
        {(list) => (
          <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {list.map((f) => (
              <li key={f.id} className="card relative flex items-center gap-3 p-3">
                <Img src={f.image_url} alt="" icon="tag" className="size-16 shrink-0 rounded-chip" />
                <Link
                  to={`/search?q=${encodeURIComponent(f.name)}`}
                  className="min-w-0 flex-1 after:absolute after:inset-0"
                >
                  <h2 className="truncate font-semibold">{f.name}</h2>
                  <p className="truncate text-sm text-muted">{localized(f.store?.name, currentLanguage())}</p>
                </Link>
                <FavoriteButton product={f} className="relative z-10" />
              </li>
            ))}
          </ul>
        )}
      </QueryView>
    </div>
  );
}

/** F25. */
export function OffersPage() {
  const { t } = useTranslation();
  const offers = useOffers();
  return (
    <div>
      <PageHeader title={t('offersTitle')} subtitle={t('offersPageSubtitle')} />
      <QueryView
        query={offers}
        isEmpty={(l) => l.length === 0}
        empty={<EmptyState title={t('offersEmptyTitle')} body={t('offersEmptyBody')} />}
      >
        {(list) => (
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {list.map((o) => (
              <OfferCard key={o.id} offer={o} wide />
            ))}
          </div>
        )}
      </QueryView>
    </div>
  );
}
