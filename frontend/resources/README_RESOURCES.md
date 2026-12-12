# WAFFRLI web handoff — supporting resources

Copied unchanged (same filenames and relative paths) from the Flutter customer app repository (`waffrli_customer`) on 2026-12-03. Nothing here contains API keys, tokens, private keys, environment files or customer data (scanned before packaging). Backend URLs, Reverb keys and the OpenAPI file are **not** included.

## Contents

| Path | What | Used by (Flutter) | Licence / usage |
|---|---|---|---|
| `assets/fonts/cairo/Cairo-{Regular,Medium,SemiBold,Bold}.ttf`, `OFL.txt` | Cairo font, weights 400/500/600/700 | all text (`pubspec.yaml` `fonts:`) | **SIL Open Font License 1.1** (full text in `OFL.txt`; "Copyright 2009 The Cairo Project Authors"). Free to use, embed and self-host in the website; keep `OFL.txt` with the fonts; do not sell the fonts alone. |
| `assets/fonts/noto_kufi_arabic/NotoKufiArabic-{Regular,Medium,SemiBold}.ttf`, `OFL.txt`, `README.txt` | Noto Kufi Arabic, weights 400/500/600 (700 maps to SemiBold) | the Arabic UI (`AppTheme.kufiFamily`) | **SIL Open Font License 1.1** (official Noto Project release; keep `OFL.txt` with the fonts). Added 2026-12-12 from the current app. |
| `assets/brand/waffrli_mark.png` (+ `2.0x/`, `3.0x/`) | WAFFRLI logo mark, three densities | splash/headers | **WAFFRLI proprietary brand asset.** Use only for the WAFFRLI customer website. Do not redraw or alter; ask the owner for an SVG/vector master if you need one. |
| `assets/icons/*.svg` (31 files) | custom UI icons: bottom-nav icons, bell, heart, search, location marker, tracking-step icons, hero arcs/decorations, cart/CTA, info, truck, star | UI | Exported project assets (design source: the WAFFRLI Figma file). **Treat as WAFFRLI proprietary**; provenance of individual icons is not recorded in the repo — confirm with the owner before redistributing outside the project. The rest of the UI uses Material icons (Apache-2.0) which are not included. |
| `assets/images/auth/{login,otp}_{light,dark}.webp` | auth artwork bands (Login, OTP; light and dark) | auth screens | **WAFFRLI proprietary artwork**; website use only. Do not crop, recolour or redraw. |
| `assets/images/auth_hero_sprite.png` | the Figma hero sprite; the *Complete profile* artwork is a crop of it | Register (light) | **WAFFRLI proprietary**; the app crops it with Figma offsets (see `lib/features/auth/presentation/widgets/auth_scaffold.dart`: `AuthHero.profile` = left offset 2.3606 × width, top −0.185 × height, sprite size 3.4808 w × 2.715 h of a 390×375 hero). Ask for a pre-cropped export if easier. |
| `assets/images/onboarding/webp/onboarding_{1,2,3}.webp` | three onboarding food photos | onboarding slides | **Provenance and licence not recorded in the repository** (stock/commissioned/generated unknown). Confirm with the owner before using on the public website. |
| `l10n/app_ar.arb`, `l10n/app_en.arb` | all UI strings, 579 keys each (synced from the app's current ARB on 2026-12-11), ICU placeholders (`{phone}`, `{time}`, `{city}`, `{amount}`…); `@key` entries are metadata | `lib/core/l10n/arb/` | **WAFFRLI proprietary copy.** Reuse; do not retranslate. Arabic is Modern Standard in recent screens. Some keys are mobile-only (push, permissions, Android) — skip those. Plurals/ICU syntax must be converted for your i18n library. |

## Not included on purpose
* `assets/images/onboarding/*.png` (original uncompressed photos; unversioned working files) — the `.webp` set above is what the app ships.
* Any `env/*.json`, `google-services.json`, keystores, `key.properties`, `.env*`, Firebase files, OpenAPI/Postman files (these belong to the backend/mobile owners; request them directly).
* Product/store images: they come from the API at runtime.

## Usage notes
* These resources are for building the WAFFRLI customer website only.
* Re-export images for the web (responsive sizes, WebP/AVIF) but keep the originals' colours and framing.
* Ask the mobile developer for updates: the app's assets and ARB files change as the mobile app evolves.
