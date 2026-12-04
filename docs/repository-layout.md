# Repository layout and the `backend/` + `frontend/` move

This document records why and how the repository moved from "Laravel at the root, website in
`customer-web/`" to a two-application layout. It also explains what an existing checkout,
including a live Windows/Laragon server, must do after it pulls the change.

## Layout

```
backend/              Laravel 12 API, Filament admin, Reverb, queue, scheduler
  app/ bootstrap/ config/ database/ lang/ public/ resources/ routes/ storage/ tests/
  artisan composer.json composer.lock phpunit.xml package.json vite.config.js
  docs/ api-tests/ e2e/ scripts/        Laravel-coupled tooling (see "Why these moved too")
  compose.yaml                          dev stack definition (included by ../compose.yaml)
  .env.example .env.docker.example .gitignore
frontend/             React customer website + Node BFF
  src/ bff/ public/ resources/ tests/e2e/ deploy/ docs/ scripts/ package.json
docker/
  php/ nginx/ mysql/ certs/             dev images and configuration (unchanged content)
  backend/ frontend/ bff/ proxy/        production images (production Docker PR)
compose.yaml          dev entry point: `include: backend/compose.yaml`, project name `waffrli`
compose.prod.yaml     production stack for the VPS (production Docker PR)
.env.production.example                (production Docker PR)
.github/workflows/    ci.yml (backend), frontend.yml (+ docker.yml in the production Docker PR)
docs/                 repository-level docs: this file (+ deployment/ in the production Docker PR)
```

## Audit before the move

Every path-sensitive consumer was checked before moving anything.

| Consumer                                                                        | Finding                                                                                                                                              | Action                                                                                                                  |
| ------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------- |
| Laravel itself (`base_path()`, `artisan`, `bootstrap/app.php`, `phpunit.xml`)   | All paths are relative to the Laravel root.                                                                                                          | Moved as one unit, so nothing changes.                                                                                  |
| `tests/load/tools/*.php`, `tests/Support/Concurrency/*.php`                     | Use `__DIR__.'/../../../vendor'`.                                                                                                                    | Still valid: `vendor/` sits in `backend/` beside `tests/`.                                                              |
| `scripts/setup.sh`, `scripts/setup.ps1`, `scripts/db/*`, `scripts/portal/*`     | `cd "$(dirname "$0")/.."`, then `.env`, `docker compose`, `docs/...`.                                                                                | Moved into `backend/`, so they still resolve to the Laravel root.                                                       |
| `docs/` (OpenAPI, inventory, ERD, schema dump), `api-tests/` (Bruno/Hoppscotch) | Written by `waffrli:openapi`, `waffrli:api-inventory`, `scripts/db/*` and the Hoppscotch generator, all relative to the Laravel root. CI diffs them. | Moved into `backend/`.                                                                                                  |
| `e2e/` (Laravel browser E2E runner)                                             | Reads `../vendor`, `.env` and `public/`.                                                                                                             | Moved into `backend/`.                                                                                                  |
| Dev `compose.yaml`                                                              | Mounts `./` as `/var/www/html`, `./docker/...` configs, build context `.`.                                                                           | Moved into `backend/`; `docker/` paths now `../docker/...`; build context `../docker`. Root `compose.yaml` includes it. |
| `docker/php/Dockerfile`                                                         | `COPY docker/certs/`, `COPY docker/php/...` from a root context.                                                                                     | Context is now `docker/`: `COPY certs/`, `COPY php/...`.                                                                |
| `.gitignore`                                                                    | Root-anchored Laravel patterns (`/vendor`, `/public/build`, ...).                                                                                    | Moved to `backend/.gitignore` (anchors are now relative to `backend/`); a small root safety net added.                  |
| `.dockerignore`                                                                 | Patterns for a root-context Laravel build.                                                                                                           | Rewritten for production builds that use the repository root as context.                                                |
| `.github/workflows/ci.yml`                                                      | Runs everything at the root.                                                                                                                         | `defaults.run.working-directory: backend`; npm cache keyed on `backend/package-lock.json`.                              |
| `.github/workflows/customer-web.yml`                                            | Path filter and working directory `customer-web`.                                                                                                    | Renamed `frontend.yml`, paths and working directory `frontend`.                                                         |
| Frontend (`playwright.config.ts`, `tsconfig.e2e.json`, ESLint, e2e fixtures)    | `e2e/` at the top of the app.                                                                                                                        | Moved to `tests/e2e/`; configs and the fixture path updated.                                                            |
| Filament / Vite assets                                                          | `vite.config.js` and `public/build` relative to the Laravel root.                                                                                    | Moved together; unchanged.                                                                                              |
| Flutter apps                                                                    | Not in this repository; they talk to the HTTP API only.                                                                                              | Not affected. No URL, route or response changed.                                                                        |
| `CLAUDE.md`, `.claude/agents/laravel-architect.md`                              | Laravel paths written relative to the root.                                                                                                          | A note says they are relative to `backend/`.                                                                            |

### Why these moved too

`docs/`, `api-tests/`, `e2e/` and `scripts/` are generated by, or read by, Laravel code and CI
relative to the Laravel root. Leaving them at the repository root would have meant changing
Laravel commands (`base_path('docs/...')`) or adding symlinks. Moving them with the app keeps
every artisan command and CI drift check byte-for-byte unchanged.

### Decision

The move is safe because the whole Laravel root moved as a single unit with `git mv`. All 1,865
entries are pure renames, so `git log --follow` and `git blame` keep their history. No PHP code
changed. The dev Docker stack keeps its project name, container names, network and named volumes,
so an existing local database volume (`waffrli_mysql-data`) is reused. The `docker compose config`
output differs from `main` only in the build context and the three `docker/` source paths.

## What an existing checkout must do after pulling

Git moves tracked files only. Untracked, ignored files stay where they were and must be moved by
hand: `.env`, `vendor/`, `node_modules/`, `public/build/`, `public/storage` (symlink),
`storage/app/*` (uploaded media), `storage/logs/*`, `storage/*.key`, `backups/`.

### Docker developers (Linux/WSL/macOS)

```bash
docker compose down                       # containers only; named volumes stay
git pull
mv .env backend/.env                      # keep your existing secrets
[ -d storage/app ] && cp -a storage/app/. backend/storage/app/   # only if you have local uploads
rm -rf vendor node_modules public         # stale, untracked leftovers at the root
docker compose up -d --build              # from the root or from backend/
docker compose exec app composer install
docker compose exec app php artisan storage:link
```

### The live Windows/Laragon server (read before pulling)

**Do not `git pull` this change on the live server without a maintenance window.** After the
pull, the web root `...\Waffril\public` no longer exists. The site would return errors until the
document root is changed. Steps, in order:

1. Take a backup: database dump plus a copy of `.env` and `storage\app`.
2. Stop the queue worker, scheduler and Reverb processes (Laragon terminals or services).
3. `git pull`.
4. Move the untracked files into `backend\`:
    ```powershell
    Move-Item .env backend\.env
    Move-Item vendor backend\vendor
    Move-Item node_modules backend\node_modules -ErrorAction SilentlyContinue
    robocopy storage\app backend\storage\app /E /MOVE
    robocopy storage\logs backend\storage\logs /E /MOVE
    Remove-Item public -Recurse -Force    # only build output and the storage link remain here
    ```
5. In `backend\`: `composer install --no-dev --optimize-autoloader`, `npm ci && npm run build && npm run build:admin-theme`,
   `php artisan storage:link`, `php artisan optimize:clear`, `php artisan config:cache`.
6. Point the Laragon / Apache / nginx virtual host's document root to `...\Waffril\backend\public`
   and reload the web server. Update any scheduled task or NSSM service paths that call
   `...\Waffril\artisan` so they call `...\Waffril\backend\artisan`.
7. Start the worker, scheduler and Reverb again and check `/api/v1/...` and `/admin`.

The Tailscale Funnel configuration is not touched by this change: it proxies to a local port, and
the port does not change.

## Branch and PR merge order

This change is in its own PR, separate from feature work. Open PRs that touch moved paths
(for example Laravel PRs) merge cleanly with Git's rename detection in most cases. If a rebase
reports conflicts, apply the change under `backend/` at the same relative path.
