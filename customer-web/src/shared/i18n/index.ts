import i18n from 'i18next';
import { icuFormat } from './icu-format';
import { initReactI18next } from 'react-i18next';
import arApp from './locales/ar/app.json';
import arWeb from './locales/ar/web.json';
import enApp from './locales/en/app.json';
import enWeb from './locales/en/web.json';

/**
 * Arabic is the default (as in the app). Strings come from the app's ARB
 * files (generated `app.json`, never retranslated) plus a small set of
 * web-only strings (`web.json`). ICU syntax is kept as-is.
 */
export const LANGUAGES = ['ar', 'en'] as const;
export type Language = (typeof LANGUAGES)[number];
export const DEFAULT_LANGUAGE: Language = 'ar';
const STORAGE_KEY = 'waffrli.language';

export function isLanguage(value: unknown): value is Language {
  return value === 'ar' || value === 'en';
}

export function directionOf(language: Language): 'rtl' | 'ltr' {
  return language === 'ar' ? 'rtl' : 'ltr';
}

/** Saved preference (a UI preference only; never anything sensitive). */
export function storedLanguage(): Language {
  try {
    const saved = localStorage.getItem(STORAGE_KEY);
    return isLanguage(saved) ? saved : DEFAULT_LANGUAGE;
  } catch {
    return DEFAULT_LANGUAGE;
  }
}

function applyToDocument(language: Language): void {
  document.documentElement.lang = language;
  document.documentElement.dir = directionOf(language);
}

export async function setLanguage(language: Language): Promise<void> {
  try {
    localStorage.setItem(STORAGE_KEY, language);
  } catch {
    // private mode: keep the in-memory choice
  }
  applyToDocument(language);
  await i18n.changeLanguage(language);
}

export function currentLanguage(): Language {
  return isLanguage(i18n.language) ? i18n.language : DEFAULT_LANGUAGE;
}

export function initI18n(language: Language = storedLanguage()) {
  applyToDocument(language);
  if (i18n.isInitialized) {
    void i18n.changeLanguage(language);
    return i18n;
  }
  void i18n
    .use(icuFormat)
    .use(initReactI18next)
    .init({
      lng: language,
      fallbackLng: DEFAULT_LANGUAGE,
      supportedLngs: LANGUAGES,
      resources: {
        ar: { translation: { ...arApp, ...arWeb } },
        en: { translation: { ...enApp, ...enWeb } },
      },
      interpolation: { escapeValue: false }, // React escapes
      returnNull: false,
      initAsync: false,
    });
  return i18n;
}

export { i18n };
