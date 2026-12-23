# Eight enhancements (2026-12-23)

Backend, dashboard and website changes. Every money rule has ONE server-side
implementation; prices, discounts, rates, distances and totals sent by apps or the
website are never trusted.

## 1. Locked return-to-office distance

`DriverTripService::startReturn` / `lockReturnDistance`; see `driver-trips.md`.

* Origin: the driver's fix sent with `POST /driver/trip/return`, else the last reported
  position when recent and accurate; mocked fixes refused. Destination: the office.
* OSRM road distance is snapshotted once (`return_locked_distance_m`, `return_lock_*`).
* Payable = actual delivery distance + locked return (when `driver_pay.pay_return_distance`).
* No valid GPS → 422 with a reason. OSRM unavailable → `pending_routing` (retried; never a
  straight line). New order during the return → lock voided and kept in `return_lock_history`.
* Arrival optional: finish while returning, or auto-completion after
  `office.return_auto_complete_minutes` (default 90).
* **Production prerequisite**: OSRM must be configured (`ROUTING_DRIVER=osrm`), otherwise every
  return stays `pending_routing` and its return distance is not paid.

## 2. Marketing audiences

Dashboard → Marketing → New campaign: multi-select **regular customers**, **active PLUS
customers**, **drivers**, plus presets **all customers** and **everyone**. Regular and PLUS are
mutually exclusive (`App\Support\Plus\PlusEligibility`: an active cycle with
`starts_at ≤ now < ends_at`; expired memberships are regular). The form shows the estimated
unique recipients (and those with a device) before sending. Recipients and device tokens are
de-duplicated; a scheduled campaign (`scheduled_for`) resolves eligibility when it is delivered
(`waffrli:marketing-dispatch-due`, every minute). Per-group counts and skipped-as-already-sent
counts are stored; retries never notify a recipient twice.

## 3. Optional area and street

`user_addresses.address_line` is nullable (migration `2026_12_23_100000`). API, dashboard and
website accept an empty value; drivers see `delivery.address = null` when absent.

## 4. Open stores first

`StoreDisplayOrder::apply` orders `CASE WHEN branch open now THEN 0 ELSE 1 END`, then the
session-seeded random key, before pagination. Open = `BranchHoursService` (weekly slots,
overnight slots, temporary/manual closures). `is_accepting_orders` is not part of "open".
The open set is snapshotted per customer and seed (page 1 refreshes it), so paging is stable.

## 5. Restaurant discount split

`App\Support\Orders\RestaurantTerms` (snapshotted at checkout on the order).

```
base                = merchandise subtotal − public offers   (offers restaurant-funded: default)
                    = merchandise subtotal                   (WAFFRLI_OFFERS_FUNDED_BY=platform)
restaurant discount = round(base × stores.restaurant_discount_percent / 100)
restaurant payable  = base − restaurant discount
platform retained   = (subtotal − offers − PLUS merchandise discount) − restaurant payable
customer total      = subtotal − offers − PLUS + delivery          (unchanged)
```

Example — subtotal 100,000 SYP, restaurant 20 %, PLUS 10 %, delivery 5,000:

| customer | pays | restaurant payable | platform retained |
|---|---|---|---|
| regular | 105,000 | 80,000 | 20,000 |
| PLUS | 95,000 | 80,000 | 10,000 |

* Order snapshot: `restaurant_discount_percent`, `restaurant_discount_base`,
  `restaurant_discount_amount`, `restaurant_payable_amount`, `platform_retained_discount_amount`
  (signed), `restaurant_terms_basis`; the customer PLUS merchandise discount is the existing
  `plus_discount_amount`. Orders placed before keep `null` (never back-filled).
* PLUS benefit stays in `plus_store_discounts`; `stores.plus_discount_percent` is not revived.
  Validation PLUS % ≤ restaurant % in Store management and PLUS plan store discounts.
* Driver: `payment.restaurant_payable`, `payment.restaurant_payment`, and
  `POST /driver/orders/{order}/restaurant-payment` (idempotent; exact amount; one per order:
  driver, order, store, branch, amount, currency, timestamp).
* Cash settlement: `restaurant_paid_amount` offsets the day's customer cash;
  `remaining = cash − restaurant paid − received − written off`;
  `reimbursement due = restaurant paid − cash − reimbursed` (admin action "Reimburse the driver",
  receipt kind `reimbursement`). Trip earnings are separate.
* Never exposed to customers (API, website, cart, orders).

**Business decisions applied (please confirm):**
1. Public offers are restaurant-funded by default (restaurant payable on the offer price).
   Switch with `WAFFRLI_OFFERS_FUNDED_BY=platform`.
2. PLUS member exceptions/overrides and fixed-amount PLUS rules may exceed the restaurant
   discount; the restaurant payable is unchanged and the platform retained amount becomes
   negative (platform subsidy, highlighted in the order view).
3. A store without restaurant terms is 0 % (restaurant paid the full merchandise; the platform
   funds any PLUS discount). Saving a PLUS % for it now requires setting the restaurant % first.
4. Packages count as merchandise (restaurant discount and PLUS apply to the package price).
5. The confirmation requires the exact payable; any other amount is refused (no guessed
   reimbursement) — the driver reports a problem instead.

## 6. Per-store USD rate and mixed-currency prices

`App\Support\Catalog\CatalogPrice`. `stores.usd_to_syp_rate` (stored SYP units per 1 USD);
`branch_products.price_currency/price_amount`, `branch_product_options.price_delta_currency/
price_delta_amount`, `store_packages.price_currency/price_amount`.

```
SYP item: customer price = amount
USD item: customer price = amount × store rate      (no rate → not orderable, never guessed)
no original currency (existing rows): the existing base price path (unchanged)
```

Dashboard: Store → "Prices in USD" (rate typed per 1 USD in new SYP); Product → Branch prices /
Option prices: currency, original amount, live customer-price preview; tables show
"2 USD × 120 = 240.00 ل.س". Rate changes apply to current prices immediately; orders snapshot
`price_snapshot` {original_currency, original_amount, store_usd_to_syp_rate, syp_amount,
final_amount, final_currency} on items and options and are never recalculated. Checkout
re-prices; optional `expected_total` → 409 on change.

## 7. Store packages (bundles)

Tables `store_packages`, `store_package_items`, `store_package_branches`, `cart_packages`;
`order_items.store_package_id`, `package_snapshot`, `package_stock_deducted`,
`package_stock_released_at` (`order_items.product_id` nullable for package lines).
`App\Services\Catalog\StorePackageService`.

* Dashboard → Stores → Packages: names/descriptions (ar/en), picture (WebP), price USD/SYP,
  same-store products with quantity, free flag and fixed options, branches with availability and
  optional stock. Same-store and option rules validated server-side; packages never nest.
* Orderable only when active, listed and available at the branch, stock sufficient, price
  computable and every component available with its options.
* One cart/order item at the package price; offers never apply on top; contents snapshotted.
* Stock deducted at checkout (row lock), restored once on cancellation.
* Website: store page "Packages" section, cart lines with contents, order details.

## 8. WebP image pipeline

`App\Services\Media\ImageOptimizer` + `App\Filament\Support\OptimizedImageUpload`, applied to
every dashboard image upload (stores, products, categories, store categories, sliders, startup
ads, packages). EXIF orientation, transparency, aspect ratio, per-purpose max box, no upscaling,
quality `WAFFRLI_IMAGE_WEBP_QUALITY` (default 82), decompression-bomb guard
`WAFFRLI_IMAGE_MAX_PIXELS`. Real `.webp` (`image/webp`) on the same disk/directory; the original
is removed after a successful conversion. SVG, animated GIF/WebP/APNG and non-images are kept as
uploaded. The Docker image build fails if GD lacks WebP/EXIF.
Optional one-off for old images (dry run by default, never run automatically):
`php artisan waffrli:images-optimize` / `--apply`.
