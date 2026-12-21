/**
 * Phone normalisation matching the server (`PhoneNumber::normalize`, default
 * country 963) and the E.164 rule `^\+[1-9]\d{6,14}$` (handoff 04 E01).
 * The app sends an already-normalised value; so does the website.
 */
export const DEFAULT_DIAL_CODE = '963';
export const E164 = /^\+[1-9]\d{6,14}$/;

/** Returns the E.164 phone, or null when it cannot be valid. */
export function normalizePhone(input: string, dialCode: string = DEFAULT_DIAL_CODE): string | null {
  // Map Arabic-Indic and Eastern Arabic-Indic digits to Latin.
  const latin = input
    .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
    .replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x06f0));
  const trimmed = latin.trim();
  const international = trimmed.startsWith('+') || trimmed.startsWith('00');
  let digits = trimmed.replace(/\D/g, '');
  if (!digits) return null;

  let e164: string;
  if (international) {
    if (trimmed.startsWith('00')) digits = digits.slice(2);
    e164 = `+${digits}`;
  } else if (digits.startsWith(dialCode) && digits.length > dialCode.length + 7) {
    // Typed with the country code but no "+" (e.g. 963912345678).
    e164 = `+${digits}`;
  } else {
    e164 = `+${dialCode}${digits.replace(/^0+/, '')}`;
  }
  return E164.test(e164) ? e164 : null;
}

/** 2026-12-20: customer and driver logins accept Syrian mobile numbers only (+9639XXXXXXXX). */
export const SYRIAN_MOBILE = /^\+9639\d{8}$/;

/**
 * "0912 345 678", "912345678", "+963 912…", "00963912…" and "963912…" → "+963912345678".
 * Landlines ("011…"), numbers with a digit missing or extra and any other country → null,
 * matching the server (`PhoneNumber::syrianMobile`).
 */
export function normalizeSyrianMobile(input: string): string | null {
  const latin = input
    .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
    .replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x06f0))
    .trim();
  if (!/^\+?[\d\s\-().\u200e\u200f]+$/.test(latin)) return null;
  const digits = latin.replace(/\D/g, '');
  let national: string | null;
  if (latin.startsWith('+')) national = digits.startsWith('963') ? digits.slice(3) : null;
  else if (digits.startsWith('00')) national = digits.slice(2).startsWith('963') ? digits.slice(5) : null;
  else if (digits.length === 12 && digits.startsWith('9639')) national = digits.slice(3);
  else national = digits.startsWith('0') ? digits.slice(1) : digits;
  if (national === null || !/^9\d{8}$/.test(national)) return null;
  return `+963${national}`;
}
