import { describe, expect, it } from 'vitest';
import type { Cart, CartPackageLine } from '@/shared/api/types';
import { cartBlocker, cartLineCount, cartUnits } from './api';

const line = (overrides: Partial<CartPackageLine> = {}): CartPackageLine => ({
  id: 1,
  package_id: 7,
  name: 'Family box',
  image_url: null,
  quantity: 2,
  notes: null,
  is_available: true,
  unavailable_reason: null,
  contents: [{ product_id: 3, name: 'Wrap', quantity: 2, is_free: false, options: [] }],
  currency: 'SYP',
  unit_price: '500.00',
  line_total: '1000.00',
  ...overrides,
});

const cart = (packages: CartPackageLine[]): Cart => ({
  id: 1,
  branch: { id: 1, name: 'Main', store: { id: 1, name: 'Store' } } as Cart['branch'],
  items: [],
  packages,
  preview: {
    currency: 'SYP',
    subtotal: '1000.00',
    offer_discount: '0.00',
    plus_discount: '0.00',
    plus_discount_percent: null,
    delivery_fee: '0.00',
    total: '1000.00',
    delivery_covered: true,
    meets_min_order: true,
  } as Cart['preview'],
  issue: null,
});

describe('package-only carts (2026-12-23)', () => {
  it('counts package lines and units', () => {
    expect(cartLineCount(cart([line()]))).toBe(1);
    expect(cartUnits(cart([line({ quantity: 3 })]))).toBe(3);
  });

  it('is not empty and blocks checkout when a package is unavailable', () => {
    expect(cartBlocker(cart([line()]))).toBeNull();
    expect(cartBlocker(cart([line({ is_available: false })]))).toBe('unavailable');
    expect(cartBlocker(cart([]))).toBe('empty');
  });
});
