import type { TFunction } from 'i18next';
import type { LocalizedText } from '../api/types';
import { formatMoney, type CurrencyInfo, type MoneyLanguage } from '../money/money';

/** Picks the UI language, then English, then any non-empty value (handoff 04 §7). */
export function localized(value: LocalizedText | undefined, language: string): string {
  if (value === null || value === undefined) return '';
  if (typeof value === 'string') return value;
  const preferred = language === 'ar' ? value.ar : value.en;
  return preferred || value.en || value.ar || '';
}

const LRI = '⁦';
const PDI = '⁩';

/** Phone numbers, codes and order numbers always read LTR, also inside Arabic. */
export function ltr(text: string): string {
  return `${LRI}${text}${PDI}`;
}

function locale(language: string): string {
  // Latin digits in both languages, as money is formatted.
  return language === 'ar' ? 'ar-SY-u-nu-latn' : 'en-GB';
}

export function formatDateTime(iso: string | null | undefined, language: string): string {
  if (!iso) return '';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  return new Intl.DateTimeFormat(locale(language), { dateStyle: 'medium', timeStyle: 'short' }).format(date);
}

export function formatDate(iso: string | null | undefined, language: string): string {
  if (!iso) return '';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  return new Intl.DateTimeFormat(locale(language), { dateStyle: 'medium' }).format(date);
}

export function formatTime(iso: string | null | undefined, language: string): string {
  if (!iso) return '';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  return new Intl.DateTimeFormat(locale(language), { timeStyle: 'short' }).format(date);
}

/** "HH:MM:SS" opening hour -> "HH:MM". */
export function formatClock(value: string): string {
  return value.slice(0, 5);
}

export function weekdayName(dayOfWeek: number, language: string): string {
  // Laravel day_of_week: 0 = Sunday … 6 = Saturday. 2023-01-01 was a Sunday.
  const date = new Date(Date.UTC(2023, 0, 1 + (dayOfWeek % 7)));
  return new Intl.DateTimeFormat(locale(language), { weekday: 'long', timeZone: 'UTC' }).format(date);
}

/** "15.0000" -> "15%" (percent values are 4-dp strings; presentation only). */
export function formatPercent(value: string | number | null | undefined): string {
  if (value === null || value === undefined || value === '') return '';
  const text = String(value);
  if (!/^-?\d+(\.\d+)?$/.test(text)) return '';
  const trimmed = text.includes('.') ? text.replace(/0+$/, '').replace(/\.$/, '') : text;
  return ltr(`${trimmed}%`);
}

/** Money in a given currency code; empty for null amounts (never computed). */
export function money(
  amount: string | null | undefined,
  currency: string | null | undefined,
  language: string,
  info?: CurrencyInfo | null,
): string {
  if (amount === null || amount === undefined || !currency) return '';
  try {
    return formatMoney({ amount, currency }, (language === 'en' ? 'en' : 'ar') as MoneyLanguage, info);
  } catch {
    return '';
  }
}

/** True for a decimal string greater than zero (display decisions only). */
export function isPositive(amount: string | null | undefined): boolean {
  return typeof amount === 'string' && /^\d*\.?\d+$/.test(amount) && /[1-9]/.test(amount);
}

/** "15.0000" -> "15" (for copy that adds its own % sign). */
export function percentNumber(value: string | number | null | undefined): string {
  if (value === null || value === undefined || value === '') return '';
  const text = String(value);
  if (!/^-?\d+(\.\d+)?$/.test(text)) return '';
  return text.includes('.') ? text.replace(/0+$/, '').replace(/\.$/, '') : text;
}

/** "38m 33s" / "38 دقيقة و33 ثانية": a readable wait, never raw seconds (as in the app). Rounds up. */
export function durationLabel(t: TFunction, seconds: number): string {
  const total = seconds <= 0 ? 0 : Math.ceil(seconds);
  const h = Math.floor(total / 3600);
  const m = Math.floor((total % 3600) / 60);
  const s = total % 60;
  if (h > 0) return m === 0 ? t('durationHours', { h }) : t('durationHoursMinutes', { h, m });
  if (m > 0) return s === 0 ? t('durationMinutes', { m }) : t('durationMinutesSeconds', { m, s });
  return t('durationSeconds', { s });
}

/** "Just now", "5 minutes ago"… as the app's relativeTime; a time in the future reads "just now". */
export function relativeTime(t: TFunction, iso: string, now: number): string {
  const minutes = Math.floor((now - new Date(iso).getTime()) / 60_000);
  const hours = Math.floor(minutes / 60);
  const days = Math.floor(hours / 24);
  if (Number.isNaN(minutes)) return '';
  if (minutes < 1) return t('timeJustNow');
  if (hours < 1) return t('timeMinutesAgo', { count: minutes });
  if (days < 1) return t('timeHoursAgo', { count: hours });
  if (days < 7) return t('timeDaysAgo', { count: days });
  if (days < 30) return t('timeWeeksAgo', { count: Math.floor(days / 7) });
  if (days < 365) return t('timeMonthsAgo', { count: Math.floor(days / 30) });
  return t('timeYearsAgo', { count: Math.floor(days / 365) });
}
