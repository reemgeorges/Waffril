# WAFFRLI customer website (`customer-web/`)

React + TypeScript single-page app with a thin same-origin **BFF** (backend-for-frontend), built on the existing Laravel customer API (`/api/v1/customer/*`).

This folder is self-contained. It does not change the Laravel backend or the Flutter app, and it has its own CI workflow (`.github/workflows/customer-web.yml`).

> **Status: Milestone M0 (foundations).**
>
> - Public pages: landing, terms, FAQ.
> - Protected placeholders: categories, cart, orders, account.
> - Also built: the auth/BFF plumbing, i18n, themes, the money/phone/envelope modules and tests.
>
> M1 verifies real backend connectivity (read-only); the phone/OTP login and registration UI is M2; catalog, cart and checkout follow. **Not deployed anywhere.**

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

Requires Node 22 or later. All commands run from `customer-web/`.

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

**Never point `BFF_API_ORIGIN` at production for development or tests.** The public pages work without a backend, but they show the error state with Retry.

### Checks

| Command                | What it does                                                                                                                                                                                       |
| ---------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `npm run check`        | All the checks below except Playwright                                                                                                                                                             |
| `npm run i18n:check`   | Verifies the generated `app.json` files match the ARB files (ar and en, same keys)                                                                                                                 |
| `npm run i18n:sync`    | Regenerates `src/shared/i18n/locales/*/app.json` after an ARB update                                                                                                                               |
| `npm run typecheck`    | `tsc -b` (app + BFF + tooling)                                                                                                                                                                     |
| `npm run lint`         | ESLint, zero warnings allowed                                                                                                                                                                      |
| `npm run format:check` | Prettier                                                                                                                                                                                           |
| `npm test`             | Vitest: unit, component and BFF tests (no network: unhandled requests fail)                                                                                                                        |
| `npm run build`        | Typecheck + production build to `dist/`                                                                                                                                                            |
| `npx playwright test`  | Smoke + axe tests on `vite preview`, at 360 / 768 / 1280 px. The backend is fully mocked. Run `npm run build` first. In the cloud dev container, add `PW_CHROMIUM_PATH=/opt/pw-browsers/chromium`. |

## Layout

```
customer-web/
  bff/                 same-origin BFF: session store, CSRF, auth endpoints, customer API proxy (+ tests)
  docs/                auth-bff.md (security design), parity-checklist.md (living), handoff/ (source docs, read-only)
  e2e/                 Playwright smoke + accessibility tests
  public/boot.js       pre-paint theme/direction script (no flash)
  resources/           licensed WAFFRLI assets + ARB copy from the app (onboarding photos excluded)
  scripts/             arb-to-json.mjs (ARB -> i18next JSON, sync check)
  src/
    app/               providers, router, layout, API singletons
    features/content/  terms + FAQ (E60/E61)
    pages/             landing, login (M0 placeholder), placeholders, 404
    shared/
      api/             envelope parsing, typed errors, same-origin HTTP client
      auth/            BFF auth client, AuthProvider (401 handling), RequireAuth, safe redirects
      i18n/            i18next setup (ar default, RTL/LTR), ICU formatter, generated + web-only strings
      money/           formatMoney (handoff 05 §1.3), no arithmetic
      phone/           E.164 normaliser (default +963)
      theme/           light/dark/system preference
      ui/              loading / empty / error states, error boundary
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
  - The money module has no arithmetic helpers, and a test asserts this.
- **Envelope rules** (`status` true/1/"1", `statusCode` when HTTP is 200, 400 vs 422) are parsed in one place: `src/shared/api/envelope.ts`.
- **The dev OTP endpoint and header are banned** by lint and blocked by the BFF (only `/api/v1/customer/*` is proxied).
- **Mobile-only endpoints** (`device-tokens`) are blocked by the BFF.
- **The copy comes from the app's ARB files** and is never retranslated. The few web-only strings live in `web.json`, with the same keys in ar and en.
- **Assets:** only licensed WAFFRLI branding plus Cairo (OFL). Onboarding photos are excluded until their rights are confirmed.

## Not in M0 (deliberately)

- The real login UI (M2): the client and BFF endpoints exist. M1 first verifies the real backend (network, BFF, session, Reverb).
- Everything that needs the shared backend to be verified for browsers (see the blockers in `docs/auth-bff.md`).
- Deployment, hosting and a production session store: decided after M1, with approval.
