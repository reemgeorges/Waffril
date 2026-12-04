import { formatAmountNumber, formatMoney, isDecimalString, parseAmount, shownPrice } from './money';
import * as moneyModule from './money';

/** Visible text without the bidi control characters. */
const visible = (s: string) => s.replace(/[⁦⁩‎]/g, '');

describe('money formatting (handoff 05 §1.3 vectors)', () => {
  it('formats new SYP in Arabic with the symbol first', () => {
    const out = formatMoney({ amount: '15000', currency: 'SYP' }, 'ar', {
      code: 'SYP',
      symbol: 'ل.س',
      decimals: 2,
    });
    expect(visible(out)).toBe('ل.س 15,000');
    expect(out.startsWith('⁦') && out.endsWith('⁩')).toBe(true); // LTR isolate
    expect(out).toContain('ل.س‎'); // LRM right after the symbol
  });

  it('formats SYP in English with the code after', () => {
    expect(visible(formatMoney({ amount: '15000', currency: 'SYP' }, 'en'))).toBe('15,000 SYP');
  });

  it('shows SYP qirsh only when there is a fraction', () => {
    expect(visible(formatMoney({ amount: '15000.5', currency: 'SYP' }, 'en'))).toBe('15,000.50 SYP');
    expect(visible(formatMoney({ amount: '15000.5000', currency: 'SYP' }, 'ar'))).toBe('ل.س 15,000.50');
    expect(visible(formatMoney({ amount: '15000.0000', currency: 'SYP' }, 'ar'))).toBe('ل.س 15,000');
  });

  it('formats USD with a Latin symbol and fixed decimals in both languages', () => {
    expect(visible(formatMoney({ amount: '8', currency: 'USD' }, 'en'))).toBe('$8.00');
    expect(
      visible(formatMoney({ amount: '8', currency: 'USD' }, 'ar', { code: 'USD', symbol: '$', decimals: 2 })),
    ).toBe('$8.00');
  });

  it('never converts SYP denominations (no ×100 / ÷100)', () => {
    expect(visible(formatMoney({ amount: '36000', currency: 'SYP' }, 'en'))).toBe('36,000 SYP');
    expect(visible(formatMoney({ amount: '0.25', currency: 'SYP' }, 'en'))).toBe('0.25 SYP');
  });

  it('handles 4-decimal strings, large values and negatives exactly', () => {
    expect(formatAmountNumber('12345678901234.5678', 'USD', 2)).toBe('12,345,678,901,234.57');
    expect(formatAmountNumber('-1500.0000', 'SYP', 2)).toBe('-1,500');
    expect(formatAmountNumber('0.005', 'USD', 2)).toBe('0.01'); // half-up
  });

  it('falls back to "number code" for unknown currencies', () => {
    expect(visible(formatMoney({ amount: '12.5', currency: 'XYZ' }, 'ar'))).toBe('12.50 XYZ');
  });

  it('uses the display conversion only for display', () => {
    expect(shownPrice({ amount: '4.00', currency: 'USD', display: { amount: '52000', currency: 'SYP' } })).toEqual({
      amount: '52000',
      currency: 'SYP',
    });
    expect(shownPrice({ amount: '4.00', currency: 'USD', display: null })).toEqual({
      amount: '4.00',
      currency: 'USD',
      display: null,
    });
  });

  it('rejects non-decimal input instead of coercing', () => {
    expect(() => parseAmount('12,000')).toThrow(TypeError);
    expect(() => parseAmount('1e3')).toThrow(TypeError);
    expect(() => parseAmount('')).toThrow(TypeError);
    expect(isDecimalString('15.0000')).toBe(true);
    expect(isDecimalString(15)).toBe(false);
  });

  it('exposes no pricing arithmetic (the server is the pricing authority)', () => {
    const exported = Object.keys(moneyModule).sort();
    expect(exported).toEqual(['formatAmountNumber', 'formatMoney', 'isDecimalString', 'parseAmount', 'shownPrice']);
  });
});
