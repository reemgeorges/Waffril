# Unused sessions and push tokens (2026-12-25)

**Status: built and tested. Both time limits are switched off until the project owner approves the periods.**

## The problem

A person signs out without a connection and never opens the app again. The server is never told. Before this
change the session had no time limit, and the phone kept receiving that account's notifications.

The server cannot detect an offline sign-out. It can only notice that a session is no longer used.

## Active after deployment, no approval needed

- Each push token remembers the session that registered it (`device_tokens.access_token_id`). Once that session
  is gone, nothing is sent to it, also when the message was already waiting in the queue.
- This closes two gaps: after a driver's password change or deactivation, and after an administrator ended one
  store session, those phones kept receiving notifications.
- A sign-out that arrives late never switches off a token that a newer session of the same account registered.
- Signing in again on the same device moves its token to the new session (customers and stores; the driver app
  registers its token after signing in).

Tokens registered before the deployment have no known session until the app registers again. They keep
working as before.

## Waiting for approval

"Unused" means **no request to the server at all**. Every request renews the session, so nobody who opens the
app is signed out, however old the session is.

| Rule | Effect | Customer | Driver | Store | Reversible |
|---|---|---|---|---|---|
| 1. Pause notifications | The session gets no push. The person stays signed in, and opening the app is enough to receive again | 60 days | 30 days | 30 days | Yes |
| 2. End the session | The session is deleted and its push tokens are switched off. The person signs in again | 180 days | 90 days | 90 days | No |
| 3. Delete old push tokens | Rows switched off this long ago are deleted (same switch as rule 2) | 90 days | 90 days | 90 days | No |

Why these periods:

- **Customers** may order rarely, and signing in costs them a WhatsApp code. Hence the long limit.
- **Drivers and stores** use the app on working days and see order data. Hence the shorter one.
- **Pausing is the rule that solves most of the problem**: it can be short because nothing is lost. Its cost:
  a customer who has not opened the app for 60 days gets no marketing messages.

A mistake in the settings cannot sign everyone out: anything below 30 days counts as 30 (pause: 7).

## Protection

- A session is deleted only if it is still unused at that moment. A phone that comes back during the run keeps it.
- Only the tokens of that session are switched off. Other phones of the same driver or store are not touched.
- Customers, drivers and stores are handled separately. Administrator sessions are never touched.

## Switching on

1. Look at the numbers on the server. This changes nothing:

   ```bash
   php artisan waffrli:cleanup-stale-sessions --dry-run
   ```

2. Rule 1 first, in the server's environment file. It loads with the next deployment:

   ```dotenv
   WAFFRLI_PUSH_PAUSE_ENABLED=true
   ```

3. Later rules 2 and 3, after a backup:

   ```dotenv
   WAFFRLI_SESSION_CLEANUP_ENABLED=true
   ```

   It then runs daily at 00:55 UTC, at most 1000 sessions per kind of account and run. Look for
   `stale_sessions.finished` in the log.
4. Fill in the bracketed sentences of the privacy policy draft (sections 11 and 13).

The periods are `WAFFRLI_PUSH_IDLE_DAYS_*`, `WAFFRLI_SESSION_IDLE_DAYS_*` (`CUSTOMER`, `DRIVER`, `STORE`) and
`WAFFRLI_PUSH_TOKEN_RETENTION_DAYS`.

## What remains

- Until a limit is reached, an abandoned phone can still receive notifications. With the recommended periods
  that is up to 60 days for a customer and 30 for a driver or store.
- A driver or store with several phones: an old phone whose token has no known session is only switched off when
  the account has no session left, or when the app registers again.
- `device_tokens.last_seen_at` also changes when a message is sent, so it does not show use. The rules read the
  session's `last_used_at`.
