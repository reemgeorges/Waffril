#!/usr/bin/env node
// Converts the Flutter ARB copy (resources/l10n/app_{ar,en}.arb, the copy
// source of truth: never retranslated here) into i18next resources at
// src/shared/i18n/locales/{ar,en}/app.json. ARB metadata keys ("@key",
// "@@locale") are dropped; ICU messages are kept verbatim (i18next-icu).
//   node scripts/arb-to-json.mjs           write the JSON files
//   node scripts/arb-to-json.mjs --check   fail if they are out of date
import { readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const check = process.argv.includes('--check');
const locales = ['ar', 'en'];

const converted = Object.fromEntries(
  locales.map((locale) => {
    const arb = JSON.parse(readFileSync(join(root, 'resources/l10n', `app_${locale}.arb`), 'utf8'));
    const messages = Object.fromEntries(
      Object.keys(arb)
        .filter((key) => !key.startsWith('@'))
        .sort()
        .map((key) => [key, arb[key]]),
    );
    return [locale, messages];
  }),
);

const [ar, en] = [Object.keys(converted.ar), Object.keys(converted.en)];
const missing = [
  ...ar.filter((k) => !en.includes(k)).map((k) => `en lacks ${k}`),
  ...en.filter((k) => !ar.includes(k)).map((k) => `ar lacks ${k}`),
];
if (missing.length) {
  console.error(`ARB files disagree:\n${missing.join('\n')}`);
  process.exit(1);
}

let stale = 0;
for (const locale of locales) {
  const target = join(root, 'src/shared/i18n/locales', locale, 'app.json');
  const body = `${JSON.stringify(converted[locale], null, 2)}\n`;
  if (check) {
    let current = '';
    try {
      current = readFileSync(target, 'utf8');
    } catch {
      // missing file counts as stale
    }
    if (current !== body) {
      console.error(`${target} is out of date: run npm run i18n:sync`);
      stale++;
    }
  } else {
    writeFileSync(target, body);
  }
}
if (stale) process.exit(1);
console.log(check ? `i18n: ${ar.length} keys per locale, in sync.` : `i18n: wrote ${ar.length} keys per locale.`);
