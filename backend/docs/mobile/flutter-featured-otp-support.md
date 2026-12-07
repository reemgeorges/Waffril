# Flutter integration — featured products, OTP timing, support contacts (2026-12-07)

All answers use the existing envelope `{data, status, error, statusCode}`. New keys are additive.

## 1. Featured products
Featured products are chosen **in the admin panel** (Products → Featured star, bulk "Feature selected", order column). Before this change the app had no
featured list (the web home's "Discover" row was the first 6 available products, picked by the client); the backend is now the only source.

`GET /api/v1/customer/products/featured?per_page=20&page=1` (customer token; `per_page` ≤ 50)

```json
{"data":{"products":[{
  "id":123,"branch_product_id":456,"name":"Chicken shawarma wrap","image_url":"https://…","categories":[{"id":1,"name":"Wraps"}],
  "price":{"amount":"15000","currency":"SYP","display":null},
  "offer":{"id":7,"name":"-10%","price_after_offer":{"amount":"13500","currency":"SYP","display":null}},
  "is_available":true,"requires_options":true,"is_featured":true,"featured_sort_order":1,
  "branch":{"id":9,"name":"Mazzeh","is_open_now":true,"is_accepting_orders":true,
            "store":{"id":3,"name":"Shami Grill","logo_url":"https://…"}}}],
  "pagination":{"current_page":1,"per_page":20,"total":1,"last_page":1}},
 "status":true,"error":null,"statusCode":200}
```
* Same card fields as every product list; `offer` is `null` when none. Open the product with `GET branches/{branch.id}/products/{id}`; add to the cart with `branch.id` + `id`.
* Only products available at an active branch of an active store **in the customer's delivery city**; one card per product (its lowest branch row), ordered by `featured_sort_order`.
* `409` when the customer has no delivery address (same as other catalogue calls). An empty list means nothing is featured: hide the section.
* Not favorites (`/favorites`), not offers (`/offers`), not best sellers.

## 2. OTP request and the countdown
`POST /auth/otp/request` (also `/auth/recovery/request`) success:
```json
{"data":{"message":"…","channel":"whatsapp","expires_in":600,"resend_in":60,"resend_in_source":"resend_cooldown"},"status":true,"error":null,"statusCode":200}
```
* All durations are **integer seconds**. `channel` is the **actual** delivery channel (`whatsapp` with LightOTP; `sms` only when SMS really is used).
* `resend_in`: seconds until the next code may be requested. It can exceed 60 (`resend_in_source: "provider_cooldown_mirror"`) because the provider enforces an escalating per-number wait.
* **Flutter:** on success start a countdown from `resend_in` (disable "Resend"); show the code field for `expires_in` seconds. Do not hard-code 60.

**HTTP 429** (all OTP refusals with a known wait):
```json
{"data":null,"status":false,"error":"Please wait 35 seconds before requesting another code.","statusCode":429,"retry_after":35,"retry_after_source":"resend_cooldown"}
```
plus the header `Retry-After: 35`. Sources: `resend_cooldown`, `provider_cooldown_mirror`, `provider_cooldown`, `provider_rate_limit`, `rate_limit`, `route_throttle`.
* **Flutter:** on 429 read `retry_after` (fallback: the `Retry-After` header; fallback 60), restart the countdown with it, keep "Resend" disabled until it reaches 0, and show `error` (localised). Never retry before it ends. If a 429 has **no** `retry_after` (provider limit without a known time), show the message and let the user retry later (do not invent a time).
* Re-sync the countdown from the **server's** number on every response; do not run your own 60 s timer.

## 3. Public support contacts (OTP screen)
`GET /api/v1/customer/auth/support` — **no token**, throttled 30/min per IP.
```json
{"data":{"support_phone":"+963112223344","support_whatsapp":"+963938000111","otp_assistance_enabled":true},"status":true,"error":null,"statusCode":200}
```
* `null` = not configured (never invented); admins edit them in Platform settings → Support (`support.phone`, `support.whatsapp`, E.164).
* Show a **Contact support** button on the OTP screen when at least one contact is non-null (prefer WhatsApp: `https://wa.me/<digits>`; else `tel:`). Show it after a delivery failure, a 429, or when "Resend" is waiting.
* `otp_assistance_enabled` only says staff can help with a code after verifying the customer; the app must **not** promise a code and never asks for one.
