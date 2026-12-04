import type { OptionGroup, ProductSummary } from '@/shared/api/types';
import { fixtures } from '@/test/fixtures';
import { estimateTotal } from './estimate';

const product = fixtures.product.product as unknown as ProductSummary & { option_groups: OptionGroup[] };
const groups = product.option_groups;

describe('estimateTotal (informational only)', () => {
  it('adds the selected option deltas to the unit price and multiplies by quantity', () => {
    // 325.00 + Tannour 13.00 + Garlic 32.50 = 370.50; × 2
    expect(estimateTotal(product, groups, { 1: [2], 2: [3] }, 2)).toEqual({ amount: '741.00', currency: 'SYP' });
    expect(estimateTotal(product, groups, { 1: [1] }, 1)).toEqual({ amount: '325.00', currency: 'SYP' });
  });

  it('uses the offer price when there is one', () => {
    const onOffer = { ...product, offer: { price_after_offer: { amount: '300.00', currency: 'SYP' } } };
    expect(estimateTotal(onOffer, groups, {}, 3)).toEqual({ amount: '900.00', currency: 'SYP' });
  });

  it('shows nothing when currencies differ or the quantity is invalid', () => {
    const mixed = { ...product, price: { amount: '2.00', currency: 'USD' } };
    expect(estimateTotal(mixed, groups, { 1: [2] }, 1)).toBeNull();
    expect(estimateTotal(product, groups, {}, 0)).toBeNull();
  });
});
