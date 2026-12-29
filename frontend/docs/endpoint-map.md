# Customer web: feature → endpoint map

Every website feature and the existing Laravel customer API it uses. No new
backend endpoint, field or response format is invented here.

**Evidence columns**

- **Route**: present in `routes/api/v1/customer.php` on `main` (82b1bb9).
- **Shape**: response shape captured from a **local, throwaway** Laravel
  (main 82b1bb9, SQLite, `WaffrliDemoSeeder`), not from the deployed server.
  The captured JSON is what the website's TypeScript types
  (`src/shared/api/types.ts`) and test fixtures follow.
- **Deployed**: whether the endpoint was exercised against
  `https://reem.tail182bf9.ts.net`. Only the public read-only checks W1/W2
  from the M1 report have been run there. Everything else is
  **staging-dependent** and needs the M2 gate: a separate staging, a QA
  customer and approved OTP delivery.

All paths are relative to `/api/v1/customer/`. The browser calls them on its
own origin; the BFF attaches the bearer token server-side. The token
endpoints (E02, E03, E05, E06) are reachable only through `/bff/auth/*`.

| Feature (handoff 02)      | Web route / component                   | Endpoint(s)                                                                                                                                | Route | Shape                                                             | Deployed                                    |
| ------------------------- | --------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------ | ----- | ----------------------------------------------------------------- | ------------------------------------------- |
| F02 Phone login           | `/login` phone step                     | E01 `POST auth/otp/request`                                                                                                                | ✅    | handoff 04 (OTP not requested locally)                            | ⏳ staging                                  |
| F03 OTP verify / resend   | `/login` code step                      | E02 via `POST /bff/auth/otp/verify`; resend = E01                                                                                          | ✅    | handoff 04                                                        | ⏳ staging                                  |
| F04 Registration          | `/login` name step                      | E03 via `POST /bff/auth/register`                                                                                                          | ✅    | handoff 04                                                        | ⏳ staging                                  |
| F05 Recovery (409)        | `/login` recovery dialog                | E04 `POST auth/recovery/request`, E05 via `POST /bff/auth/recovery/verify`                                                                 | ✅    | handoff 04                                                        | ⏳ staging                                  |
| F06 Session / one device  | `AuthProvider`, BFF                     | `GET /bff/session`; any 401 ends the session                                                                                               | n/a   | BFF                                                               | ⏳ staging                                  |
| F07 Logout                | header + account                        | E06 via `POST /bff/auth/logout`                                                                                                            | ✅    | BFF                                                               | ⏳ staging                                  |
| F08 Profile               | `/account/profile`                      | E07 `GET me`, E08 `PATCH me`                                                                                                               | ✅    | ✅ `me.json`                                                      | ⏳ staging (401 without session ✅ W2)      |
| F09 Avatar                | `/account/profile`                      | E09 `POST me/avatar` (multipart `avatar`), E10 `DELETE me/avatar`                                                                          | ✅    | handoff 04                                                        | ⏳ staging                                  |
| F10 Email verification    | `/account/profile`                      | E11 `POST me/email/verification`, E12 `POST me/email/verify`                                                                               | ✅    | handoff 04                                                        | ⏳ staging                                  |
| F46 Settings              | `/account/settings`                     | E08 `PATCH me {language}`, `{display_currency_id}`; E13 `GET currencies`                                                                   | ✅    | ✅ `currencies.json`                                              | ⏳ staging                                  |
| Browsing context          | header location                         | `GET context`                                                                                                                              | ✅    | ✅ `context.json`                                                 | ⏳ staging                                  |
| F11 Location picker       | `LocationPicker`                        | E14 `GET cities`, E15 `POST cities/detect` (404 = outside)                                                                                 | ✅    | ✅ `cities.json`, detect 200/404                                  | ⏳ staging                                  |
| F12 Addresses             | `/account/addresses`                    | E16 `GET addresses`, E17 `POST`, E18 `PATCH addresses/{id}`, E19 `DELETE`, E20 `POST addresses/{id}/default`                               | ✅    | ✅ `addresses.json`, 422 outside / 400 validation                 | ⏳ staging                                  |
| F14 Home                  | `/` (signed in)                         | E27 `GET sliders`, E21, E23 (first page), E32, E25 (discover)                                                                              | ✅    | ✅                                                                | ⏳ staging                                  |
| F15 Store categories      | `/categories`                           | E21 `GET store-categories`                                                                                                                 | ✅    | ✅                                                                | ⏳ staging                                  |
| F16/F17 Stores            | `/stores?category=&q=`                  | E23 `GET branches?page&per_page&store_category_id&search`                                                                                  | ✅    | ✅ `branches.json`                                                | ⏳ staging                                  |
| F18/F19 Store page        | `/stores/:branchId`                     | E24 `GET branches/{id}`, E25 `GET branches/{id}/products`, E22                                                                             | ✅    | ✅ `branch.json`, `branch-products.json`                          | ⏳ staging                                  |
| F20–F22 Product + options | `/stores/:branchId/products/:productId` | E26 `GET branches/{b}/products/{p}`, E34                                                                                                   | ✅    | ✅ `product.json`                                                 | ⏳ staging                                  |
| F23 Favorites             | `/favorites`, heart buttons             | E28 `GET favorites`, E29 `POST`/E30 `DELETE products/{id}/favorite`                                                                        | ✅    | ✅ `favorites.json`                                               | ⏳ staging                                  |
| F24 Search                | `/search?q=`                            | E31 `GET search?q=` (2–60 chars)                                                                                                           | ✅    | ✅ `search.json`                                                  | ⏳ staging                                  |
| F25 Offers                | `/offers`, home section                 | E32 `GET offers`                                                                                                                           | ✅    | ✅ `offers.json`                                                  | ⏳ staging                                  |
| F26/F27 Cart              | `/cart`                                 | E33 `GET carts`, E34 `POST cart/items`, E35 `PATCH cart/items/{id}`, E36 `DELETE cart/items/{id}`, E37 `DELETE carts/{id}`                 | ✅    | ✅ `carts.json`, `cart-add.json`                                  | ⏳ staging                                  |
| F28/F29 Checkout          | `/checkout/:cartId`                     | `GET carts/{id}` (re-read before submit), E48 `GET wallet`, E16, E38 `POST carts/{id}/checkout` + `Idempotency-Key` (`fulfillment_method`) | ✅    | ✅ `checkout.json` (+ replay, 422 without key)                    | ⏳ staging; **never against production**    |
| F36 Order history         | `/orders`                               | E39 `GET orders?scope=current\|previous`                                                                                                   | ✅    | ✅ `orders.json`                                                  | ⏳ staging                                  |
| F37/F38 Order detail      | `/orders/:id`                           | E40 `GET orders/{id}`                                                                                                                      | ✅    | ✅ `order-*.json`                                                 | ⏳ staging                                  |
| F39 Cancel                | `/orders/:id`                           | E41 `POST orders/{id}/cancel`, E42 `POST orders/{id}/cancellation-request`                                                                 | ✅    | handoff 04                                                        | ⏳ staging                                  |
| F40/F41/F52 Live tracking | `/orders/:id`                           | E62 `POST broadcasting/auth` (form) + Reverb `private-order.{id}`, `private-user.{id}`; polling of E40 as fallback                         | ✅    | ✅ local chain: channel auth 200, `order.status_changed` received | ❌ W4 502 (Reverb was down); retest pending |
| F42 Order rating          | `/orders/:id` rating dialog             | E52 `PUT orders/{id}/rating`                                                                                                               | ✅    | handoff 04                                                        | ⏳ staging                                  |
| F43 Driver rating         | `/orders/:id` rating dialog             | E53 `PUT orders/{id}/driver-rating`                                                                                                        | ✅    | handoff 04                                                        | ⏳ staging                                  |
| F31 PLUS                  | `/plus`                                 | E43 `GET plus/plans`, E44 `GET plus/membership`                                                                                            | ✅    | ✅                                                                | ⏳ staging                                  |
| F32 PLUS requests         | `/plus`                                 | E45 `GET plus/requests`, E46 `POST plus/requests`                                                                                          | ✅    | ✅ `plus-requests.json`                                           | ⏳ staging                                  |
| F33 PLUS discounts        | `/plus`                                 | E47 `GET plus/eligible-discounts`                                                                                                          | ✅    | ✅                                                                | ⏳ staging                                  |
| F34 Wallet                | `/wallet`                               | E48 `GET wallet`, E49 `GET wallet/transactions?currency`                                                                                   | ✅    | ✅                                                                | ⏳ staging                                  |
| F35 Payments / refunds    | `/wallet` tabs                          | E50 `GET payments`, E51 `GET refunds`                                                                                                      | ✅    | ✅                                                                | ⏳ staging                                  |
| F44 Notifications         | `/notifications`, bell badge            | E54 `GET notifications`, E55 `GET notifications/unread-count`, E56 `POST notifications/read`, E57 `POST notifications/{uuid}/read`         | ✅    | ✅                                                                | ⏳ staging                                  |
| F45 Push                  | in-page toast                           | Reverb `BroadcastNotificationCreated` on `private-user.{id}`; **no Web Push** (needs backend work)                                         | ✅    | handoff 04                                                        | ⏳ staging                                  |
| F51 Terms / FAQ           | `/terms`, `/faq`                        | E60 `GET content/terms` (404 = unpublished), E61 `GET content/faqs`                                                                        | ✅    | ✅                                                                | ✅ W2 (FAQ 200 empty, terms 404)            |
| Account deletion          | not built                               | `DELETE me` exists but **Flutter has no flow**: not built, so the website stays at parity                                                  | ✅    | n/a                                                               | n/a                                         |

## Not used by the website

| Endpoint                    | Reason                                                                              |
| --------------------------- | ----------------------------------------------------------------------------------- |
| `device-tokens` (all)       | FCM, mobile only. The BFF refuses it with 404.                                      |
| `/api/v1/dev/*`             | Development OTP endpoint. The BFF never exposes it, and the website never calls it. |
| `POST products/{id}/rating` | Replaced by order and driver ratings (E52/E53).                                     |

## Missing backend capabilities (documented, not built)

These features are absent in Flutter too, so leaving them out keeps parity.
Each would need separate backend approval.

| Capability                                                 | Status                                                                                                                   |
| ---------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------ |
| Web Push notifications                                     | No endpoint for web push subscriptions. The website shows in-page toasts from Reverb and polls the unread count instead. |
| Coupons / promo codes, tips, online payment, wallet top-up | Not in the backend.                                                                                                      |
| Driver phone / plate / photo, ETA                          | Not in the API.                                                                                                          |
| Branch distance / sort / open-now filter                   | Not in the API. The website filters only by category and text, like the app.                                             |
| `is_favorite` on products                                  | Not in the API. The state is derived from E28, like the app.                                                             |
| Error codes                                                | The envelope has only a localized message. The website branches on endpoint and status, never on message text.           |

## Realtime configuration (public values only)

The website reads the Reverb connection settings at runtime from
`GET /bff/config`. The BFF fills them from `REVERB_PUBLIC_*` environment
variables: the app key, host, port and scheme are public by design. No
Reverb secret is ever given to the BFF or the browser.
