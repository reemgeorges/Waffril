import { IntlMessageFormat } from 'intl-messageformat';

/**
 * Minimal i18next `i18nFormat` module that formats ARB/ICU messages with
 * `intl-messageformat` (plurals, selects, `{name}` arguments).
 *
 * Replaces `i18next-icu`, whose default import of intl-messageformat fails
 * under Node ESM (tests, SSR tooling). Numbers inside messages use Latin
 * digits in both languages, like the app (handoff 05 §1.3).
 */
const cache = new Map<string, IntlMessageFormat>();

function icuLocale(lng: string): string {
  return `${lng}-u-nu-latn`;
}

export const icuFormat = {
  type: 'i18nFormat' as const,
  init() {},
  parse(res: unknown, options: Record<string, unknown>, lng: string, ns: string, key: string): unknown {
    if (typeof res !== 'string' || !res.includes('{')) return res;
    const cacheKey = `${lng}\u0000${ns}\u0000${key}\u0000${res}`;
    let format = cache.get(cacheKey);
    try {
      if (!format) {
        format = new IntlMessageFormat(res, icuLocale(lng), undefined, { ignoreTag: true });
        cache.set(cacheKey, format);
      }
      return format.format(options as Record<string, string | number | boolean | Date | null | undefined>);
    } catch {
      // A missing argument or bad message must not crash the page: show the raw copy.
      return res;
    }
  },
  addLookupKeys(finalKeys: string[]) {
    return finalKeys;
  },
};
