# Admin-assisted customer OTP (2026-12-07)

For a customer whose WhatsApp/SMS code does not arrive, an authorised operator
may generate **one** single-use login/registration code in the admin panel
(**People → OTP assistance**) and give it to the customer **after independently
verifying who they are**. It is **off by default**.

## Switches
| What | Where | Default |
|---|---|---|
| Feature on/off | `WAFFRLI_ASSISTED_OTP_ENABLED` (`config('waffrli.assisted_otp.enabled')`) in `.env.production`, then restart the app containers | **false** |
| Permission | `customers.assist_otp`, granted to a person (or a dedicated role) in Admin → Roles / Admins. It is in **no role template**; ordinary admins do not have it. The unrestricted `super-admin` role passes permission checks, but the feature is still off unless enabled above | nobody |

The page is hidden and every call refused when the feature is off or the permission is missing. A public
`GET /api/v1/customer/auth/support` returns `otp_assistance_enabled` (the switch only).

## Mandatory independent verification (before issuing)
A caller who merely says "this is my number" is **not** verified. The operator must verify with one of these and
record which one (the form offers only these):

1. **outbound_call_to_number** — the operator phones the number themselves (from the company line) and the customer answers.
2. **in_person** — in person, with an identity check.
3. **verified_video_call** — a video call in which the customer shows the identity document matching the account.
4. **verified_registered_contact** — confirmation through contact details *already stored on the account* (never details given by the caller).

Never use details supplied by the requester as the only proof. Do **not** read a code to anyone who cannot be verified:
use another verified delivery channel instead (for example an in-app message to the signed-in device, or WhatsApp from the
company number to the verified person) or ask them to retry later. The form also needs a **case reference**, a **reason**
(≥ 10 characters) and the operator's attestation.

## What the system enforces
* Recent re-authentication: the admin re-types their own password (valid 5 minutes, 5 wrong attempts lock it for 15 minutes).
* A new CSPRNG code (6 digits); only its bcrypt hash is stored in `otps` (`channel = admin_assisted`, `delivery_provider = admin_assisted`).
* Expires in **5 minutes**; earlier outstanding login codes of that phone are invalidated; single use; the normal attempt ceiling (5) applies.
* Limits: 3 per phone and 10 per admin per hour.
* Suspended, closed/deleted or inactive accounts are refused (the usual sign-in rules still apply when the customer enters the code). No access token is issued to the admin: the customer signs in in the app with the code.
* The code is shown **once** in the page and cleared with "Done"; existing codes can never be read back. There is no fixed or universal code.
* It is not a provider delivery: it has no `delivered_at`, so it never counts in LightOTP's mirrored cooldown chain.
* Audit (`customer_otp.assisted_issued` / `_refused` / `_reauth_failed`): admin, time, IP, reason, case reference, verification method, a **masked** phone (+963••••750) and a hash prefix. Never the code or the full phone.

## Rollout
1. Decide who may use it; document the verification procedure for them.
2. Set `WAFFRLI_ASSISTED_OTP_ENABLED=true`, restart `app`/`backend-web`/`queue`.
3. Grant `customers.assist_otp` to those people only.
4. Review **Audit log** entries regularly.
