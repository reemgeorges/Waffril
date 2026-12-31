import Big from 'big.js';
import type { Cart, PlusPlan } from '@/shared/api/types';
import { formatPercent } from '@/shared/format/format';

/**
 * What PLUS would take off this cart at its store, computed as the server does for a member
 * (OrderPricingService::plusDiscount) and as the app shows it: the store's own rate on the
 * merchandise subtotal, with the listed plan's cap and minimum when it carries that same rate.
 * Null when it cannot be said exactly, and always with a package in the cart.
 */
export function plusPotential(
  cart: Cart,
  storePercent: string | number | null,
  plan: PlusPlan | null,
  decimals: number,
): { amount: string; percent: string } | null {
  const preview = cart.preview;
  if (!preview || cart.packages?.length || storePercent === null) return null;
  let rate = new Big(storePercent);
  if (rate.lte(0)) return null;
  if (rate.gt(100)) rate = new Big(100);
  const subtotal = new Big(preview.subtotal);
  if (subtotal.lte(0)) return null;
  const listed = plan?.store_benefits.find((b) => b.store.id === cart.branch.store.id);
  const rule = listed?.discount_type === 'percent' && rate.eq(listed.discount_value) ? listed : null;
  const bounded = Boolean(rule && (rule.max_discount ?? rule.min_order) !== null);
  if (bounded && plan?.currency !== preview.currency) return null;
  if (rule?.min_order && subtotal.lt(rule.min_order)) return null;
  let discount = subtotal.times(rate).div(100).round(decimals, Big.roundHalfUp);
  if (rule?.max_discount && discount.gt(rule.max_discount)) discount = new Big(rule.max_discount);
  if (discount.gt(subtotal)) discount = subtotal;
  return discount.lte(0) ? null : { amount: discount.toString(), percent: formatPercent(rate.toString()) };
}
