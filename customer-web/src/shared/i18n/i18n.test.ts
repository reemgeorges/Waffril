import arApp from './locales/ar/app.json';
import arWeb from './locales/ar/web.json';
import enApp from './locales/en/app.json';
import enWeb from './locales/en/web.json';
import { parse, TYPE, type MessageFormatElement } from '@formatjs/icu-messageformat-parser';
import { currentLanguage, directionOf, i18n, initI18n, setLanguage } from './index';

/** Argument names used by an ICU message (plural/select branches included). */
function argumentNames(elements: MessageFormatElement[], out = new Set<string>()): Set<string> {
  for (const el of elements) {
    if ('value' in el && typeof el.value === 'string' && el.type !== TYPE.literal) out.add(el.value);
    if ('options' in el) for (const option of Object.values(el.options)) argumentNames(option.value, out);
    if ('children' in el) argumentNames(el.children, out);
  }
  return out;
}

describe('i18n resources', () => {
  it('has identical key sets in Arabic and English', () => {
    expect(Object.keys(arApp).sort()).toEqual(Object.keys(enApp).sort());
    expect(Object.keys(arWeb).sort()).toEqual(Object.keys(enWeb).sort());
  });

  it('does not let web-only strings shadow the app copy', () => {
    const clash = Object.keys(enWeb).filter((k) => k in enApp);
    expect(clash).toEqual([]);
  });

  it('keeps ICU placeholders identical across languages', () => {
    const placeholders = (s: string) => [...argumentNames(parse(s, { ignoreTag: true }))].sort();
    const en = { ...enApp, ...enWeb } as Record<string, string>;
    const ar = { ...arApp, ...arWeb } as Record<string, string>;
    const mismatched = Object.keys(en).filter(
      (k) => JSON.stringify(placeholders(en[k]!)) !== JSON.stringify(placeholders(ar[k]!)),
    );
    expect(mismatched).toEqual([]);
  });
});

describe('i18n runtime', () => {
  it('defaults to Arabic RTL and switches to English LTR', async () => {
    localStorage.clear();
    initI18n();
    expect(currentLanguage()).toBe('ar');
    expect(document.documentElement.dir).toBe('rtl');
    expect(document.documentElement.lang).toBe('ar');
    expect(i18n.t('navHome')).toBe('الرئيسية');

    await setLanguage('en');
    expect(document.documentElement.dir).toBe('ltr');
    expect(i18n.t('navHome')).toBe('Home');
    expect(i18n.t('footerRights', { year: 2026 })).toBe('© 2026 WAFFRLI. All rights reserved.');
    expect(localStorage.getItem('waffrli.language')).toBe('en');
    await setLanguage('ar');
  });

  it('formats ICU plurals with Latin digits in Arabic', () => {
    expect(i18n.t('footerRights', { year: 2026 })).toContain('2026');
  });

  it('maps languages to directions', () => {
    expect(directionOf('ar')).toBe('rtl');
    expect(directionOf('en')).toBe('ltr');
  });
});
