# PROMPT — WAFFRLI Store Flutter app: WF order numbers, sign-in details, packing marks

You are working on the existing WAFFRLI **store** Flutter app (Arabic RTL first, English LTR). Use only the endpoints and fields below. If something is missing, ask; do not invent it.

**Is an update required?**

- **For the releases of 2027-01-05 and 2027-01-06: no code change is needed**, provided the checks in Part 1 pass. No endpoint, parameter or field of the store API changed. Installed versions keep working.
- **Part 2 is needed** only if the shared packing marks and the store logo of 2026-12-31 are not in the app yet.

API: `{API_BASE}/api/v1/store/…`. Contract: `backend/docs/waffrli/openapi/waffrli-api.yaml`.

---

# Part 1 — these releases: check, and change only what fails

## 1. Order numbers and search

New orders have `WF` and **random digits**, six or more: `WF583921`, `WF274806`, `WF916350` (since 2027-01-06; they do not count up). Older ones keep their reference (`WF000125`, `WF7K3QXM`, `WF261110-8RSIEC`).

- `order_number` is still a string. Show it in full, large enough to read out, left to right in Arabic, with Western digits. No check on length or pattern; `id` is the key. A higher number does not mean a newer order: never sort by it.
- `GET orders?search=` finds a part of the number: `921`, `583921`, `WF583921`, `#WF583921`, and **also Arabic digits** (`٥٨٣٩٢١`). Send the text as typed: the search field must accept letters, digits, `#` and `-`, not digits only.

## 2. Notifications

Titles may carry the number («طلب جديد WF583921» / "New order WF583921"); bodies do not. Store bodies had no number before either, so the texts are as they were.

Unchanged: `event`, `event_id`, `order_id`, `order_number`, `branch_id`, sounds, deadlines, deduplication by `event_id`, and opening the order by `order_id`. No code may read a number out of a text.

## 3. Sign-in

The sheet with the sign-in details that administrators hand over is now a simple page: the store's logo, name, branch, user name, password and phone. The account rules did not change: `POST login` with `username`, `password`, `device_name`; the temporary password must be changed at the first sign-in (`must_change_password`, `POST password`).

Check that the sign-in screen takes exactly what the sheet shows:

- user name such as `store_hama_125` and password such as `Ab7@X92#k` (made-up examples), **pasted** and typed;
- both fields left to right, also in Arabic; no autocorrect, no suggestions, no automatic capital letter; no formatter that removes or changes `@ # _ . -` or letters;
- trim only spaces and line breaks around the user name. **Do not change the password in any way.**

## 4. Branding

- `account.store.logo_url` / `logo_thumb_url` is the store's own logo (may be transparent: `BoxFit.contain` on a neutral surface). The new cover image is for customers and is not sent to this app.
- Add-ons in `items[].options[]`: since 2027-01-06 a customer takes an add-on once per piece, so its `quantity` is 1 in new orders; older orders may show more. Show what is received.

## 5. Verification

1. `WF583921`, `WF5839210`, `WF000125`, `WF7K3QXM` on cards, details, history and the handover screen, in both languages.
2. Search with `921`, `WF583921`, `٥٨٣٩٢١`, and an old reference.
3. New order: foreground, background, app closed; one alert; opens the right order.
4. First sign-in with a pasted user name and password, then the forced password change, then a normal sign-in.
5. Confirm → prepare → extend → ready → pickup by the driver, and handover to the customer with the code; pause and resume; availability.
6. `flutter analyze` and `flutter test`.

If everything passes: **report "no code change" with the results**. If a check fails, fix only that and add a test for it.

---

# Part 2 — additions of 2026-12-31, in case they are not in the app yet

## 1. Store logo

`account.store` has `logo_url` and `logo_thumb_url` (URL or `null`) in login, `GET me`, `PATCH profile` and the password answer.

## 2. Packing marks shared between devices

`GET orders/{order}` and every action answer with order details:

```json
{"packing": {"version": 7, "can_edit": true, "packed_count": 2, "total_count": 3},
 "items": [
   {"id": 411, "kind": "product", "quantity": 3, "packed": true, "package_contents": null},
   {"id": 412, "kind": "package", "quantity": 1, "packed": null, "package_contents": [
     {"index": 0, "quantity": 1, "total_quantity": 1, "is_free": false, "packed": true},
     {"index": 1, "quantity": 2, "total_quantity": 2, "is_free": true, "packed": false}]}]}
```

- Missing `packing` = older backend: keep the local marks. `can_edit: false` = show the marks, disabled.
- A package line has `packed: null`; its parts have the marks. Lists and the dashboard do not carry these fields.

Change marks with `PUT orders/{order}/packed` (permission `orders.ready`, 1–100 lines, all or nothing, the wanted state and not a toggle):

```json
{"lines": [{"item_id": 411, "index": null, "packed": true}, {"item_id": 412, "index": 0, "packed": false}]}
```

Optional: `expected_version` (only after being offline) and the header `X-Socket-ID` (this device's Reverb socket id). Answer: `{packing, lines}`.

| HTTP | `error_code` | In the app |
|---|---|---|
| 403 | `permission_denied` | disable the boxes |
| 404 | `order_not_found` | close the order |
| 409 | `taken_over`, `packing_closed` | read the order again, drop waiting changes |
| 409 | `packing_version_conflict` | see below |
| 422 | `packing_line_invalid` | read the order again |

Event `store.order_packed` on `private-store-account.{id}`: `{order_id, branch_id, version, lines, server_time}`, only the changed lines, no sound.

One rule for the event **and** for the `PUT` answer: version = local + 1 → apply and keep it; higher → read the order again; equal or lower → ignore. Never store a higher version straight from a `PUT` answer.

Offline: keep the last wanted state per box and the `version` shown at the first unsent change; send everything in one request with `expected_version`. On `packing_version_conflict` nothing was written: read the order, show it, let the employee decide. **Never resend automatically with the new version.** Ordinary taps are sent without `expected_version`, collected for about 400 ms. Do not upload old local marks.

"Ready" with open boxes: a warning only; the server does not require marks.

## 3. Arabic texts have no closing full stop

Never compare message texts; use `error_code` or the HTTP status.

Tests for Part 2: two accounts on one order see each other's marks; part `index = 0`; offline change → conflict → nothing overwritten; ready with open boxes; an older backend without `packing`.

Deliver: what was changed (or "no code change"), the test results, and anything not finished.
