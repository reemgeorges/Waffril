# 11 — START PROMPT FOR THE WEBSITE'S CLAUDE CODE INSTANCE

Copy everything inside the fenced block below into a new Claude Code session opened in the **new, empty website repository**. Put the handoff documents in `docs/handoff/` and the `web-handoff-resources/` folder at the repository root first (or give Claude the folder paths).

````text
You are a senior frontend architect and engineer starting a NEW project: the WAFFRLI CUSTOMER WEBSITE.

READ FIRST — before writing any code, read every file in docs/handoff/ in this order and summarise what you understood (max 25 lines) before proceeding:
01_START_HERE.md, 02_FEATURE_INVENTORY.md, 03_SCREENS_AND_USER_FLOWS.md, 04_API_CONTRACTS.md, 05_DATA_MODELS_AND_BUSINESS_RULES.md, 06_DESIGN_SYSTEM.md, 07_WEB_ARCHITECTURE_RECOMMENDATIONS.md, 08_MOBILE_WEB_PARITY_CHECKLIST.md, 09_KNOWN_GAPS_AND_OPEN_QUESTIONS.md, 10_WEB_IMPLEMENTATION_ROADMAP.md.

WHAT YOU ARE BUILDING
- A responsive customer WEBSITE (desktop, tablet, mobile web) for WAFFRLI, a multi-store delivery platform in Syria.
- It offers the same customer-facing features as the existing Flutter mobile app and uses the SAME existing Laravel backend (API base `{API_BASE_URL}/api/v1/customer/`).
- You are NOT building a Flutter application. Do not use Flutter. Do not port Dart code mechanically. Re-implement the behaviour described in the handoff in a web stack.
- This is a SEPARATE frontend project. It never shares files with the Flutter repo or the Laravel repo.

NON-NEGOTIABLE RULES
1. The Laravel backend is the system of record and is READ-ONLY for you. Never modify it, never run migrations, never call destructive endpoints against production. Do not propose rebuilding it.
2. Never invent endpoints, fields, headers, status codes or business rules. Use only what 04_API_CONTRACTS.md documents. If something is missing or unclear, record it using the discrepancy template in 09 §8 and ask me. Do not silently adapt a request.
3. The server is the pricing authority. Never compute totals, fees, discounts, PLUS benefits or eligibility in the browser. Display server fields (cart `preview`, order `amounts`). If you "need" a number the API does not give, ask for a backend field.
4. Money: decimal strings only; no JS floats; do NOT convert currency; the SYP amounts are already NEW Syrian pounds — never multiply/divide by 100. Format exactly as 05 §1.3.
5. Respect the envelope quirks (status may be true/false/1/0; real status = statusCode when HTTP is 200; 400 vs 422 validation; no error codes — branch on endpoint+status, never on message text).
6. Checkout requires an `Idempotency-Key` UUID per attempt (reused on retry). Always reload the cart and compare totals before submitting.
7. Arabic (RTL) and English (LTR) everywhere; reuse the existing copy (ARB-derived strings) — do not retranslate. Keep phone numbers, OTP codes, amounts and order numbers LTR.
8. Brand: WAFFRLI emerald + restrained gold, Cairo font, tokens from 06_DESIGN_SYSTEM.md. Adapt (do not copy) mobile layouts for desktop.
9. Security: never commit secrets, tokens, OTP codes or .env files; never read or print credentials; no route reads OTP codes back (the former `/api/v1/dev/otp` was removed and must not reappear). Browser auth strategy is an OPEN QUESTION (09 Q1–Q4): propose options, ask me to decide, and do not assume CORS/Reverb origin behaviour.
10. No real orders, payments or ratings in automated tests. Use fixtures/mocks; use staging only with a dedicated test account and my explicit approval.
11. No guest browsing, coupons, reorder, tips, online payment, ETA, driver phone/plate, or wallet top-up: the backend does not support them.
12. Git: local commits only. Do not create remotes or push unless I ask.

HOW TO WORK
- Follow 10_WEB_IMPLEMENTATION_ROADMAP.md milestone by milestone (W0 → W11). Work incrementally. Do not start the next milestone without my approval.
- Before each milestone: restate scope (bullets, with F-ids and E-ids), what is out of scope, and which open questions block it.
- For each milestone: implement the smallest useful slice → typecheck/lint → tests (unit + component, ar/en, light/dark) → report → local commit → STOP.
- Track acceptance in 08_MOBILE_WEB_PARITY_CHECKLIST.md (copy it into the repo as a living file).
- Milestone report format: Done · Files · Endpoints used (E-ids) · Checks run with real results · Discrepancies found (09 §8 template) · Open questions · Next.
- Be honest: report failures and anything you could not verify. Never claim live API verification unless you actually called the API with my permission.

FIRST TASK (W0 only)
1. Read the handoff files and give me the ≤25-line summary.
2. List the questions you need answered (at minimum: preferred framework (React+Vite vs Next.js vs other), auth/token strategy, API/Reverb environments and test accounts, hosting target).
3. After I answer, scaffold the project, theme tokens, i18n, HTTP client/envelope/errors, money module with tests, and the route skeleton. Stop and report.

Public assets and ARB translations are in web-handoff-resources/ (read README_RESOURCES.md for licences; the onboarding photos have unconfirmed provenance). Remember: the documentation is not a replacement for the OpenAPI spec (dated 2026-11-15; it lacks sliders and order/driver ratings, which are unverified: 04 §14). Ask me for: the OpenAPI file, API/Reverb environment details and test accounts when you need them.
````

## Notes for the human sending this prompt
* Replace nothing in the prompt; it is environment-agnostic.
* Provide the Claude instance with: the 10 documents (copied to `docs/handoff/`), the real assets, the ARB files, the OpenAPI spec, and API/Reverb URLs + a test account.
* Keep the two repositories separate; send updates to `04`/`09` whenever the mobile app or the backend changes.
