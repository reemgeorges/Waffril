import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router';
import { isApiError } from '@/shared/api/errors';
import { isPositive, localized, percentNumber } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { shownPrice } from '@/shared/money/money';
import { TextArea } from '@/shared/ui/Field';
import { Icon } from '@/shared/ui/Icon';
import { EmptyState, Img, ListSkeleton, LoadMore, PageHeader, QueryView, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { useCartMutations } from '../cart/api';
import { NotFoundPage } from '@/pages/NotFoundPage';
import { estimateTotal } from './estimate';
import { useBranch, useBranches, useFavorites, useOffers, useProduct, useSearch, useStoreCategories } from './api';
import {
  AddToCartBar,
  BranchCard,
  CartShortcut,
  FavoriteButton,
  PhotoOfferBadge,
  PriceTag,
  priceText,
  Stepper,
  useStoreStateText,
} from './components';
import { OfferTile } from './OfferTile';
import { MenuProductRow } from './StorePage';
import { useCurrencies } from '../account/api';
import { usePlusMembership } from '../plus/api';
import type { StoreCategory } from '@/shared/api/types';
import {
  firstUnmetGroup,
  initialSelection,
  isAddonGroup,
  isSingleChoice,
  optionLimit,
  toCartOptions,
  toggleOption,
  type Selection,
} from './options';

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
  const membership = usePlusMembership();
  const promotePlus = membership.isSuccess && membership.data === null;
  return (
    <div className="mx-auto max-w-3xl">
      <PageHeader title={t('navCategories')} subtitle={t('shopByCategory')} />
      <div className="relative -mt-10">
        <QueryView
          query={categories}
          loading={<ListSkeleton rows={3} className="h-40" />}
          isEmpty={(l) => l.length === 0}
          empty={<EmptyState title={t('storesEmptyTitle')} body={t('storesEmptyBody')} />}
        >
          {(list) => <CategoryMosaic list={list} />}
        </QueryView>
        <div className="mt-3">
          {promotePlus ? (
            <Link
              to="/plus"
              className="relative flex items-center gap-3 overflow-hidden rounded-[20px] border border-[#e3cb8e]/80 bg-gradient-to-br from-[#0f4a39] to-[#062b20] p-4 text-white shadow-[0_10px_20px_-8px_rgba(201,163,90,0.3)]"
            >
              <span className="stub-sweep flex size-12 shrink-0 items-center justify-center rounded-[14px] bg-gradient-to-br from-[#efd9a0] to-[#c9a35a] text-[#1f1405]">
                <Icon name="crown" />
              </span>
              <span className="min-w-0 flex-1">
                <span dir="ltr" className="block text-xs font-bold tracking-[0.18em] text-[#e6cf94]">
                  WAFFRLI PLUS
                </span>
                <span className="block font-bold">{t('plusTitle')}</span>
                <span className="block text-[13px] text-white/75">{t('plusBody')}</span>
              </span>
              <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-gold px-3 py-1.5 text-sm font-bold text-on-gold">
                {t('plusCta')}
                <Icon name="chevron" className="size-4" />
              </span>
            </Link>
          ) : (
            <Link to="/stores" className="card flex items-center gap-3 rounded-[20px] p-4">
              <span className="flex size-11 items-center justify-center rounded-[12px] bg-chip text-accent">
                <Icon name="store" />
              </span>
              <span className="flex-1">
                <span className="block text-[13px] text-muted">{t('categoriesNotSure')}</span>
                <span className="block font-bold">{t('categoriesExploreStores')}</span>
              </span>
              <Icon name="chevron" className="size-5 text-muted" />
            </Link>
          )}
        </div>
      </div>
    </div>
  );
}

/** Tall beside short: the pattern flips on every row, so the two columns interlock (app mosaic). */
const tileHeight = (i: number) => ((Math.floor(i / 2) + (i % 2)) % 2 === 0 ? 184 : 126);

/**
 * The app's editorial mosaic: a wide hero, then two interlocking columns of photo tiles that end on
 * the same line (the shorter column's last tile takes the difference); an odd leftover is a wide tile.
 */
function CategoryMosaic({ list }: { list: StoreCategory[] }) {
  const [hero, ...others] = list;
  const paired = others.length % 2 === 0 ? others : others.slice(0, -1);
  const leftover = others.length % 2 === 0 ? null : others.at(-1);
  const columns: { c: StoreCategory; h: number }[][] = [[], []];
  paired.forEach((c, i) => columns[i % 2]?.push({ c, h: tileHeight(i) }));
  const sums = columns.map((col) => col.reduce((n, x) => n + x.h, 0));
  const diff = (sums[0] ?? 0) - (sums[1] ?? 0);
  const shorter = diff > 0 ? columns[1] : columns[0];
  const last = shorter?.at(-1);
  if (last) last.h += Math.abs(diff);
  return (
    <div className="flex flex-col gap-3">
      {hero ? <CategoryTile category={hero} height={188} /> : null}
      {paired.length ? (
        <div className="grid grid-cols-2 gap-3">
          {columns.map((col, ci) => (
            <div key={ci} className="flex flex-col gap-3">
              {col.map(({ c, h }) => (
                <CategoryTile key={c.id} category={c} height={h} />
              ))}
            </div>
          ))}
        </div>
      ) : null}
      {leftover ? <CategoryTile category={leftover} height={126} /> : null}
    </div>
  );
}

function CategoryTile({ category, height }: { category: StoreCategory; height: number }) {
  return (
    <Link
      to={`/stores?category=${category.id}`}
      style={{ height }}
      className="group relative block overflow-hidden rounded-[20px] bg-hero shadow-[0_6px_16px_-8px_rgba(5,61,46,0.4)]"
    >
      <Img
        src={category.image_url}
        alt=""
        icon="grid"
        className="absolute inset-0 size-full transition-transform duration-[380ms] group-hover:scale-105"
      />
      <span className="absolute inset-x-0 bottom-0 h-2/3 bg-gradient-to-t from-[#053d2e]/90 via-[#053d2e]/40 to-transparent" />
      <span className="absolute inset-x-0 bottom-0 flex items-end gap-2 p-3">
        <span className="flex-1 text-[17px] leading-tight font-bold text-white">{category.name}</span>
        <span className="flex size-8 shrink-0 items-center justify-center rounded-full border border-gold/70 bg-white/15 text-gold backdrop-blur-sm">
          <Icon name="chevron" className="size-4" />
        </span>
      </span>
    </Link>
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
      <PageHeader title={t('storesTitle')} eyebrow={t('storesEyebrow')} back={true} />
      <div className="relative -mt-10 mb-4 flex flex-col gap-3">
        <label className="flex h-[54px] items-center gap-2 rounded-[18px] border border-line bg-surface px-4 shadow-[0_4px_18px_-6px_rgba(11,42,28,0.12)]">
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
              className={`filter-chip ${!categoryId ? 'filter-chip-on' : ''}`}
              onClick={() => setCategory(null)}
            >
              {t('allFilter')}
            </button>
            {categories.data.map((c) => (
              <button
                key={c.id}
                type="button"
                aria-pressed={categoryId === c.id}
                className={`filter-chip ${categoryId === c.id ? 'filter-chip-on' : ''}`}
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
          <div className="mb-3 flex items-baseline justify-between gap-2">
            <h2 className="border-b-2 border-gold pb-0.5 text-[17px] font-bold">{t('storesInCity')}</h2>
            {total !== undefined ? (
              <span className="text-[13px] text-muted">{t('storesCount', { count: total })}</span>
            ) : null}
          </div>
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
      <CartShortcut />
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
  const membership = usePlusMembership();
  const offers = useOffers();
  const currencies = useCurrencies();
  const { add } = useCartMutations();
  const toast = useToast();
  const navigate = useNavigate();
  const errorMessage = useErrorMessage();
  const stateText = useStoreStateText();
  const [selection, setSelection] = useState<Selection | null>(null);
  const [counts, setCounts] = useState<Record<number, number>>({});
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
  // As the server: an active member's PLUS discount on this store replaces product offers.
  const cycle = membership.data?.current_cycle;
  const plusApplies = Boolean(
    cycle &&
    branch.data &&
    (isPositive(percentNumber(branch.data.store.plus_discount_percent)) ||
      cycle.store_discounts.some((d) => d.store.id === branch.data.store.id)),
  );
  const code = p.price ? shownPrice(p.price).currency : null;
  const estimate = estimateTotal(p, groups, sel, quantity, {
    quantities: counts,
    productId: p.id,
    branchId: p.branch.id,
    offers: offers.data ?? [],
    plusReplacesOffers: plusApplies,
    decimals: currencies.data?.find((c) => c.code === code)?.decimals ?? 2,
  });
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
        ...(groups.length ? { options: toCartOptions(sel, counts) } : {}),
        ...(trimmed ? { notes: trimmed } : {}),
      },
      {
        onSuccess: () =>
          toast.show(t('addedToCart'), 'success', { label: t('viewCart'), onClick: () => void navigate('/cart') }),
        onError: (e) => {
          setError(errorMessage(e));
          // Sold out, or its options changed: show the product as it is now.
          if (isApiError(e) && (e.status === 409 || e.status === 422)) void product.refetch();
        },
      },
    );
  }

  const favorite = {
    id: p.id,
    name: p.name,
    image_url: p.image_url,
    store: p.branch.store ? { id: p.branch.store.id, name: p.branch.store.name } : null,
  };
  // As the app's product screen: photo, summary card with the base-price box, option groups (or
  // "no options"), quantity and note, then the add-to-cart bar with the informational total.
  return (
    <div className="mx-auto max-w-2xl">
      <PageHeader title={t('productTitle')} eyebrow={t('productEyebrow')} back={`/stores/${branchId}`} />
      <div className="relative -mt-10 flex flex-col gap-3 pb-4">
        <div className="relative h-[188px] overflow-hidden rounded-[20px] sm:h-64">
          <Img src={p.image_url} alt={p.name} icon="tag" className="size-full" />
          <FavoriteButton product={favorite} className="absolute end-3 top-3 size-10" />
          <PhotoOfferBadge offer={p.offer} className="absolute start-3 bottom-3" />
        </div>
        <section className="card rounded-[20px] p-3">
          <div className="flex items-start gap-2">
            <div className="min-w-0 flex-1">
              <h1 className="text-xl leading-snug font-bold break-words">{p.name}</h1>
              <Link to={`/stores/${branchId}`} className="text-[13px] text-muted hover:text-primary">
                {p.branch.store.name} · {p.branch.name}
              </Link>
            </div>
            <div className="min-w-[104px] rounded-chip bg-chip px-2 py-1.5 text-center">
              <p className="text-xs text-muted">{t('basePrice')}</p>
              <PriceTag product={p} className="justify-center" />
            </div>
          </div>
          {p.description ? <p className="mt-2 text-sm whitespace-pre-line text-muted">{p.description}</p> : null}
          {!p.is_available ? (
            <span className="mt-2 inline-block rounded-full bg-bg px-3 py-1 text-xs font-semibold text-muted">
              {t('unavailable')}
            </span>
          ) : null}
          {branchClosed && branch.data ? (
            <p className="mt-2 text-sm font-semibold text-danger">{stateText(branch.data)}</p>
          ) : null}
        </section>

        {groups.length ? (
          groups.map((g) => {
            const chosen = sel[g.id] ?? [];
            const addon = isAddonGroup(g);
            const single = isSingleChoice(g);
            return (
              <fieldset
                key={g.id}
                id={`group-${g.id}`}
                tabIndex={-1}
                className={`card rounded-[20px] p-3 ${unmet === g.id ? 'border-danger ring-1 ring-danger' : ''}`}
                aria-describedby={`group-${g.id}-rule`}
              >
                <legend className="sr-only">{g.name}</legend>
                <p aria-hidden="true" className="text-[15px] font-bold">
                  {g.name}
                </p>
                <p
                  id={`group-${g.id}-rule`}
                  className={`mb-2 text-xs ${unmet === g.id ? 'text-danger' : 'text-muted'}`}
                >
                  {addon
                    ? t('addonsOptionalWeb')
                    : [
                        g.min_select >= 1 ? t('optionRequired') : null,
                        single ? t('optionChooseOne') : t('optionChooseUpTo', { count: g.max_select }),
                      ]
                        .filter(Boolean)
                        .join(' · ')}
                </p>
                <ul className="flex flex-col gap-2">
                  {g.options.map((o) => {
                    const disabled = o.is_available === false;
                    const on = chosen.includes(o.id);
                    const delta =
                      o.price_delta && /[1-9]/.test(o.price_delta.amount)
                        ? `+ ${priceText(o.price_delta)}`
                        : addon
                          ? t('addonFreeWeb')
                          : '';
                    return (
                      <li key={o.id} className="flex items-center gap-2">
                        <label
                          className={`flex flex-1 min-h-12 cursor-pointer items-center gap-3 rounded-[14px] border px-3 transition-colors ${on ? 'border-accent bg-chip' : 'border-line'} ${disabled ? 'cursor-not-allowed opacity-50' : ''}`}
                        >
                          <span className="flex-1 text-sm font-semibold">{o.name}</span>
                          {disabled ? (
                            <span className="text-xs text-muted">{t('unavailable')}</span>
                          ) : delta ? (
                            <span className="text-[13px] font-semibold text-accent">{delta}</span>
                          ) : null}
                          <input
                            type={single ? 'radio' : 'checkbox'}
                            name={`group-${g.id}`}
                            className="size-5 accent-[var(--wf-primary)]"
                            checked={on}
                            disabled={disabled}
                            onChange={() => {
                              setSelection(toggleOption(sel, g, o.id));
                              if (unmet === g.id) setUnmet(null);
                            }}
                            onClick={(e) => {
                              // Let an optional single choice be cleared by clicking it again.
                              if (single && g.min_select === 0 && on) {
                                e.preventDefault();
                                setSelection(toggleOption(sel, g, o.id));
                              }
                            }}
                          />
                        </label>
                        {on && optionLimit(g, o) > 1 ? (
                          <Stepper
                            value={counts[o.id] ?? 1}
                            min={1}
                            max={optionLimit(g, o)}
                            label={`${t('quantity')}: ${o.name}`}
                            onChange={(n) => setCounts((c) => ({ ...c, [o.id]: n }))}
                          />
                        ) : null}
                      </li>
                    );
                  })}
                </ul>
              </fieldset>
            );
          })
        ) : (
          <section className="card rounded-[20px] p-3">
            <h2 className="text-[15px] font-bold">{t('productOptions')}</h2>
            <p className="text-xs text-muted">{t('noOptions')}</p>
          </section>
        )}

        <section className="card rounded-[20px] p-3">
          <div className="mb-3 flex items-center justify-between gap-3">
            <h2 className="text-[15px] font-bold">{t('quantity')}</h2>
            <Stepper value={quantity} onChange={setQuantity} min={1} max={99} disabled={!p.is_available} />
          </div>
          <TextArea
            label={t('itemNotesHint')}
            value={notes}
            onChange={(e) => setNotes(e.target.value)}
            maxLength={255}
            rows={2}
          />
        </section>
        {error ? (
          <p role="alert" className="text-sm text-danger">
            {error}
          </p>
        ) : null}
      </div>
      {plusApplies ? <p className="mt-1 text-center text-xs text-muted">{t('productPlusNote')}</p> : null}
      <AddToCartBar disabled={!p.is_available} busy={add.isPending} onClick={submit}>
        {t('addToCart')}
        {estimate ? ` · ${priceText(estimate)}` : ''}
      </AddToCartBar>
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
      <PageHeader title={t('searchTitle')} eyebrow={t('storesEyebrow')} back={true} />
      <label className="relative -mt-10 mb-5 flex h-[54px] items-center gap-2 rounded-[18px] border border-line bg-surface px-4 shadow-[0_4px_18px_-6px_rgba(11,42,28,0.12)]">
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
              <div className="mb-3 flex items-baseline justify-between gap-2">
                <h2 className="text-[17px] font-bold">{t('searchStores')}</h2>
                <span className="text-[13px] text-muted">
                  {t('storesCount', { count: search.data.branches.length })}
                </span>
              </div>
              <div className="grid gap-3 md:grid-cols-2">
                {search.data.branches.map((b) => (
                  <BranchCard key={b.id} branch={b} />
                ))}
              </div>
            </section>
          ) : null}
          {search.data.products.length ? (
            <section>
              <h2 className="mb-3 inline-block border-b-2 border-gold pb-0.5 text-[17px] font-bold">
                {t('searchProducts')}
              </h2>
              <ul className="grid gap-3 md:grid-cols-2">
                {search.data.products.map((p) =>
                  p.branch ? (
                    <li key={`${p.branch.id}-${p.id}`}>
                      <MenuProductRow
                        product={p}
                        branchId={p.branch.id}
                        subtitle={p.branch.store?.name ?? p.branch.name}
                      />
                    </li>
                  ) : null,
                )}
              </ul>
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
      <PageHeader title={t('favoritesTitle')} eyebrow={t('favoritesSubtitle')} back={true} />
      <div className="relative -mt-10">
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
            <ul className="grid gap-3 md:grid-cols-2">
              {list.map((f) => (
                <li key={f.id} className="card relative flex items-center gap-3 rounded-card p-2.5">
                  <Img
                    src={f.image_url}
                    thumb={f.image_thumb_url}
                    alt=""
                    icon="tag"
                    className="h-[84px] w-[92px] shrink-0 rounded-[12px]"
                  />
                  <Link
                    to={`/search?q=${encodeURIComponent(f.name)}`}
                    className="min-w-0 flex-1 after:absolute after:inset-0"
                  >
                    <h2 className="truncate font-semibold">{f.name}</h2>
                    <p className="truncate text-sm text-muted">{localized(f.store?.name, currentLanguage())}</p>
                  </Link>
                  <FavoriteButton
                    product={f}
                    className="relative z-10 rounded-full bg-surface text-[#e5484d] shadow-md"
                  />
                </li>
              ))}
            </ul>
          )}
        </QueryView>
      </div>
    </div>
  );
}

/** F25. */
export function OffersPage() {
  const { t } = useTranslation();
  const offers = useOffers();
  return (
    <div>
      <PageHeader title={t('offersTitle')} eyebrow={t('offersPageSubtitle')} back={true} />
      <div className="relative -mt-10">
        <QueryView
          query={offers}
          isEmpty={(l) => l.length === 0}
          empty={<EmptyState title={t('offersEmptyTitle')} body={t('offersEmptyBody')} />}
        >
          {(list) => (
            <div className="grid grid-cols-2 gap-3 min-[600px]:grid-cols-3 lg:grid-cols-4">
              {[...new Map(list.map((o) => [o.id, o])).values()].map((o) => (
                <OfferTile key={o.id} offer={o} />
              ))}
            </div>
          )}
        </QueryView>
      </div>
    </div>
  );
}
