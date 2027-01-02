# PROMPT — WAFFRLI Customer Flutter app: optional add-ons, random order references, store pictures and order

You are working on the existing WAFFRLI **customer** Flutter app (Arabic RTL first, English LTR). Implement exactly what is described here, with tests. Everything else stays as it is: packages, offers, PLUS, wallet, self-pickup, checkout, cancellation, ratings. Use only the endpoints and fields below. If something is missing, ask; do not invent it.

**This prompt replaces `WAFFRLI_CUSTOMER_BRANDING_SORTING_FLUTTER_PROMPT.md`.** Order numbers and add-ons changed since then; the parts that are still valid are repeated here.

**Is an update required?** Yes. Installed versions keep working: no endpoint or field was added, removed or renamed in this release.

- API: `{API_BASE}/api/v1/customer/…`, same token, headers and envelope `{"data", "status", "error", "statusCode"}` (with `error_code` on many refusals).
- Contract with examples: `backend/docs/waffrli/openapi/waffrli-api.yaml`.

---

# Part 1 — this release (2027-01-06)

## 1. Add-ons are simple and optional

`GET branches/{branch}/products/{product}` answers `data.product.option_groups[]`. Each group has a `kind`:

| `kind` | Meaning | Control |
|---|---|---|
| `addon` | optional extras | **checkboxes**: none, one, several or all |
| `size` | exactly one | radio, as today |
| `choice` | the group's own minimum and maximum | as today (radio when `max_select` is 1, otherwise checkboxes with the limit) |

```json
{
  "id": 25, "name": "Shawarma sandwich",
  "price": {"amount": "20000.00", "currency": "SYP", "display": null},
  "is_available": true,
  "requires_options": true,
  "option_groups": [
    {
      "id": 9, "name": "Add-ons", "kind": "addon", "min_select": 0, "max_select": 3,
      "options": [
        {"id": 24, "name": "Garlic cream", "max_quantity": 1, "price_delta": {"amount": "1000.00", "currency": "SYP", "display": null}, "is_available": true},
        {"id": 25, "name": "Pomegranate molasses", "max_quantity": 1, "price_delta": {"amount": "2000.00", "currency": "SYP", "display": null}, "is_available": true},
        {"id": 26, "name": "Pickles", "max_quantity": 1, "price_delta": {"amount": "0.00", "currency": "SYP", "display": null}, "is_available": true}
      ]
    },
    {
      "id": 10, "name": "Size", "kind": "size", "min_select": 1, "max_select": 1,
      "options": [
        {"id": 27, "name": "Regular", "max_quantity": 1, "price_delta": {"amount": "0.00", "currency": "SYP", "display": null}, "is_available": true},
        {"id": 28, "name": "Large", "max_quantity": 1, "price_delta": {"amount": "5000.00", "currency": "SYP", "display": null}, "is_available": true}
      ]
    }
  ]
}
```

(`requires_options` is `true` here because of the size. Add-ons never make it `true`.)

**For `kind == "addon"`:**

- One row per add-on: checkbox, name, price (`+ 1,000`), or «مجاني» / "Free" when the amount is zero. The whole row can be tapped. Nothing is selected at the start.
- **Remove**: the `+` / `−` buttons and any quantity of an add-on, "choose up to N", "N of M selected", "required", and every check that blocks the button because of add-ons.
- **Do not read** `min_select`, `max_select` and `max_quantity` of these groups. An older backend may send other values; the app behaves the same. No limit on how many different add-ons are chosen.
- `is_available: false`: shown disabled, cannot be chosen.
- Under the group's name: «اختياري» / "Optional".
- An unknown or missing `kind`: follow `min_select` and `max_select` as today.

Groups of kind `size` and `choice` keep their rules, their messages and, where `max_quantity` is above 1, their stepper. Do not turn them into add-ons, and do not invent new required choices.

**The quantity of the product itself stays** (1–99) and multiplies everything.

## 2. Price on the product page

`(product price + chosen options) × quantity`. With the sandwich above and the regular size:

| Chosen | One | Two |
|---|---|---|
| no add-on | 20,000 | 40,000 |
| garlic cream | 21,000 | 42,000 |
| pomegranate molasses | 22,000 | 44,000 |
| both | 23,000 | **46,000** |
| all three | 23,000 | 46,000 |

Add with `Decimal`, never `double`. This sum is for display; the cart shows the server's numbers (offers and PLUS are applied there). Always use the `price_delta` of the product and branch on screen: the same add-on can cost something else in another product or branch.

## 3. Cart

`POST cart/items`:

```json
{"branch_id": 1, "product_id": 25, "quantity": 2, "options": [{"id": 27}, {"id": 24}, {"id": 25}], "notes": null}
```

- Send each chosen id once, without `quantity` for add-ons. `options` may be `[]` or missing when nothing is chosen.
- Send no prices: the server does not read them.
- A countable `choice` option (`max_quantity` above 1) is still sent as `{"id": 31, "quantity": 2}`.

Answer (`data.cart.items[]`, shortened):

```json
{
  "id": 1, "product_id": 25, "name": "Shawarma sandwich", "quantity": 2, "notes": null, "is_available": true,
  "options": [
    {"id": 24, "name": "Garlic cream", "group": "Add-ons", "quantity": 1, "unit_price_delta": "1000.00", "total_price_delta": "1000.00"},
    {"id": 25, "name": "Pomegranate molasses", "group": "Add-ons", "quantity": 1, "unit_price_delta": "2000.00", "total_price_delta": "2000.00"},
    {"id": 27, "name": "Regular", "group": "Size", "quantity": 1, "unit_price_delta": "0.00", "total_price_delta": "0.00"}
  ],
  "currency": "SYP", "base_unit_price": "20000.00", "options_unit_price": "3000.00", "unit_price": "23000.00",
  "line_subtotal": "46000.00", "offer_discount": "0.00", "line_total": "46000.00"
}
```

- The option's `quantity` is **per piece** of the product: do not multiply it by the line's quantity, and show «× N» only when it is above 1.
- The same product with the same choices joins the existing line; other choices make a new line.
- **Lines and orders saved before** may have an add-on with a quantity above 1. Show it as received. Do not correct it.

**Changing a line.** `PATCH cart/items/{item}` takes `quantity` (0–99; 0 removes the line) and `notes` only. There is no endpoint that changes the options of a line. To edit add-ons: open the product with the line's option ids preselected, add the new choice with `POST cart/items`, and after it succeeds remove the old line with `DELETE cart/items/{item}`. If the choice did not change, send only the `PATCH`. If the delete fails, show the cart as the server has it.

## 4. Errors

| HTTP | `error_code` | When | In the app |
|---|---|---|---|
| 422 | `option_invalid` | an option was removed, switched off or is not sold in this branch | show `error`, load the product again, drop ids that are gone |
| 422 | `option_selection_rule` | a size or a choice is missing or too many | show `error`, scroll to that group |
| 422 | `item_unavailable` | the product is not available | as today |

```json
{"data": null, "status": false, "error": "Choose between 1 and 1 options for Size.", "statusCode": 422, "error_code": "option_selection_rule"}
```

Before `POST carts/{cart}/checkout` the app checks nothing about add-ons. An `issue` on the cart and a refusal of the checkout are handled as today, with the same `Idempotency-Key` rules.

Packages (`cart/packages`) are not affected: their contents and choices are fixed by the store. Show them as today.

## 5. Order references are random

New orders have `WF` and random digits, six or more: `WF583921`, `WF274806`, `WF916350`. Older orders keep theirs: `WF000125`, `WF7K3QXM`, `WF261110-8RSIEC`.

- The field is the same: `order_number`, a **string**. Show it as received, never shorten, pad or parse it.
- A higher number does not mean a newer order. Sort by the order of the list or `created_at`, never by the number.
- Delete any check on its length or pattern. Let it wrap or scale; do not end it with "…".
- In Arabic keep it left to right with Western digits. Copy must copy the exact value.
- Use `id` for requests, routes and keys.

---

# Part 2 — release of 2027-01-05, in case it is not in the app yet

Skip what is already done.

## 6. Store logo and cover image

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

## 7. Store order comes from the backend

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

## 8. Notification texts

The **body** no longer contains the order number. The title keeps it.

| Event | Before | Now |
|---|---|---|
| `order.accepted` AR | تم قبول طلبك WF7K3QXM | تم قبول طلبك |
| `order.accepted` EN | Your order WF7K3QXM was accepted. | Your order was accepted. |
| `order.picked_up` AR | طلبك WF7K3QXM في الطريق إليك | طلبك في الطريق إليك |
| `order.cancelled` EN | Your order WF7K3QXM was cancelled. | Your order was cancelled. |

Title, unchanged: «الطلب WF583921» / "Order WF583921".

The data is unchanged in all three channels:

- FCM `data` (strings): `event`, `notification_id`, `order_id`, `order_number`, …
- Reverb `notification.created`: `event`, `title`, `message`, `order_id`, `order_number`, …
- `GET notifications`: `id`, `type`, `event`, `title`, `message`, `references {order_id, order_number}`, `read_at`, `created_at`.

So: open the order with `order_id`; deduplicate with the notification id as today; **never read an order number out of the text**. If such code exists, replace it with `order_id`. Notifications saved earlier keep their old text; do not edit them.

---

# Part 3 — released after 2026-12-30, in case it is not in the app yet

1. **Store picture in orders.** `branch.store.logo_url` and `logo_thumb_url` in `GET orders`, `GET orders/{order}` and the checkout and cancel answers. Read them from the order, not from the catalog.
2. **Search.** `GET search?q=` ignores Arabic spelling differences (`أ إ آ ا`, `ى ي`, diacritics) and word order, and answers `totals {products, branches}`. With `type=products` or `type=branches` it answers that list alone with `pagination`; `page` from 1, `per_page` 1–50 (20), and the same `sort_seed` for every page. Another `type` is 422. Send the text as typed and delete the app's own retry searches. Missing `totals` = older backend: keep the previous behaviour.
3. **Arabic texts have no closing full stop.** Never compare message texts; use `error_code` or the HTTP status.

---

# Texts

| Key | Arabic | English |
|---|---|---|
| `addonsOptional` | اختياري | Optional |
| `addonFree` | مجاني | Free |
| `addonSemantics` | {name}، {price} | {name}, {price} |
| `cartEditAddons` | تعديل الإضافات | Edit add-ons |
| `storeCoverSemantics` | صورة متجر {store} | {store} cover image |
| `storeLogoSemantics` | شعار {store} | {store} logo |
| `orderNumberCopied` | تم نسخ رقم الطلب | Order number copied |

Arabic texts have no closing full stop. Names of groups and add-ons come from the API in the language of `Accept-Language`.

# Tests

1. Add-on group with none, one, several and all selected: the request holds exactly the chosen ids, once each; the button is never blocked by add-ons.
2. An add-on group with `min_select: 1`, `max_select: 1`, `max_quantity: 5` (older backend): still free checkboxes, no stepper, no counter.
3. Prices of the table above, with quantity 1 and 2, a free add-on, and amounts as decimals.
4. A product with a size and add-ons: the size is required, add-ons are not. A `choice` with a limit and one with `max_quantity` above 1 work as before.
5. Cart: same choices join, other choices make a second line; editing add-ons adds first and removes the old line after; an old line with an add-on × 2 is shown unchanged.
6. 422 `option_invalid` and `option_selection_rule`; double tap on "Add to cart" sends once.
7. Packages with and without choices: existing tests stay green.
8. References `WF583921`, `WF5839210`, `WF000125`, `WF7K3QXM`, `WF261110-8RSIEC` in full in both languages, copied exactly; the order list is not sorted by the number.
9. Store pictures (four URLs, `null`, missing keys, load error), stores in the received order, `sort_seed` on page 2, a repeated `id` dropped.
10. A notification without a number in its body opens the right order by `order_id`: foreground, background, closed app, list. The same one by Reverb and FCM is shown once.
11. Screen reader: each add-on is read as a checkbox with name, price and state.
12. `flutter analyze` and `flutter test` without new problems; screenshots of the product page, cart, Home and order details in both languages, light and dark.

Deliver: the changed files, the test results, and a list of anything not finished.
