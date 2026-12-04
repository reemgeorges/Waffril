# WAFFRLI

Delivery platform monorepo.

| Folder                  | What it is                                                                                          | Start here                                               |
| ----------------------- | --------------------------------------------------------------------------------------------------- | -------------------------------------------------------- |
| [`backend/`](backend)   | Laravel 12 (PHP 8.3): customer and driver APIs, Filament admin, Reverb WebSockets, queue, scheduler | [`backend/README.md`](backend/README.md)                 |
| [`frontend/`](frontend) | React customer website with a same-origin Node BFF (HttpOnly session cookie + CSRF)                 | [`frontend/README.md`](frontend/README.md)               |
| [`docker/`](docker)     | Dockerfiles and server configuration                                                                | [`docs/repository-layout.md`](docs/repository-layout.md) |

The Flutter customer and driver apps live in their own repositories. They use the same HTTP API.

## Local development

```bash
cd backend && ./scripts/setup.sh --demo      # Laravel dev stack in Docker (Windows: scripts\setup.ps1)
```

```bash
cd frontend && npm ci && npm run dev:bff     # BFF against your local API (second terminal: npm run dev)
```

`docker compose ...` works from the repository root as well as from `backend/` (the root
`compose.yaml` includes `backend/compose.yaml`).

## Production

The whole platform runs from `compose.prod.yaml` on one VPS (Caddy HTTPS proxy, website, BFF,
Laravel PHP-FPM + nginx, queue, scheduler, Reverb, MySQL, Redis). Runbook:
[`docs/deployment/vps.md`](docs/deployment/vps.md). Settings template:
[`.env.production.example`](.env.production.example).

## CI

- `.github/workflows/ci.yml`: backend PHPUnit on SQLite and MySQL 8.4, API inventory and OpenAPI drift.
- `.github/workflows/frontend.yml`: frontend typecheck, lint, unit/BFF tests, build, Playwright + axe.
- `.github/workflows/docker.yml`: production compose validation and image builds (no push, no deploy).

## Moving an existing checkout

Laravel moved from the root into `backend/`. See
[`docs/repository-layout.md`](docs/repository-layout.md) for what to move by hand (`.env`,
`vendor/`, uploads) and for the live-server steps. **Do not pull this change on a live server
without following that page.**
