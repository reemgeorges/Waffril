# 06 — DESIGN SYSTEM

Extracted from the Flutter source: `lib/app/theme/app_colors.dart`, `app_tokens.dart`, `app_theme.dart`, `control_colors.dart`, `lib/features/auth/presentation/widgets/premium_auth.dart`, `lib/core/widgets/*` [A]. The Figma file (`uq79H9j8rF0hdMSToGfJKb`, page `14:2143`, frames `MASTER / customer / {light|dark} / <screen>`) is the original design source but is Arabic-only and ~70% complete; the **Flutter app is the current visual truth**. Figma has no components/variables, only positioned frames.

## 1. Brand identity
* **Emerald green** = brand and primary actions; **gold** = restrained accent (badges, progress, highlights, ratings); calm neutrals. Photos of food are the hero content. Tone: premium, calm, not playful. Avoid many accent colours, heavy borders/shadows, big decorative gradients.
* **Gold usage rule:** small and rare — step indicator, PLUS, "Open" and rating stars, thin rings. Never large gold fills.

## 2. Colour tokens

### 2.1 App palette [A `AppColors`]
| Token | Light | Dark |
|---|---|---|
| background | `#F0F3ED` | `#26292D` |
| surface (cards, nav) | `#FFFFFF` | `#353A3F` |
| hero (header green) | `#053D2E` | `#1F3A2F` |
| primary (buttons) | `#075C3D` | `#7DC29B` |
| onPrimary | `#FFFFFF` | `#13241B` |
| accent (links, prices, active) | `#147D4B` | `#8CCBA6` |
| gold | `#D8AC55` | `#E2BE72` |
| onGold | `#0A3D29` | `#2A2214` |
| textPrimary | `#081C18` | `#F2F3F1` |
| textSecondary | `#65747A` | `#B8BEC1` |
| border | `rgba(226,234,224,.95)` (`#F2E2EAE0`) | `#454B51` |
| chip / tint | `#EDF6EE` | `#34443C` |
| navBackground / navBorder | `#FFFFFF` / `#DDE8DD` | `#2E3236` / `#41464C` |
| navInactive / navActive | `#69756C` / `#147D4B` | `#A3AAAE` / `#8CCBA6` |
| badge (cart) / onBadge | `#F3CA76` / `#0A3D29` | `#E2BE72` / `#2A2214` |
| heroOverlay | `#071C13` | `#1E2124` |
| onHero | `#FFFFFF` | `#F2F3F1` |

Brand tokens from the project rules (Figma verified): hero `#053D2E`, primary `#075C3D`, gold `#D8AC55`, text `#081C18`, muted `#65747A`, chip `#EDF6EE`, card border `rgba(226,234,224,.95)`, background `#F0F3ED`. Backend theme colours (forest `#071B12`, emerald `#20A053`, `#0E7A44`, gold `#D9AD59`, ivory `#F6EDD6`) are **reference only — do not use**.

### 2.2 Auth screens look (screen-specific) [A `AuthLook`]
| Token | Light | Dark |
|---|---|---|
| page | `#F0F3ED` | `#171C1F` |
| eyebrow / accent | `#147D4B` | `#86E0AC` / `#6DD79D` |
| title | `#081C18` | `#F5F6F3` |
| body | `#5E6B70` | `#C3C9CB` |
| gold | `#D8AC55` | `#F0C86F` |
| field fill / border | `#FFFFFF` / `#D5DDD3` | `#22292E` / `#39424A` |
| filled-slot tint | `#F3FAF5` | `#1E2D2A` |
| error | `#B3261E` | `#F2B8B5` |
| CTA fill | `#075C3D` | `#1F8A5B` (white label) |

Status semantics: closed/secondary = textSecondary, open = accent; errors use the error token (Material-like red). Do **not** invent more.

## 3. Typography
* **Font: Cairo** (Arabic and Latin), weights 400/500/600/700 (`assets/fonts/cairo/Cairo-{Regular,Medium,SemiBold,Bold}.ttf`; included in `web-handoff-resources/assets/fonts/cairo/` (SIL OFL 1.1)). Arabic line-heights are generous because of tall ascenders.

| Style | Size / weight / line-height |
|---|---|
| headlineMedium | 24 / 700 / 1.3 (auth title 26) |
| headlineSmall | 20 / 700 / 1.3 |
| titleLarge | 17 / 700 / 1.35 |
| titleMedium | 15 / 600 / 1.4 |
| titleSmall | 14 / 600 / 1.4 |
| bodyLarge | 15 / 400 / 1.5 |
| bodyMedium | 14 / 400 / 1.5 |
| bodySmall | 13 / 400 / 1.45 |
| labelLarge | 15 / 600 / 1.3 |
| labelMedium | 13 / 500 / 1.3 |
| labelSmall | 12 / 500 / 1.3 |

Web may scale up (e.g. +10–20% on desktop) but keep the hierarchy and Cairo.

## 4. Spacing, radii, sizes [A `app_tokens.dart`]
* **Spacing scale (8-pt rhythm):** 4 / 8 / 12 / 16 / 20 / 24 / 32; side gutter **16**; section gap **28**; launch inset 20.
* **Radii:** tag 6; image 12; chip 12; button 14; tab 14; **card 16**; nav 20; hero 20; photo 20; OTP box 12; **input 14**; pill 16; dialog 20; sheet 24. (CLAUDE.md lists older Figma values — card 20/button 18/chip 14 — superseded by the 2026-11 UI pass.)
* **Sizes:** button 50; input 56 (auth fields 54); min touch 48; nav height 64; icon 22; compact in-card button 38; badge 17.
* **Shadows (soft, two-layer):** card = `0 1 3 rgba(11,42,28,.04)` + `0 10 24 -8 rgba(11,42,28,.07)`; soft controls; floating nav; sheet shadow upward; button `0 6 14 -6 rgba(11,74,44,.16)`. Dark mode relies on borders more than shadows.

## 5. Components
| Component | Description | Source |
|---|---|---|
| **Primary button** | solid primary, 50–54 high, radius 14, white label (dark: dark label on sage), pressed scale .98, loading spinner, disabled opacity .55 | `AuthCta`, `core/widgets/primary_cta.dart` |
| **Secondary/text button** | accent-coloured text, 44+ high | |
| **Input** | label above (13.5/600), 54–56 high box, 1 px border → **1.5 px emerald ring on focus**, red on error, inline error with icon below | `AuthField` |
| **Phone input** | country chip + dial code + hairline + number; always LTR | `PhoneField` |
| **OTP** | 6 slots 36–56 wide × 54, radius 14, focus ring, filled tint, LTR | `OtpInput` |
| **Card** | surface, radius 16, 1 px border, soft shadow | `context.cardDecoration()` |
| **Store card** | photo (aspect from width), status chip (dot + Open/Closed), PLUS badge top-start, name 1 line, "branch · categories" 1 line; equal heights (min-order text removed) | `home_tab.dart` `_StoreTile` |
| **Chips / pills** | chip fill, radius 12–16; selected = accent text + border | |
| **Category tile / mosaic** | photo, emerald gradient scrim, white title with shadow; hero tile wider; asymmetric 2-column layout; tiny gold chevron disc | `categories_screen.dart` |
| **Category carousel (Home)** | infinite wheel, centre card scaled 1.08, mint strip, edge fade | `home_category_carousel.dart` (mobile pattern) |
| **Discovery cards** | "Not sure what to choose?" / "Explore Stores"; Explore card on Home | |
| **Header** | emerald hero (gradient + faint gold curves, rounded 28 bottom) on Home; `BrandHeaderScaffold` green curved header on Cart/Account | `location_header.dart`, `core/widgets/brand_header_scaffold.dart` |
| **Bottom navigation** | 5 items, centre cart with badge | → replace by top nav on web |
| **Skeletons** | shimmer blocks matching final heights (`SkeletonShimmer`) | `core/widgets/` |
| **Empty state** | icon tile + title + body + CTA | `core/widgets/empty_state.dart` |
| **Error view** | message + Retry | |
| **Dialogs** | radius 20, destructive = error colour confirm | |
| **Bottom sheets** | radius 24, drag handle (country picker, details) → use modals/drawers on web | |
| **Snackbars** | transient confirmations ("Address saved") → toasts | |
| **Status timeline** | steps pending→delivered with icons `track_*.svg`, "Driver changed" as its own event | |

## 6. Iconography
Mostly **Material Rounded/Outlined** icons plus custom SVGs in `assets/icons/` (nav: home/categories/cart/orders/account; `bell, heart, heart_overlay, search, location_marker, precise_location, info, delivery_truck, star_gold, edit, field_user, track_clock/confirmed/preparation/picked_up/on_the_way/delivered, arcs and hero decorations`). **Directional icons mirror in RTL** (back arrows, chevrons).

## 7. Imagery and assets
* Backend images arrive as absolute URLs; demo catalog images may be **SVG** — handle both. Always show a fallback tile (tinted fill + category icon) on missing/failed images.
* Auth artwork: three hero illustrations (login, OTP, profile) in `assets/images/auth/` (+ light/dark variants) — included in `web-handoff-resources/assets/images/` (proprietary; see `web-handoff-resources/README_RESOURCES.md`); onboarding photos (`onboarding/webp/`) have **unrecorded provenance — confirm the licence before public use**.
* Brand assets in `assets/brand/`. **Never redraw the logo/arcs; use the exported assets.**

## 8. Arabic RTL / English LTR
* Arabic is the primary language; layout mirrors fully (`dir="rtl"`; use CSS logical properties `margin-inline-start`, `padding-inline-end`, `inset-inline-*`, `text-align:start`).
* **Keep LTR islands:** phone numbers, OTP codes, amounts, order numbers (Unicode isolate / `dir="ltr"` + `unicode-bidi: isolate`). SYP in Arabic: symbol left of number (see `05` §1.3).
* Mirror directional icons; do not mirror pictures/artwork/maps.
* Pick text by language; server strings are already localized.
* **Copy:** Arabic is Modern Standard in recent screens; do not hand-translate — get the ARB files (`lib/core/l10n/arb/app_ar.arb`, `app_en.arb`, 549 keys each) and reuse the strings.

## 9. Dark mode
Charcoal page `#26292D` (auth `#171C1F`), surfaces `#353A3F`, softened sage primary `#7DC29B`, muted gold. Avoid glare (no pure white/black). Follow `prefers-color-scheme` initially and let the user override (stored locally).

## 10. Motion
* Tokens: press 110 ms, short 200 ms, entrance 380 ms, stagger 45 ms, curve `easeOutCubic`. Calm, no bounce. **Honour reduced motion** (everything, including the onboarding auto-slide and the Categories entrance, is disabled). Entrance animations play once.

## 11. Responsive behaviour (mobile app)
* Layouts are tested at 320 / 360 / 393 / 412 dp and 1.0×–2.0× text scale (no overflow, controls reachable with the keyboard open). Card heights are computed from text scale. The web should be tested at 320–1440 px and with browser zoom 200%.

## 12. Adapt, don't copy (mobile → web)

| Mobile pattern | Web adaptation |
|---|---|
| Bottom tab bar | top navigation + mobile bottom bar only at small widths |
| Full-screen pushed pages | routed pages / side panels / modals |
| Bottom sheets | modals or popovers |
| Horizontal card rows | responsive grids (3–4 columns desktop) |
| Infinite category carousel | simple scrollable/grid chips; carousel optional |
| Category mosaic | CSS grid hero + tiles |
| Single-column cart/checkout | two-column: items + sticky summary |
| Pull-to-refresh | refresh button / background revalidation |
| Auth hero artwork band | split layout: artwork panel + form on desktop |
| Haptics, system back | not applicable |
| Map in a full-screen route | map in a modal or side panel |

Keep: colours, Cairo, radii, card language, gold restraint, status chips, empty/error voice.
