# WAFFRLI — Phase 5 mobile handoff (2026-12-24)

For the Flutter customer and driver apps. Every JSON example is a real response captured from
isolated tests on synthetic data (long objects trimmed with `…`).

> **Update, phase 6 (2026-12-24).** Phase 5 was merged into `main` as `3f9fdf6`; the table below shows the state
> when this file was written. By business decision packages have **unlimited quantity**: section 4 is
> superseded. `insufficient_stock` is no longer sent and `stock_left` is always `null`; an app that already
> handles them needs no change. Only the limit of 99 per cart line remains (`quantity_limit`).

## Status: implemented is not deployed

| | State |
|---|---|
| Backend and website code | Implemented and tested on branch `claude/phase-5-performance` |
| `main` / production | **Not merged, not deployed** when this file was written |
| Flutter apps | Not changed; the work for each app is listed below |

Everything is additive. Released apps keep working against the new backend, and new apps must keep
working against the old one: treat every new field as optional.

**How to tell that production has this release:** an unauthenticated
`GET {API_BASE}/api/v1/customer/content/privacy` answers in the standard envelope. The message says
the page is *not published yet* (404), or it returns the page (200). An older backend answers 404
with a generic route message. `image_thumb_url` present in a product card is the second sign.

---

## 1. Breaking behaviour to know about

There is one intentional removal: **customers no longer receive `driver.location`** on
`private-order.{id}`. According to the project owner the customer app already ignores it. Keep the channel subscription: status
changes still arrive there. `tracking` in `order.status_changed` still means "this order channel is
active", so keep leaving the channel when it is `false`; it says nothing about GPS.

Cart package requests that used to be accepted and then made the cart unpriceable are now refused
straight away (section 4).

## 2. Thumbnails

New optional fields, always next to the existing one:

| Field | Where |
|---|---|
| `image_thumb_url` | product cards and details, search, featured, favorites, offers' product, packages, cart items, cart package lines, product categories, store categories |
| `logo_thumb_url` | every `store` object that has `logo_url` |

About 400 px wide WebP, aspect ratio and transparency kept, never upscaled. `null` when there is no
image, when the image is animated, or when the thumbnail has not been generated yet (images uploaded
before this release stay `null` until the maintenance command runs on the server).

```json
{ "name": "Shami Grill", "logo_url": "…/storage/stores/shami.webp",
  "logo_thumb_url": "…/storage/stores/thumbs/shami-400.webp" }
```

**Flutter:** in lists use `image_thumb_url ?? image_url`; on detail screens keep `image_url`.
A thumbnail can equal the full image URL when the original is already small. Measured on a
1600×1600 synthetic photo: 361 KB full WebP, 50 KB thumbnail.

## 3. Offer details on product cards

`offer` (still `null` without an offer) gains two fields. `price_after_offer` is unchanged and stays
the price to display; do not recompute it.

```json
"price": { "amount": "325.00", "currency": "SYP", "display": null },
"offer": { "id": 6, "name": "Ten",
  "price_after_offer": { "amount": "292.50", "currency": "SYP", "display": null },
  "discount_type": "percent", "discount_value": "10" }
```
```json
"offer": { "id": 6, "name": "Ten",
  "price_after_offer": { "amount": "260.00", "currency": "SYP", "display": null },
  "discount_type": "fixed", "discount_value": { "amount": "65.00", "currency": "SYP", "display": null } }
```

- `discount_type`: `"percent"` or `"fixed"`. Hide the badge for any other value.
- `discount_value`: a **decimal string** for `percent`, a **price object** for `fixed`.
- Parse the percentage as a decimal: product cards send `"10"`, `GET offers` sends `"10.0000"`.
- Favorites carry no offer (unchanged). Cart and order lines keep their existing `offer` /
  `offer_discount` fields.

## 4. Package stock in the cart (superseded: see the update above)

`POST cart/packages` and `PATCH cart/packages/{line}` now check the quantity the line **would have**
(existing plus added). A refusal leaves the cart exactly as it was. Nothing is reserved until
checkout, which checks again.

```json
{ "data": null, "status": false, "error": "Only 3 of this package are left. Choose a smaller quantity.",
  "statusCode": 422, "error_code": "insufficient_stock" }
```
Arabic: `"تبقّى 3 فقط من هذه الباقة. اختر كمية أقل."`

| `error_code` | Meaning | App |
|---|---|---|
| `insufficient_stock` | more than the branch has left | show `error`, keep the old quantity |
| `package_unavailable` | inactive, not at this branch, a component is unavailable, or no price | show `error`, refresh packages |
| `quantity_limit` | more than 99 on one line (was silently capped) | cap the stepper at 99 |

If the stock runs out after the cart was built, checkout answers 422 `package_unavailable` (or
`insufficient_stock` if another customer takes the last ones at the same moment): re-read the cart.
Retrying a checkout with the **same** `Idempotency-Key` still returns the original order, even when that
order took the last package.

`stock_left` on a package (`null` = not tracked) lets the stepper stop early. Only packages have
stock; ordinary products have availability, not a count.

## 5. Option quantity limit

One rule everywhere: the option's own `max_quantity` (already in product details), never above
**50**. The API used to refuse anything above 20.

- Above the option's `max_quantity`: 422, `error_code: option_invalid`.
- Above 50: 422 with `errors` and no `error_code`:
  `{"errors": {"options.1.quantity": ["The options.1.quantity field must be between 1 and 50."]}, …}`

**Flutter:** drive the stepper from `max_quantity`; if the app has a fixed limit of 20, remove it.

## 6. Error codes

Business refusals may carry `error_code`: stable, snake_case, same in every language. The status,
`error` and the envelope are unchanged, and errors without a code look exactly as before.

```json
{ "data": null, "status": false,
  "error": "Prices changed since you opened your cart. The new total is 550.16 SYP. Please review your cart and confirm again.",
  "statusCode": 409, "error_code": "price_changed" }
```

**Customer**

| HTTP | `error_code` |
|---|---|
| 403 | `ordering_blocked`, `account_suspended` |
| 409 | `price_changed`, `ordering_paused`, `checkout_conflict`, `plus_benefit_unavailable`, `orders_in_progress`, `account_pending_deletion`, `account_closed` |
| 422 | `package_unavailable`, `insufficient_stock`, `quantity_limit`, `item_unavailable`, `option_invalid`, `option_selection_rule`, `store_closed`, `store_not_accepting`, `delivery_not_covered`, `below_min_order`, `not_in_your_city`, `cart_empty` |

**Driver**

| HTTP | `error_code` |
|---|---|
| 409 | `already_delivered`, `already_returning`, `orders_open`, `return_required`, `trip_assignment_failed` (accepting an offer: nothing was assigned, the driver may retry), `restaurant_payment_not_applicable`, `restaurant_payment_not_allowed`, `restaurant_payment_already_confirmed` |
| 422 | `return_location_required`, `location_mocked_location`, `location_stale_fix`, `location_inaccurate_fix`, `location_invalid_coordinates`, `restaurant_payment_amount_mismatch`, `restaurant_payment_currency_mismatch`, `illegal_transition` |

Two codes also occur with another status: `not_in_your_city` (404 when opening a store of another
city) and `plus_benefit_unavailable` (422). Branch on the code, not on the pair.

**Flutter:** add `String? errorCode` to the API error model. Branch on the code, display `error`,
and treat an unknown code like no code. An older backend sends no `error_code`, so keep whatever
fallback the app uses today for `price_changed`.

## 7. Order history filters (customer)

`GET orders` accepts optional filters next to `scope`, `page` and `per_page`:

| Parameter | Value |
|---|---|
| `status` | one or several, comma-separated: `pending`, `accepted`, `assigned`, `picked_up`, `driver_arrived`, `delivered`, `cancelled` |
| `from`, `to` | `YYYY-MM-DD`, both days included, `to` ≥ `from` |

Days are calendar days in **Asia/Damascus**, applied to the order's creation time: an order placed
at 21:30 UTC on 1 December belongs to 2 December. Filtering happens before pagination, so `total`
and `last_page` describe the filtered list.

`GET orders?status=delivered,cancelled&per_page=1` →
`"pagination": {"current_page": 1, "per_page": 1, "total": 2, "last_page": 2}`

An invalid value answers 422 with `errors`. An older backend ignores these parameters and returns
everything, so check the returned statuses if you support both.

## 8. Address updates

Both `PATCH addresses/{id}` and `PUT addresses/{id}` work and do the same partial update. The app's
`PATCH` was right; earlier documentation that said `PUT` was wrong. No change needed.

## 9. Driver app

**Notifications.** `GET notifications` items have `trip_id` (int or null). Push and realtime already
carried it.

```json
{ "event": "driver.trip_return_requested", "order_id": null, "order_number": null, "trip_id": 1,
  "message": "Please return to the office Head office after your deliveries.", "read_at": null, … }
```

**Trip history.** `GET trips?include_cancelled=1` adds cancelled trips. Without it, completed trips
only, as today.

**Arrival at the office.** A position sent with `POST trip/arrived-office` is refused when it is
mocked, older than 120 s, less accurate than 100 m, or invalid:

```json
{ "data": null, "status": false,
  "error": "Your position could not confirm the arrival at the office: a simulated location cannot be used.",
  "statusCode": 422, "error_code": "location_mocked_location" }
```

Send `is_mocked` honestly, take a fresh fix right before the call, and offer "Try again". With no
usable GPS, call it without a body: that is still accepted and reviewed by an administrator.
`POST trip/finish` never fails because of a bad fix.

**Reporting interval.** Keep about 12 seconds. A proposal for stationary drivers is in
`backend/docs/waffrli/driver-gps-reporting-recommendations.md`; do not implement it before it is
agreed.

## 10. Privacy policy and account deletion

| Page | Path on the customer website | Notes |
|---|---|---|
| Privacy policy | `/privacy-policy` | Shows the text the owner publishes in the dashboard; "not published yet" until then |
| Account deletion | `/delete-account` | Public; signs the customer in with the existing phone code, then runs the same `DELETE me` |

**The final public URLs are not available yet**: the pages are not deployed and the policy text is an
unpublished draft. Once live, the URLs are the website's address plus the paths above; use them in
Google Play and in the app's account screen.

The text is also available as JSON: `GET /api/v1/customer/content/privacy` (public).

`DELETE me` itself is unchanged. It answers 409 while an order is in progress, now with a code:

```json
{ "data": null, "status": false, "error": "You have orders in progress. Delete your account after they are completed.",
  "statusCode": 409, "error_code": "orders_in_progress" }
```

**Needed from the Flutter developer before the policy is published:** the exact list of telemetry in
the released builds (Crashlytics, Performance Monitoring, Analytics, anything else), and whether the
app reads the device location for anything besides placing an address pin.

## 11. Checklist

**Customer app**
- [ ] `image_thumb_url` / `logo_thumb_url` in lists, with fallback
- [ ] Offer badge from `discount_type` / `discount_value`
- [ ] `errorCode` in the error model; `price_changed`, `insufficient_stock`, `package_unavailable`
- [ ] Package stepper limited by `stock_left` and 99; option stepper by `max_quantity`
- [ ] Order history filters
- [ ] Links to the two pages once live; telemetry list for the policy
- [ ] Optional: remove the `driver.location` handler

**Driver app**
- [ ] Open the trip from `trip_id` in the notification list
- [ ] Handle the four `location_*` codes on arrival; `return_required` on finish
- [ ] Optional: cancelled trips toggle
