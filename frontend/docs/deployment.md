# Customer website: deployment

**Nothing here has been deployed.** These are the configurations and steps
for when a deployment is approved. Running any of them against a shared or
live machine, or changing the Tailscale Funnel configuration, needs separate
approval.

> **Docker (recommended for the VPS):** the whole platform, website included,
> runs from `compose.prod.yaml` at the repository root. See
> [`../../docs/deployment/vps.md`](../../docs/deployment/vps.md). This page
> covers running the website on a plain host (nginx or Caddy + systemd, or
> Windows) and the topology both setups share.

## Topology: one HTTPS origin

The browser talks to **one origin** only. A reverse proxy on that origin
splits the traffic:

| Public path (same origin)     | Goes to                 | Notes                                                                      |
| ----------------------------- | ----------------------- | -------------------------------------------------------------------------- |
| `/`, `/assets/*`, other paths | static `dist/`          | SPA: unknown paths fall back to `index.html`                               |
| `/bff/*`                      | BFF `127.0.0.1:8787`    | session, CSRF, login/register/logout, `/bff/config`                        |
| `/api/v1/customer/*`          | BFF `127.0.0.1:8787`    | the BFF adds the bearer token server-side                                  |
| `/app/*` (WebSocket)          | Reverb `127.0.0.1:8085` | Pusher protocol; channel auth goes through the BFF                         |
| any other `/api/*`, `/apps/*` | **404**                 | admin/driver APIs, the dev OTP endpoint and Reverb's HTTP API stay private |
| `*.map`                       | **404**                 | source maps are not published                                              |

```
browser ──HTTPS──▶ reverse proxy (nginx or Caddy) ──▶ dist/ (static files)
                     │  /bff, /api/v1/customer ──▶ BFF 127.0.0.1:8787 ──▶ Laravel API
                     │  /app (wss)              ──▶ Reverb 127.0.0.1:8085
                     └  BFF sessions            ──▶ Redis 127.0.0.1:6379 (password)
```

Rules:

- The BFF, Reverb and Redis listen on **loopback only**. Never open 8787, 8085
  or 6379 in a firewall or a tunnel.
- The proxy **overwrites** `X-Forwarded-For` with the address it saw. The BFF
  believes it only from `BFF_TRUSTED_PROXIES` (`127.0.0.1,::1`).
- Production refuses to start without `BFF_REDIS_URL`, `BFF_ALLOWED_ORIGINS`
  (https only), `BFF_TRUSTED_PROXIES` and an https or loopback
  `BFF_API_ORIGIN`. `BFF_INSECURE_DEV_COOKIES` is rejected in production.
- The browser receives only public values: `GET /bff/config` returns the
  Reverb app key, host, port and scheme. No token, Reverb secret or Redis
  password ever reaches it.

### Files

| File                                     | Purpose                                                                |
| ---------------------------------------- | ---------------------------------------------------------------------- |
| `deploy/nginx/waffrli-web.conf`          | nginx site (TLS, headers, CSP, routes above, auth rate limit)          |
| `deploy/nginx/waffrli-proxy.conf`        | shared proxy settings → `/etc/nginx/snippets/`                         |
| `deploy/caddy/Caddyfile`                 | Caddy with automatic HTTPS (own domain, ports 80/443)                  |
| `deploy/caddy/Caddyfile.behind-tls`      | Caddy on loopback HTTP behind a TLS terminator (e.g. Tailscale Funnel) |
| `deploy/systemd/waffrli-web-bff.service` | Linux service for the BFF (hardened)                                   |
| `deploy/bff.env.example`                 | production BFF settings template                                       |
| `deploy/windows/build.ps1`               | Windows: build site + BFF into `C:\waffrli-web`                        |
| `deploy/windows/start-bff.ps1`           | Windows: load `bff.env` and start the BFF                              |

Placeholders to replace: `WEB_HOST` (the website host), `API_ORIGIN` (the
Laravel origin that serves product and store images, for the CSP `img-src`),
certificate paths and the `dist` path.

### Backend settings the website needs (Laravel; separate approval)

- `REVERB_ALLOWED_ORIGINS` must include the website **host name** (for example
  `web.example.com`). Otherwise Reverb refuses the browser's WebSocket.
- Product, store and avatar image URLs come from Laravel's `APP_URL`, so that
  origin goes into the CSP `img-src`.
- Nothing else changes in Laravel: the website uses the existing customer API.

## Linux (Ubuntu 22.04/24.04, nginx)

Run as an administrator on the web server. `web.example.com` and
`api.example.com` are examples.

1. Install Node 22, nginx, Redis and certbot:
   ```bash
   sudo apt-get install -y nginx redis-server certbot python3-certbot-nginx
   ```
2. Protect Redis: in `/etc/redis/redis.conf` keep `bind 127.0.0.1 ::1` and set
   `requirepass` to a long random value, then restart it:
   ```bash
   sudo systemctl restart redis-server
   ```
3. Build on a build machine, from `frontend/`:
   ```bash
   npm ci && npm run build && npm run build:bff
   ```
4. Copy `dist/`, `dist-bff/`, `package.json` and `package-lock.json` to
   `/srv/waffrli-web/`, delete the source maps, and install the BFF's runtime
   packages:
   ```bash
   sudo find /srv/waffrli-web/dist -name '*.map' -delete
   ```
   ```bash
   cd /srv/waffrli-web && sudo npm ci --omit=dev --ignore-scripts
   ```
5. Create the service user and the settings file:
   ```bash
   sudo useradd --system --no-create-home --shell /usr/sbin/nologin waffrli-web
   ```
   ```bash
   sudo install -d -m 0750 -o root -g waffrli-web /etc/waffrli-web
   ```
   ```bash
   sudo install -m 0640 -o root -g waffrli-web deploy/bff.env.example /etc/waffrli-web/bff.env
   ```
   Edit `/etc/waffrli-web/bff.env`: `BFF_API_ORIGIN`, `BFF_ALLOWED_ORIGINS`,
   `BFF_REDIS_URL` (with the Redis password) and `REVERB_PUBLIC_*`.
6. Install and start the BFF service:
   ```bash
   sudo cp deploy/systemd/waffrli-web-bff.service /etc/systemd/system/
   ```
   ```bash
   sudo systemctl daemon-reload && sudo systemctl enable --now waffrli-web-bff
   ```
   ```bash
   journalctl -u waffrli-web-bff -n 20
   ```
   The log must show `session store: redis` and `trusted proxies: 127.0.0.1, ::1`.
7. Install the nginx site, replacing the placeholders first:
   ```bash
   sudo cp deploy/nginx/waffrli-proxy.conf /etc/nginx/snippets/
   ```
   ```bash
   sudo cp deploy/nginx/waffrli-web.conf /etc/nginx/sites-available/waffrli-web
   ```
   ```bash
   sudo ln -s /etc/nginx/sites-available/waffrli-web /etc/nginx/sites-enabled/
   ```
   ```bash
   sudo certbot certonly --nginx -d web.example.com
   ```
   ```bash
   sudo nginx -t && sudo systemctl reload nginx
   ```
8. Check from outside (see [Smoke checks](#smoke-checks)).

Updates: rebuild, replace `dist/` and `dist-bff/`, then
`sudo systemctl restart waffrli-web-bff`. Sessions survive restarts because
they live in Redis.

## Windows (the current Laragon machine)

The Laravel API (`127.0.0.1:8000`) and Reverb (`127.0.0.1:8085`) already run
on this machine. The website adds three local processes: Redis, the BFF and
Caddy. All commands are PowerShell, run from the `frontend` folder unless
stated.

### 1. Install the tools

- **Node.js 22 LTS** from nodejs.org.
- **Caddy for Windows**: download `caddy.exe` from caddyserver.com, place it
  in `C:\caddy\`.
- **Redis-compatible store**: Memurai (Redis for Windows), or Redis inside WSL
  or Docker Desktop. Bind it to `127.0.0.1` only and set a password.
- Optional: **NSSM** (nssm.cc) to run the BFF and Caddy as Windows services.

### 2. Build into `C:\waffrli-web`

```powershell
powershell -ExecutionPolicy Bypass -File deploy\windows\build.ps1
```

The script runs `npm ci`, `npm run build`, `npm run build:bff`, copies
`dist`, `dist-bff`, `start-bff.ps1` and the runtime packages to
`C:\waffrli-web`, deletes the source maps, and creates
`C:\waffrli-web\bff.env` from the example on the first run.

### 3. Edit `C:\waffrli-web\bff.env`

For the temporary Tailscale setup (website on port 10000 of the existing
Funnel host):

```ini
NODE_ENV=production
BFF_PORT=8787
BFF_API_ORIGIN=http://127.0.0.1:8000
BFF_ALLOWED_ORIGINS=https://reem.tail182bf9.ts.net:10000
BFF_TRUSTED_PROXIES=127.0.0.1,::1
BFF_REDIS_URL=redis://:YOUR_REDIS_PASSWORD@127.0.0.1:6379/2
REVERB_PUBLIC_APP_KEY=<the public REVERB_APP_KEY from Laravel>
REVERB_PUBLIC_HOST=reem.tail182bf9.ts.net
REVERB_PUBLIC_PORT=10000
REVERB_PUBLIC_SCHEME=https
```

`BFF_API_ORIGIN` points at the **local** Laravel, so BFF traffic never leaves
the machine. Only the public Reverb app key is used here, never
`REVERB_APP_SECRET`.

### 4. Start the BFF

```powershell
powershell -ExecutionPolicy Bypass -File C:\waffrli-web\start-bff.ps1
```

The first lines must read `session store: redis` and
`trusted proxies: 127.0.0.1, ::1`. To run it as a service with NSSM:

```powershell
nssm install waffrli-web-bff powershell.exe "-ExecutionPolicy Bypass -File C:\waffrli-web\start-bff.ps1"
```

```powershell
nssm start waffrli-web-bff
```

### 5. Start Caddy (behind the Funnel)

Copy `deploy\caddy\Caddyfile.behind-tls` to `C:\caddy\Caddyfile` and replace:

- `WEB_WSS` with `wss://reem.tail182bf9.ts.net:10000`;
- `API_ORIGIN` with `https://reem.tail182bf9.ts.net`;
- the root path with `C:/waffrli-web/dist` (already the default).

```powershell
C:\caddy\caddy.exe validate --config C:\caddy\Caddyfile
```

```powershell
C:\caddy\caddy.exe run --config C:\caddy\Caddyfile
```

Caddy listens on `http://127.0.0.1:10001` only.

### 6. Point Funnel port 10000 at Caddy (needs your approval)

This **changes the live Funnel configuration**: port 10000 stops serving the
temporary preview. Run it only once you decide to. Check the current state
first:

```powershell
tailscale funnel status
```

```powershell
tailscale funnel --bg --https=10000 http://127.0.0.1:10001
```

Ports 443 (Laravel) and 8443 (Reverb) stay as they are. To undo, point port
10000 back at the preview, or turn it off:

```powershell
tailscale funnel --https=10000 off
```

**Limits of the Funnel setup (staging only):**

- The website (`:10000`) and Laravel (`:443`) share the host name, and browsers
  scope cookies by host, not port. Each side therefore receives the other's
  cookies. The BFF never forwards browser cookies to Laravel, and its own
  cookies are `__Host-` prefixed and HttpOnly, but production should use a
  **separate host name** for the website.
- Funnel adds the visitor address in `X-Forwarded-For`. Caddy trusts it only
  from loopback and passes it to the BFF. This was not verified on the real
  Funnel; check the BFF rate limits with two different networks.
- Funnel is temporary and is not production hosting.

## Smoke checks

Run after a deployment (replace the origin). None of them signs in or changes
data.

```bash
curl -sI https://web.example.com/ | grep -iE 'content-security|strict-transport|x-frame'
```

```bash
curl -s https://web.example.com/bff/config
```

```bash
for p in /orders /api/v1/customer/me /api/v1/dev/otp /api/v1/admin/x /apps/1/events /assets/x.js.map; do echo "$p $(curl -s -o /dev/null -w '%{http_code}' https://web.example.com$p)"; done
```

Expected: `/orders` 200 (SPA), `me` 401 (no session), the rest 404.

## What was verified, and how

Verified in the cloud development container with a **local, throwaway**
Laravel (SQLite demo data), local Reverb and local Redis. These checks say
nothing about the deployed server:

- `nginx -t` passes for `deploy/nginx/waffrli-web.conf` (nginx 1.24).
- The full chain runs: nginx (self-signed TLS) → BFF in `NODE_ENV=production`
  with Redis sessions (password) → Laravel, plus `/app` → Reverb.
- Routes: SPA paths 200; `/api/v1/customer/me` 401 without a session; the dev
  OTP path, other `/api` paths, `/apps/*` and `.map` files 404; security
  headers present.
- Realtime through the same origin: WebSocket upgrade 101, channel auth
  `POST /api/v1/customer/broadcasting/auth` 200 for `private-user.{id}` and
  `private-order.{id}`. A status change on the local backend reached the open
  order page in about 0.4 s, and the page re-read the order once over REST.

Not verified: the Caddy files (no Caddy binary was available in the
container), Windows services, the real Funnel, and anything against
`reem.tail182bf9.ts.net`.
