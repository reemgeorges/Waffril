# Admin-assisted customer OTP (2026-12-07)

For a customer whose WhatsApp/SMS code does not arrive, an authorised operator
may generate **one** single-use login/registration code in the admin panel and give
it to the customer **after independently verifying who they are**. It is **off by
default** in code; production turns it on in the server's `.env.production` (see Rollout).

## Where it is (2026-12-12)
* Sidebar, group **Customers & drivers**: **Generate Customer OTP** / «توليد رمز دخول للعميل»
  (`/admin/otp-assistance`): manual phone entry, also for registration assistance.
* `/admin/customers`, each row: **Generate Login Code** / «توليد رمز دخول» (phone pre-filled).
* Customer details page header: the same action.

All three use `AssistedOtpService` and the same checks (`App\Filament\Support\AssistedOtpActions`).
The code appears once in a second modal with a copy button and the expiry; closing it discards it.

## Why `/admin/otp-assistance` returned 403
`AssistedOtpPage::canAccess()` requires the feature switch **and** the permission. The switch
(`WAFFRLI_ASSISTED_OTP_ENABLED`) defaults to `false` and the production example had it `false`, so the
page was hidden and refused even for a super-admin (who passes the permission check). The fix is the
switch, not removing the check: an admin without `customers.assist_otp` still gets 403.

## Switches
| What | Where | Default |
|---|---|---|
| Feature on/off | `WAFFRLI_ASSISTED_OTP_ENABLED` (`config('waffrli.assisted_otp.enabled')`) in `.env.production`, then restart the app containers | **false** |
| Permission | `customers.assist_otp`, granted to a person (or a dedicated role) in Admin → Roles / Admins. It is in **no role template**; ordinary admins do not have it. The unrestricted `super-admin` role passes permission checks, but the feature is still off unless enabled above | nobody |

The page is hidden and every call refused when the feature is off or the permission is missing. A public
`GET /api/v1/customer/auth/support` returns `otp_assistance_enabled` (the switch only).

## Mandatory independent verification (before issuing)
A caller who merely says "this is my number" is **not** verified. The operator must verify independently using an appropriate method, such as:

1. **outbound_call_to_number** — the operator phones the number themselves (from the company line) and the customer answers.
2. **in_person** — in person, with an identity check.
3. **verified_video_call** — a video call in which the customer shows the identity document matching the account.
4. **verified_registered_contact** — confirmation through contact details *already stored on the account* (never details given by the caller).

Never use details supplied by the requester as the only proof. Do **not** read a code to anyone who cannot be verified:
use another verified delivery channel instead (for example an in-app message to the signed-in device, or WhatsApp from the
company number to the verified person) or ask them to retry later. The simplified form requires only the phone and the operator's explicit ownership verification attestation. Support metadata is optional and is never fabricated.

## What the system enforces
* An active authenticated admin session with the dedicated permission is required. No separate password prompt is used; protect admin sessions carefully because this feature can grant customer account access.
* A new CSPRNG code (6 digits); only its bcrypt hash is stored in `otps` (`channel = admin_assisted`, `delivery_provider = admin_assisted`).
* Expires in **5 minutes**; earlier outstanding login codes of that phone are invalidated; single use; the normal attempt ceiling (5) applies.
* Limits: 3 per phone and 10 per admin per hour.
* Suspended, closed/deleted or inactive accounts are refused (the usual sign-in rules still apply when the customer enters the code). No access token is issued to the admin: the customer signs in in the app with the code.
* The code is shown **once** in the page and cleared with "Done"; existing codes can never be read back. There is no fixed or universal code.
* It is not a provider delivery: it has no `delivered_at`, so it never counts in LightOTP's mirrored cooldown chain.
* Audit (`customer_otp.assisted_issued` / `_refused` / `_reauth_failed`): admin, time, verification attestation, optional support metadata, a **masked** phone (+963••••750) and a hash prefix. Never the code or the full phone.

## Rollout (production VPS)
The backend containers read `.env.production` through `env_file` **when the container is created**,
and the entrypoint runs `config:cache` at start, so a plain restart is not enough: the PHP containers
must be recreated. `backend-web` (nginx) has no PHP config and needs nothing. No image build and no
database change are needed.

```bash
cd /srv/waffrli/app
grep -c '^WAFFRLI_ASSISTED_OTP_ENABLED=' .env.production
# 1 → change the value in place (other lines untouched); 0 → append it
grep -q '^WAFFRLI_ASSISTED_OTP_ENABLED=' .env.production \
  && sed -i 's/^WAFFRLI_ASSISTED_OTP_ENABLED=.*/WAFFRLI_ASSISTED_OTP_ENABLED=true/' .env.production \
  || printf '\nWAFFRLI_ASSISTED_OTP_ENABLED=true\n' >> .env.production
# make sure compose would use the image that is running now (no build, no pull)
docker compose -f compose.prod.yaml --env-file .env.production config --images | grep backend-app
docker inspect --format '{{.Config.Image}}' "$(docker compose -f compose.prod.yaml --env-file .env.production ps -q app)"
# if both lines name the same image:
docker compose -f compose.prod.yaml --env-file .env.production up -d --no-deps --no-build --pull never --force-recreate app queue
docker compose -f compose.prod.yaml --env-file .env.production exec -T app php artisan config:show waffrli.assisted_otp
```

Then: grant `customers.assist_otp` only to the people who should use it (super-admin already passes),
write down the verification procedure for them, and review the **Audit log** regularly.
