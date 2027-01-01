#!/usr/bin/env bash
# WAFFRLI — READ-ONLY check of the deployed release, for the server owner.
#
#   bash verify-release.sh                # in /srv/waffrli/app or anywhere on the server
#   APP_DIR=/other/path bash verify-release.sh
#
# It only reads: git log, container states, the route list, migration states and
# health addresses. It changes nothing, sends nothing, creates no order, and
# prints no environment value, credential, customer data or log line.
set -uo pipefail

APP_DIR="${APP_DIR:-/srv/waffrli/app}"
cd "$APP_DIR" 2>/dev/null || { echo "FAIL  folder $APP_DIR not found"; exit 1; }
for file in compose.prod.yaml .env.production; do
  [ -r "$file" ] || { echo "FAIL  $APP_DIR/$file is missing or not readable by $(id -un)"; exit 1; }
done

failed=0; unknown=0
ok()   { echo "OK    $1"; }
bad()  { echo "FAIL  $1"; failed=$((failed + 1)); }
skip() { echo "????  $1"; unknown=$((unknown + 1)); }
dc()   { timeout 60 docker compose -f compose.prod.yaml --env-file .env.production "$@" </dev/null 2>/dev/null; }
art()  { dc exec -T app php artisan "$@" --no-ansi; }

echo "== Code on the server (checkout)"
git log -1 --format='      %H%n      %cd  %s' --date=iso 2>/dev/null || skip "git log is not readable by $(id -un)"
if grep -q "orders/{order}/packed" backend/routes/api/v1/store.php 2>/dev/null; then ok "checkout contains the packing endpoint"; else bad "checkout does not contain the packing endpoint yet"; fi
systemctl is-active --quiet waffrli-auto-deploy-watch.timer 2>/dev/null && echo "      automatic deployment timer: active" || echo "      automatic deployment timer: not active, or not visible"

echo "== Containers"
for service in proxy frontend bff backend-web app queue scheduler reverb mysql redis; do
  id=$(dc ps -q "$service" | head -1)
  if [ -z "$id" ]; then bad "$service is not running"; continue; fi
  state=$(docker inspect -f '{{.State.Status}}/{{if .State.Health}}{{.State.Health.Status}}{{else}}no healthcheck{{end}}' "$id" 2>/dev/null)
  started=$(docker inspect -f '{{.State.StartedAt}}' "$id" 2>/dev/null | cut -c1-19)
  case "$state" in running/healthy|"running/no healthcheck") ok "$service $state, since $started UTC" ;; *) bad "$service ${state:-unknown}" ;; esac
done
# The queue sends the live events, so it must run the same image as the API.
image() { docker inspect -f '{{.Image}}' "$(dc ps -q "$1" | head -1)" 2>/dev/null; }
api_image=$(image app)
for service in queue scheduler reverb; do
  if [ -z "$api_image" ]; then skip "$service image could not be compared"
  elif [ "$(image "$service")" = "$api_image" ]; then ok "$service runs the same image as app"
  else bad "$service runs another image than app: recreate it"; fi
done

echo "== Migrations"
if migrations=$(art migrate:status) && [ -n "$migrations" ]; then
  for name in 2027_01_03_100000_add_search_text_to_catalog 2027_01_04_100000_add_order_packing \
    2027_01_05_100000_create_order_numbers_table 2027_01_05_110000_add_store_image_and_optional_sort_order 2027_01_05_120000_create_product_addons_table; do
    if echo "$migrations" | grep "$name" | grep -q "Ran"; then ok "$name"; else bad "$name has not run"; fi
  done
  pending=$(echo "$migrations" | grep -c "Pending")
  if [ "$pending" -eq 0 ]; then ok "no pending migration"; else bad "$pending pending migration(s)"; fi
else skip "migration states could not be read"; fi

echo "== Routes the running application answers"
if routes=$(art route:list --path=api/v1 --json) && [ -n "$routes" ]; then
  routes=$(echo "$routes" | tr -d '\\')
  for uri in \
    'api/v1/store/orders/{order}/packed' 'api/v1/store/orders/{order}/ready' 'api/v1/store/orders/{order}' 'api/v1/store/me' \
    'api/v1/customer/search' 'api/v1/customer/branches' 'api/v1/customer/orders/{order}' \
    'api/v1/driver/orders/active' 'api/v1/driver/offers/current' 'api/v1/driver/trip' 'api/v1/driver/me'; do
    if echo "$routes" | grep -qF "\"uri\":\"$uri\""; then ok "$uri"; else bad "$uri is missing"; fi
  done
else skip "the route list could not be read"; fi

echo "== Capabilities in the running container"
has() { if dc exec -T app grep -q "$2" "$3"; then ok "$1"; else bad "$1: not in the running container"; fi; }
has "driver: delivery fee, pictures"      "delivery_fee" app/Http/Resources/Model/Driver/DriverOrderResource.php
has "driver: translated vehicle type"     "type_label"   app/Http/Resources/Model/Driver/DriverProfileResource.php
has "customer: independent search totals" "totals"       app/Http/Controllers/Customer/CustomerCatalogController.php
has "store: logo in the account"          "logo_url"     app/Http/Resources/Model/StoreApp/StoreAccountResource.php
has "store: live packing event"           "store.order_packed" app/Events/Realtime/StoreOrderPacked.php
# The image carries no documents, so the contract version is the checkout's.
version=$(grep -m1 '^  version:' backend/docs/waffrli/openapi/mobile-api.yaml 2>/dev/null | cut -d: -f2- | tr -d ' ')
if [ -n "$version" ]; then echo "      API contract in the checkout: $version"; else skip "API contract version not found in the checkout"; fi

echo "== Health inside the private network"
if dc exec -T backend-web wget -q -T 10 -O /dev/null http://127.0.0.1:8080/up; then ok "Laravel answers /up"; else bad "Laravel does not answer /up"; fi
if dc exec -T reverb php -r 'exit(@fsockopen("127.0.0.1", 8080, $e, $m, 5) ? 0 : 1);'; then ok "Reverb accepts connections"; else bad "Reverb does not accept connections"; fi
if dc exec -T queue pgrep -f 'queue:work' >/dev/null; then ok "queue worker process is running"; else bad "queue worker process is not running"; fi

echo
echo "Not checked, because it would need an account or change data: a real packing change between two"
echo "devices, live events in the apps, pushes, and the data shown for one order."
echo "Result: $failed failed, $unknown not verifiable"
[ "$failed" -eq 0 ]
