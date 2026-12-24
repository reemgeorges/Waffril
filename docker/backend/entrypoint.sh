#!/bin/sh
# WAFFRLI backend container entrypoint (production).
# Builds Laravel's caches from the runtime environment, then runs the command.
# It never migrates, seeds or deletes anything: migrations are an explicit
# operator step (docs/deployment/vps.md).
set -eu
cd /var/www/html

: "${FPM_MAX_CHILDREN:=16}"
export FPM_MAX_CHILDREN

# Every connected app is one open file in Reverb. Docker may start containers with a soft
# limit of 1,024: raise it as far as the hard limit allows. Never lowers it.
soft=$(ulimit -Sn); hard=$(ulimit -Hn); want=65536
if [ "$soft" != "unlimited" ] && [ "$soft" -lt "$want" ]; then
  if [ "$hard" != "unlimited" ] && [ "$hard" -lt "$want" ]; then want=$hard; fi
  ulimit -Sn "$want" || true
fi

if [ -z "${APP_KEY:-}" ]; then
  echo "[waffrli] APP_KEY is not set; refusing to start (see .env.production.example)" >&2
  exit 1
fi

mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions \
  storage/framework/views storage/logs

if [ "${WAFFRLI_SKIP_CACHE:-false}" != "true" ]; then
  php artisan config:cache --no-ansi -q
  php artisan route:cache --no-ansi -q
  php artisan view:cache --no-ansi -q
  php artisan event:cache --no-ansi -q
fi

exec "$@"
