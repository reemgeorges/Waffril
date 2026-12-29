# Prompt for the Driver Flutter developer: one signed-in device per driver

Implement this in the WAFFRLI **driver** Flutter app. It describes the backend as implemented on 2026-12-29. Do not change the customer or store apps.

## Goal

A driver account is signed in on one device at a time. When a driver signs in on a second device, the app asks before signing the first one out. The device that was signed out stops its work, returns to the login screen and says why.

The server enforces this even when the old device is offline. The app's job is to ask, to react quickly and to clean up.

## General

- Base path: `/api/v1/driver`. Send `Accept: application/json` and `Accept-Language: ar` or `en`.
- Envelope: `{data, status, error, statusCode}`. Refusals listed here add `error_code`. Decide by `error_code`, never by the text; show `error` to the driver as it is.
- Authenticated calls: `Authorization: Bearer <token>`.

## 1. Installation identifier

- Create a random UUID v4 the first time the app runs: `installation_id`. Keep it in secure storage (`flutter_secure_storage`, one constant key).
- Format accepted by the server: 16 to 191 characters, only letters, digits and `. _ : -`.
- Keep it on logout, on session replacement and on app update. Only reinstalling may create a new one.
- Android: exclude this key from auto backup and device transfer, so a new phone never inherits the old phone's id. iOS: use `first_unlock_this_device` accessibility. The iOS keychain can survive a reinstall; keeping the same id then is fine.
- Never use the FCM token, the IP address, the phone number or a hardware id.
- **If the installed app already sends a stable `device_id` to `POST device-tokens`, and it fits the format, reuse that value as `installation_id`.** The server then recognises the same phone after the update and does not ask about it.
- From now on send the same value in both places: `installation_id` for sign-in, and `device_id` for push registration and logout.

## 2. Login

`POST /api/v1/driver/login` (no token; 5 per minute per IP and phone)

```json
{
  "phone": "+963900550203",
  "password": "…",
  "device_name": "Pixel 8",
  "installation_id": "6f1c2b0e-3a57-4d0b-9c1d-5e2f7a8b9c0d"
}
```

`200`: no other device is signed in, or it was this same device (its old session is replaced without a question):

```json
{
  "data": {
    "token": "123|…",
    "token_type": "Bearer",
    "driver": { "id": 3, "name": "…", "phone": "+963900550203" },
    "session": {
      "device_bound": true,
      "realtime_channel": "private-driver.3.k3v9x0q7m2c8n5t1r6w4y8z0a2b4d6f8"
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

(`driver` is the same object as before, shortened here.)

`409`: the password was right, and another device is signed in. **Nothing was signed out.**

```json
{
  "data": {
    "takeover": {
      "token": "<64 characters>",
      "expires_at": "2026-12-29T18:03:00+00:00",
      "expires_in_seconds": 180
    }
  },
  "status": false,
  "error": "حسابك مسجل الدخول على جهاز آخر. هل تريد تسجيل الخروج من الجهاز السابق والمتابعة على هذا الجهاز؟",
  "statusCode": 409,
  "error_code": "driver_active_session_exists"
}
```

`data.takeover` is `null` only for a request without `installation_id`. If you ever see that, show `error` with one "OK" button.

## 3. Confirmation dialog

Show the server's `error` text and two buttons:

- **إلغاء** (Cancel): close the dialog, forget the takeover token, stay on the login screen. Send nothing. The other device stays signed in.
- **تسجيل الخروج من الجهاز الآخر والمتابعة** (Sign out the other device and continue): call the takeover.

The dialog cannot be dismissed by tapping outside. Disable both buttons while the request runs. Keep the takeover token in memory only; never store or log it. Do not keep the password for this step.

## 4. Takeover

`POST /api/v1/driver/login/takeover` (no token; 10 per minute per IP)

```json
{
  "takeover_token": "<from the 409>",
  "installation_id": "6f1c2b0e-3a57-4d0b-9c1d-5e2f7a8b9c0d",
  "device_name": "Pixel 8"
}
```

`200`: the same body as a successful login. The other device is now signed out. Orders, trips, restaurant payments, holds, earnings and settlements are unchanged, so continue with the normal start of the app and load `orders/active` and `trip`.

`422`:

```json
{ "data": null, "status": false, "error": "انتهت صلاحية هذا التأكيد. سجّل الدخول من جديد.", "statusCode": 422, "error_code": "driver_takeover_invalid" }
```

It means expired (3 minutes), already used, another installation, the password changed, or a different device signed in meanwhile. Show `error` and return to the login form.

If the connection drops during the takeover, do not repeat it: the token works once. Ask the driver to log in again. If the first call did succeed, the server sees the same installation and signs in without a question.

## 5. Updating an app that is already signed in

After the update, an existing token still works but is not linked to the phone. `GET /me` now also returns `data.session`. On start, when a token is stored and `session.device_bound` is `false`, call once:

`POST /api/v1/driver/session/bind` (with the token)

```json
{ "installation_id": "6f1c2b0e-3a57-4d0b-9c1d-5e2f7a8b9c0d", "device_name": "Pixel 8" }
```

- `200`: `{"data": {"session": {"device_bound": true, "realtime_channel": "private-driver.3.…"}}, …}`. The token does not change. **Subscribe to the new channel at once; the old one becomes silent.** Repeating the call is harmless.
- `409 driver_active_session_exists`: the account is also signed in elsewhere. Show the same dialog. Confirm → section 4; the answer has a **new token**, so replace the stored one. Cancel → this device is still signed in and works as before; ask again at the next start, not in a loop.
- `409 driver_session_installation_mismatch`: this token belongs to another installation (for example a cloned app). Clean up locally as in section 7 and go to login.
- `404`: the server is not updated yet. Continue as before.

If `me` has no `session`, the server is older: do not call `bind`.

## 6. Realtime (Reverb)

- Subscribe to exactly `session.realtime_channel` from the last login, takeover, bind or `me`. It already has the `private-` prefix. Do not build the name yourself.
- If `session` is missing (older server), use `private-driver.{driver_id}` as today.
- The channel belongs to one session. After every login or takeover, unsubscribe from the old channel and subscribe to the new one.
- Authorization is unchanged: `POST /api/v1/driver/broadcasting/auth` with `socket_id` and `channel_name`.
- **A linked session (`device_bound: true`) must not subscribe to `private-order.{id}`; the server answers 403.** The driver's channel carries the same `order.status_changed` events.
- All other events on the driver's channel keep their names and payloads.
- New event `driver.session_replaced`, sent to the **old** device's channel:

```json
{ "error_code": "driver_session_replaced", "server_time": "2026-12-29T18:01:12+00:00" }
```

Treat it as a hint: call `GET /me` once. If the answer is `401 driver_session_replaced`, follow section 7. Never depend on this event alone: a sleeping phone may miss it.

## 7. The device that was signed out

Every authenticated call from the old device now answers:

```json
{
  "data": null,
  "status": false,
  "error": "تم تسجيل الدخول إلى حسابك من جهاز آخر، لذلك تم تسجيل خروجك من هذا الجهاز.",
  "statusCode": 401,
  "error_code": "driver_session_replaced"
}
```

Handle it in one place (the HTTP interceptor), for calls from the foreground **and** the background isolate. Run it once even if ten calls fail together:

1. Stop the GPS background service, its notification, timers, geofences and any scheduled restart (boot receiver, WorkManager, `BGTaskScheduler`).
2. Disconnect the WebSocket and stop reconnecting.
3. Delete the FCM token on the phone (`FirebaseMessaging.instance.deleteToken()`) and clear shown and scheduled notifications. Do **not** call `logout` or `device-tokens`; the server has already switched this device's push off.
4. Delete the stored access token, the realtime channel and cached orders, trip and customer data. Keep `installation_id`.
5. Go to the login screen, clear the navigation stack and show `error` until the driver closes it.

Then nothing may be sent with the old token. GPS points still queued for sending are dropped, not saved for later.

**Exception: unsent restaurant payment confirmations or claims (phase 7.1).** Do not delete them. Keep them stored under the driver's id with their original `operation_id`. Send them only after the same driver signs in on this phone again, with the new token. They are money records.

A plain `401` without `error_code` (expired session, password reset): the same clean-up, with your usual "sign in again" text.

If the app was closed: on start, call `GET /me` before showing any order or starting GPS.

## 8. GPS service

- Start it only after a successful login, takeover or `me`, and pass it the current token.
- After a takeover, bind-takeover or new login, give the service the new token before it sends again.
- The service must treat `401` as final: stop itself, store the reason (`driver_session_replaced` or none) and let the app show it when opened. No retry loop.
- `429`, `5xx` and network errors are not a logout. Retry as today.

## 9. Push (FCM)

- After every login, takeover and bind, register: `POST /api/v1/driver/device-tokens` with `{"token": "<fcm>", "platform": "android|ios", "device_id": "<installation_id>", "device_name": "…"}`. Register again on token refresh.
- The server sends driver pushes only to the device with the active session.
- A push can already be on its way when the session changes. If a push arrives while no token is stored, ignore it.

## 10. Logout

`POST /api/v1/driver/logout` with `{"device_id": "<installation_id>"}`. Unchanged. Afterwards another device can sign in without a question.

## 11. Token storage

- Store the access token in secure storage only. Never in shared preferences, logs, analytics or crash reports.
- Write the new token before starting any service that uses it, and replace the old one in a single step.
- Store `realtime_channel` beside it. It is not a password, but do not log it.

## 12. Error codes

| HTTP | `error_code` | Where | What the app does |
|---|---|---|---|
| 409 | `driver_active_session_exists` | login, bind | ask (section 3) |
| 422 | `driver_takeover_invalid` | takeover | back to the login form |
| 401 | `driver_session_replaced` | any authenticated call | sign out locally (section 7) |
| 401 | none, on login | login | wrong phone or password; show `error` |
| 401 | none, elsewhere | any authenticated call | clean up, sign in again |
| 403 | `account_inactive` | login, takeover, any | show `error` and the support contacts |
| 403 | `driver_app_update_required` | login or any call without a linked session | stored token and new app: call `bind` once, then repeat the request. Otherwise show the update screen |
| 409 | `driver_session_installation_mismatch` | bind | clean up, sign in again |
| 400 | none | login, takeover, bind | invalid input |
| 429 | none | any | wait `retry_after` seconds |

## 13. Compatibility and rollout

1. The backend is deployed first. Driver apps that do not send `installation_id` keep signing in as today, on `private-driver.{id}`.
2. This app version is released. It works with an older server too: unknown fields are ignored there, `session` is missing, and `bind` is not called.
3. During the change, a driver who is signed in with the **new** app cannot also sign in with an **old** app: the old app gets `409` and shows the server's text. Signing out of the new app solves it. If that phone was lost, install the new app version on the other phone, sign in and confirm.
4. When all drivers have the new version, an administrator turns on "Require the app version that supports one device per driver" (`drivers.single_device_required`, off by default). Old versions then get `403 driver_app_update_required`.

## 14. Tests to deliver

Unit and widget tests with a fake server:

- the id is created once and survives restart, logout and replacement;
- login 200 / 409 / 401 / 403 / 429;
- Cancel sends no request; Confirm sends exactly one, even on a double tap;
- takeover 422 returns to login; a lost connection does not repeat the call;
- several simultaneous `401 driver_session_replaced` run the clean-up once and show the message once;
- unsent restaurant payment confirmations survive the clean-up; queued GPS points do not;
- bind: 200, 409 confirm, 409 cancel, 404;
- the channel changes after takeover and bind, and `private-order.{id}` is not subscribed.

On two real phones against the test server:

1. Sign in on A, start a delivery. Sign in on B, cancel: A continues with GPS and push.
2. Sign in on B, confirm: A returns to login with the message; its GPS notification disappears; B shows the same order and trip.
3. Repeat with A in the background, with A closed, and with A in airplane mode; then bring A back.
4. Create an offer after the takeover: only B is notified.
5. Sign in twice on B: no question.
6. Confirm after more than 3 minutes: the "expired" message.
7. Update the app over an old signed-in version: the driver stays signed in and receives events.

Report which of these ran on real devices and which did not.
