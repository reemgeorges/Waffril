import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import type { Cart, CartItem, CartPreview } from '@/shared/api/types';
import { formatPercent, isPositive, ltr, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { ConfirmDialog } from '@/shared/ui/Dialog';
import { Icon } from '@/shared/ui/Icon';
import { EmptyState, Img, PageHeader, QueryView, SummaryRow, useErrorMessage } from '@/shared/ui/kit';
import { useToast } from '@/shared/ui/Toast';
import { Stepper } from '../catalog/pages';
import { cartBlocker, useCartMutations, useCarts, type CartBlocker } from './api';

/** F26/F27: one server cart per branch, grouped by store for display; each cart is its own order. */
export function CartPage() {
  const { t } = useTranslation();
  const carts = useCarts();
  return (
    <div className="mx-auto max-w-4xl">
      <QueryView
        query={carts}
        isEmpty={(list) => list.length === 0}
        empty={
          <>
            <PageHeader title={t('cartTitle')} />
            <EmptyState
              title={t('cartEmptyTitle')}
              body={t('cartEmptyBody')}
              action={
                <Link to="/stores" className="btn-primary">
                  {t('cartBrowse')}
                </Link>
              }
            />
          </>
        }
      >
        {(list) => {
          const groups = groupByStore(list);
          const first = list[0];
          return (
            <>
              <PageHeader
                title={t('cartTitle')}
                eyebrow={
                  list.length === 1 && first
                    ? t('cartEyebrowSingle', { store: first.branch.store.name, branch: first.branch.name })
                    : t('cartEyebrowMany', { count: list.length })
                }
              />
              <div className="flex flex-col gap-6">
                {groups.map((group) => (
                  <section key={group.storeId} aria-label={group.storeName} className="flex flex-col gap-4">
                    {group.carts.map((cart) => (
                      <CartCard key={cart.id} cart={cart} />
                    ))}
                  </section>
                ))}
              </div>
              <p className="mt-4 text-center text-sm text-muted">{t('cartPricesNote')}</p>
            </>
          );
        }}
      </QueryView>
    </div>
  );
}

function groupByStore(carts: Cart[]) {
  const map = new Map<number, { storeId: number; storeName: string; carts: Cart[] }>();
  for (const cart of carts) {
    const key = cart.branch.store.id;
    const entry = map.get(key) ?? { storeId: key, storeName: cart.branch.store.name, carts: [] };
    entry.carts.push(cart);
    map.set(key, entry);
  }
  return [...map.values()];
}

// eslint-disable-next-line react-refresh/only-export-components
export function blockerMessage(blocker: CartBlocker, cart: Cart, t: (k: string) => string): string | null {
  switch (blocker) {
    case 'unavailable':
      return t('blockerUnavailable');
    case 'issue':
      return cart.issue ?? t('blockerIssue');
    case 'notCovered':
      return t('blockerNotCovered');
    case 'minOrder':
      return t('blockerMinOrder');
    default:
      return null;
  }
}

function CartCard({ cart }: { cart: Cart }) {
  const { t } = useTranslation();
  const [clearing, setClearing] = useState(false);
  const { clear } = useCartMutations();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const blocker = cartBlocker(cart);
  const message = blockerMessage(blocker, cart, t);

  return (
    <article className="card overflow-hidden">
      <header className="flex items-center gap-3 border-b border-line p-4">
        <Img src={cart.branch.store.logo_url} alt="" className="size-12 rounded-chip" />
        <div className="min-w-0 flex-1">
          <h2 className="truncate font-bold">
            <Link to={`/stores/${cart.branch.id}`} className="hover:text-primary">
              {cart.branch.store.name}
            </Link>
          </h2>
          <p className="truncate text-sm text-muted">
            {cart.branch.name} · {t('cartGroupItems', { count: cart.items.reduce((n, i) => n + i.quantity, 0) })}
          </p>
        </div>
        <button type="button" className="btn-ghost text-danger" onClick={() => setClearing(true)}>
          {t('cartClear')}
        </button>
      </header>
      <ul className="divide-y divide-line">
        {cart.items.map((item) => (
          <CartLine key={item.id} item={item} />
        ))}
      </ul>
      <div className="border-t border-line bg-bg/50 p-4">
        {cart.preview ? <AmountSummary preview={cart.preview} /> : null}
        {message ? (
          <p role="alert" className="mt-3 rounded-chip bg-danger/10 p-3 text-sm font-semibold text-danger">
            {message}
          </p>
        ) : null}
        <div className="mt-4 flex flex-col gap-2 sm:flex-row sm:justify-end">
          <Link to={`/stores/${cart.branch.id}`} className="btn-secondary">
            {t('editCart')}
          </Link>
          {blocker ? (
            <button type="button" className="btn-primary" disabled>
              {t('cartCheckoutCta')}
            </button>
          ) : (
            <Link to={`/checkout/${cart.id}`} className="btn-primary">
              {t('cartCheckoutCta')}
            </Link>
          )}
        </div>
      </div>
      <ConfirmDialog
        open={clearing}
        onOpenChange={setClearing}
        title={t('cartClearTitle')}
        body={t('cartClearBody', { store: cart.branch.store.name })}
        confirmLabel={t('cartClear')}
        danger
        busy={clear.isPending}
        onConfirm={() =>
          clear.mutate(cart.id, {
            onSuccess: () => setClearing(false),
            onError: (e) => toast.show(errorMessage(e), 'error'),
          })
        }
      />
    </article>
  );
}

function CartLine({ item }: { item: CartItem }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const { setQuantity, removeItem } = useCartMutations();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const busy = setQuantity.isPending || removeItem.isPending;
  const currency = item.currency ?? null;
  const options = item.options.map((o) => (o.group ? `${o.group}: ${o.name}` : o.name)).join(t('listSeparator'));

  return (
    <li className={`flex gap-3 p-4 ${item.is_available ? '' : 'bg-danger/5'}`}>
      <Img src={item.image_url} alt="" icon="tag" className="size-16 shrink-0 rounded-chip" />
      <div className="flex min-w-0 flex-1 flex-col gap-1">
        <h3 className="font-semibold break-words">{item.name}</h3>
        {options ? <p className="text-sm text-muted">{options}</p> : null}
        {item.notes ? <p className="text-sm text-muted italic">“{item.notes}”</p> : null}
        {!item.is_available ? <p className="text-sm font-semibold text-danger">{t('cartUnavailableItem')}</p> : null}
        {item.unit_price && item.line_subtotal && currency ? (
          <p className="text-sm text-muted">
            {t('lineEquation', {
              quantity: ltr(String(item.quantity)),
              unit: money(item.unit_price, currency, lang),
              total: money(item.line_subtotal, currency, lang),
            })}
          </p>
        ) : null}
        {isPositive(item.offer_discount) && currency ? (
          <p className="text-sm text-accent">
            {t('lineOfferDiscount', { amount: money(item.offer_discount, currency, lang) })}
          </p>
        ) : null}
        <div className="mt-1 flex flex-wrap items-center justify-between gap-2">
          <Stepper
            value={item.quantity}
            min={1}
            max={99}
            disabled={busy}
            label={`${t('quantity')}: ${item.name}`}
            onChange={(quantity) =>
              setQuantity.mutate(
                { itemId: item.id, quantity },
                {
                  onSuccess: () => toast.show(t('cartQuantityUpdated')),
                  onError: (e) => toast.show(errorMessage(e) || t('cartUpdateFailed'), 'error'),
                },
              )
            }
          />
          <div className="flex items-center gap-2">
            {item.line_total && currency ? (
              <span className="font-bold">{money(item.line_total, currency, lang)}</span>
            ) : null}
            <button
              type="button"
              className="btn-ghost text-danger"
              aria-label={`${t('cartRemove')}: ${item.name}`}
              disabled={busy}
              onClick={() =>
                removeItem.mutate(item.id, {
                  onSuccess: () => toast.show(t('cartLineRemoved')),
                  onError: (e) => toast.show(errorMessage(e), 'error'),
                })
              }
            >
              <Icon name="trash" />
            </button>
          </div>
        </div>
      </div>
    </li>
  );
}

/**
 * Server preview, shown verbatim (handoff 05: never computed client-side).
 * `useFreeDelivery` picks the server's alternative quote when the customer declines free delivery.
 */
export function AmountSummary({ preview, useFreeDelivery }: { preview: CartPreview; useFreeDelivery?: boolean }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const c = preview.currency;
  const declined = preview.free_delivery_available && useFreeDelivery === false && preview.without_free_delivery;
  const quote = declined && preview.without_free_delivery ? preview.without_free_delivery : preview;
  const freeApplied = !declined && preview.free_delivery_applied;
  const percent = formatPercent(preview.plus_discount_percent);
  const deliveryPercent = formatPercent(quote.plus_delivery_discount_percent ?? null);
  return (
    <dl className="flex flex-col gap-1.5 text-sm">
      <SummaryRow label={t('subtotalLabel')} value={money(preview.subtotal, c, lang)} />
      {isPositive(preview.offer_discount) ? (
        <SummaryRow
          label={t('summaryDiscounts')}
          value={`− ${money(preview.offer_discount, c, lang)}`}
          tone="success"
        />
      ) : null}
      {isPositive(preview.plus_discount) ? (
        <SummaryRow
          label={percent ? t('summaryPlusPercent', { percent }) : t('summaryPlusStore')}
          value={`− ${money(preview.plus_discount, c, lang)}`}
          tone="success"
        />
      ) : null}
      {isPositive(quote.delivery_fee_original ?? null) && quote.delivery_fee_original !== quote.delivery_fee ? (
        <SummaryRow label={t('summaryDeliveryOriginal')} value={money(quote.delivery_fee_original ?? null, c, lang)} />
      ) : null}
      {isPositive(quote.plus_delivery_discount ?? null) ? (
        <SummaryRow
          label={
            deliveryPercent
              ? t('summaryPlusDeliveryDiscountPercent', { percent: deliveryPercent })
              : t('summaryPlusDeliveryDiscount')
          }
          value={`− ${money(quote.plus_delivery_discount ?? null, c, lang)}`}
          tone="success"
        />
      ) : null}
      {freeApplied ? (
        <SummaryRow label={t('summaryPlusFreeDelivery')} value={t('plusFreeDelivery')} tone="success" />
      ) : null}
      <SummaryRow label={t('summaryDelivery')} value={money(quote.delivery_fee, c, lang)} />
      <div className="my-1 border-t border-line" />
      <SummaryRow label={t('summaryExpectedTotal')} value={money(quote.total, c, lang)} strong />
    </dl>
  );
}
