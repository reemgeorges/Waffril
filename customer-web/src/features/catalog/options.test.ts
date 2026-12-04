import type { OptionGroup } from '@/shared/api/types';
import { firstUnmetGroup, initialSelection, toCartOptions, toggleOption } from './options';

const price = { amount: '0', currency: 'SYP' };
const bread: OptionGroup = {
  id: 1,
  name: 'Bread',
  min_select: 1,
  max_select: 1,
  options: [
    { id: 10, name: 'Saj', price_delta: price, is_available: false },
    { id: 11, name: 'Tannour', price_delta: price },
    { id: 12, name: 'Pita', price_delta: price },
  ],
};
const size: OptionGroup = {
  id: 2,
  name: 'Size',
  min_select: 0,
  max_select: 1,
  options: [{ id: 20, name: 'L', price_delta: price }],
};
const extras: OptionGroup = {
  id: 3,
  name: 'Extras',
  min_select: 1,
  max_select: 2,
  options: [
    { id: 30, name: 'a', price_delta: price },
    { id: 31, name: 'b', price_delta: price },
    { id: 32, name: 'c', price_delta: price },
  ],
};

describe('product options', () => {
  it('pre-selects the first available option of required single groups only', () => {
    expect(initialSelection([bread, size, extras])).toEqual({ 1: [11], 2: [], 3: [] });
  });

  it('keeps a required radio selected, lets an optional one be cleared, ignores unavailable', () => {
    let s = initialSelection([bread, size]);
    s = toggleOption(s, bread, 11);
    expect(s[1]).toEqual([11]);
    s = toggleOption(s, bread, 12);
    expect(s[1]).toEqual([12]);
    s = toggleOption(s, bread, 10);
    expect(s[1]).toEqual([12]);
    s = toggleOption(s, size, 20);
    expect(s[2]).toEqual([20]);
    s = toggleOption(s, size, 20);
    expect(s[2]).toEqual([]);
  });

  it('caps multi-choice at max_select and reports the first unmet group', () => {
    let s = initialSelection([bread, extras]);
    expect(firstUnmetGroup([bread, extras], s)?.id).toBe(3);
    s = toggleOption(s, extras, 30);
    s = toggleOption(s, extras, 31);
    s = toggleOption(s, extras, 32);
    expect(s[3]).toEqual([30, 31]);
    expect(firstUnmetGroup([bread, extras], s)).toBeNull();
    expect(toCartOptions(s)).toEqual([
      { id: 11, quantity: 1 },
      { id: 30, quantity: 1 },
      { id: 31, quantity: 1 },
    ]);
  });
});
