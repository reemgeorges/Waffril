# Road routing for the operations map (2026-12-16)

The admin operations map (`/admin/driver-map`) asks the **server** for routes
(`App\Services\Maps\RoutePlanner`). The browser never talks to the router, so
no routing credential reaches it.

| Setting (`.env.production`) | Default | Meaning |
|---|---|---|
| `WAFFRLI_ROUTING_DRIVER` | `none` | `none`: approximate straight lines (labelled, distance only, no ETA). `osrm`: road routes. |
| `WAFFRLI_ROUTING_OSRM_URL` | — | Base URL of an OSRM-compatible `/route/v1` service. |
| `WAFFRLI_ROUTING_PROFILE` | `driving` | OSRM profile in the URL. |
| `WAFFRLI_ROUTING_TIMEOUT` | `4` | Seconds per request. A timeout falls back to the approximate line. |
| `WAFFRLI_ROUTING_CACHE_SECONDS` | `900` | Cache lifetime of a successful route. |
| `WAFFRLI_ROUTING_ORIGIN_PRECISION` | `4` | Origin rounding for the cache (4 ≈ 11 m). |
| `WAFFRLI_ROUTING_MAX_FIX_AGE` | `30` | Driver navigation: a GPS fix older than this (seconds) is not used. |
| `WAFFRLI_ROUTING_MAX_ACCURACY` | `50` | Driver navigation: a GPS fix less accurate than this (metres) is not used. |
| `WAFFRLI_ROUTING_DRIVER_PER_MINUTE` | `20` | Driver navigation: route requests per driver per minute. |
| `WAFFRLI_ROUTING_DEVIATION_METERS` | `150` | The map re-plans only when the driver is this far from the drawn route. |

Distance and travel time come only from the router. Nothing is invented.

## Recommended provider: self-hosted OSRM (free, no key, no request limits)

The public demo server `router.project-osrm.org` is **not** for production. Run
OSRM on the VPS with the Syria extract from Geofabrik. Expect roughly 1–2 GB of
RAM while preparing the data, and well under 1 GB while serving. The container
joins the existing internal `backend` network, so it is not exposed to the
internet. It is a separate container: `compose.prod.yaml` and the auto-deploy
are untouched.

### 1. Prepare the data (once, then whenever you refresh the map data)

```bash
mkdir -p /srv/waffrli/osrm
```

```bash
cd /srv/waffrli/osrm && curl -fL -o syria-latest.osm.pbf https://download.geofabrik.de/asia/syria-latest.osm.pbf
```

```bash
docker run --rm -t -v /srv/waffrli/osrm:/data ghcr.io/project-osrm/osrm-backend:v5.27.1 osrm-extract -p /opt/car.lua /data/syria-latest.osm.pbf
```

```bash
docker run --rm -t -v /srv/waffrli/osrm:/data ghcr.io/project-osrm/osrm-backend:v5.27.1 osrm-partition /data/syria-latest.osrm
```

```bash
docker run --rm -t -v /srv/waffrli/osrm:/data ghcr.io/project-osrm/osrm-backend:v5.27.1 osrm-customize /data/syria-latest.osrm
```

### 2. Run the router on the internal backend network

Check the network name first. It should be `waffrli-prod_backend`:

```bash
docker network ls --format '{{.Name}}' | grep backend
```

```bash
docker run -d --name waffrli-osrm --restart unless-stopped --log-opt max-size=10m --log-opt max-file=3 --network waffrli-prod_backend -v /srv/waffrli/osrm:/data:ro ghcr.io/project-osrm/osrm-backend:v5.27.1 osrm-routed --verbosity WARNING --algorithm mld /data/syria-latest.osrm
```

### 3. Check it from the app container

```bash
cd /srv/waffrli/app && docker compose -f compose.prod.yaml --env-file .env.production exec -T app php -r 'echo substr(file_get_contents("http://waffrli-osrm:5000/route/v1/driving/36.2765,33.5138;36.3000,33.5200?overview=false"), 0, 120), PHP_EOL;'
```

The output must start with `{"code":"Ok"`.

### 4. Turn it on

Each command changes only its own line, or appends it if it is missing:

```bash
cd /srv/waffrli/app && (grep -q '^WAFFRLI_ROUTING_DRIVER=' .env.production && sed -i 's/^WAFFRLI_ROUTING_DRIVER=.*/WAFFRLI_ROUTING_DRIVER=osrm/' .env.production || printf '\nWAFFRLI_ROUTING_DRIVER=osrm\n' >> .env.production)
```

```bash
cd /srv/waffrli/app && (grep -q '^WAFFRLI_ROUTING_OSRM_URL=' .env.production && sed -i 's#^WAFFRLI_ROUTING_OSRM_URL=.*#WAFFRLI_ROUTING_OSRM_URL=http://waffrli-osrm:5000#' .env.production || printf 'WAFFRLI_ROUTING_OSRM_URL=http://waffrli-osrm:5000\n' >> .env.production)
```

Then recreate the PHP container, without a build or a pull, and check the result:

```bash
cd /srv/waffrli/app && docker compose -f compose.prod.yaml --env-file .env.production up -d --no-deps --no-build --pull never --force-recreate app
```

```bash
cd /srv/waffrli/app && docker compose -f compose.prod.yaml --env-file .env.production exec -T app php artisan config:show waffrli.routing
```

On the map, the route panel shows "Road route" with a distance and an ETA. If
the router is down, it shows "Approximate straight line".

### 5. Keep coordinates out of the router's log

At its default log level `osrm-routed` writes every request, and the request
contains the coordinates. `--verbosity WARNING` in step 2 stops that, and the
two `--log-opt` settings cap the log at 30 MB. A container created without them
(production, checked on 2026-12-24) must be recreated. Removing it also removes
its old log; the map data in `/srv/waffrli/osrm` stays.

Do it while no driver is on a trip: for a few seconds distances fall back to
the straight line.

```bash
docker rm -f waffrli-osrm
```

Then run the `docker run` command of step 2 and the check of step 3.

## Alternative: a hosted OSRM-compatible API

Any service that answers `GET {url}/route/v1/driving/{lng},{lat};{lng},{lat}`
in OSRM format works. Put its base URL, including any key it needs, in
`WAFFRLI_ROUTING_OSRM_URL`. It stays on the server and is never sent to
browsers. Check that provider's pricing and limits: the map asks for at most
one route per selected order, and again only on real movement, deviation from
the route, or a status change.
