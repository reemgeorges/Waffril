# PROMPT — WAFFRLI Store: new Flutter application (Phase 6)

You are a senior Flutter engineer. Build **WAFFRLI Store**, a new application (Android and iOS, phones and tablets, Arabic RTL first and English LTR) with which restaurant and shop employees confirm orders, choose the preparation time and mark orders ready. The backend is finished: use exactly the endpoints, fields, events and codes below, and invent nothing. When something is missing, stop and ask; never guess a field or simulate a success.

- API: `{API_BASE}/api/v1/store/…`, for example `https://api.179-67-230-240.sslip.io/api/v1/store/dashboard`.
- Before release: `GET {API_BASE}/api/v1/store/app-version?platform=android&version=1.0.0` must answer 200. A 404 means the backend release is not deployed yet.
- Machine-readable contract: `backend/docs/waffrli/openapi/waffrli-api.yaml` (tag *Store*) and the Bruno collection `backend/api-tests/bruno/WAFFRLI-Store`.

## 1. The order in one minute

1. The customer orders. An administrator approves. The store has **not seen the order before this moment**.
2. The store receives it (`awaiting_store`) with a confirmation deadline (3 minutes by default) and confirms with a preparation time. Preparation starts at once: `expected_ready_at = confirmation time + minutes`.
3. The store may change the time, report a problem, and marks the order **ready** when it really is.
4. A driver is assigned by WAFFRLI, may arrive before or after readiness, and collects the order.

```
awaiting_store ──confirm──▶ preparing ──ready──▶ ready ──driver collects──▶ collected
      │                        │                   │
      ├──reject──▶ issue ──an administrator decides──▶ preparing / awaiting_store / cancelled
      └────────────── cancelled is possible from every open state ──────────────┘
```

Rules the app must never break:

- **The server decides.** A button press changes nothing until the server answers 2xx. Never show "confirmed" or "ready" from a local guess.
- After the deadline the store **may still confirm** as long as `allowed_actions` contains `confirm`. The deadline alerts administrators; it does not cancel or confirm.
- Rejecting does not cancel. An administrator decides, usually after talking to the customer.
- The store cannot cancel, change prices, change the items, substitute a product or see money. None of this exists in the API; do not design screens for it.
- `collected` is set only by the driver or an administrator. There is no "handed over" button.

## 2. Architecture and project

- Flutter stable, Dart 3, null safety, Material 3. State: Riverpod (or Bloc if the team's other apps use it). Navigation: `go_router`. HTTP: `dio`. Realtime: a Pusher-protocol client (`dart_pusher_channels`, or `pusher_channels_flutter` with a custom host). Storage: `flutter_secure_storage` for the token, `shared_preferences` for harmless settings. Push: `firebase_messaging` and `flutter_local_notifications`. Sound: `audioplayers` or `just_audio`. `package_info_plus`, `device_info_plus`, `connectivity_plus`, `wakelock_plus`.
- Layers per feature: `data` (DTOs, API), `domain` (models, rules), `application` (controllers), `presentation` (screens).

```
lib/
  app/        router, theme, localization, bootstrap, environment
  core/       api client, envelope, errors, clock, realtime, push, sound, storage
  features/   auth, account, home, orders, order_detail, catalog, branches, notifications, version
  l10n/       app_ar.arb, app_en.arb
test/ integration_test/
```

- Environment through `--dart-define-from-file=env/<name>.json` (never committed with real values): `API_BASE`, `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` (`wss`), `REVERB_APP_KEY` (public key; the Reverb **secret never** enters an app). Flavors `dev`, `staging`, `production` with different application ids and Firebase projects. Suggested ids: `com.waffrli.store`, `com.waffrli.store.dev`.

## 3. API rules

- Envelope of every answer except realtime authorization: `{"data": …, "status": bool, "error": string|null, "statusCode": int}` and, for refusals, an optional `"error_code"`. Show `error` to the user (it is already in the requested language); branch only on the HTTP status and `error_code`, never on the text.
- Headers: `Accept: application/json`, `Accept-Language: ar|en`, and `Authorization: Bearer <token>` everywhere except `login`, `app-version` and `support`.
- All times are ISO-8601 with offset (UTC). Show them in the `timezone` returned by the dashboard (`Asia/Damascus`), not in the phone's zone.
- Ignore unknown fields, unknown `allowed_actions`, unknown events and unknown states (show `state_label`). Every nullable field may really be `null`.
- Limits: 180 requests per minute per session. Sign-in: 5 per minute per user name and address, 20 per minute per address, 60 per hour per user name. On 429 respect `Retry-After`; never retry in a loop.

| HTTP | Meaning | App behaviour |
|---|---|---|
| 400 | invalid input (first message in `error`) | show it next to the form |
| 401 | no, invalid or ended session; `login_failed` on sign-in | on sign-in show the message, elsewhere clear the session and open Login |
| 403 | see the codes below | |
| 404 | not yours or does not exist | leave the screen, refresh the list |
| 409 | the order moved on; `data` holds the current state | show the message and the **returned state**, reload the order, let the employee decide again |
| 422 | a rule was not met | show the message, keep the input |
| 429, 5xx, no network | nothing was decided, or the answer was lost | section 11 |

`error_code` values:

- Session: `login_failed` (401), `account_inactive`, `account_suspended`, `store_app_disabled` (403: explain, show support contacts, return to Login), `password_change_required` (403: open the password screen), `permission_denied` (403: refresh `me`, hide the button), `current_password_wrong` (422), `session_not_found`, `notification_not_found` (404).
- Not found: `order_not_found`, `branch_not_found`, `item_not_found` (404).
- Order conflicts (409): `already_confirmed`, `already_ready`, `already_collected`, `order_cancelled`, `order_not_pending`, `not_confirmed`, `not_approved`, `not_tracked`, `taken_over`, `issue_open`, `issue_already_open`, `stale_revision`, `operation_id_reused`.
- Input (422): `preparation_out_of_range`, `reason_required`, `issue_item_required`, `issue_item_invalid`.
- Branch (409): `already_paused`, `closed_by_admin`.

A 409 body, for example after changing the time from an old screen:

```json
{ "data": { "order_id": 38, "order_number": "WFEC2CSJ", "order_status": "accepted",
    "fulfilment": { "state": "preparing", "revision": 3, "expected_ready_at": "2026-12-24T20:25:53+00:00", "…": "same object as in an order" },
    "server_time": "2026-12-24T20:00:54+00:00" },
  "status": false, "error": "The order changed meanwhile. Check the current time and try again.", "statusCode": 409, "error_code": "stale_revision" }
```

`data` can be `null` on a 409; then reload the order.

## 4. Sign-in and account

Accounts are created by a WAFFRLI administrator, who hands over a PDF with the user name and a temporary password. There is **no registration and no "forgot password"**: show "Contact WAFFRLI to reset your password" with the contacts from `GET support`.

| Method and path | Purpose |
|---|---|
| `POST login` | sign in |
| `GET support` (public) | `{support_phone, support_whatsapp, support_email, support_phones[]}`, all nullable |
| `GET app-version?platform=android\|ios&version=1.0.0&build=1` (public) | section 13 |
| `POST password` | change the password |
| `GET me` | the account; reload on start, on resume and after `store.account_changed` |
| `PATCH profile` | `{"language": "ar"\|"en", "muted_notifications": ["collected"]}` (either field) |
| `GET sessions`, `DELETE sessions/{id}`, `POST sessions/revoke-others` | signed-in devices |
| `POST logout` | ends this session and removes its push token |

`POST login`

```json
{ "username": "shami-mazzeh", "password": "…", "device_id": "<stable random UUID of this installation>", "device_name": "Kitchen tablet" }
```

```json
{ "data": { "token": "12|…", "token_type": "Bearer", "must_change_password": false,
  "account": { "id": 1, "username": "shami-mazzeh", "name": "Mazzeh counter", "role": "manager", "role_label": "Store manager",
    "language": "en", "must_change_password": false,
    "permissions": ["orders.confirm", "orders.estimate", "orders.ready", "catalog.availability", "branch.pause"],
    "store": { "id": 1, "name": "Shami Grill", "logo_url": null, "logo_thumb_url": null }, "all_branches": true, "branches": [ { "id": 1, "name": "Mazzeh branch" } ],
    "notifications": { "optional": ["driver_assigned", "driver_reassigned", "driver_unassigned", "collected", "ready_by_admin"], "muted": [] },
    "realtime_channel": "private-store-account.1" } },
  "status": true, "error": null, "statusCode": 200 }
```

- A wrong user name and a wrong password give the same 401 `login_failed`. Do not tell them apart.
- **First sign-in:** with `must_change_password: true` every other endpoint answers 403 `password_change_required`. Open "Choose a new password" without a way around it (only Logout). `POST password` with `{"current_password", "password", "password_confirmation"}`; the new one has at least 10 characters and differs from the old one. Other sessions end, this one continues. Then call `me` and open Home.
- Keep the token only in secure storage. Never store the password, never log the token or bodies of sign-in and password requests, and turn off screenshots on the password screens (Android `FLAG_SECURE`).
- Several devices may use one account at the same time (at most 10 receive notifications).
- `permissions` decides which controls exist; `role` is only a label. An employee normally cannot pause a branch.
- On a changed language, call `PATCH profile` as well: notifications are written in the account's language.

## 5. Data model

**Order** (list and detail)

| Field | Type | Notes |
|---|---|---|
| `id`, `order_number` | int, string | show the number large |
| `type`, `type_label` | `immediate\|scheduled` | |
| `scheduled_for`, `created_at` | ISO or null | |
| `branch` | `{id, name}` | show it when the account has more than one branch |
| `items_count` | int | sum of quantities |
| `fulfilment` | object | below |
| `pickup` | `{progress, progress_label, driver, assigned_at, arrived_at_store_at}` | `driver`: `{first_name, vehicle_type, vehicle_plate}` or null, each nullable |
| `issue` | object or null | the open problem: `{id, kind: rejection\|issue, reason, reason_label, note, order_item_id, component_index, affected, reported_at}` |
| `allowed_actions` | string[] | `confirm`, `reject`, `change_estimate`, `ready`, `report_issue`; **the only source for buttons** |
| `server_time` | ISO | section 6 |

Detail adds `customer_notes` (nullable), `items` and `preparation_options`.

**`fulfilment`**: `state` (`awaiting_store|issue|preparing|ready|collected|cancelled`), `state_label`, `revision` (int, grows with every change), `managed_by` (`store`, or `admin` when WAFFRLI took the order over: then show it read-only), `requested_at`, `confirmation_deadline_at`, `deadline_passed` (bool), `confirmed_at`, `confirmed_by` (`store|admin`), `preparation_started_at`, `original_preparation_minutes`, `original_ready_at`, `expected_ready_at`, `estimate_changes` (int), `is_overdue` (bool), `ready_at`, `collected_at`, `cancelled_at`. Every `*_at` and the minutes are nullable.

**`pickup.progress`**: `unassigned → offered → assigned → en_route → arrived_at_store → collected`. `en_route` may be skipped. The store never receives a driver's phone number or position.

**Item**: `{id, kind: product|package, name, quantity, notes, options: [{group, option, quantity}], package_contents}`. For a package, `package_contents` is `[{index, name, quantity, total_quantity, is_free, options}]`; prepare `total_quantity` (already multiplied by the line quantity). It is `null` for products. Items never change after the order.

**`preparation_options`**: `{default_minutes: 20, quick_minutes: [5,10,15,20,30,45,60], quick_extensions: [5,10,15], min_minutes: 1, max_minutes: 180}`. Values come from the administrators; never hard-code them.

## 6. Time

Phones have wrong clocks. Keep `offset = server_time − device time at receipt` from every answer or event that carries `server_time`, and count with `now = device time + offset`. Prefer a monotonic clock between two answers. Recalculate after resume, reconnection or a changed device clock. Countdowns are local drawings only: at zero, reload the order; never change its state yourself.

- Confirmation: until `confirmation_deadline_at`; above 60 s calm, last 60 s amber, then red "Deadline passed, you can still confirm" with the time since.
- Preparation: until `expected_ready_at`; then red "Late by mm:ss" counting up.
- Ready with the driver present or waiting: time since `ready_at` and since `arrived_at_store_at`.

## 7. Endpoints for orders

`GET dashboard?branch_id=` returns `counters {new, deadline_passed, preparing, overdue, ready, rejected, driver_waiting, attention}`, `today {received, confirmed_by_store, confirmed_by_admin, collected, cancelled}`, `new_orders[]` (up to 20), `attention[]` (up to 10), `branches[]`, `settings {confirmation_deadline_minutes, quick_minutes, quick_extensions, min_preparation_minutes, max_preparation_minutes, extension_reason_minutes, extension_reason_from}`, `unread_notifications`, `timezone`, `server_time`.

`GET orders` with `status`, `branch_id`, `search` (order number, up to 40 characters), `from`, `to` (`YYYY-MM-DD`), `page`, `per_page` (up to 50). `status`: `active` (default), `new`, `attention`, `preparing`, `overdue`, `ready`, `issue`, `collected`, `cancelled`, `all`. When `search` or a date is sent without a status, all orders are searched. The answer is `{orders[], pagination {current_page, per_page, total, last_page}, server_time}`.

`GET orders/{id}` returns `{order}`. Opening an order never confirms it. `GET orders/{id}/timeline` returns `{timeline: [{id, type, type_label, state, actor: store|admin|driver|system|customer, expected_ready_at, previous_ready_at, reason, at}], server_time}`.

Actions all answer `{message, order}` with the complete new order: replace your copy with it.

| Action | Request | Body |
|---|---|---|
| Confirm | `POST orders/{id}/confirm` | `{"preparation_minutes": 20, "operation_id": "<uuid>"}` |
| Reject | `POST orders/{id}/reject` | `{"reason": "product_unavailable", "order_item_id": 61, "component_index": 0, "note": "…", "operation_id": "<uuid>"}` |
| Report a problem (after confirmation) | `POST orders/{id}/issue` | the same body |
| Change the time | `POST orders/{id}/preparation` | `{"mode": "add", "minutes": 5, "reason": "…", "revision": 2, "operation_id": "<uuid>"}` |
| Ready | `POST orders/{id}/ready` | `{"operation_id": "<uuid>"}` |

- `reason` for reject and issue: `product_unavailable`, `package_component_unavailable`, `store_closed`, `kitchen_overloaded`, `cannot_fulfil_instructions`, `other` (needs a note). The two product reasons need `order_item_id`; for one part of a package send `component_index` = the `index` in `package_contents`. `note` has at most 500 characters.
- `mode: "add"` adds minutes to the current expected time; `mode: "remaining"` means "ready in N minutes from now" (also to shorten). Always send the `revision` on the screen: an older one gives 409 `stale_revision`. A written `reason` is required from `extension_reason_minutes` added minutes, or from the `extension_reason_from`-th change; ask for it before sending, and keep the input when the server answers 422 `reason_required`.
- While `issue` is open the order cannot be marked ready (409 `issue_open`): show "WAFFRLI is handling this problem".

`POST orders/38/confirm` answers (shortened):

```json
{ "data": { "message": "Order confirmed. Preparation started.", "order": { "id": 38, "order_number": "WFEC2CSJ", "items_count": 3,
  "fulfilment": { "state": "preparing", "state_label": "Preparing", "revision": 2, "managed_by": "store", "confirmed_at": "2026-12-24T20:00:53+00:00", "confirmed_by": "store",
    "original_preparation_minutes": 20, "expected_ready_at": "2026-12-24T20:20:53+00:00", "estimate_changes": 0, "is_overdue": false, "ready_at": null },
  "pickup": { "progress": "unassigned", "progress_label": "No driver yet", "driver": null, "assigned_at": null, "arrived_at_store_at": null },
  "issue": null, "allowed_actions": ["ready", "change_estimate", "report_issue"], "server_time": "2026-12-24T20:00:53+00:00" } },
  "status": true, "error": null, "statusCode": 200 }
```

## 8. Branches and availability

- `GET branches` → `{branches: [{id, name, address, is_open_now, is_accepting_orders, order_intake: open|paused_by_store|closed_by_admin|outside_hours, pause: {reason, reason_label, note, started_at, ends_at}|null, default_preparation_minutes, opening_hours: [{day_of_week 0-6, opens_at, closes_at}]}]}`.
- `POST branches/{id}/pause` `{"reason": "busy", "minutes": 30, "note": null}`. Reasons: `busy`, `kitchen_issue`, `staff_shortage`, `products_unavailable`, `temporarily_closed`, `other` (note required). `minutes` 5 to 10080, or omitted for "until I open again". It stops **new** orders only; say so in the dialog. It ends by itself at `ends_at`.
- `POST branches/{id}/resume`. A branch closed by an administrator answers 409 `closed_by_admin`: show the message, offer support.
- `GET branches/{id}/products?search=&available=1|0&page=&per_page=` → `{products: [{id, name, image_url, image_thumb_url, categories[], is_available}], pagination}`; `PATCH branches/{id}/products/{product}` `{"is_available": false}`.
- `GET branches/{id}/packages` → `{packages: [{id, name, image_url, image_thumb_url, is_available, problem, components: [{product_id, name, quantity, is_free}]}], pagination}`; `PATCH branches/{id}/packages/{package}` `{"is_available": true}`. `problem` (nullable text) explains why customers cannot order the package although it is switched on.
- There are no stock quantities and no prices. A changed availability never changes existing orders.

## 9. Notifications, push and sound

`GET notifications?unread=1&page=` (without `unread`: all) → `{notifications: [{id, event, event_id, title, message, order_id, order_number, branch_id, read_at, created_at}], unread_count, pagination}`; `POST notifications/{id}/read`; `POST notifications/read` `{"ids": ["…"]}` or `{}` for all. Reading never confirms an order and never solves a problem, so the order stays highlighted until its state changes.

Push registration after sign-in, on every token refresh and on start: `POST device-tokens` `{"token": "<fcm>", "platform": "android"|"ios", "device_id": "<same as login>", "device_name", "app_version"}`. Also `GET device-tokens`, `PATCH device-tokens/{id}`, `DELETE device-tokens/{id}`. Use the **same `device_id` as at sign-in**, so that ending a session also stops its notifications.

FCM message (`data` values are strings; absent when null):

```json
{ "notification": { "title": "New order WF7UQGRB", "body": "Confirm it within 3 minutes and choose the preparation time." },
  "data": { "event": "store.new_order", "notification_id": "13e41dc1-…", "event_id": "dc3dea29-…", "order_id": "41", "order_number": "WF7UQGRB",
            "branch_id": "1", "state": "awaiting_store", "revision": "1", "confirmation_deadline_at": "2026-12-24T20:03:50+00:00" },
  "android": { "priority": "HIGH", "ttl": "1800s", "notification": { "channel_id": "store_orders_urgent", "sound": "store_new_order" } },
  "apns": { "headers": { "apns-priority": "10" }, "payload": { "aps": { "sound": "store_new_order.caf" } } } }
```

| `event` | When | Android channel, sound |
|---|---|---|
| `store.new_order` | approved, waiting for you | `store_orders_urgent`, `store_new_order` |
| `store.confirmation_reminder` | shortly before the deadline | the same |
| `store.confirmation_deadline_exceeded` | deadline passed, you can still confirm | the same |
| `store.cancelled` | stop preparing | `store_orders_urgent`, default |
| `store.driver_arrived` | the driver is at the store | `store_orders_urgent`, default |
| `store.preparation_overdue` | the time ended | `store_orders_urgent`, default |
| `store.admin_confirmed` | WAFFRLI confirmed for you: start | `store_updates`, default |
| `store.taken_over` | WAFFRLI handles the order now | `store_updates`, default |
| `store.estimate_changed`, `store.issue_resolved` | by an administrator | `store_updates`, default |
| `store.driver_assigned`, `store.driver_reassigned`, `store.driver_unassigned`, `store.collected`, `store.ready_by_admin` | may be muted in Settings | `store_updates`, default |

- Create both Android channels at first start (`store_orders_urgent`: importance max, sound `res/raw/store_new_order`, vibration, visible on the lock screen; `store_updates`: default importance). Bundle `store_new_order.caf` (at most 30 s) in the iOS app. A channel's sound cannot be changed later, so choose the sound before the first release.
- **Drop duplicates by `event_id`:** the same event arrives by push, over the socket and in the list, and on several devices. Keep the last 200 ids. Never play the sound twice for one id.
- App in the foreground: no system banner; show the in-app alert and **repeat the order sound every 10 seconds while at least one order is in `awaiting_store` and may be confirmed by this account**, until it is opened, confirmed, rejected or gone. Offer "Silence for 1 minute", never "off for good".
- Platform limits, to be stated in Settings: in the background only the system plays one sound per message; iOS plays none with the silent switch on or without permission; Android battery savers of some brands delay messages. Ask for the notification permission with an explanation (Android 13+, iOS), show a permanent warning while it is denied, and link to the system settings and to the battery exception. Do not request iOS critical alerts and do not run a permanent background service.
- A tapped notification opens `/orders/{order_id}`. After a cold start sign-in state is checked first. If the order answers 404, open the list with the message.

## 10. Realtime (Reverb, Pusher protocol 7)

Connect to `wss://{REVERB_HOST}:{REVERB_PORT}/app/{REVERB_APP_KEY}`, any cluster name, without an `Origin` header. Subscribe to `realtime_channel` from the account (`private-store-account.{id}`). Authorize with `POST {API_BASE}/api/v1/store/broadcasting/auth` `{"socket_id", "channel_name"}` and the bearer token; the answer is the raw `{"auth": "…"}`, **not the envelope**. 403: not your channel, or the session ended.

| Event | Payload | Do |
|---|---|---|
| `store.order_changed` | `{kind, order_id, order_number, branch_id, state, revision, confirmation_deadline_at, expected_ready_at, server_time}` | if `revision` is newer than your copy (or the order is unknown), reload that order and the counters; otherwise ignore |
| `store.account_changed` | `{kind: session_revoked\|account_changed, server_time}` | `session_revoked`: clear the session, open Login with an explanation; `account_changed`: reload `me` |
| `Illuminate\Notifications\Events\BroadcastNotificationCreated` | `{event, title, message, event_id, order_id, order_number, branch_id, state, revision, …}` | in-app alert, after the duplicate check |

Events are hints. Their content is never enough to change an order on the screen: fetch it. Collect several events within 300 ms into one refresh. Reconnect with growing pauses (1, 2, 5, 10, 30 s, with jitter) and authorize again. After **every** (re)connection, resume and network change: reload `dashboard`, the visible list and the open order. While the socket is down show "Live updates paused" and poll the dashboard every 20 seconds in the foreground.

## 11. Offline, retries and conflicts

- Offline: keep showing the last data with its age and a banner. Disable every action that changes something. **Never queue a confirmation, a rejection or a "ready" for later, and never pretend it worked.**
- Create one `operation_id` (UUID v4) when the employee presses the button, and reuse it for retries of **that same press only**. The server then answers with the result of the first attempt and does nothing twice. A new decision gets a new id. The same id for a different action gives 409 `operation_id_reused`.
- After a timeout or a lost connection the result is unknown: show "Checking…", load the order first, and only if the action is still in `allowed_actions` send it again with the same id. At most 2 automatic attempts, then a visible "Try again".
- Lock the pressed button and show progress until the answer.
- On 409 replace the order with the returned state and explain in one line, for example "An administrator already confirmed this order".
- Two employees can work on the same order on two devices; one succeeds, the other sees the current state.

## 12. Screens

Routes: `/login`, `/password`, `/home`, `/orders?status=`, `/orders/:id`, `/orders/:id/timeline`, `/catalog`, `/branches`, `/notifications`, `/settings`, `/settings/sessions`, `/update`. Phone: bottom bar with Home, Orders, Availability, More. Tablet (from 840 dp, landscape): side rail, list on the left and the order on the right, both live.

1. **Login:** user name, password with show/hide, support button, language switch. Generic error text.
2. **New password:** current (prefilled only in memory after sign-in), new, repeat, rules shown live.
3. **Home:** branch switch (hidden with one branch; "All branches" first), intake state with Pause/Open, large cards for New (countdown, items count, Confirm), Attention, then counters that open the filtered list, then today's figures. Empty: "No new orders. You will hear a sound."
4. **Orders:** tabs New, Preparing, Ready, Problems, Finished; search by number; date filter for finished ones; pull to refresh; endless paging. A card shows number, branch, items count, state, the relevant countdown, driver progress and one main button.
5. **Order:** number, state, countdown; customer note highlighted; items as a checklist (ticks stay on the device only); package contents indented with `total_quantity` and a "free" mark; driver block; problem block; the timeline. A fixed bottom bar holds only the buttons in `allowed_actions`.
6. **Confirm sheet:** big chips from `quick_minutes` with `default_minutes` marked, a stepper for other values within min and max, the resulting clock time, one button "Confirm – ready at 14:35". Two taps from Home to confirmed.
7. **Reject / problem sheet:** reason, affected line (and package part) when needed, note, warning "WAFFRLI will contact you; the order is not cancelled yet".
8. **Change time sheet:** chips from `quick_extensions`, "Ready in N minutes", reason when required.
9. **Ready:** one confirmation step ("Is everything packed?"), because the driver is told at once and it cannot be undone.
10. **Availability:** Products and Packages, search, switch per row with progress and rollback on failure, filter "unavailable".
11. **Branches:** state, opening hours, pause sheet (15, 30, 60 minutes, until I open again), the countdown to reopening.
12. **Notifications**, **Settings** (profile, language, optional alerts, test sound, permission state, sessions, change password, support, version, privacy policy link, logout).

Every list has loading (skeleton), empty, error with retry, and offline states. Every string is in both `.arb` files; use the server's `*_label` for states and reasons.

**Design:** WAFFRLI logo and colours from the existing WAFFRLI apps' theme package or brand assets supplied by the owner; ask for them, do not invent a palette. States use colour **and** icon and text. Touch targets at least 48 dp (main actions 56 dp), text up to 200 %, contrast AA, screen-reader labels for countdowns ("2 minutes left", announced at 60 s and 0 s, not every second), full RTL mirroring with Western digits in order numbers. Keep the screen awake while Home or an order is open on a tablet (a setting).

## 13. Version, platforms, privacy

- `GET app-version` answers `{status: up_to_date|optional|mandatory, update_available, mandatory, latest_version, latest_build, min_supported_version, min_supported_build, download_url, message, …}` (nullable while no policy exists). `optional`: dismissible once per version. `mandatory`: full-screen update, **except while open orders exist**: then a permanent banner, and the screen after the last one. A failed check never blocks.
- Android: `minSdk 24`, `targetSdk` current, `POST_NOTIFICATIONS`, `INTERNET`, `VIBRATE`, no location, no contacts, no camera; `allowBackup=false`; no cleartext traffic in production; R8 on. iOS 14+: push capability, `remote-notification` background mode, no location keys. Deep link `waffrli-store://orders/{id}`.
- Privacy: customer notes are shown, not stored after logout. On logout, `session_revoked` or 401 delete the token, cached orders, the duplicate list and shown notifications. No order content, tokens or names in logs or crash reports.

## 14. Tests and acceptance

- Unit: envelope and error mapping for every code above; unknown enum values; nullable fields; clock offset with a device clock 1 hour wrong in both directions; reason rules; duplicate removal; button list from `allowed_actions`.
- Widget and golden: every screen in ar/en, light/dark, phone/tablet, text at 200 %, all states of section 1.
- Integration against a mock server with the examples of the OpenAPI document: first sign-in with password change; confirm; reject a package part; extend with a stale revision; ready; pause and resume; push opened from background and after a cold start; lost answer after confirm (no second effect); reconnect after 5 minutes offline; `session_revoked`; `taken_over` while the sheet is open; order cancelled during preparation.
- On real devices: sound in foreground, background and with the screen locked (Android 10, 13, 15 and one iPhone), a full order with the driver app on a **test** server, 8 hours open on a tablet without losing live updates.

Accepted when: a new order is audible within 5 seconds with the app open; confirming takes two taps; no action is ever shown as done before the server's 2xx; two devices never disagree for more than one refresh; a revoked session closes the app's data at once; no string, minute value or permission is hard-coded; analyzer without warnings and all tests green.

## 15. Build and hand over

`flutter build appbundle --flavor production --dart-define-from-file=env/production.json` and `flutter build ipa …`; signing keys stay outside the repository. Deliver the source, a README (setup, flavors, Firebase files, release steps), test results, screenshots of every screen in both languages, and a list of everything not finished. The owner supplies the application ids, the store accounts, the Firebase configuration, the Reverb public key and host, the logo and colours, and the order sound.
