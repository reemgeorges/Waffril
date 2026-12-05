# WAFFRLI production on a VPS (Docker)

This runbook deploys the whole platform on one Linux VPS with Docker Compose. It covers the
Laravel API and admin, the queue, scheduler and Reverb, the customer website and its BFF, MySQL,
Redis and an HTTPS edge proxy.

> **Status: prepared, not deployed.** The images build, and the stack has been started and
> smoke-tested in a disposable container with placeholder secrets (see "What was verified").
> Nothing in this repository connects to, or changes, a real server. Every command below is for
> the operator to run on the VPS after approval.

## Architecture

```
                 Internet ── 80/443 ──► proxy (Caddy, Let's Encrypt)
                                         │  network "web" (internal, 172.31.10.0/24)
          ┌──────────────────────────────┼───────────────────────────────┐
  WEB_DOMAIN /            WEB_DOMAIN /bff, /api/v1/customer     WEB_DOMAIN|API_DOMAIN /app
          ▼                              ▼                               ▼
   frontend (nginx,              bff (Node, .20) ── network "sessions" ── redis
   static SPA)                           │ http://backend-web:8080        ▲
                                         ▼                               │
  API_DOMAIN /* ───────────────► backend-web (nginx) ── network "backend" (internal)
                                         │ fastcgi app:9000              │
                                         ▼                               │
                                       app (PHP-FPM) ── queue ── scheduler ── reverb
                                         │                               │
                                         └────────── mysql ──────────────┘
                     network "egress": app, queue, scheduler → push / SMS / mail providers
```

| Service       | Image                                    | Published | Networks          | State                                               |
| ------------- | ---------------------------------------- | --------- | ----------------- | --------------------------------------------------- |
| `proxy`       | `caddy:2.10-alpine`                      | 80, 443   | edge, web         | volumes `caddy-data`, `caddy-config` (certificates) |
| `frontend`    | `docker/frontend/Dockerfile`             | no        | web               | none (read-only)                                    |
| `bff`         | `docker/bff/Dockerfile`                  | no        | web, sessions     | none (sessions live in Redis DB 2)                  |
| `backend-web` | `docker/backend/Dockerfile` target `web` | no        | web, backend      | reads `backend-storage`                             |
| `app`         | `docker/backend/Dockerfile` target `app` | no        | backend, egress   | `backend-storage` (uploads)                         |
| `queue`       | same as `app`                            | no        | backend, egress   | —                                                   |
| `scheduler`   | same as `app`                            | no        | backend, egress   | —                                                   |
| `reverb`      | same as `app`                            | no        | web, backend      | —                                                   |
| `mysql`       | `mysql:8.4`                              | no        | backend           | volume `mysql-data`                                 |
| `redis`       | `redis:7.4-alpine`                       | no        | backend, sessions | volume `redis-data` (AOF)                           |

Routing done by the proxy (`docker/proxy/Caddyfile`):

| Host         | Path                                        | Goes to            |
| ------------ | ------------------------------------------- | ------------------ |
| `WEB_DOMAIN` | `/bff/*`, `/api/v1/customer/*`              | `bff:8787`         |
| `WEB_DOMAIN` | `/app/*` (WebSocket)                        | `reverb:8080`      |
| `WEB_DOMAIN` | other `/api/*`, `/apps/*`                   | 404                |
| `WEB_DOMAIN` | everything else                             | `frontend:8080`    |
| `API_DOMAIN` | `/app/*` (WebSocket)                        | `reverb:8080`      |
| `API_DOMAIN` | `/apps/*`, `/api/v1/dev/*`                  | 404                |
| `API_DOMAIN` | everything else (API, `/admin`, `/storage`) | `backend-web:8080` |

### Security properties

- Only the proxy publishes ports. MySQL, Redis, PHP-FPM, the BFF, Reverb and both nginx
  containers are on `internal: true` networks with no published ports.
- Customer bearer tokens stay in the BFF (Redis, password-protected, separate DB). The browser
  gets only `__Host-` HttpOnly Secure cookies plus a CSRF token.
- **Visitor IP.** The proxy replaces any client-sent `X-Forwarded-For` with the TCP peer. The BFF
  trusts `X-Forwarded-For` only from the proxy's fixed address (`172.31.10.10`). The backend
  nginx applies it (`real_ip`) only from the proxy and the BFF (`.10`, `.20`). Laravel therefore
  sees each visitor's own IP as `REMOTE_ADDR`, so per-IP limits such as OTP throttles stay per
  visitor. No Laravel change was needed.
- **HTTPS.** TLS ends at the proxy. The backend nginx passes `HTTPS=on` to PHP, so Laravel
  generates `https://` URLs and the admin session cookie is `Secure` (`SESSION_SECURE_COOKIE=true`).
- **Forced off in production by `compose.prod.yaml`:** `APP_DEBUG`, API docs, the fixed test OTP
  and the dev OTP peek token. `/api/v1/dev/*` is also blocked at the proxy and in nginx.
- Containers run as non-root users (`www-data`, `node`, `nginx`). They have
  `no-new-privileges`, and the stateless containers have read-only root filesystems.
- Logs go to the Docker `json-file` driver with rotation (10 MB × 5 per container).

## 1. Prepare the VPS (once)

Requirements: Ubuntu 24.04 LTS (or Debian 12), at least 2 vCPU, 4 GB RAM and 40 GB disk. You need
a DNS name for the website and one for the API, both pointing at the VPS.

```bash
# Docker Engine + Compose plugin (official repository)
sudo apt-get update && sudo apt-get install -y ca-certificates curl git
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" | sudo tee /etc/apt/sources.list.d/docker.list
sudo apt-get update && sudo apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
```

```bash
# Keep the real visitor IP on published ports (no userland proxy)
echo '{ "userland-proxy": false, "log-driver": "json-file", "log-opts": { "max-size": "10m", "max-file": "5" } }' | sudo tee /etc/docker/daemon.json
sudo systemctl restart docker
```

```bash
# Firewall: SSH + HTTP/HTTPS only. Docker publishes only the proxy.
sudo ufw allow OpenSSH && sudo ufw allow 80/tcp && sudo ufw allow 443/tcp && sudo ufw allow 443/udp && sudo ufw enable
```

```bash
# A deploy user that owns the checkout
sudo adduser --disabled-password --gecos "" waffrli && sudo usermod -aG docker waffrli
sudo mkdir -p /srv/waffrli && sudo chown waffrli:waffrli /srv/waffrli
```

## 2. Read-only GitHub deploy key and clone

On the VPS, as `waffrli`:

```bash
ssh-keygen -t ed25519 -N "" -C "waffrli-vps-deploy" -f ~/.ssh/waffrli_deploy
cat ~/.ssh/waffrli_deploy.pub
```

In GitHub, open the repository's **Settings → Deploy keys → Add deploy key**. Paste the public key
and leave **Allow write access unchecked**. The private key never leaves the VPS.

```bash
cat >> ~/.ssh/config <<'EOF'
Host github-waffrli
  HostName github.com
  User git
  IdentityFile ~/.ssh/waffrli_deploy
  IdentitiesOnly yes
EOF
ssh-keyscan github.com >> ~/.ssh/known_hosts
git clone git@github-waffrli:reemgeorges/Waffril.git /srv/waffrli/app
cd /srv/waffrli/app
```

## 3. Configure

```bash
cp .env.production.example .env.production && chmod 600 .env.production
mkdir -p secrets && chmod 700 secrets
```

Generate secrets on the VPS and paste them into `.env.production`:

```bash
openssl rand -hex 24   # DB_PASSWORD, DB_ROOT_PASSWORD, REDIS_PASSWORD (one run each)
openssl rand -hex 16   # REVERB_APP_KEY, REVERB_APP_SECRET (one run each)
shuf -i 100000-999999 -n 1   # REVERB_APP_ID
```

Then set `WEB_DOMAIN`, `API_DOMAIN`, `ACME_EMAIL`, `APP_URL=https://API_DOMAIN`,
`REVERB_PUBLIC_HOST=API_DOMAIN` and `REVERB_ALLOWED_ORIGINS=WEB_DOMAIN,API_DOMAIN`, plus mail, SMS
and push providers once their production credentials are approved. Firebase service-account
JSON goes in `secrets/firebase.json`, with
`FIREBASE_CREDENTIALS=/run/secrets/waffrli/firebase.json`.

Build the images, then generate `APP_KEY` with the built image:

```bash
docker compose -f compose.prod.yaml --env-file .env.production build
docker compose -f compose.prod.yaml --env-file .env.production run --rm --no-deps \
  -e APP_KEY=base64:placeholderplaceholderplaceholderplace= -e WAFFRLI_SKIP_CACHE=true \
  app php artisan key:generate --show
# paste the printed base64:... value into APP_KEY in .env.production
```

A shell alias keeps the remaining commands short:

```bash
alias dcp='docker compose -f compose.prod.yaml --env-file .env.production'
```

## 4. First start, migrations, storage

```bash
dcp up -d mysql redis            # wait until both are healthy: dcp ps
dcp run --rm app php artisan migrate --force
dcp up -d                        # everything else; Caddy requests the certificates
dcp ps                           # all services "healthy"
```

- Migrations run **only** when an operator runs them. Containers never migrate on start.
- **Seeding:** never run demo or development seeders in production. Create the first admin with
  the documented admin command (backend README), as a deliberate, separate step.
- Storage: uploads live in the `backend-storage` volume. The web image already contains the
  `public/storage` link, so there is no `storage:link` step.

Check:

```bash
curl -fsS https://API_DOMAIN/up
curl -fsS https://WEB_DOMAIN/bff/health
curl -sI https://WEB_DOMAIN/ | grep -i strict-transport
dcp logs --tail=50 app queue scheduler reverb bff proxy
```

## 5. Updates

```bash
cd /srv/waffrli/app
git fetch origin && git log --oneline HEAD..origin/main      # review what will change
PREV=$(git rev-parse HEAD) && echo "$PREV" >> ~/waffrli-deploys.log
git merge --ff-only origin/main
dcp build                                     # or only what changed, e.g. dcp build bff frontend
dcp run --rm app php artisan migrate --force  # only if the release has migrations (take a backup first)
dcp up -d                                     # recreates only the services whose image changed
dcp exec queue php artisan queue:restart      # workers pick up new code after their current job
```

You can rebuild and restart one service without touching the others:

```bash
dcp up -d --build --no-deps frontend
```

The same works for `bff`, `backend-web` and `app`. `queue`, `scheduler` and `reverb` reuse the
`app` image.

## 6. Rollback

```bash
git checkout --detach "$PREV"      # the commit recorded before the update
dcp build && dcp up -d
```

If the failed release ran migrations, check them before you roll back. Restore the backup taken
before the update (section 7) only if the new migrations are not backwards-compatible. Never run
`migrate:rollback` against production data without a reviewed plan.

With prebuilt images (`WAFFRLI_IMAGE_TAG` set to a commit SHA), rollback is
`WAFFRLI_IMAGE_TAG=<previous sha> dcp up -d`.

## 7. Backup and restore

```bash
# Database (consistent InnoDB dump; the password stays inside the container)
mkdir -p ~/backups
dcp exec -T mysql sh -c 'exec mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --routines --triggers "$MYSQL_DATABASE"' | gzip > ~/backups/waffrli-$(date +%F-%H%M).sql.gz

# Uploaded files
docker run --rm -v waffrli-prod_backend-storage:/data:ro -v ~/backups:/backup alpine \
  tar czf /backup/storage-$(date +%F-%H%M).tar.gz -C /data .

# Keep .env.production and secrets/ in your password manager or encrypted offsite storage, not in Git.
```

Copy backups off the VPS (for example with `rclone` to object storage) and test a restore
regularly. Restore, in a maintenance window:

```bash
dcp stop app queue scheduler reverb backend-web bff
gunzip -c ~/backups/waffrli-YYYY-MM-DD-HHMM.sql.gz | dcp exec -T mysql sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"'
docker run --rm -v waffrli-prod_backend-storage:/data -v ~/backups:/backup alpine \
  sh -c 'tar xzf /backup/storage-YYYY-MM-DD-HHMM.tar.gz -C /data'
dcp up -d
```

Redis holds the cache, the queue and website sessions. Losing it logs website customers out and
drops queued jobs that have not run. It is persisted (AOF) but not part of the backup.

## 8. HTTPS certificates

Caddy obtains and renews certificates automatically and stores them in the `caddy-data` volume.
For that, DNS must point at the VPS and ports 80 and 443 must be reachable. Check renewals with
`dcp logs proxy | grep -i certificate`.

If TLS is terminated before this stack (an existing reverse proxy, load balancer or tunnel), set
`CADDYFILE=Caddyfile.behind-tls` and `TRUSTED_PROXY_RANGES` to that terminator's address. Then
publish port 80 only to it.

## 9. Reverb / WebSockets

- One Reverb server serves customers, drivers, Filament and the website.
- **Website:** connects same-origin to `wss://WEB_DOMAIN/app/<key>`. The BFF publishes the public
  key and host at `GET /bff/config`.
- **Mobile apps and Filament:** connect to `wss://API_DOMAIN/app/<key>`
  (`REVERB_PUBLIC_HOST=API_DOMAIN`, port 443, `https`).
- **Server side:** Laravel publishes to Reverb over the private network
  (`REVERB_HOST=reverb`, port 8080, plain HTTP inside Docker).
- `/apps/*` (Reverb's server API) is never exposed.
- Check: `curl -sI https://API_DOMAIN/app/<key>` returns `400`/`426` (an upgrade is required),
  not `502`.

## 10. CI and deploy preparation

- `.github/workflows/ci.yml`: backend tests (SQLite + MySQL) and contract drift checks.
- `.github/workflows/frontend.yml`: frontend checks, build, Playwright.
- `.github/workflows/docker.yml`: validates `compose.prod.yaml` and builds all production images
  for pull requests. It pushes nothing, and it holds no secrets.

Automatic deployment is **not** enabled. A later step can push images to a registry (for example
GHCR, tagged with the commit SHA) and deploy over SSH with a GitHub environment that requires
manual approval. That needs new secrets (an SSH key restricted to the deploy user, registry
credentials), which must be added by the repository owner, never committed.

## 11. What was verified, and what was not

See the PR description for the exact commands and output. In short:

- **Verified in a disposable container with placeholder secrets:**
    - all images build;
    - `docker compose config` is valid;
    - the stack starts and every service reports healthy;
    - routing, security headers, the private-network isolation and the dev-route blocks behave as
      described;
    - Laravel migrations run against the MySQL container.
- **Not verified:**
    - real certificates (no public DNS in the test container; Caddy ran with its internal CA);
    - real SMS, push and mail providers;
    - production data;
    - load at production scale;
    - deployment on the actual VPS.

## 12. WhatsApp OTP through LightOTP (only after approval)

Laravel generates, hashes, expires and verifies the code. LightOTP only delivers it over
WhatsApp. The Flutter API does not change: the same `POST /api/v1/customer/auth/otp/request` and
`/otp/verify` endpoints return the same envelope, with `channel` set to `whatsapp`.

What the integration does:

- **Idempotency.** Each new code gets a new UUID `idempotencyKey`. A timeout or 5xx is retried
  once with the same key and the same body, so LightOTP never sends or charges twice.
- **Cooldown.** LightOTP's per-number cooldown (30 s, 60 s, 120 s ..., up to 6 h, reset after
  6 quiet hours, failed sends not counted) is applied before sending. The answer's `resend_in`
  gives the real wait in seconds.
- **Errors.** The documented `errorMessage` codes are matched exactly.
  - An invalid number returns 422.
  - A rate limit or cooldown returns 429.
  - Every other failure returns 503.
  - Account problems (key, balance, sender, template) are logged at `critical`. The code, the key
    and the full phone number are never logged or returned.
- **Status check.** Delivery status (`Pending`/`Sent` means accepted, not delivered) can only be
  checked from a shell, with `waffrli:otp-status`. No HTTP route exists for it.

Steps, in a maintenance window, after the release that contains this change is deployed. Take a
database backup first (section 7).

1. Add a **new** key to the server's `.env.production`. Never put it in Git, in a ticket or in the
   apps. Keep `WAFFRLI_SMS_DRIVER=fake` for now.

    ```bash
    cd /srv/waffrli/app
    nano .env.production   # LIGHTOTP_API_KEY=<new key>, LIGHTOTP_LANGUAGE=ar, LIGHTOTP_ERROR_LANGUAGE=en
    chmod 600 .env.production
    ```

2. Run the additive migration. It adds four nullable columns to `otps` and changes no data.

    ```bash
    dcp run --rm app php artisan migrate --force
    ```

3. Switch the driver. `env_file` is read when a container is created, and `config:cache` runs at
   container start, so recreate the PHP containers:

    ```bash
    sed -i 's/^WAFFRLI_SMS_DRIVER=.*/WAFFRLI_SMS_DRIVER=lightotp/' .env.production
    dcp up -d --force-recreate --no-deps app queue scheduler reverb
    dcp exec app php artisan waffrli:otp-check   # sends nothing; prints the key's length, never its value
    ```

4. Make one real test send to the approved test number `+963938764750`. This costs one message.
   Send it through the normal API, exactly as the app does:

    ```bash
    curl -sS -X POST https://API_DOMAIN/api/v1/customer/auth/otp/request \
      -H 'Accept: application/json' -H 'Content-Type: application/json' -H 'Accept-Language: ar' \
      -d '{"phone":"0938764750"}'
    # expected: 200, "channel":"whatsapp", "resend_in":60 — and no code in the answer
    ```

    Enter the code that arrives on WhatsApp:

    ```bash
    curl -sS -X POST https://API_DOMAIN/api/v1/customer/auth/otp/verify \
      -H 'Accept: application/json' -H 'Content-Type: application/json' \
      -d '{"phone":"+963938764750","code":"<code from WhatsApp>","device_id":"ops-test"}'
    ```

    Check the delivery status of that send:

    ```bash
    dcp exec app php artisan tinker --execute='echo App\Models\Otp::latest("id")->value("id");'
    dcp exec app php artisan waffrli:otp-status <that id> --save
    dcp logs --tail=100 app | grep '\[otp\]'
    ```

5. Roll back: set `WAFFRLI_SMS_DRIVER` back to its previous value and run
   `dcp up -d --force-recreate --no-deps app queue scheduler reverb`. The new columns can stay.
