# Hama demo data (2026-12-06)

Demo data **on top of the real Hama catalogue** (411 stores, branches and areas
imported by `HamaRealCatalogSeeder`), so the apps can be tested before real
menus exist.

**No demo customer is ever created** (decision of 2026-12-06): no demo
customers, addresses, accounts, orders, wallets, PLUS memberships, ratings,
favorites or notifications, and no fixed or demo OTP. Real customers log in
exactly as before and nothing is ordered or subscribed in their name. The
order, PLUS and rating seeding code remains only for the test database
(`HamaDemoSeeder::$withCustomers`, default `false`, never set by the command).

Everything is managed with one command and can be removed without touching
real data:

```
php artisan waffrli:demo-data status
php artisan waffrli:demo-data seed   [--rate=<stored rate>] [--confirm-production]
php artisan waffrli:demo-data credentials [--drivers=5] [--confirm-production]
php artisan waffrli:demo-data purge  [--confirm-production]
```

Code: `database/seeders/HamaDemo/` (data in `data/catalogue.php` and
`data/content.php`), `app/Console/Commands/Waffrli/DemoDataCommand.php`,
`app/Support/Demo/DemoData.php`, `app/Services/Demo/`.
Tests: `tests/Feature/Demo/HamaDemoDataTest.php`.

## What `seed` adds

| Area | Content |
|---|---|
| Menus | 15–30 demo products per store, chosen from the store's category templates (7 categories, 24–32 templates each); **≈ 9,087 products on the 411 stores** (computed from the deterministic menu sizes). AR/EN names and descriptions, internal categories `demo-hama-*` (under "Demo products"), options (bread, extras, sizes, weights, cups), branch prices, ~10 % shown as unavailable. |
| Prices | Typed in NEW Syrian pounds, ±10 % per store, converted with the **exchange rate stored in the database** (`OperationalMoney::toBase`, as the admin panel). The rate must be the approved one (`WAFFRLI_APPROVED_OPERATIONAL_RATE`) or be confirmed with `--rate`. Amounts that cannot be stored exactly move to the nearest shop-like amount and are listed. |
| Images | Every demo product shows a picture from the licensed Hama library (`hama/illustrative/…`, imported by `waffrli:catalog-media`; credits on the Photo credits page). `seed` refuses if a library file is missing. No file is copied or duplicated. |
| Logos | Stores without a logo get an **illustrative** picture of their category (path under `hama/illustrative/`, never a photo of that store). Registered as a reversible change. |
| Drivers | 30 demo drivers (`+1 202 555 04NN`, vehicle and plate `DEMO-HM-4NN`, map positions): 18 available, 7 offline, 5 inactive. They hold no order. |
| Offers, banners | Product offers on demo products only (active, expired, percent and fixed), 4 home banners `demo-hama-1…4` (3 current, 1 ended) with library pictures. |
| PLUS | The 3 plans `demo-hama-plus-basic/gold/family` with their store benefits (plans and benefits only: no member, no request). |
| Content | 32 AR/EN FAQs (about, contact, account, ordering, delivery, cancellation/refund, ratings, wallet, PLUS, drivers, privacy). A **draft** terms page (terms of use, privacy, delivery, cancellation and refund, PLUS terms), **unpublished**, titled as a draft: it must be reviewed and approved before launch. Created only if no terms page exists. No contact detail is invented. |

The app has one content page (`terms`); about/contact/instructions are
therefore FAQs, and the policies are sections of the draft terms page.

## How demo data is marked and isolated

* Every row the seeder creates, and every real value it changes (with the
  value before and after), is registered in `demo_records`.
* Conventions no real record can carry: e-mails at `demo.waffrli.test`,
  phones `+1 202 555 …`, order numbers `DEMO-…`, plan codes `demo-…`,
  banner codes `demo-hama-…`, descriptions saying "demo".
* A real customer cannot add or order a demo product (cart and checkout
  refuse it), and the demo PLUS plans are not offered to real customers.
* Real orders never go to a demo driver.
* Dashboards and finance figures leave demo drivers and demo plans out
  unless `WAFFRLI_DEMO_DATA_IN_REPORTS=true` (default: out in production).
* While seeding, broadcasting, push and admin alerts are muted and queued
  jobs run in the seeding process. No SMS, push or e-mail is sent.
* Demo drivers have random unknown passwords. `waffrli:demo-data credentials`
  sets random passwords for drivers 1..N and writes them to a file in the
  server's private storage (`storage/app/private/demo/credentials/hama-demo-accounts.txt`).
  Nothing is printed or committed. `purge` deletes the file.

## Idempotency

Every record has a deterministic key; a re-run adds only what is missing
(tested: the second run changes no count). A real value changed once is not
changed again, so an admin's later edit wins.

## Removal (`purge`)

Starts from the registry, follows the database's own foreign keys to the
dependent rows (items, payments, ledger rows, ratings, cycles, …) and
deletes deepest first. It **never deletes a real record**: when a demo
record is needed by real data (for example a demo fee rule used by a real
order), that record is kept and listed. Changed real values are put back
only if they still hold the value the seeder wrote. Tokens, notifications
and one-time codes of demo accounts are removed too. Audit-log entries
(marked `generated_demo`) are kept, as the audit log is append-only.

## Production run (by the operator)

1. Photo library present (already imported): `waffrli:catalog-media … --download` (no `--replace`).
2. `php artisan migrate --force` (adds the `demo_records` table only).
3. `php artisan waffrli:demo-data seed --confirm-production` (add `--rate=<rate shown>` if no approved rate is configured).
4. Optional: `php artisan waffrli:demo-data credentials --drivers=5 --confirm-production`.
5. Before launch: `php artisan waffrli:demo-data purge --confirm-production`.

## Known limits

* The licensed library has 45 photos. Openverse rate-limited the search for
  more product photos (3 of 61 queries completed), so pharmacy, household
  and some grocery items show their category picture. No unreviewed photo
  was added.
* Store pictures are illustrative (the kind of shop), not photos of the
  stores themselves.
