# 02 — FEATURE INVENTORY

52 features. Status values: **Implemented** (works in the Flutter app), **Partial**, **Conditional** (depends on server data/config), **Mobile-only** (not applicable to a website as-is). Evidence tags are explained in `01_START_HERE.md` §4. Paths are relative to the Flutter repo root. Endpoint paths are relative to `{API}/api/v1/customer/` — details in `04_API_CONTRACTS.md` (use the endpoint IDs `E01…E62` there).

All list screens have loading (skeleton), empty and error (message + Retry) states unless stated. Error messages are the server's localized `error` text.

---

## A. Entry and authentication

### F01 Onboarding
* **Purpose:** first-run intro. **Status:** Implemented (mobile). **Source:** `lib/app/launch/launch_screen.dart` [A].
* **Behavior:** 3 full-screen food photos, counter "n / 3", copy per slide, Next → Start, Skip. Photos **auto-advance every 2 s** (pause on drag/background/reduced-motion). Ends at `/login`.
* **API:** none. **Web:** optional; a hero/landing section replaces it. LATER.

### F02 Phone login (request OTP)
* **Status:** Implemented. **Source:** `lib/features/auth/presentation/screens/login_screen.dart`, `lib/features/auth/domain/phone_number.dart` [A].
* **UI:** country chip (flag + dial code, picker sheet) + national number field; "Send verification code".
* **Validation:** digits only (spaces/dashes/brackets stripped), leading zeros of the national part removed, final E.164 must match `^\+[1-9]\d{6,14}$` [A], same rule server-side [B]. Default country Syria `+963`. Country list is a UI convenience: SY, LB, JO, IQ, SA, AE, TR, DE, US.
* **API:** E01 `POST auth/otp/request {phone}` → `{expires_in, resend_in, channel?, message?}`.
* **Errors:** invalid → inline "Enter a valid mobile number" (no API call); 429 throttled (`customer-otp`) [B]; server message otherwise. A previous "session ended" 401 shows a notice here.
* **Web:** MUST. Same validation. Phone shown LTR always, also in Arabic.

### F03 OTP verification and resend
* **Status:** Implemented. **Source:** `.../screens/otp_screen.dart` [A].
* **UI:** 6 slots (LTR even in Arabic), paste + SMS autofill supported, auto-submit on 6th digit, countdown to resend (`resend_in`), "Change number", expiry check client-side (`expires_in`).
* **API:** E02 `POST auth/otp/verify {phone, code, device_id, device_name}` → either `status:"logged_in"` (+`token`,`user`) **or** `status:"registration_required"` (+`registration_token`,`expires_in`). Resend = E01 again.
* **Validation:** code length 6 (server accepts 4–8) [A comment]. Incomplete → "Enter the full code"; expired → "The code has expired. Request a new one."
* **Edge cases:** wrong code clears the boxes; **409 at login** = account pending deletion/closed → dialog offering **recovery** (F05).
* **Web:** MUST. `device_id` = a stable per-browser UUID (see `07`).

### F04 Complete profile (registration)
* **Status:** Implemented. **Source:** `.../screens/register_screen.dart` [A].
* **UI:** first name + last name (both required, max 100), language = current UI language. Success → signed in (router redirects to Home).
* **API:** E03 `POST auth/register {registration_token, first_name, last_name, language, device_id, device_name}` → `{token, user}`.
* **Edge:** **422 here = the single-use registration session expired** → button becomes "Verify again" → back to login. Inline error "First and last name are required".
* **Web:** MUST.

### F05 Account recovery (pending deletion)
* **Status:** Implemented (rare path). [A] `otp_screen.dart`, [B] `auth/recovery/*`.
* **Flow:** login OTP verify returns 409 → dialog "Recover account" → E04 `POST auth/recovery/request {phone}` → OTP screen with purpose recovery → E05 `POST auth/recovery/verify {phone, code, device_id, device_name}` → `{token,user}`.
* **Web:** SHOULD.

### F06 Session handling and one-active-device rule
* **Status:** Implemented. **Source:** `lib/core/session/session_controller.dart`, `lib/core/network/network_providers.dart` [A].
* **Behavior:** token stored securely, restored on start (then `GET me` validates); any `401` on a request that carried a token ends the session and goes to login; a new login elsewhere invalidates the old token ("session ended" notice). Tokens do not expire and there is no refresh [CLAUDE.md C].
* **Web:** MUST; see browser storage trade-offs in `07` §3 and open question `09` Q1.

### F07 Logout
* **API:** E06 `POST auth/logout {device_id}` (also deactivates that device's push token). Confirm dialog first.
* **Web:** MUST.

---

## B. Account and profile

### F08 Account tab and profile management
* **Status:** Implemented. **Source:** `lib/app/shell/account_tab.dart`, `lib/features/profile/**` [A].
* **UI:** greeting, PLUS card, menu: edit profile, saved addresses, favorites, wallet, PLUS, settings, terms, FAQ, logout.
* **Edit profile:** first/last name, email (optional, clearable), language, display currency (optional/clearable). API E07 `GET me`, E08 `PATCH me` (only changed keys sent; `email:null` clears; `display_currency_id:null` clears).
* **Profile model:** `{id, phone, first_name, last_name, email, email_verified, avatar_url, language, selected_address{id,label}, delivery_city{id,name}, display_currency{id,code}}`.
* **Web:** MUST (name, language); SHOULD (email, currency).

### F09 Avatar
* **API:** E09 `POST me/avatar` (multipart field `avatar`) / E10 `DELETE me/avatar` → `{user}`. **Web:** SHOULD (file input + upload). Server limits: jpg/jpeg/png/webp, max 3072 KB, max 4000×4000 px [B].

### F10 Email verification
* **API:** E11 `POST me/email/verification` (send code; throttled 6/min [B]) and E12 `POST me/email/verify {code}` (10/min [B]) → `{user}`. **Web:** SHOULD.

### F46 Settings (language, theme, currency)
* **Status:** Implemented. **Source:** `lib/app/shell/settings_screen.dart` [A].
* Language (ar/en) saved locally **and** sent as `PATCH me {language}` so server messages/notifications follow. Theme light/dark (local only). Display currency = F49. **Web:** MUST (language, theme).

---

## C. Location and addresses

### F11 Delivery location selection
* **Status:** Implemented. **Source:** `lib/app/shell/location_header.dart`, `.../location_picker_screen.dart` [A].
* **Header:** shows `selected_address.label` + `delivery_city.name`; **no address** shows a call to action "Set delivery location / Add an address to discover nearby stores" → opens the address book.
* **Picker:** real OpenStreetMap map (`https://tile.openstreetmap.org/{z}/{x}/{y}.png`, attribution "© OpenStreetMap contributors"), pin fixed at centre, city chips (e.g. Hama/Homs from E14), GPS fix on first open (permission asked once), manual drag, each move checks the city with E15 (`POST cities/detect`) → 404 = not served ("We don't deliver to this area yet"). **Nothing is saved until Confirm.**
* **Web:** MUST. Browser Geolocation + Leaflet/MapLibre; respect OSM tile usage policy.

### F12 Address creation, editing, default selection, deletion
* **Status:** Implemented. **Source:** `lib/features/addresses/**` [A].
* **Fields (request):** `label` (≤60, nullable), `address_line` (required, ≤255), `details` (≤500, nullable), `lat`, `lng` (required), `is_default` (bool). Empty optional text sent as `null`.
* **Label rule (new, 2026-12):** the form offers **Home** (sends the localized word "المنزل"/"Home") or **Custom name** (free text, required, ≤60). Saved labels "Work"/"Family" are no longer offered but remain valid; editing one shows it as a custom name. **The label is a free string; there is no enum.** [A]
* **API:** E16 `GET addresses` (default first), E17 `POST addresses`, E18 `PATCH addresses/{id}`, E19 `DELETE addresses/{id}` (backend promotes the most recently updated remaining address if default deleted), E20 `POST addresses/{id}/default`.
* **Errors:** 422 when the point is outside every active city. Missing location → "Pick the delivery location on the map".
* **Edge:** the **default address decides the catalog city**; with none the catalog returns 409 (F11 header prompts).
* **Web:** MUST.

### F13 City list and detection
* **API:** E14 `GET cities` (`center_lat/lng`, `radius_km` are **decimal strings**), E15 `POST cities/detect {lat,lng}` → `{city}` or 404.

---

## D. Discovery

### F14 Home
* **Status:** Implemented. **Source:** `lib/app/shell/home_tab.dart`, `home_discovery.dart`, `home_category_carousel.dart` [A].
* **Sections (top→bottom):** location header + favorites/notifications actions; search field; promotional slider (E27); store categories carousel (infinite wheel + "More" → Categories tab); **Suggested stores** (first 6 branches, horizontal cards: logo, name, branch · categories, open/closed chip, PLUS % badge — **minimum-order text intentionally removed**); Featured offers (hidden when none/failed); Discover products grid (up to 6 available products with photos from up to 3 open stores); More stores; "Explore all stores" card.
* **Web:** MUST (adapt layout; see `06`).

### F15 Store categories
* **API:** E21 `GET store-categories` → `{store_categories:[{id,name,image_url?}]}`. Categories tab: editorial mosaic (hero + 2 columns), tile → branch list filtered by `store_category_id`; bottom card "Not sure what to choose? / Explore Stores" → all stores.

### F16 Suggested / recommended stores
* **Status:** Implemented as "Suggested stores" = first page of E23 `GET branches` (no personalization, no sort, no distance — backend has none). **Popular/ranked stores: not in backend [D].**

### F17 Store (branch) list and filtering
* **API:** E23 `GET branches?page&per_page(20)&store_category_id&search` → paginated `{branches:[…], pagination}`. Search text trimmed, omitted if empty.
* **Web:** MUST (infinite scroll or pagination).

### F18 Store details
* **API:** E24 `GET branches/{id}` → `{branch:{id,name,store{id,name,logo_url,categories[],plus_discount_percent?},address,is_open_now,is_accepting_orders,min_order{amount,currency,display?}|null,phone,product_categories[],opening_hours[{day_of_week,opens_at,closes_at}]}}`.
* **UI:** header, opening hours, product category tabs/chips, product list, cart bar.

### F19 Store open/closed behavior
* Card chip: `is_open_now` → "Open" / "Closed". Store page: "Open now". `is_accepting_orders` is parsed; closed or non-accepting branches are shown but checkout is refused by the server (business error) [A comments in `checkout_screen.dart`]. **Exact add-to-cart behavior on a closed branch: confirm [D].**

### F20 Product browsing
* **API:** E25 `GET branches/{id}/products?page&per_page(30)&category_id&search` → paginated `{products:[ProductSummary]}`; E22 `GET product-categories` → `{categories:[{id,name,children[]}]}`.
* **ProductSummary:** `{id, branch_product_id, name, price{amount,currency,display?}, image_url?, categories[], offer{id,name?,price_after_offer{…}}?, is_available, requires_options?}`.

### F21 Product details
* **API:** E26 `GET branches/{b}/products/{p}` → `{product:{…summary, description, branch{id,name,store{id,name}}, option_groups[]}}`. UI: photo, description, option groups, quantity stepper, notes, "Add to cart" with an **informational** total (`(unit or offer price + selected deltas) × qty`, labelled estimate; the server prices the cart).

### F22 Product options / customization
* **Option group:** `{id, name, kind(default "choice"), min_select(0), max_select(1), options:[{id,name,price_delta{…},max_quantity(1),is_available(true)}]}`.
* **Rules (client mirror of `OrderPricingService::resolveOptions`):** single-choice group (`max_select==1`): radio; if required (`min_select≥1`) the first available option is pre-selected; optional single group can be un-selected. Multi-choice: toggle up to `max_select`. Add-to-cart blocked until every group has ≥ `min_select`; the first unmet group is highlighted. Option `quantity` is sent (currently 1 per selected option in the app; `max_quantity` exists; the server accepts 1–20) — **confirm multi-quantity use [D]**.
* **Server is final:** invalid options → cart/checkout `issue` text.

### F23 Favorites
* **API:** E28 `GET favorites` → `{favorites:[{id,name,image_url?,store{id,name}}]}`, E29 `POST products/{id}/favorite`, E30 `DELETE products/{id}/favorite`. **No `is_favorite` flag on products** (backend gap) — the app derives state from the favorites list [A]. Favorites screen reachable from the header and the account tab.

### F24 Search and filtering
* **API:** E31 `GET search?q=` (min 2 chars, truncated to 60; throttled 60/min [B]) → `{branches:[BranchSummary], products:[ProductSummary]}`. Filtering = F17 (category, text) and F20 (product category, text).

### F25 Offers (promotions listing)
* **API:** E32 `GET offers` → `{offers:[{id,name?,discount_type("percent"|"fixed"),discount_value(percent as 4-dp string e.g. "15.0000" | price object for fixed),store{id,name},branch{id}?,product{id,name,image_url?}?}]}`. Home "Featured offers" cards. Per-product offers also appear as `offer.price_after_offer` on products.

---

## E. Cart and checkout

### F26 Cart management
* **Source:** `lib/features/cart/**` [A].
* **API:** E33 `GET carts`, E34 `POST cart/items {branch_id, product_id, quantity, options:[{id,quantity}], notes?}`, E35 `PATCH cart/items/{id} {quantity}`, E36 `DELETE cart/items/{id}`, E37 `DELETE carts/{id}`. Mutations return the updated `{cart}`.
* **Cart JSON:** `{id, branch{id,name,store{id,name}}, items:[{id,product_id,name,image_url?,quantity,notes?,is_available,currency?, base_unit_price?,options_unit_price?,unit_price?,line_subtotal?,offer_discount?,line_total?, options:[{id,name,group?,quantity,unit_price_delta?,total_price_delta?}]}], preview:{…}|null, issue?}`. Line prices exist only on backends with PR #11 (null otherwise → show no line price).
* **Edge:** 404 on a line/cart (checked out elsewhere) → reload carts. Unavailable item blocks checkout.

### F27 Multi-store cart grouping
* The backend keeps **one cart per branch**, and **each cart becomes its own order**. The app groups carts **by store** for display ("cart by store"); badge = number of stores. **Checkout is per cart** (`/checkout/{cartId}`); with exactly one cart a sticky checkout bar is shown. Two branches of one store remain two carts/orders. [A] `lib/features/cart/domain/cart.dart` (`StoreCartGroup`).

### F28 Checkout
* **Source:** `lib/features/cart/presentation/checkout_screen.dart` [A].
* **UI:** default address (change → address book), order summary from `preview`, PLUS free-delivery toggle (when available), "Use wallet balance" toggle, notes (optional), place order.
* **API:** E38 `POST carts/{id}/checkout` + header `Idempotency-Key: <uuid>`; body `{address_id, wallet_amount:"max"?, use_free_delivery: bool, notes?}` → `{order, replayed}`.
* **Rules:** one UUID per checkout screen instance (generated once, reused on every retry from that screen: network error → same key → `replayed:true`, no duplicate). Missing/invalid key → 422. The server also accepts fields the app never sends (`currency_id`, `scheduled_for`, decimal `wallet_amount`) — see `04` E38. Before submitting the app **re-reads the cart**; if the total changed it shows "prices changed" and stops. Needs a **default address**. Blocked when `cart.blocker != null` (see F29). After success go to "Order placed", invalidate wallet balances.
* **Payment:** **cash on delivery + optional wallet part only.** No online payment.

### F29 Delivery fee and minimum-order rules
* **Server-calculated** in `preview`: `delivery_fee`, `delivery_fee_original`, `delivery_covered`, `meets_min_order`, free-delivery fields. **Blocker order (mirrors backend):** empty → unavailable item → no preview/issue → delivery not covered → below minimum order. Messages: "Your order is below this store's minimum." etc.
* **Display change (2026-12):** the **minimum-order amount is no longer shown on Home store cards**; the **rule still applies at checkout** (`meets_min_order`). The branch still carries `min_order` in the API.

### F30 Promotions and discounts
* **Offer discounts:** per-line `offer_discount`, totals `offer_discount`. **PLUS discounts:** `plus_discount`, `plus_discount_percent`, delivery discounts (F31). **Coupons / promo codes: NOT supported by the backend** (CLAUDE.md known gap) — do not build.

---

## F. PLUS, wallet, payments

### F31 WAFFRLI PLUS membership
* **Status:** Implemented (read + request flows); purchase is **not** in-app. **Source:** `lib/features/plus/**` [A].
* **API:** E43 `GET plus/plans` → `{program{free_deliveries_per_cycle, delivery_discount_percent, subscription{message, whatsapp_number, whatsapp_url}}, plans:[{id,name,description,duration_days,free_deliveries_per_cycle,display_price?,currency?,store_benefits:[…]}]}`; E44 `GET plus/membership` → `{membership|null}` with `status`, `status_label`, `plan{id,name}`, `next_plan`, `renewal_policy_label`, `cancelled_at`, `current_cycle/next_cycle/past_cycles` (`number,status,starts_at,ends_at,free_deliveries_total/used/remaining,store_discounts[],delivery_discount_percent`).
* **WhatsApp:** only `https://wa.me/...` links built by the server are opened [A].
* **Web:** SHOULD.

### F32 PLUS requests
* E45 `GET plus/requests` (history `{id,type,type_label,status,status_label,created_at,plan{name}?,note?,admin_note?,reviewed_at?}`), E46 `POST plus/requests {type: new|renew|change|cancel|custom, plan_id?, note?}` (throttle 10/min [B]). Admin approves out of band.

### F33 PLUS eligible discounts / benefits
* E47 `GET plus/eligible-discounts` → `{has_active_cycle, free_deliveries_remaining, discounts:[{store{id,name}, discount_type("percent"|"fixed"), discount_value, max_discount, min_order}], note?}`.
* **Visibility vs eligibility:** stores show a PLUS badge (`plus_discount_percent`) to everyone; the **actual** discount applies only with an active cycle and is computed by the server in `preview`. **Known data quirk:** `max_discount`/`min_order` for some stores look like pre-redenomination values ("6 SYP") — backend data issue, no client fix.

### F34 Wallet
* E48 `GET wallet` → `{wallets:[{currency, symbol, balance}]}`, E49 `GET wallet/transactions?currency&page&per_page` → `{transactions:[{id,type,type_label,direction(credit|debit),direction_label,currency,amount,balance_after,order_number?,created_at}]}`. **Wallets are funded only by refunds; no top-up endpoint.** Amounts are 4-decimal strings (format by currency decimals).

### F35 Payments and refunds records ("payment methods")
* E50 `GET payments` → `{payments:[{order_number,method(wallet|cash),method_label,currency,amount,status,status_label,collected,reversed,refunded,paid_at}]}`, E51 `GET refunds` → `{refunds:[{order_number,currency,amount,reason,reason_label,credited_to,created_at}]}`. **Payment methods available at checkout: wallet + cash only; there is no "payment methods" CRUD.**

---

## G. Orders

### F36 Order history
* E39 `GET orders?scope=current|previous&page&per_page` → `{orders:[…], pagination}`. Tabs: Active (`current`), Completed and Cancelled (both from `previous`, split client-side by status).

### F37 Order details
* E40 `GET orders/{id}` → `{order}` (see `05` §3 for the full shape): number, status/label, store/branch, items with snapshot names `{ar,en}`, `amounts{subtotal,offer_discount,plus_discount,delivery_fee,delivery_fee_original,free_delivery_applied,plus_*,total}`, `payments`, `refunds`, `status_history`, `cancellation`, `cancellation_requests`, `driver{first_name,vehicle_type}` (only while assigned/picked up), `realtime_channel`, `delivery{address{label,line,details},distance_km,lat,lng,notes}`, `ratings`.

### F38 Order status lifecycle
* `pending → accepted → assigned → picked_up → delivered`, or `cancelled`. **"Preparing" is not a status.** A second `assigned` right after `assigned` (`from==to`) = **driver changed** (shown as its own event). Active = pending/accepted/assigned/picked_up; final = delivered/cancelled.

### F39 Cancel and cancellation request
* E41 `POST orders/{id}/cancel {note?}` when `can_cancel`; E42 `POST orders/{id}/cancellation-request {note?}` when `can_request_cancellation`; request statuses `pending|approved|rejected` with `admin_note`.

### F40 Live order tracking
* **Source:** `lib/features/orders/presentation/order_tracking_screen.dart`, `order_live.dart`, `lib/core/realtime/**` [A].
* Reverb: join `private-order.{id}` (auth via E62) while the order is active; events `order.status_changed` and `driver.location {driver_id, lat, lng, at}`; on every status event the app **re-reads the order over REST**. Map shows destination + the driver's **real** reported position; until the first report: "Waiting for driver location". **No ETA, no REST last-known position.** Leave channel on delivered/cancelled. Connection pill (live/connecting/reconnecting/off).
* **Web:** MUST (status via polling at minimum), SHOULD (WebSocket).

### F41 Driver assignment and info
* `driver{first_name, vehicle_type}` only while assigned/picked up. **No driver phone/plate/photo in the API.** Status history shows "Driver assigned" and "Driver changed".

### F42 Order rating
* **Status:** Implemented (backend PR #12; **not in the local backend checkout [B]**). E52 `PUT orders/{id}/rating {rating:1–5, comment:string|null}` → `{rating:{rating,comment,is_hidden,updated_at}}`. Eligibility = `ratings.can_rate_order` from the order JSON. Comment ≤ **1000 Unicode characters**. `null` comment clears a saved comment. Saved rating can be edited; hidden-by-moderator ratings remain visible/editable to the customer.

### F43 Driver rating
* E53 `PUT orders/{id}/driver-rating` (same body/response). Independent of F42 (own eligibility `can_rate_driver`, own submit). The app shows a rating screen **once automatically** after a live delivery, then only via "Rate" buttons.

---

## H. Notifications and realtime

### F44 Notifications inbox
* E54 `GET notifications?page&per_page(20; 50 for unread)&unread=1` → `{notifications:[{id(uuid),type,event,title,message,references{order_id?,order_number?},read_at,created_at}], pagination}`; E55 `GET notifications/unread-count` → `{unread_count}`; E56 `POST notifications/read {ids?}` → `{marked}`; E57 `POST notifications/{uuid}/read`.
* UI: grouped by date, unread badge on the bell, tap → routes by `event` (`order.*` → order, `plus.*` → PLUS). **Opening the screen does not silently mark all read:** only loaded unread rows are marked, explicitly.

### F45 Push notifications
* **Mobile-only.** FCM (`POST device-tokens`, `PATCH device-tokens/{id}`; E58/E59). The server skips FCM while the user is connected to Reverb. **Web equivalent:** in-page toasts from Reverb `BroadcastNotificationCreated` + polling; Web Push would need new backend work [D].

### F52 Realtime connection
* Connect in foreground, disconnect in background; channels `private-user.{id}` (events: `order.status_changed`, `Illuminate\Notifications\Events\BroadcastNotificationCreated`) and `private-order.{id}`. Events are de-duplicated by key (same event arrives on both channels and after resubscribe).

---

## I. Cross-cutting

### F47 Arabic / English localization
* Arabic (RTL) default, English (LTR). 549 ARB keys in `lib/core/l10n/arb/app_ar.arb` / `app_en.arb` [A]. **Copy tone:** Arabic is Modern Standard in recent screens (cart empty, address, location copy) — reuse these ARB files as the **copy source of truth** (ask for them). Numbers/phone/codes stay LTR (Unicode isolates). Server strings follow `Accept-Language`.

### F48 Light and dark themes
* Both fully tokenised (`06`). User choice stored locally.

### F49 Currency presentation
* See `05` §1. Display currency is an optional profile choice (`display_currency_id`); catalog prices may carry `display` conversions that are **informational** — the payable amount is the server's.

### F50 Loading, empty and error states
* Skeleton shimmer for lists, empty-state cards with icon/title/body/CTA, error view with message + Retry, offline = `NetworkFailure`. Pull-to-refresh on lists.

### F51 Terms and FAQ
* E60 `GET content/terms` → `{page:{key,title,body,version,published_at}}` (**404 until published** → show empty, not an error), E61 `GET content/faqs` → `{faqs:[{id,question,answer}]}`. Public (no token), throttled 60/min/IP [B]. Body format (plain/Markdown/HTML) **not specified [D]** — sanitize.

---

## J. Backend-supported but NOT implemented in Flutter (do not treat as features)

| Item | Evidence | Note |
|---|---|---|
| Account deletion request (`DELETE me`) | route exists [B]; no Flutter call | planned/unknown |
| `GET context` | route exists [B]; unused by Flutter | purpose unclear |
| `GET carts/{id}` | route exists [B]; app uses list only | |
| Product rating `POST products/{id}/rating` | route exists [B]; **replaced by order/driver ratings** in the app | |
| `GET/DELETE device-tokens` | routes exist [B]; unused | |

## K. Explicitly NOT available (backend gaps)

Coupons/promo codes, reorder, tips, online payment, ETA, driver phone/plate, wallet top-up/withdraw, guest browsing, branch distance/sort/open-now filter, `is_favorite`, app-config/force-update, error codes, support/contact endpoint.
