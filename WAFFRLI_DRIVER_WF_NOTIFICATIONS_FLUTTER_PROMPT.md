# PROMPT — WAFFRLI Driver Flutter app: WF order numbers, notification texts

You are working on the existing WAFFRLI **driver** Flutter app (Arabic RTL first, English LTR). Use only the endpoints and fields below. If something is missing, ask; do not invent it.

**Is an update required?**

- **For the releases of 2027-01-05 and 2027-01-06: no code change is needed**, provided the checks in Part 1 pass. No endpoint, parameter or field of the driver API changed. Installed versions keep working.
- **Part 2 is needed** only if the additions of 2026-12-31 are not in the app yet.

API: `{API_BASE}/api/v1/driver/…`. Contract: `backend/docs/waffrli/openapi/waffrli-api.yaml`.

---

# Part 1 — these releases: check, and change only what fails

## 1. Order numbers

New orders have `WF` and **random digits**, six or more: `WF583921`, `WF274806`, `WF916350` (since 2027-01-06; they do not count up). Older ones keep their reference (`WF000125`, `WF7K3QXM`, `WF261110-8RSIEC`).

- `order_number` is still a string in the same places. It must be shown in full, left to right in Arabic, with Western digits.
- A higher number does not mean a newer order: never sort by it.
- The app must not check its length or pattern, parse it, or use it as a key. Requests and routes use `id` / `order_id`.

## 2. Notification texts

The body no longer contains the order number; it names the store.

| Notification | Arabic | English |
|---|---|---|
| new offer | طلب من مشاوي الشامي. اقبله أو ارفضه خلال 45 ثانية | An order from Shami Grill. Accept or decline within 45 seconds. |
| assigned | تم إسناد توصيل جديد إليك من مشاوي الشامي | A new delivery from Shami Grill was assigned to you. |
| reassigned | أُعيد إسناد توصيلك من مشاوي الشامي إلى سائق آخر | Your delivery from Shami Grill was given to another driver. |
| cancelled | تم إلغاء توصيلك من مشاوي الشامي | Your delivery from Shami Grill was cancelled. |
| payment to the restaurant approved | تم قبول دفعتك إلى مشاوي الشامي | Your payment to Shami Grill was approved. |
| payment on hold | لا تدفع إلى مشاوي الشامي الآن، ربما دُفع له مسبقاً. افتح الطلب | Do not pay Shami Grill now. It may already have been paid. Open the order. |

(The number of seconds comes from the server. Titles did not change.)

Unchanged: FCM `data` (`event`, `notification_id`, `order_id`, `order_number`, and `offer_id`, `expires_at` for an offer), Android tag `order-{order_id}`, Reverb events and their contents, `GET notifications`, and the offer's sound, countdown and expiry.

Search the app for code that reads an order number out of `title`, `body` or `message`. There should be none; if there is, use `order_id`.

## 3. Store pictures and lists

The driver API carries the store's **logo** only. The new cover image is for customers and is not sent to drivers. The new store order does not affect drivers. Order items show add-ons as options, as before. Since 2027-01-06 a customer takes an add-on once per piece, so its `quantity` is 1 in new orders; older orders may show more. Show what is received.

## 4. Verification

1. Orders `WF583921`, `WF5839210`, `WF000125`, `WF7K3QXM` in the active list, history, details, offer and trip, in both languages.
2. Offer push in the foreground, background and with the app closed: opens the offer, once, with the right countdown; an expired offer is not shown as open.
3. Assigned, reassigned, cancelled and payment notifications open the right order by `order_id`; a cancellation replaces the assignment in the phone's drawer.
4. Full delivery: accept → arrived at the store → pickup → driver arrived → deliver; single device login; return and trip totals; settlement screens. Nothing looks different.
5. `flutter analyze` and `flutter test`.

If everything passes: **report "no code change" with the results**. If a check fails, fix only that and add a test for it.

---

# Part 2 — additions of 2026-12-31, in case they are not in the app yet

1. **Pictures and package contents** in every answer with an order (`GET orders/active`, `orders/history`, `orders/{order}`, and the accept, arrival, pickup and deliver answers):
   - `store.logo_url`, `store.logo_thumb_url`; `items[].image_url`, `items[].image_thumb_url`: URL or `null`. Order: thumbnail → original → placeholder.
   - `items[].package_contents`: `null` for an ordinary product, otherwise `[{name, quantity, is_free, options}]`. `quantity` is the **full** quantity of the line: do not multiply it by the number of packages.
2. **Delivery fee.** `payment.delivery_fee` (string) is what the customer pays for the delivery. It is already inside `order_total`. Collect `cash_to_collect` and nothing else. It is **not** the driver's earning, which stays in `earnings` of `GET trip` and `GET trips`. `"0.00"` = free delivery for the customer. Label: «أجرة التوصيل (يدفعها الزبون)» / "Delivery fee (paid by the customer)".
3. **Offers** (`GET offers/current`, events `offer.created`, `offer.accepted`, `offer.withdrawn`): also `store.logo_url`, `store.logo_thumb_url`, `payment.delivery_fee`. No item list: `items_count` and `lines_count` as before.
4. **Vehicle** in `GET me`, login and `PATCH profile`: `vehicle.type_label` follows `Accept-Language`. Show `type_label ?? type`.
5. **Arabic texts have no closing full stop.** Never compare message texts; use `error_code` or the HTTP status.

Tests for Part 2: models with the keys present, `null` and missing; a package with a free part and a quantity above 1; a free delivery; the two vehicle labels.

Deliver: what was changed (or "no code change"), the test results, and anything not finished.
