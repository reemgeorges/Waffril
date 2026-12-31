import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import { NotFoundPage } from '@/pages/NotFoundPage';
import { isApiError } from '@/shared/api/errors';
import type { Cart, StorePackage } from '@/shared/api/types';
import { localized } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { parseAmount, shownPrice, type Price } from '@/shared/money/money';
import { TextArea } from '@/shared/ui/Field';
import { Icon } from '@/shared/ui/Icon';
import { EmptyState, Img, ListSkeleton, LoadMore, PageHeader, SectionTitle, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState, Skeleton, Spinner } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { useCartMutations, useCarts } from '../cart/api';
import { useBranchPackage, useRestaurantOffers } from './api';
import { AddToCartBar, CartShortcut, DiscountPill, priceText, Stepper } from './components';

/** The most units of one package an order can have (the API's limit). */
const MAX_UNITS = 99;

/**
 * The struck-through "separately" price: only as the server states it, in the same currency as the
 * price and higher than it. Never calculated here.
 */
function comparePrice(pkg: StorePackage): Price | null {
  const before = pkg.original_price;
  if (!before) return null;
  const a = shownPrice(before);
  const b = shownPrice(pkg.price);
  try {
    return a.currency === b.currency && parseAmount(a.amount).gt(parseAmount(b.amount)) ? before : null;
  } catch {
    return null;
  }
}

/** Units of a package already in this branch's cart (every line of it, with or without a note). */
function unitsInCart(carts: Cart[] | undefined, branchId: number, packageId: number): number {
  const lines = carts?.find((c) => c.branch.id === branchId)?.packages ?? [];
  return lines.filter((l) => l.package_id === packageId).reduce((n, l) => n + l.quantity, 0);
}

/**
 * A ready-made package, as in the app (offer_package_card.dart): gold rim, wide photo with the
 * "Package" tag, the server's saving on a pill, name, the restaurant (or the contents inside a
 * store), the price beside the struck-through separate price, and a direct add.
 */
export function OfferPackageCard({
  pkg,
  branchId,
  withRestaurant = true,
  className = '',
}: {
  pkg: StorePackage;
  branchId: number;
  withRestaurant?: boolean;
  className?: string;
}) {
  const { t } = useTranslation();
  const before = comparePrice(pkg);
  const branch = pkg.branch;
  const paused = branch?.is_open_now === true && branch.is_accepting_orders === false;
  const closed = branch?.is_open_now === false;
  const href = `/stores/${branchId}/packages/${pkg.id}`;
  const lang = currentLanguage();
  const names = pkg.contents.map((c) =>
    t('packageContentLine', { quantity: c.quantity, name: localized(c.name, lang) }),
  );
  return (
    <article
      className={`card relative flex flex-col rounded-[20px] border-gold/60 p-1.5 transition-shadow hover:shadow-lg dark:border-gold/45 ${pkg.is_available ? '' : 'opacity-60'} ${className}`}
    >
      <div className="relative aspect-[1/0.56] w-full overflow-hidden rounded-[15px]">
        <Img src={pkg.image_url} thumb={pkg.image_thumb_url} alt="" icon="bag" className="size-full" />
        <span className="absolute start-2 top-2 inline-flex items-center gap-1 rounded-[10px] bg-gradient-to-br from-[#f0d898] to-[#d8ac55] px-2 py-0.5 text-xs font-bold text-[#1f1405] shadow-[0_2px_6px_rgba(0,0,0,0.2)]">
          <Icon name="tag" className="size-3.5" />
          {t('packageBadge')}
        </span>
        {closed || paused ? (
          <span className="absolute end-2 top-2 rounded-[10px] bg-[#0b1410]/75 px-2 py-0.5 text-xs font-semibold text-white">
            {closed ? t('closedNow') : t('storeNotTakingOrders')}
          </span>
        ) : null}
        {pkg.savings_percent || pkg.savings_amount ? (
          <DiscountPill
            percent={pkg.savings_percent}
            amount={pkg.savings_amount}
            className="absolute start-2 bottom-2"
          />
        ) : null}
      </div>
      <div className="flex flex-1 flex-col px-2 pt-2 pb-1">
        <h3 className="truncate text-base leading-snug font-bold">
          <Link to={href} className="after:absolute after:inset-0 after:rounded-[20px] hover:text-primary">
            {pkg.name}
          </Link>
        </h3>
        {withRestaurant && branch ? (
          <p className="mt-1 flex items-center gap-1.5 text-[12.5px] text-muted">
            <Img
              src={branch.store.logo_url}
              thumb={branch.store.logo_thumb_url}
              alt=""
              className="size-[22px] shrink-0 rounded-full"
            />
            <span className="truncate">{branch.store.name}</span>
          </p>
        ) : (
          <ul aria-label={t('packageContents')} className="mt-1 text-[12.5px] leading-snug text-muted">
            {names.slice(0, 2).map((name, i) => (
              <li key={i} className="truncate">
                {name}
              </li>
            ))}
            {names.length > 2 ? (
              <li className="font-semibold text-accent">{t('packageMoreContents', { count: names.length - 2 })}</li>
            ) : null}
          </ul>
        )}
        <div className="mt-auto flex items-end justify-between gap-2 pt-2">
          {pkg.is_available ? (
            <span className="flex min-w-0 flex-wrap items-baseline gap-x-2">
              <span className="text-[17px] leading-snug font-bold text-accent">{priceText(pkg.price)}</span>
              {before ? <s className="text-[13px] text-muted">{priceText(before)}</s> : null}
            </span>
          ) : (
            <span className="text-[13px] text-muted">{t('packageUnavailable')}</span>
          )}
          {pkg.is_available ? <PackageStepper pkg={pkg} branchId={branchId} /> : null}
        </div>
      </div>
    </article>
  );
}

/** "+", then − n + once in the cart. The number is always the server cart's. */
function PackageStepper({ pkg, branchId }: { pkg: StorePackage; branchId: number }) {
  const { t } = useTranslation();
  const carts = useCarts();
  const { addPackage, setPackageQuantity, removePackage } = useCartMutations();
  const toast = useToast();
  const navigate = useNavigate();
  const errorMessage = useErrorMessage();
  const cart = carts.data?.find((c) => c.branch.id === branchId);
  const line = cart?.packages?.find((l) => l.package_id === pkg.id && !l.notes);
  const inCart = unitsInCart(carts.data, branchId, pkg.id);
  const busy = addPackage.isPending || setPackageQuantity.isPending || removePackage.isPending;
  const onError = (e: unknown) => toast.show(errorMessage(e), 'error');
  if (!line)
    return (
      <button
        type="button"
        disabled={busy || inCart >= MAX_UNITS}
        aria-label={`${t('addToCart')}: ${pkg.name}`}
        className="relative z-[1] flex size-[38px] shrink-0 items-center justify-center rounded-[12px] bg-primary text-on-primary shadow-[0_6px_14px_-6px_rgba(11,74,44,0.45)] disabled:opacity-50"
        onClick={() =>
          addPackage.mutate(
            { branch_id: branchId, package_id: pkg.id, quantity: 1 },
            {
              onSuccess: () =>
                toast.show(t('packageAdded'), 'success', {
                  label: t('viewCart'),
                  onClick: () => void navigate('/cart'),
                }),
              onError,
            },
          )
        }
      >
        {busy ? <Spinner className="size-4" /> : <Icon name="plus" className="size-5" />}
      </button>
    );
  return (
    <div
      role="group"
      aria-label={`${t('quantity')}: ${pkg.name}`}
      className="relative z-[1] flex h-[38px] shrink-0 items-center rounded-[12px] bg-primary text-on-primary"
    >
      <button
        type="button"
        disabled={busy}
        aria-label={line.quantity === 1 ? t('cartRemove') : t('cartDecrease')}
        className="flex size-[38px] items-center justify-center disabled:opacity-50"
        onClick={() =>
          line.quantity === 1
            ? removePackage.mutate(line.id, { onError })
            : setPackageQuantity.mutate({ lineId: line.id, quantity: line.quantity - 1 }, { onError })
        }
      >
        <Icon name={line.quantity === 1 ? 'trash' : 'minus'} className="size-[18px]" />
      </button>
      <output dir="ltr" aria-live="polite" className="min-w-5 text-center text-sm font-bold">
        {line.quantity}
      </output>
      <button
        type="button"
        disabled={busy || inCart >= MAX_UNITS}
        aria-label={t('cartIncrease')}
        className="flex size-[38px] items-center justify-center disabled:opacity-50"
        onClick={() => setPackageQuantity.mutate({ lineId: line.id, quantity: line.quantity + 1 }, { onError })}
      >
        <Icon name="plus" className="size-[18px]" />
      </button>
    </div>
  );
}

/** Horizontal row (Home, and the first section of a store's menu); a single package takes the width. */
export function PackageRow({
  packages,
  branchId,
  withRestaurant = true,
}: {
  packages: StorePackage[];
  branchId?: number;
  withRestaurant?: boolean;
}) {
  const single = packages.length === 1;
  return (
    <ul className="scrollbar-none -mx-4 flex snap-x scroll-px-4 gap-3 overflow-x-auto px-4 pt-1 pb-3">
      {packages.map((p) => {
        const id = branchId ?? p.branch?.id;
        if (!id) return null;
        return (
          <li
            key={`${id}-${p.id}`}
            className={`flex shrink-0 snap-start ${single ? 'w-full max-w-[420px]' : 'w-[70%] max-w-[300px] min-w-[224px]'}`}
          >
            <OfferPackageCard pkg={p} branchId={id} withRestaurant={withRestaurant} className="w-full" />
          </li>
        );
      })}
    </ul>
  );
}

export function PackageGrid({
  packages,
  branchId,
  withRestaurant = true,
}: {
  packages: StorePackage[];
  branchId?: number;
  withRestaurant?: boolean;
}) {
  return (
    <ul className="grid gap-3 min-[560px]:grid-cols-2 min-[900px]:grid-cols-3">
      {packages.map((p) => {
        const id = branchId ?? p.branch?.id;
        return id ? (
          <li key={`${id}-${p.id}`} className="flex">
            <OfferPackageCard pkg={p} branchId={id} withRestaurant={withRestaurant} className="w-full" />
          </li>
        ) : null;
      })}
    </ul>
  );
}

/** Home: the first restaurant packages of the city. Hidden when there are none or it fails. */
export function HomeRestaurantOffers() {
  const { t } = useTranslation();
  const offers = useRestaurantOffers(null);
  if (offers.isPending) return <Skeleton className="h-56" />;
  const list = offers.data?.pages.flatMap((p) => p.packages).filter((p) => p.is_available) ?? [];
  if (!list.length) return null;
  return (
    <section>
      <SectionTitle
        title={t('restaurantOffersTitle')}
        action={{ to: '/restaurant-offers', label: t('restaurantOffersMore') }}
      />
      <PackageRow packages={list.slice(0, 5)} />
    </section>
  );
}

/** Every restaurant's packages in the delivery city, with a chip per restaurant that has any. */
export function RestaurantOffersPage() {
  const { t } = useTranslation();
  const [storeId, setStoreId] = useState<number | null>(null);
  const offers = useRestaurantOffers(storeId);
  const errorMessage = useErrorMessage();
  const list = offers.data?.pages.flatMap((p) => p.packages).filter((p) => p.is_available) ?? [];
  const stores = offers.data?.pages[0]?.stores ?? [];
  const chip = (id: number | null, label: string) => (
    <button
      key={id ?? 'all'}
      type="button"
      aria-pressed={storeId === id}
      className={`filter-chip ${storeId === id ? 'filter-chip-on' : ''}`}
      onClick={() => setStoreId(id)}
    >
      {label}
    </button>
  );
  return (
    <div>
      <PageHeader title={t('restaurantOffersTitle')} eyebrow={t('restaurantOffersSubtitle')} back="/" />
      <div className="relative -mt-10">
        {stores.length > 1 ? (
          <div
            role="group"
            aria-label={t('storesTitle')}
            className="scrollbar-none -mx-4 mb-4 flex gap-2 overflow-x-auto px-4 pb-1"
          >
            {chip(null, t('allFilter'))}
            {stores.map((s) => chip(s.id, s.name))}
          </div>
        ) : null}
        {offers.isPending ? (
          <ListSkeleton rows={3} className="h-60" />
        ) : offers.isError ? (
          <ErrorState message={errorMessage(offers.error)} onRetry={() => void offers.refetch()} />
        ) : list.length ? (
          <div aria-busy={offers.isFetching} className={offers.isPlaceholderData ? 'opacity-60' : ''}>
            <PackageGrid packages={list} />
            <LoadMore query={offers} />
          </div>
        ) : (
          <EmptyState title={t('restaurantOffersEmptyTitle')} body={t('restaurantOffersEmptyBody')} />
        )}
      </div>
      <CartShortcut />
    </div>
  );
}

/** One package: photo, price, what is inside it, quantity, a note, and the add bar. */
export function PackagePage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const params = useParams();
  const branchId = /^\d+$/.test(params.branchId ?? '') ? Number(params.branchId) : 0;
  const packageId = /^\d+$/.test(params.packageId ?? '') ? Number(params.packageId) : 0;
  const pkg = useBranchPackage(branchId, packageId);
  const carts = useCarts();
  const { addPackage } = useCartMutations();
  const toast = useToast();
  const navigate = useNavigate();
  const errorMessage = useErrorMessage();
  const [quantity, setQuantity] = useState(1);
  const [notes, setNotes] = useState('');

  if (!branchId || !packageId) return <NotFoundPage />;
  const header = <PageHeader title={t('packageDetailsTitle')} eyebrow={t('packageDetailsSubtitle')} back={true} />;
  if (pkg.isPending)
    return (
      <div className="mx-auto max-w-2xl">
        {header}
        <ListSkeleton rows={3} className="h-40" />
      </div>
    );
  if (pkg.isError) {
    const gone = isApiError(pkg.error) && pkg.error.status === 404;
    return (
      <div className="mx-auto max-w-2xl">
        {header}
        {gone ? (
          <EmptyState
            title={t('packageUnavailable')}
            action={
              <Link to={`/stores/${branchId}`} className="btn-primary">
                {t('packageBackToStore')}
              </Link>
            }
          />
        ) : (
          <ErrorState message={errorMessage(pkg.error)} onRetry={() => void pkg.refetch()} />
        )}
      </div>
    );
  }

  const p = pkg.data;
  const before = comparePrice(p);
  const inCart = unitsInCart(carts.data, branchId, p.id);
  const most = MAX_UNITS - inCart;
  const units = Math.min(quantity, Math.max(most, 1));
  const canAdd = p.is_available && most > 0;

  function submit() {
    const trimmed = notes.trim();
    addPackage.mutate(
      { branch_id: branchId, package_id: p.id, quantity: units, ...(trimmed ? { notes: trimmed } : {}) },
      {
        onSuccess: () => {
          setQuantity(1);
          setNotes('');
          toast.show(t('packageAdded'), 'success', { label: t('viewCart'), onClick: () => void navigate('/cart') });
        },
        onError: (e) => {
          toast.show(errorMessage(e), 'error');
          // Not what this page shows any more: read it again.
          if (isApiError(e) && (e.status === 404 || e.status === 409)) void pkg.refetch();
        },
      },
    );
  }

  return (
    <div className="mx-auto max-w-2xl">
      {header}
      <div className="relative -mt-10 flex flex-col gap-3 pb-4">
        <div className="relative aspect-[1/0.66] max-h-[340px] w-full overflow-hidden rounded-[20px]">
          <Img src={p.image_url} alt={p.name} icon="bag" className="size-full" />
          {p.savings_percent || p.savings_amount ? (
            <DiscountPill percent={p.savings_percent} amount={p.savings_amount} className="absolute start-3 bottom-3" />
          ) : null}
        </div>
        <section className="card rounded-[20px] p-4">
          <h2 className="text-xl leading-snug font-bold break-words">{p.name}</h2>
          {p.branch ? (
            <Link to={`/stores/${branchId}`} className="text-[13px] text-muted hover:text-primary">
              {p.branch.store.name} · {p.branch.name}
            </Link>
          ) : null}
          <p className="mt-2 flex flex-wrap items-baseline gap-x-2">
            <span className="text-xl font-bold text-accent">{priceText(p.price)}</span>
            {before ? <s className="text-sm text-muted">{priceText(before)}</s> : null}
          </p>
          {!p.is_available ? (
            <p className="mt-2 text-sm font-semibold text-danger">{p.unavailable_reason || t('packageUnavailable')}</p>
          ) : null}
          {p.description ? <p className="mt-2 text-sm whitespace-pre-line text-muted">{p.description}</p> : null}
        </section>
        <section className="card rounded-[20px] p-4">
          <h2 className="mb-3 font-bold">{t('packageContents')}</h2>
          <ul className="flex flex-col gap-3">
            {p.contents.map((c, i) => {
              const options = c.options.map((o) => localized(o.name, lang)).filter(Boolean);
              return (
                <li key={`${c.product_id ?? 'x'}-${i}`} className="flex items-center gap-3">
                  <Img
                    src={c.image_url}
                    thumb={c.image_thumb_url}
                    alt=""
                    icon="tag"
                    className="size-14 shrink-0 rounded-chip"
                  />
                  <span className="min-w-0 flex-1">
                    <span className="block text-sm font-semibold">
                      {t('packageContentLine', { quantity: c.quantity, name: localized(c.name, lang) })}
                    </span>
                    {options.length ? (
                      <span className="block text-[13px] text-muted">{options.join(t('listSeparator'))}</span>
                    ) : null}
                  </span>
                  {c.is_free ? (
                    <span className="shrink-0 rounded-[8px] bg-chip px-2 py-0.5 text-xs font-bold text-accent">
                      {t('packageFreeItem')}
                    </span>
                  ) : null}
                </li>
              );
            })}
          </ul>
        </section>
        {p.is_available ? (
          <section className="card flex flex-col gap-3 rounded-[20px] p-4">
            <div className="flex items-center justify-between gap-3">
              <span>
                <span className="block font-bold">{t('quantity')}</span>
                {inCart ? (
                  <span className="block text-[13px] text-muted">{t('packageInCart', { count: inCart })}</span>
                ) : null}
              </span>
              <Stepper value={units} onChange={setQuantity} min={1} max={Math.max(most, 1)} disabled={most <= 0} />
            </div>
            {most <= 0 ? <p className="text-sm font-semibold text-danger">{t('packageLimitReached')}</p> : null}
            <TextArea
              label={t('itemNotesHint')}
              value={notes}
              maxLength={255}
              rows={2}
              onChange={(e) => setNotes(e.target.value)}
            />
          </section>
        ) : null}
      </div>
      <AddToCartBar disabled={!canAdd} busy={addPackage.isPending} onClick={submit}>
        {p.is_available ? t('addToCart') : t('unavailable')}
      </AddToCartBar>
    </div>
  );
}
