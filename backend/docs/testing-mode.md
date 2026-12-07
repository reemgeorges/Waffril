# Testing mode (2026-12-07)

Lets **explicitly authorised, existing** customer accounts run the whole app against the **demo catalogue**
while the project is under test. No demo customer is created. With the mode off, every production restriction is
exactly as before (`DemoData` isolation is not removed).

## Controls (admin panel, permission `testing.manage`)
* **Platform → Testing mode**: the switch, "ignore branch hours" (default on while testing), a **read-only readiness check**, and the list of authorised customers.
* **Customers → ⋮ → Authorize for testing / Revoke testing access** (and a "Test accounts" filter).
* Server side only: a client cannot send a testing flag. Authorisation = platform switch **and** the account's `is_test_account` mark.
* CLI (read only): `php artisan waffrli:testing-mode status`.

## What a test account can do
Browse and order demo products (cart, checkout, offers, cancellation); admin accept → assignment to **demo drivers** → delivery lifecycle;
PLUS plans (demo plans) and membership; ratings; notifications. It cannot order real products while authorised
(the catalogue is demo-only for it), exactly like demo customers.

## Isolation
* Orders are numbered `DEMO-XXXXXX` (existing demo marker): demo drivers only, excluded from dashboards and finance (`WAFFRLI_DEMO_DATA_IN_REPORTS=false` in production).
* **Cash on delivery only**: a wallet payment is refused (`422`), so no real wallet balance moves; refunds of test orders are refused (nothing was collected); driver cash settlements concern demo drivers and are excluded from reports.
* Test accounts and everything tied to them (wallets, PLUS memberships/cycles/requests) are left out of customer/PLUS/finance figures permanently (even after the mode is switched off).
* While the mode is on the test account ignores the branch's opening hours and "accepting orders" for **its own orders** (and an admin can accept them). The platform pause (`orders.accepting_new`) still applies.
* Revoking a customer only clears the live flag; `test_authorized_at` is kept as history. Their `DEMO-` orders stay test orders (no refunds, demo drivers, out of reports), and their PLUS memberships, requests, cycles and wallet rows stay out of customer/PLUS/finance figures. A revoked customer is an ordinary customer again for new orders.
* Switching the mode off: the marked accounts become ordinary customers again (demo products blocked). Past test orders keep their `DEMO-` numbers.

## Blockers audit (`TestingReadiness`, also on the page)
platform accepting orders · mode on · bypass on · usable test accounts with a default address · demo products priced and available ·
demo drivers available · cash method active · demo PLUS plans · delivery areas **and** fee rules in every city that sells demo products ·
branches accepting orders. A failing line names what to fix (e.g. a city without delivery fee rules makes checkout answer "delivery not covered": that
is real configuration, not something testing mode invents).

## Use
1. Deploy; open **Platform → Testing mode**; check the readiness list.
2. Authorise the testers' existing accounts in **Customers**; switch the mode on.
3. When testing ends: switch it off, revoke accounts, and remove demo data (`waffrli:demo-data purge`) when you decide.
