# 03 — SCREENS, ROUTES AND USER FLOWS

Source: `lib/app/router/routes.dart`, `lib/app/router/app_router.dart`, `lib/app/shell/*`, each feature's `presentation/` folder [A]. The website should map these to **URL routes** of its own (suggestions in the last column) — do not copy the mobile navigation model (bottom tabs, full-screen pushes) literally.

## 1. Route map of the Flutter app

| Flutter route | Screen | Auth | Notes | Suggested web route |
|---|---|---|---|---|
| `/` | Launch / onboarding | public | 3 slides, auto-advance | `/` landing (optional) |
| `/login` | Phone entry | public | step 1/3 | `/login` |
| `/login/otp` | Code entry | public (needs challenge) | step 2/3; redirects away without args | `/login/verify` |
| `/login/register` | Name entry | public (needs registration token) | step 3/3 | `/login/register` |
| `/home` | Home tab | ✔ | shell tab | `/` (signed in) |
| `/categories` | Store categories tab | ✔ | mosaic | `/categories` |
| `/cart` | Cart tab | ✔ | grouped by store | `/cart` |
| `/orders` | Orders tab | ✔ | tabs Active/Completed/Cancelled | `/orders` |
| `/orders/:id` | Order details | ✔ | | `/orders/:id` |
| `/orders/:id/track` | Live tracking | ✔ | map + timeline | `/orders/:id/track` |
| `/orders/:id/rate?focus=order\|driver` | Ratings | ✔ | two independent sections | `/orders/:id/rate` |
| `/account` | Account tab | ✔ | | `/account` |
| `/account/profile` | Edit profile | ✔ | | `/account/profile` |
| `/account/addresses` | Saved addresses | ✔ | | `/account/addresses` |
| `/account/settings` | Language, theme, currency | ✔ | | `/account/settings` |
| `/account/terms`, `/account/faqs` | Content | ✔ in app (API is public) | | `/terms`, `/faq` (public) |
| `/address/book` | Addresses above the shell | ✔ | used from checkout/home | modal/drawer |
| `/address/form` | Add/edit address | ✔ | label Home/Custom | `/account/addresses/new`, `/:id` |
| `/address/map` | Location picker | ✔ | returns a `LocationPick` | step inside the form |
| `/stores` (`?category=`) | Branch list | ✔ | | `/stores` |
| `/stores/:branchId` | Store page | ✔ | | `/stores/:branchId` |
| `/stores/:branchId/products/:productId` | Product page | ✔ | options, quantity | `/stores/:b/products/:p` or modal |
| `/search?q=` | Search | ✔ | ≥2 chars | `/search` |
| `/favorites` | Favorites | ✔ | | `/favorites` |
| `/notifications` | Inbox | ✔ | | `/notifications` |
| `/wallet` | Wallet + payments | ✔ | | `/wallet` |
| `/plus`, `/plus/request`, `/plus/discounts`, `/plus/benefits`, `/plus/requests` | PLUS | ✔ | | `/plus/*` |
| `/checkout/:cartId` | Checkout (one cart) | ✔ | | `/checkout/:cartId` |
| `/order-placed` | Order received | ✔ | gets the order as route extra | `/orders/:id?placed=1` |

**Guards [A app_router.dart]:** `AppRoutes.public = {/, /login, /login/otp, /login/register}`. Everything else requires a session; no session → login. OTP and register redirect to login if their in-memory args (challenge / registration token) are missing — on the web keep them in memory/session storage and apply the same redirect on reload.

## 2. Shell and navigation (mobile)
Bottom navigation: Home, Categories, Cart (centre, badge = number of **stores** in the cart), Orders, Account. The cart tab shows a sticky checkout bar when exactly one cart exists. For web use a top header (logo, search, location chip, cart with badge, notifications bell, account menu) and a footer; keep the five destinations as primary nav.

## 3. Key screens and UI states

| Screen | Main states | Interactions |
|---|---|---|
| Home | skeleton per section; sections hide when empty (offers); error → retry per section; "no address" header state | search, slider tap (store link), category tap, store tap, product tap, see-all links |
| Categories | skeleton mosaic, 0/1/n categories, error retry | tile → stores filtered |
| Stores list | skeleton, empty ("no stores"), pagination | search box, category filter |
| Store page | loading, closed state, product categories, product list | add (quick add when product has no required options), open product |
| Product | loading, unavailable, option groups with validation highlight | choose options, quantity, notes, add |
| Cart | empty state (CTA "Browse stores"), per-store groups, line stepper, unavailable lines, blockers, issue text | change qty, remove, clear cart, go to checkout per cart |
| Checkout | loading, no address (add), blocked reasons, submitting, failure banner, "prices changed" | change address, free-delivery toggle, wallet toggle, notes, place order |
| Order placed | success + number | view order, track |
| Orders | tabs + pagination | open order |
| Order detail | timeline, items, amounts, payments/refunds, cancellation, driver, rate buttons | cancel / request cancellation, track, rate |
| Tracking | waiting-for-driver, live pill, map | none (read-only) |
| Rating | delivered card, two sections (stars + comment ≤1000), saved read-only with edit | submit each independently |
| Account | greeting, PLUS card, menu | logout confirm |
| Wallet | balances per currency, transactions/payments/refunds with detail | filter by currency |
| PLUS | not available / intro / pending / active / expired etc. | request subscribe/renew/change/cancel/custom (WhatsApp link) |
| Notifications | grouped by date, unread dot, empty | tap → deep link, mark read |

## 4. User journeys

Format per journey: Entry → Sequence → Data → Loading → Success → Errors/recovery → Backend.

### A. New customer registration
* **Entry:** `/` or `/login`. **Sequence:** enter phone (E01) → OTP (E02 → `registration_required`) → name (E03) → signed in → Home.
* **Data:** `registration_token` in memory only. **Loading:** button spinner. **Success:** token stored, route to Home; push-token registration is mobile-only.
* **Errors:** invalid phone inline; wrong code clears slots; code expired → resend; register 422 → "Verify again"; 429 → show message, no auto retry.

### B. Returning customer login
* E01 → E02 `logged_in` → store token → E07 `GET me` (restores profile). 409 → recovery (F05). One-device rule may end an older session elsewhere.

### C. Choosing delivery location
* **Entry:** Home header (no address) or checkout "change". Address book → "Add" → form: type (Home/Custom) → map picker (GPS once, manual pin, city check E15) → confirm → address line/details → save (E17). First address becomes default and **unlocks the catalog** (otherwise 409). After saving refresh E07 and catalog queries.
* **Errors:** location denied (explain, map still usable), outside city (422/404 message), tiles failing (notice + retry).

### D. Browsing stores and products
* Home or Categories → E23 (filtered) → store E24 + E25 (+ E22 categories) → product E26. Search: E31. All data depends on the default address city.

### E. Configuring a product
* Product page → option groups (rules in `02` F22) → quantity → optional note → add. Local total is **informational**.

### F. Adding to cart
* E34. The response contains the updated cart (replace in cache). Quick add exists for products without required options (plain line). Adding from a different branch creates a second cart.

### G. Multi-store checkout
* Cart groups carts by store → per cart "Checkout" → `/checkout/{cartId}` → **one order per cart**. The customer repeats checkout for each cart. There is no combined payment or single multi-order submit.

### H. Applying discounts
* No customer action: offer discounts (per product) and PLUS discounts/free deliveries are applied by the server and appear in `preview`. Only choice: **free delivery on/off** (`use_free_delivery`) and wallet. No promo code.

### I. Placing an order
* Checkout: reload carts → compare total → E38 with `Idempotency-Key` → `{order}` → "Order placed". Failure: banner with server message + reload carts (not for network failures); retry reuses the same key. Remember to refresh wallet (E48).

### J. Tracking an order
* Orders → detail → Track: E40, join `private-order.{id}` via E62, apply `order.status_changed` by re-reading E40, draw `driver.location`. Web fallback: poll E40 every few seconds while active (see `07`).

### K. Completing an order
* Status `delivered` arrives → channel left; the app opens the rating screen **once automatically** (only after a live delivery seen in-session), otherwise via "Rate" buttons on the order.

### L. Rating order and driver independently
* From the rating screen or "Rate order"/"Rate driver": each section is shown only if `can_rate_order` / `can_rate_driver`; submit with E52 / E53 separately; may edit later. "Maybe later" returns to order details.

### M. Managing profile and addresses
* Account → Edit profile (E08), avatar (E09/E10), email verify (E11/E12), addresses (E16–E20), settings (language also `PATCH me`).

### N. Managing notifications
* Bell badge from E55 (also bumped by realtime events). Inbox E54; mark read E57 / E56. Tap routes by `event`.

### O. Wallet, payments and PLUS
* Wallet (E48/E49), payment history (E50), refunds (E51); no top-up. PLUS: plans (E43), membership (E44), requests (E45/E46), eligible discounts (E47). PLUS purchase happens **outside the app** (WhatsApp/admin).

## 5. Navigation rules worth keeping
* Back from OTP returns to phone entry ("Change number"). Registration replaces OTP (no back to OTP).
* Cart → checkout → placed uses `go` (replaces) so back does not return to a placed checkout.
* Opening the rating screen from tracking happens at most once per order.
* Pushing the account-branch routes from outside the shell crashes Flutter's navigator, hence `/address/book`; irrelevant to web, but explains why addresses exist as two routes.
