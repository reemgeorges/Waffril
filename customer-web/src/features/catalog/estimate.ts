import Big from 'big.js';
import type { OptionGroup, ProductSummary } from '@/shared/api/types';
import { isDecimalString, shownPrice, type Money } from '@/shared/money/money';
import type { Selection } from './options';

/**
 * F21: the app's INFORMATIONAL estimate on the product page,
 * `(unit or offer price + selected option deltas) × quantity`, labelled as an
 * estimate. It is never sent anywhere: the server prices the cart and the cart
 * shows the server's line total. Returns null when the parts do not share one
 * currency or an amount is not a plain decimal (then nothing is shown).
 */
export function estimateTotal(
  product: Pick<ProductSummary, 'price' | 'offer'>,
  groups: readonly OptionGroup[],
  selection: Selection,
  quantity: number,
): Money | null {
  const unit = shownPrice(product.offer?.price_after_offer ?? product.price);
  const parts: Money[] = [unit];
  for (const group of groups) {
    for (const id of selection[group.id] ?? []) {
      const option = group.options.find((o) => o.id === id);
      if (option?.price_delta) parts.push(shownPrice(option.price_delta));
    }
  }
  if (!Number.isInteger(quantity) || quantity < 1) return null;
  if (parts.some((p) => p.currency !== unit.currency || !isDecimalString(p.amount))) return null;
  const decimals = Math.max(...parts.map((p) => p.amount.split('.')[1]?.length ?? 0));
  const sum = parts.reduce((acc, p) => acc.plus(new Big(p.amount)), new Big(0)).times(quantity);
  return { amount: sum.toFixed(decimals), currency: unit.currency };
}
