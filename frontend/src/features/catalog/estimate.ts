import Big from 'big.js';
import type { Offer, OptionGroup, ProductSummary } from '@/shared/api/types';
import { isDecimalString, type Money, type Price } from '@/shared/money/money';
import type { OptionQuantities, Selection } from './options';

export interface EstimateContext {
  quantities?: OptionQuantities;
  productId?: number;
  branchId?: number;
  /** `GET offers`: the only place that states an offer's type and value. */
  offers?: readonly Offer[];
  /** No public offer applies when a PLUS discount applies to the order (the server's rule). */
  plusReplacesOffers?: boolean;
  /** Decimals of the currency (percentages are rounded half up to them). */
  decimals?: number;
}

/**
 * F21: the app's INFORMATIONAL total on the product page (product_total.dart), the way the server
 * prices a line: (price + options) × quantity, then the best public offer on the whole line (a
 * percentage includes the options; a fixed amount is per unit; never above the subtotal). Without a
 * usable entry in `GET offers` the price after the offer is used as sent. It is never sent anywhere:
 * the server prices the cart and the order. Null when the parts do not share one currency or an
 * amount is not a plain decimal (then nothing is shown).
 */
export function estimateTotal(
  product: Pick<ProductSummary, 'price' | 'offer'>,
  groups: readonly OptionGroup[],
  selection: Selection,
  quantity: number,
  context: EstimateContext = {},
): Money | null {
  if (!Number.isInteger(quantity) || quantity < 1 || !product.price) return null;
  const after = product.offer?.price_after_offer ?? null;
  const options: { price: Price; count: number }[] = [];
  for (const group of groups) {
    for (const id of selection[group.id] ?? []) {
      const option = group.options.find((o) => o.id === id);
      if (option?.price_delta) options.push({ price: option.price_delta, count: context.quantities?.[id] ?? 1 });
    }
  }
  const parts = [product.price, ...(after ? [after] : []), ...options.map((o) => o.price)];
  // One currency throughout: the display one only when every part has it.
  const display = parts.every((p) => p.display);
  const of = (p: Price): Money => (display && p.display ? p.display : p);
  const { currency } = of(product.price);
  if (parts.some((p) => of(p).currency !== currency || !isDecimalString(of(p).amount))) return null;
  const places = Math.max(...parts.map((p) => of(p).amount.split('.')[1]?.length ?? 0), context.decimals ?? 0);
  const num = (p: Price) => new Big(of(p).amount);
  const result = (value: Big): Money => ({ amount: value.toFixed(places), currency });

  const price = num(product.price);
  const extras = options.reduce((sum, o) => sum.plus(num(o.price).times(o.count)), new Big(0));
  const subtotal = price.plus(extras).times(quantity);
  if (!after || context.plusReplacesOffers) return result(subtotal);
  const asSent = num(after).plus(extras).times(quantity);
  if (extras.eq(0)) return result(asSent);

  const decimals = context.decimals ?? 2;
  const discount = (offer: Offer, line: Big, units: number): Big | null => {
    let value: Big;
    if (offer.discount_type === 'percent' && isDecimalString(offer.discount_value)) {
      value = line.times(new Big(offer.discount_value)).div(100).round(decimals, Big.roundHalfUp);
    } else if (offer.discount_type === 'fixed' && typeof offer.discount_value === 'object' && offer.discount_value) {
      const fixed = display ? offer.discount_value.display : offer.discount_value;
      if (!fixed || fixed.currency !== currency || !isDecimalString(fixed.amount)) return null;
      value = new Big(fixed.amount).times(units);
    } else return null;
    return value.gt(line) ? line : value;
  };

  const offers = context.offers ?? [];
  const current = offers.find((o) => o.id === product.offer?.id);
  // The list may be older than the product: used only if it gives the price the server just sent.
  const check = current ? discount(current, price, 1) : null;
  if (!check || !price.minus(check).round(decimals, Big.roundHalfUp).eq(num(after).round(decimals, Big.roundHalfUp)))
    return result(asSent);
  let best = new Big(0);
  for (const offer of offers) {
    if (offer.product?.id !== context.productId) continue;
    if (offer.branch && offer.branch.id !== context.branchId) continue;
    const value = discount(offer, subtotal, quantity);
    if (value?.gt(best)) best = value;
  }
  return result(subtotal.minus(best));
}
