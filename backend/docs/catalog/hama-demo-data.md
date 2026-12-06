# Hama demo data (2026-12-06)

Demo data **on top of the real Hama catalogue** (411 stores, branches and areas
imported by `HamaRealCatalogSeeder`), so the customer app, the driver app and
the admin panel can be tested end to end before real menus exist.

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
| Ordering | 36 stores (4–8 per category) have their branch opened for orders, with round-the-clock demo hours where the store has no real (OSM) hours. Hama delivery-fee bands are added only if the city has none. All reversible. |
| People | 50 demo customers (fictional Syrian names, `hama-demo-customer-NN@demo.waffrli.test`, `+1 202 555 03NN`, 66 addresses spread over the Hama neighbourhoods; 2 suspended, 3 with an unfinished profile). 30 demo drivers (`+1 202 555 04NN`, vehicle and plate `DEMO-HM-4NN`, map positions): 11 busy with active orders, 7 available, 7 unavailable, 5 inactive. |
| Orders | 200 orders `DEMO-HM-0001…0200`, placed through the real checkout and moved through the real order services: delivered (128, including 6 refunded and 4 whose cancellation request was rejected), cancelled by the customer, by an admin (4 reasons), after an approved request, after pickup (driver returned it), pending (some with a pending cancellation request), scheduled, accepted, assigned, picked up. Delivery fees, payments and status history come from the real services. |
| Finance | Cash payments (paid on delivery), refunds to the wallet, driver cash settlements per day (settled, disputed, open). |
| Engagement | Order and driver ratings (some hidden by moderation), favorites, stored in-app notifications (rows only: nothing is sent). |
| Offers, banners | Product offers on demo products only (active, expired, percent and fixed), 4 home banners `demo-hama-1…4` (3 current, 1 ended) with library pictures. |
| PLUS | 3 plans `demo-hama-plus-basic/gold/family` with store benefits, 20 members (monthly, custom, one-time; current and past cycles; cancelled and ended; an exclusion; free deliveries used up and partly used), requests in every state (pending, approved, rejected, custom resolved). Built only through `PlusService`. |
| Content | 32 AR/EN FAQs (about, contact, account, ordering, delivery, cancellation/refund, ratings, wallet, PLUS, drivers, privacy). A **draft** terms page (terms of use, privacy, delivery, cancellation and refund, PLUS terms), **unpublished**, titled as a draft: it must be reviewed and approved before launch. Created only if no terms page exists. No contact detail is invented. |

The app has one content page (`terms`); about/contact/instructions are
therefore FAQs, and the policies are sections of the draft terms page.

## How demo data is marked and isolated

* Every row the seeder creates, and every real value it changes (with the
  value before and after), is registered in `demo_records`.
* Conventions no real record can carry: e-mails at `demo.waffrli.test`,
  phones `+1 202 555 …`, order numbers `DEMO-…`, plan codes `demo-…`,
  banner codes `demo-hama-…`, descriptions saying "demo".
* A real customer cannot add or order a demo product; a demo customer can
  order demo products only (cart and checkout).
* Demo orders go to demo drivers only; real orders never to a demo driver.
* Demo PLUS plans are shown to and requestable by demo customers only.
* Dashboards and finance figures leave demo orders, payments, customers,
  drivers and PLUS figures out unless `WAFFRLI_DEMO_DATA_IN_REPORTS=true`
  (default: out in production, in elsewhere).
* While seeding, broadcasting, push and admin alerts are muted and queued
  jobs run in the seeding process (never on the queue worker). No SMS,
  push or e-mail is sent.
* Demo accounts have random unknown passwords. Test access:
  * customers: set `WAFFRLI_DEMO_LOGIN_ENABLED=true` and a 6–8 digit
    `WAFFRLI_DEMO_LOGIN_CODE` in the server's `.env.production`. The code
    works only for login (never recovery), only for a `+1 202 555` number
    that belongs to a demo customer; everything else in the OTP service
    (hashing, expiry, cooldown, limits, attempts, single use) is unchanged;
  * drivers: `waffrli:demo-data credentials` sets random passwords for
    drivers 1..N and writes them to a file in the server's private storage
    (`storage/app/private/demo/credentials/hama-demo-accounts.txt`). Nothing
    is printed or committed. `purge` deletes the file.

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
4. Optional: `php artisan waffrli:demo-data credentials --drivers=5 --confirm-production`, then set the demo login variables and restart the app containers.
5. Before launch: `php artisan waffrli:demo-data purge --confirm-production`.

## Known limits

* The licensed library has 45 photos. Openverse rate-limited the search for
  more product photos (3 of 61 queries completed), so pharmacy, household
  and some grocery items show their category picture. No unreviewed photo
  was added.
* Store pictures are illustrative (the kind of shop), not photos of the
  stores themselves.
