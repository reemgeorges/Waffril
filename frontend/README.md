# WAFFRLI customer website (`frontend/`)

React + TypeScript single-page app with a thin same-origin **BFF** (backend-for-frontend), built on the existing Laravel customer API (`/api/v1/customer/*`).

This folder is self-contained. It does not change the Laravel backend or the Flutter app, and it has its own CI workflow (`.github/workflows/frontend.yml`). The Laravel API lives in [`../backend`](../backend); production containers are described in [`../docs/deployment/vps.md`](../docs/deployment/vps.md).

> **Status: full customer website built (M2–M9), not deployed.**
>
> - Every customer feature of the Flutter app is implemented against the existing Laravel customer API. See [docs/parity-checklist.md](docs/parity-checklist.md) for the matrix and [docs/endpoint-map.md](docs/endpoint-map.md) for endpoints per feature.
> - Verified with mocked tests and on a **local** chain (nginx → BFF with Redis → throwaway Laravel + Reverb). Integration with the deployed server is **staging-dependent** and not claimed.
> - Deployment configs and steps: [docs/deployment.md](docs/deployment.md). Nothing has been deployed.

## Stack

All dependency versions are pinned exactly in `package.json`.

| Area           | Choice                                                                                 |
| -------------- | -------------------------------------------------------------------------------------- |
| UI             | React 19, TypeScript (strict), Vite 7, Tailwind CSS 4, Radix UI (direction, dialog)    |
| Routing / data | React Router 7, TanStack Query 5, zod 4                                                |
| i18n           | i18next + `intl-messageformat` (ICU), using strings generated from the app's ARB files |
| Money          | `big.js`; display only, the server computes every amount                               |
| BFF            | Hono on Node 22 (`bff/`)                                                               |
| Tests          | Vitest + Testing Library + MSW; Playwright + axe-core                                  |
| Quality        | ESLint 9 (typescript-eslint strict), Prettier                                          |

## Run locally

Requires Node 22 or later. All commands run from `frontend/`.

1. Install the dependencies:
   ```bash
   npm ci
   ```
2. Copy the example settings once. `.env.local` is git-ignored:
   ```bash
   cp .env.example .env.local
   ```
3. Start the BFF in terminal 1. It proxies to `BFF_API_ORIGIN` (default `http://127.0.0.1:8000`, a local Laravel). The command sets the dev variables inline because the BFF does not read `.env.local` by itself:
   ```bash
   BFF_INSECURE_DEV_COOKIES=true BFF_API_ORIGIN=http://127.0.0.1:8000 npm run dev:bff
   ```
4. Start the website in terminal 2, at http://localhost:5173 (it proxies `/api` and `/bff` to the BFF):
   ```bash
   npm run dev
   ```

### Windows (PowerShell)

Run from `frontend\`, one terminal each:

```powershell
npm ci
```

```powershell
$env:BFF_INSECURE_DEV_COOKIES='true'; $env:BFF_API_ORIGIN='http://127.0.0.1:8000'; npm run dev:bff
```

```powershell
npm run dev
```

Then open http://localhost:5173. To enable live updates in development, also
set `$env:REVERB_PUBLIC_APP_KEY`, `$env:REVERB_PUBLIC_HOST='127.0.0.1'`,
`$env:REVERB_PUBLIC_PORT='8085'` and `$env:REVERB_PUBLIC_SCHEME='http'` before
`npm run dev:bff` (public values only; never the Reverb secret).

Production build (site + BFF bundle):

```powershell
npm run build; npm run build:bff
```

**Never point `BFF_API_ORIGIN` at production for development or tests.** The public pages work without a backend, but they show the error state with Retry.

### Checks

| Command                | What it does                                                                                                                                                                                                                              |
| ---------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `npm run check`        | All the checks below except Playwright                                                                                                                                                                                                    |
| `npm run i18n:check`   | Verifies the generated `app.json` files match the ARB files (ar and en, same keys)                                                                                                                                                        |
| `npm run i18n:sync`    | Regenerates `src/shared/i18n/locales/*/app.json` after an ARB update                                                                                                                                                                      |
| `npm run typecheck`    | `tsc -b` (app + BFF + tooling)                                                                                                                                                                                                            |
| `npm run lint`         | ESLint, zero warnings allowed                                                                                                                                                                                                             |
| `npm run format:check` | Prettier                                                                                                                                                                                                                                  |
| `npm test`             | Vitest: unit, component and BFF tests (no network: unhandled requests fail)                                                                                                                                                               |
| `npm run build`        | Typecheck + production build to `dist/`                                                                                                                                                                                                   |
| `npx playwright test`  | Smoke, signed-in journey (20 pages, ar/en) and axe tests on `vite preview`, at 360 / 768 / 1280 px. The backend is fully mocked. Run `npm run build` first. In the cloud dev container, add `PW_CHROMIUM_PATH=/opt/pw-browsers/chromium`. |
| `npm run build:bff`    | Bundles the BFF to `dist-bff/server.mjs` for production (`npm run start:bff`)                                                                                                                                                             |

## Layout

```
frontend/
  bff/                 same-origin BFF: Redis/memory session store, CSRF, auth endpoints, customer API proxy, /bff/config (+ tests)
  deploy/              nginx, Caddy, systemd, Windows scripts, production bff.env template
  docs/                deployment, endpoint map, parity matrix, auth design, handoff/ (source docs, read-only)
  tests/e2e/           Playwright: public shell, signed-in journey on captured shapes, axe
  public/boot.js       pre-paint theme/direction script (no flash)
  resources/           licensed WAFFRLI assets + ARB copy from the app (onboarding photos excluded)
  scripts/             arb-to-json.mjs (ARB -> i18next JSON, sync check)
  src/
    app/               providers, router, layout (header, nav, cart and unread badges)
    features/
      auth/            phone, OTP, registration, recovery
      addresses/       address book, Leaflet/OSM location picker
      catalog/         home, categories, stores, store page, product + options, search, favorites, offers
      cart/            carts by store, checkout (idempotency, price-change stop)
      orders/          history, details, live tracking map, cancel, ratings
      account/         account menu, profile, avatar, email, settings
      wallet/ plus/ notifications/ content/
    shared/
      api/             envelope parsing, typed errors, same-origin HTTP client, API types
      auth/            BFF auth client, AuthProvider (401 handling), RequireAuth, safe redirects
      realtime/        Reverb (pusher-js) provider, event dedupe
      format/ money/ phone/ i18n/ theme/ ui/
    test/              MSW server + fixtures captured from a local throwaway Laravel
    styles/index.css   design tokens (handoff 06), Cairo @font-face, components
```

## Rules this code enforces

- **Authentication is option B (BFF).**
  - The Sanctum token and the registration token never reach the browser.
  - The session cookie is HttpOnly, Secure, SameSite=Lax and `__Host-` prefixed.
  - CSRF uses double-submit plus an `Origin` allowlist.
  - Details are in [docs/auth-bff.md](docs/auth-bff.md).
- **No token in `localStorage` or `sessionStorage`.** The only stored keys are `waffrli.language` and `waffrli.theme` (an e2e test asserts this).
- **The server is the pricing authority.**
  - Amounts are decimal strings, formatted only.
  - `parseFloat` is banned by lint.
  - The money module has no arithmetic helpers, and a test asserts this. The only client sum is the product page's labelled _estimate_ (`features/catalog/estimate.ts`, as in the app); it is never sent, and the cart shows the server's total.
- **Envelope rules** (`status` true/1/"1", `statusCode` when HTTP is 200, 400 vs 422) are parsed in one place: `src/shared/api/envelope.ts`.
- **The dev OTP endpoint and header are banned** by lint and blocked by the BFF (only `/api/v1/customer/*` is proxied).
- **Mobile-only endpoints** (`device-tokens`) are blocked by the BFF.
- **The copy comes from the app's ARB files** and is never retranslated. The few web-only strings live in `web.json`, with the same keys in ar and en.
- **Assets:** only licensed WAFFRLI branding plus Cairo (OFL). Onboarding photos are excluded until their rights are confirmed.

## Not built (and why)

- **Web Push**: the backend has no web-push subscription endpoint; the website shows in-page toasts from Reverb and polls the unread count.
- **Account deletion**: the endpoint exists but Flutter has no flow, so the website stays at parity.
- **Coupons, tips, online payment, wallet top-up, driver phone/plate/ETA, store distance/sort**: not in the backend (see [docs/endpoint-map.md](docs/endpoint-map.md)).
