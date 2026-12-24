# Closed accounts: personal data cleanup (2026-12-24, phase 6)

**Status: implemented and tested, switched off.** Nothing is removed automatically until the project
owner approves the policy below and sets `WAFFRLI_PERSONAL_DATA_CLEANUP_ENABLED=true`.

## Two separate steps

| Step | When | Effect | Reversible |
|---|---|---|---|
| 1. Closure | The customer confirms deletion (app or `/delete-account`); refused with an order in progress | Account closed at once, sessions and push stopped, cart removed; every record is still complete | Yes, for 30 days, with a one-time code |
| 2. Anonymization | After the 30 days + `DELAY_DAYS`, if nothing is owed | Personal data removed, financial records kept without identity, phone number free for a new account | No |

Step 2 has always existed as an admin action (Customers → customer → "Finalize anonymization").
Phase 6 adds the scheduled command and one shared list of what is removed
(`App\Services\Customer\CustomerDataEraser`), used by both.

## What happens to each kind of data

| Data | Step 2 |
|---|---|
| Name, phone, e-mail, avatar, verification dates, social id, suspension note | Removed from `users`; the row stays (id only) because orders and the wallet refer to it |
| Avatar files | Deleted |
| Saved addresses and coordinates, favorites, carts | Deleted |
| API tokens, device (FCM) tokens and device names, notifications, OTP rows, password resets | Deleted |
| Orders: address, coordinates, delivery notes; notes on items | Removed; numbers, items, amounts, city, area, distance and dates stay |
| Notes the customer wrote when cancelling, asking for cancellation or for Plus | Removed |
| The customer's coordinates in driver trips (`stops`, `segments`) | Removed; distances, amounts and settlement state stay byte for byte. Such a trip can no longer be recalculated |
| Lifted ordering blocks | Number and reason removed |
| Payments, refunds, wallet ledger, Plus cycles, driver settlements, status history | **Kept**, without identity |
| Active ordering block (number + reason) | **Kept**: otherwise deleting the account would escape the block. *Owner decision* |
| Staff notes (admin cancellation notes, refund notes, audit log reasons) | **Kept**: operational record; staff should not write personal details there. *Owner decision* |
| Rating comments | **Kept** unless `WAFFRLI_PERSONAL_DATA_ERASE_RATING_COMMENTS=true`. *Owner decision* |
| Delivery proof photos | **Kept** unless `WAFFRLI_PERSONAL_DATA_ERASE_DELIVERY_PHOTOS=true`. *Owner decision* |

Outside the database, and not touched by the command: database backups (they keep the old data until they
rotate), web server and application logs, Firebase, and the SMS/WhatsApp provider's own records.
Dashboard sessions are unrelated: customers have no server sessions. Route cache entries hold rounded
coordinates without an account and expire after 15 minutes.

## Safety

* An account is processed only if it is closed, its `recovery_until` has passed (plus the delay) and it has
  no open order, pending payment, open cancellation request or wallet balance. Accounts closed without a
  recovery date are counted, never processed.
* Recovery and cleanup lock the same row: exactly one wins, verified with separate processes on MySQL.
* One transaction per account, files last: an interruption leaves the account closed and complete, and the
  next run takes it again. A second run changes nothing.
* Output, logs and the audit entry contain internal ids and counts only. On an error the exception class is
  logged, never its message.

## Commands

Preview (writes nothing, works while the cleanup is off; `-v` lists account ids):

```bash
php artisan waffrli:anonymize-closed-accounts --dry-run -v
```

Leftovers of accounts anonymized by an admin before phase 6 (avatar file, notifications, item notes, trip
coordinates):

```bash
php artisan waffrli:anonymize-closed-accounts --dry-run --repair
```

## Activation (after the owner's approval)

1. Record the approved policy: delay after the 30 days, rating comments, delivery photos, active blocks,
   wallet balances of closed accounts.
2. Take a database backup and check it can be restored. Anonymization cannot be undone.
3. Run the preview on the server and compare its counts with expectations.
4. Set in the server's environment file:

   ```dotenv
   WAFFRLI_PERSONAL_DATA_CLEANUP_ENABLED=true
   WAFFRLI_PERSONAL_DATA_CLEANUP_DELAY_DAYS=0
   WAFFRLI_PERSONAL_DATA_CLEANUP_BATCH=50
   WAFFRLI_PERSONAL_DATA_ERASE_RATING_COMMENTS=false
   WAFFRLI_PERSONAL_DATA_ERASE_DELIVERY_PHOTOS=false
   ```

   The next regular deployment (or container recreation) loads them.
5. First run by hand with one account, then check that customer and one of their orders in the dashboard:

   ```bash
   php artisan waffrli:anonymize-closed-accounts --limit=1 -v
   ```

6. From then on it runs daily at 00:45 UTC (03:45 in Damascus). Look for `personal_data_cleanup.finished` and
   `personal_data_cleanup.account_failed` in the application log (production logs warnings: a run with nothing to do
   leaves no line).
7. Update the retention paragraph of the privacy policy with the approved period.

To stop it, set `WAFFRLI_PERSONAL_DATA_CLEANUP_ENABLED=false`. Accounts already anonymized stay so.

**While it is off:** a customer whose 30 days have passed cannot recover the account and cannot register the
same number again until an administrator finalizes the anonymization.
