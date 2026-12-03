import Big from 'big.js';

/**
 * WAFFRLI money — PRESENTATION ONLY (handoff 05 §1, 07 §16).
 *
 * - Amounts arrive as decimal strings in major units with a currency code.
 * - The server is the pricing authority: this module parses and FORMATS.
 *   It deliberately exports no add/multiply/discount helpers. Every total
 *   the customer sees comes verbatim from the server (cart `preview`,
 *   order `amounts`).
 * - SYP values are already NEW Syrian pounds: never ×100 or ÷100.
 * - Never use JS numbers for money (no parseFloat / Number()).
 */

export interface Money {
  /** Decimal string in major units, e.g. "15000", "8.00", "15.0000". */
  readonly amount: string;
  /** ISO code, e.g. "SYP", "USD". */
  readonly currency: string;
}

/** Display metadata for a currency (from GET currencies or an order's `currency`). */
export interface CurrencyInfo {
  readonly code: string;
  readonly symbol?: string | null;
  readonly decimals?: number | null;
}

export type MoneyLanguage = 'ar' | 'en';

const DECIMAL = /^-?\d+(\.\d+)?$/;
const ARABIC_SCRIPT = /[؀-ۿ]/;
const LRI = '⁦';
const PDI = '⁩';
const LRM = '‎';

/** Known symbols used when the server did not send currency metadata. */
const FALLBACK_SYMBOLS: Record<string, string> = { SYP: 'ل.س', USD: '$' };

/** Strictly parses a decimal string. Throws on anything else (never coerces). */
export function parseAmount(amount: string): Big {
  const trimmed = amount.trim();
  if (!DECIMAL.test(trimmed)) {
    throw new TypeError(`Not a decimal amount: ${JSON.stringify(amount)}`);
  }
  return new Big(trimmed);
}

export function isDecimalString(value: unknown): value is string {
  return typeof value === 'string' && DECIMAL.test(value.trim());
}

/** "1234567.5" -> "1,234,567.5" using Latin digits (both languages), no float conversion. */
function groupThousands(fixed: string): string {
  const negative = fixed.startsWith('-');
  const unsigned = negative ? fixed.slice(1) : fixed;
  const [int = '0', fraction] = unsigned.split('.');
  const grouped = int.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  return `${negative ? '-' : ''}${grouped}${fraction !== undefined ? `.${fraction}` : ''}`;
}

/**
 * The number part, following Flutter `formatMoney`:
 * SYP: round to `decimals` (default 2); a whole result shows 0 decimals.
 * Other currencies: always `decimals` (default 2).
 */
export function formatAmountNumber(amount: string, currency: string, decimals?: number | null): string {
  const places = decimals ?? 2;
  const rounded = parseAmount(amount).round(places, Big.roundHalfUp);
  if (currency.toUpperCase() === 'SYP' && rounded.eq(rounded.round(0, Big.roundDown))) {
    return groupThousands(rounded.toFixed(0));
  }
  return groupThousands(rounded.toFixed(places));
}

/**
 * Formats a server amount for display, wrapped in an LTR isolate so it reads
 * correctly inside Arabic text.
 *   SYP, ar  -> "ل.س 15,000"   (symbol visually left; LRM after the symbol)
 *   SYP, en  -> "15,000 SYP"
 *   USD      -> "$8.00"
 *   unknown  -> "12.50 XYZ"
 */
export function formatMoney(money: Money, language: MoneyLanguage, info?: CurrencyInfo | null): string {
  const code = money.currency.toUpperCase();
  const number = formatAmountNumber(money.amount, code, info?.decimals);
  const symbol = info?.symbol ?? FALLBACK_SYMBOLS[code] ?? null;

  let text: string;
  if (symbol && ARABIC_SCRIPT.test(symbol)) {
    // Arabic-script symbols (e.g. ل.س): symbol first in Arabic, code after in English.
    text = language === 'ar' ? `${symbol}${LRM} ${number}` : `${number} ${code}`;
  } else if (symbol && symbol.toUpperCase() !== code) {
    // Latin symbols ($, €): prefix, no space, in both languages.
    text = `${symbol}${number}`;
  } else {
    text = `${number} ${code}`;
  }
  return `${LRI}${text}${PDI}`;
}

/** Catalog price object `{amount, currency, display?}`: the display conversion is informational. */
export interface Price extends Money {
  readonly display?: Money | null;
}

/** `Price.shown = display ?? base` (05 §1.3 step 6). */
export function shownPrice(price: Price): Money {
  return price.display ?? price;
}
