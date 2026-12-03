# Customer web — parity checklist (living)

This tracks progress against the handoff's [08_MOBILE_WEB_PARITY_CHECKLIST.md](handoff/08_MOBILE_WEB_PARITY_CHECKLIST.md), which holds the full acceptance criteria. The handoff copy stays read-only; update this file each milestone.

A feature is ✅ only when its acceptance criteria pass in:

- ar and en;
- light and dark;
- at 360 px and at 1280 px.

**Legend:**

- ✅ done
- 🟡 foundation in place, feature not built
- ⬜ not started
- ➖ not applicable to the web

## M0 — foundations (this milestone)

| ID  | Feature                          | Status          | Evidence                                                                                                                              |
| --- | -------------------------------- | --------------- | ------------------------------------------------------------------------------------------------------------------------------------- |
| F01 | Landing (onboarding replacement) | ✅              | `src/pages/LandingPage.tsx`; app copy (`launchTitle`/`launchSubtitle`); no onboarding photos; e2e + axe                               |
| F02 | Phone login                      | 🟡              | Normaliser + vectors (`src/shared/phone`); E01 client (`authClient.requestOtp`). UI in M2                                             |
| F03 | OTP verify/resend                | 🟡              | BFF `/bff/auth/otp/verify` (token kept server-side), tested. UI in M2                                                                 |
| F04 | Registration                     | 🟡              | BFF `/bff/auth/register` (registration token kept server-side), tested. UI in M2                                                      |
| F05 | Recovery                         | 🟡              | BFF `/bff/auth/recovery/verify`, `authClient.requestRecovery`. UI in M2                                                               |
| F06 | Session                          | 🟡              | BFF cookie session; global 401 handler; `sessionEnded` message; route guard. Live backend not verified                                |
| F07 | Logout                           | 🟡              | BFF logout (local session cleared even if Laravel fails); caches cleared. Confirm dialog in M2                                        |
| F47 | Localization                     | ✅ (shell)      | ARB → JSON (549 keys, sync check); ar default; RTL/LTR on `<html>`; ICU plurals with Latin digits; tests                              |
| F48 | Themes                           | ✅ (shell)      | Tokens from handoff 06; light/dark/system; pre-paint `boot.js` (no flash); e2e                                                        |
| F49 | Currency presentation            | ✅ (module)     | `formatMoney` with every handoff vector; LTR isolate; no arithmetic                                                                   |
| F50 | Loading / empty / error          | ✅ (components) | Skeleton, empty, error + retry, error boundary; used by terms/FAQ                                                                     |
| F51 | Terms / FAQ                      | ✅              | E60 (404 → "not published yet"), E61 (empty state); plain-text rendering; component + e2e tests with mocks. **Live API not verified** |
| F45 | Push                             | ➖              | FCM is mobile-only; `device-tokens` is blocked by the BFF                                                                             |

The remaining features (F08–F44, F46, F52) are ⬜, scheduled for M2+ (after the M1 backend verification) according to `handoff/10`.

## Cross-cutting acceptance

| Item                                                                                                    | Status                     |
| ------------------------------------------------------------------------------------------------------- | -------------------------- |
| Every request carries `Accept-Language`; `Authorization` is added server-side by the BFF when signed in | ✅                         |
| Envelope parsed in one place (true/false/1/0, `statusCode` when HTTP 200, 400 vs 422)                   | ✅                         |
| No money computed client-side; no `number` for money (lint bans `parseFloat`)                           | ✅                         |
| Works at 360 / 768 / 1280 px with no horizontal scroll                                                  | ✅ e2e (public shell)      |
| 320 px, 200% zoom, full keyboard and screen-reader pass                                                 | ⬜ (M2, with the login UI) |
| Reduced motion respected                                                                                | ✅ (global CSS)            |
| No secrets in the repo or bundle; no dev OTP endpoint in any build (lint + BFF block)                   | ✅                         |
| axe (WCAG 2.1 A/AA): no serious or critical issues on the public pages, light and dark                  | ✅ e2e                     |
