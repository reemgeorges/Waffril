# PROMPT — WAFFRLI Customer Flutter app: cover image, store order, WF order numbers, notification texts

> **Replaced on 2027-01-06 by `WAFFRLI_CUSTOMER_ADDONS_ORDER_REFS_FLUTTER_PROMPT.md`.** Order numbers (section 3) and add-ons (section 5) changed; do not implement this file.

You are working on the existing WAFFRLI **customer** Flutter app (Arabic RTL first, English LTR). Implement exactly what is described here, with tests. Everything else stays as it is: packages, offers, PLUS, wallet, self-pickup, checkout, cancellation, ratings. Use only the endpoints and fields below. If something is missing, ask; do not invent it.

**Is an update required?** Yes, to show the cover image and the store order correctly. Installed versions keep working: every change is an addition, and no field was removed or renamed.

- API: `{API_BASE}/api/v1/customer/…`, same token, headers and envelope `{"data", "status", "error", "statusCode"}` (with `error_code` on many refusals).
- Contract with examples: `backend/docs/waffrli/openapi/waffrli-api.yaml`.

---

# Part 1 — this release (2027-01-05)

## 1. Store logo and cover image

Each store now has two separate pictures. The branch's `store` object carries both:

```json
"store": {
  "id": 1, "name": "Shami Grill",
  "logo_url": "https://…/stores/logo.webp",
  "logo_thumb_url": "https://…/stores/thumbs/logo-400.webp",
  "image_url": "https://…/stores/covers/cover.webp",
  "image_thumb_url": "https://…/stores/covers/thumbs/cover-400.webp",
  "plus_discount_percent": null, "categories": [{"id": 1, "name": "Restaurants"}]
}
```

`image_url` and `image_thumb_url` are **new**, in exactly these answers:

| Endpoint | Where |
|---|---|
| `GET branches` | `data.branches[].store` |
| `GET branches/{branch}` | `data.branch.store` |
| `GET search` | `data.branches[].store` |

They are **not** in orders, carts, packages, products or offers. Those show the logo, as today.

Each of the four fields is a full URL or `null`; a missing field counts as `null`. A thumbnail may be `null` while its original exists. Nothing is filled in for existing stores: until an administrator uploads a cover, `image_url` is `null`.

| Place | Picture, first one that exists and loads |
|---|---|
| Store page header (wide) | `image_url` → `logo_url` → placeholder |
| Large store card (Home, suggested stores, wide list cards) | `image_thumb_url` → `image_url` → `logo_thumb_url` → `logo_url` → placeholder |
| Small square or round logo (list rows, search rows, cart, orders, packages) | `logo_thumb_url` → `logo_url` → placeholder. **Never the cover** |
| Store page, next to the store name | the logo, only when the store has both pictures, so the same picture is not shown twice |

- Cover: `BoxFit.cover`, with the existing dark gradient under text and buttons. Administrators are asked for a wide picture (16:9).
- Logo: `BoxFit.contain` on a neutral surface. It may be a **transparent** WebP: do not put black behind it, and check it in dark mode.
- A load error moves on to the next picture in the row above. Cache by URL: a replaced picture has a new URL.
- Semantics label of a picture: the store name.

## 2. Store order comes from the backend

`GET branches` (Home stores, "all stores", a category, a subsection, `search=`) returns stores in this order, decided **before pagination**:

1. open stores, then closed stores;
2. in each group, stores with a place chosen by the administrator, 1 first;
3. then the remaining stores in the rotating order of `sort_seed`.

Example: A open place 1, B open place 2, C open without a place, D closed place 1, E closed place 2 → **A, B, C, D, E**.

`GET search` puts the best text match first, then uses the same order.

- **Show the rows exactly as received.** Delete every local `sort`, shuffle, "open first" regrouping or distance sort of store lists that runs by default.
- Pagination is unchanged: append page after page; page 1 answers `sort_seed`; send the same `sort_seed` for pages 2+; a new launch or pull-to-refresh starts without it. Drop a repeated `id` between pages.
- The place itself is not in the API. Do not look for it, and do not show it.
- `is_open_now` can change while a list is on screen: update the badge, keep the order until the next refresh.
- There is **no "featured stores" endpoint**. Home stores are `GET branches`. `GET products/featured` is for products and keeps its own order.
- The stores filter in `GET packages` (`data.stores`) also follows the chosen places; the packages themselves keep their order.

## 3. Order numbers

New orders are numbered `WF000001`, `WF000002`, … `WF000125`, and later `WF1000000`. Older orders keep their reference, for example `WF7K3QXM` or `WF261110-8RSIEC`.

- The field is the same: `order_number`, a **string**. Show it as received, never shorten, pad, parse, or count with it. Numbers may skip.
- Delete any check on its length or pattern. Let it wrap or scale; do not end it with "…".
- In Arabic keep it left to right (`Directionality` LTR or a `textDirection: TextDirection.ltr` on that text), with Western digits. Copy must copy the exact value.
- Use `id` for requests, routes and keys, never `order_number`.

## 4. Notification texts

The **body** no longer contains the order number. The title keeps it.

| Event | Before | Now |
|---|---|---|
| `order.accepted` AR | تم قبول طلبك WF7K3QXM | تم قبول طلبك |
| `order.accepted` EN | Your order WF7K3QXM was accepted. | Your order was accepted. |
| `order.picked_up` AR | طلبك WF7K3QXM في الطريق إليك | طلبك في الطريق إليك |
| `order.cancelled` EN | Your order WF7K3QXM was cancelled. | Your order was cancelled. |

Title, unchanged: «الطلب WF000125» / "Order WF000125".

The data is unchanged in all three channels:

- FCM `data` (strings): `event`, `notification_id`, `order_id`, `order_number`, …
- Reverb `notification.created`: `event`, `title`, `message`, `order_id`, `order_number`, …
- `GET notifications`: `id`, `type`, `event`, `title`, `message`, `references {order_id, order_number}`, `read_at`, `created_at`.

So: open the order with `order_id`; deduplicate with the notification id as today; **never read an order number out of the text**. If such code exists, replace it with `order_id`. Notifications saved earlier keep their old text; do not edit them.

## 5. Product add-ons

Administrators now choose add-ons from one list per store («إضافات المنتجات»). For the app **nothing changes**: an add-on arrives as an ordinary option in `option_groups[].options[]` of `GET branches/{branch}/products/{product}` with `id`, `name`, `max_quantity`, `price_delta`, `is_available`, and is sent as an option of `POST cart/items`.

- Prices differ between products and branches: always use `price_delta` of the product being shown, never a cached price of an option with the same name.
- An option may disappear or be renamed between opening the product and adding it. A 422 shows `error` and reloads the product, as today.
- Past orders keep the names and prices they were placed with.

---

# Part 2 — released after 2026-12-30, in case it is not in the app yet

Skip what is already done.

1. **Store picture in orders.** `branch.store.logo_url` and `logo_thumb_url` in `GET orders`, `GET orders/{order}` and the checkout and cancel answers. Read them from the order, not from the catalog.
2. **Search.** `GET search?q=` ignores Arabic spelling differences (`أ إ آ ا`, `ى ي`, diacritics) and word order, and answers `totals {products, branches}`. With `type=products` or `type=branches` it answers that list alone with `pagination`; `page` from 1, `per_page` 1–50 (20), and the same `sort_seed` for every page. Another `type` is 422. Send the text as typed and delete the app's own retry searches. Missing `totals` = older backend: keep the previous behaviour.
3. **Arabic texts have no closing full stop.** Never compare message texts; use `error_code` or the HTTP status.

---

# Texts

| Key | Arabic | English |
|---|---|---|
| `storeCoverSemantics` | صورة متجر {store} | {store} cover image |
| `storeLogoSemantics` | شعار {store} | {store} logo |
| `orderNumberCopied` | تم نسخ رقم الطلب | Order number copied |

Arabic texts have no closing full stop.

# Tests

1. Model: a store with four URLs, with `null` values, and with the two new keys missing.
2. Header and large card: cover; no cover → logo; cover fails to load → logo; nothing → placeholder. Small logo places never use the cover. The logo beside the name appears only when both exist.
3. Lists: rows stay in the received order with mixed `is_open_now`; page 2 is appended with the same `sort_seed`; a repeated `id` is dropped; refresh draws a new order.
4. Order numbers `WF000125`, `WF1000000`, `WF7K3QXM`, `WF261110-8RSIEC` are shown in full in both languages, left to right, and copied exactly.
5. A notification without a number in its body opens the right order by `order_id`: in the foreground, from the background, from a closed app, and from the notification list. The same notification by Reverb and FCM is shown once.
6. Product options, cart, checkout (delivery and pickup), packages and order details: existing tests stay green.
7. `flutter analyze` and `flutter test` without new problems; screenshots of Home, the store page and order details in both languages, light and dark.

Deliver: the changed files, the test results, and a list of anything not finished.
