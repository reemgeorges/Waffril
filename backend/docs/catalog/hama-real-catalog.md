# Hama real catalogue

The real catalogue for the city of Hama, built only from verifiable sources. It is separate from
the demo data (`DemoHamaSeeder`) and never runs as a side effect of another seeder.

- Data report (areas, every store, counts): [hama-real-catalog-report.md](hama-real-catalog-report.md)
- Seeder: `database/seeders/HamaRealCatalogSeeder.php`
- Data: `database/seeders/Real/data/hama/catalog.json`, built from `osm-snapshot.json`
- Photo import: `php artisan waffrli:catalog-media`

## Sources

| Data | Source | Licence |
|---|---|---|
| City boundary | OpenStreetMap relation 18354844 (`place=city`, Hama) | ODbL 1.0, © OpenStreetMap contributors |
| Area names and centres | OpenStreetMap `place=neighbourhood` nodes, a neighbourhood way, named residential areas and villages inside the city boundary | ODbL 1.0 |
| Stores (names, positions, addresses, phones, hours) | OpenStreetMap objects tagged `amenity=restaurant / fast_food / cafe / ice_cream / pharmacy`, `shop=bakery / supermarket / greengrocer / butcher`, inside the city boundary | ODbL 1.0 |
| English addresses | Nominatim lookup with `accept-language=en` (OSM `name:en` tags) | ODbL 1.0 |

Data was retrieved on 2026-12-05 through the Nominatim API, at one request every 2.5 seconds,
following its usage policy. OpenStreetMap must be credited wherever this data is shown in public,
for example "© OpenStreetMap contributors" in the app's about page.

## What is real, what is missing

**Real, from OSM:**
- names in Arabic;
- positions;
- street and neighbourhood;
- category (from the OSM tag, refined by words in the name such as مشاوي, بيتزا, حلويات);
- phone for 6 stores;
- opening hours for 5 stores.

**Transliterated:** the English name of 375 stores has no `name:en` in OSM. It is transliterated
and marked `"name_en_source": "transliteration"` in `catalog.json`. Review these names in the admin
panel.

**Missing, not invented:**
- **Products and prices.** No store publishes a menu with prices in a source that can be checked.
  Stores are imported visible, with `is_accepting_orders = false`, so customers see them but
  cannot order. An admin adds the real menu and then turns on accepting orders.
- **Photos.** None of these OSM objects has an `image` or `wikimedia_commons` tag. Wikimedia
  Commons could not be searched from the build server, which received HTTP 429 (rate limit) on
  the first request. Photos from Google Maps or social media were not copied, because their
  rights are unknown.
- **Opening hours.** Every store without hours in OSM shows as closed (`is_open_now = false`)
  until an admin sets its hours.
- **Delivery fees.** No published source. The seeder adds no fee rule. If the Hama demo seeder
  ran before, its fee rules are left as they are.

## Delivery areas

- **City of Hama:** reused if it already exists, matched by its Arabic or English name.
- **Whole-city area:** the verified OSM boundary. It has the lowest priority, so no address
  inside the city is rejected.
- **32 named areas:**
  - built as nearest-centre cells around the OSM neighbourhood points and clipped to the city
    boundary;
  - every point of the city lies in exactly one area (no gaps, no overlaps), which the test
    suite checks on a grid;
  - they are approximate (`boundary_quality = approximate`, with the OSM source in
    `boundary_source`), because OSM has no official neighbourhood polygons for Hama;
  - an admin can redraw any area. The seeder never redraws an existing area.
- **No duplicates with the demo data:** the area names are the same as the Hama demo seeder's.
  When the demo ran first, its areas are reused.

## Seeder behaviour

```bash
php artisan db:seed --class="Database\\Seeders\\HamaRealCatalogSeeder"
```

- **Idempotent.** Areas are matched by name, store categories by slug (`hama-…`), stores by slug
  (`hama-<name>-<osm id>`). An existing row is never modified or deleted. A re-run adds nothing.
- **Adds:** the city if missing, the areas, 7 store categories, and per store: the store, one
  branch at its OSM position, the address and phone, and the opening hours when OSM has them.
- **Never creates:** products, prices, fees, orders, payments, customers, drivers or admin
  accounts. It does not change any existing account.
- **Photos:** only those imported with `waffrli:catalog-media` and listed in
  `hama/manifest.json`. A store photo is set only where the store has none.

## Adding real photos

Photos come from the stores themselves (with their permission) or carry a free licence. Put them
in a folder with a `sources.json`:

```json
{"images": [
  {"file": "front.jpg", "kind": "store_cover", "store": "hama-orontes-w371239336",
   "source_url": "https://…", "author": "…", "permission": "Written permission from the owner, 2026-12-10",
   "collected_at": "2026-12-10"},
  {"file": "grills.jpg", "kind": "store_category", "category": "hama-grills",
   "source_url": "https://commons.wikimedia.org/wiki/File:…", "author": "…", "license": "CC BY-SA 4.0",
   "collected_at": "2026-12-10"}
]}
```

```bash
php artisan waffrli:catalog-media /path/to/folder --dry-run   # check only
php artisan waffrli:catalog-media /path/to/folder
```

**Supported kinds:**
- `store_cover`: becomes the store logo;
- `store_gallery`;
- `product`: the product must already exist; it becomes the product image;
- `store_category`: becomes the category image;
- `area`.

**What the command checks:**
- A photo with neither a licence nor a recorded permission is refused.
- A `source_url` is required unless a permission is recorded.
- `collected_at` is required.

**What it writes:**
- Each photo is re-encoded to WebP, keeping its aspect ratio, with the longest side at most
  1600 px and quality 82.
- File paths:

  ```
  storage/app/public/hama/
    stores/<store-slug>/cover.webp
    stores/<store-slug>/gallery/<name>.webp
    products/<store-slug>/<product-slug>.webp
    categories/<category-slug>.webp
    areas/<area>.webp
    manifest.json
  ```

- Each photo gets an entry in `manifest.json`: its path, original file, source URL, author,
  licence or permission, collection and import dates, size and SHA-256.

## Storage on the VPS

The admin panel (Filament) and the API both read images from the Laravel `public` disk:
`storage/app/public`, served at `https://API_DOMAIN/storage/...`. In `compose.prod.yaml` that
folder is on the `backend-storage` volume:
- `app`, `queue`, `scheduler` and `reverb` mount it read-write.
- `backend-web` mounts it read-only and serves it through `public/storage`.

The volume survives image rebuilds and container re-creation.

The `waffrli-files` container is a file manager started outside `compose.prod.yaml`. To edit these
images with it, it must mount the same volume, `waffrli-prod_backend-storage`. Check with:

```bash
docker inspect waffrli-files --format '{{json .Mounts}}'
docker volume inspect waffrli-prod_backend-storage --format '{{.Mountpoint}}'
```

Files written through the file manager must stay readable by the app user, `www-data` (uid 33).

## Server steps (not run; need approval)

1. Take a database and storage backup (see `docs/deployment/vps.md` §7).
2. Deploy the release that contains this seeder.
3. Run `dcp exec app php artisan db:seed --class="Database\\Seeders\\HamaRealCatalogSeeder" --force`.
4. When real photos with rights are available, copy them into the `app` container and run
   `dcp exec app php artisan waffrli:catalog-media /tmp/hama-photos`.

## Refreshing the data

The snapshot is a fixed file, so builds are reproducible. To refresh it, re-query Nominatim with
the special phrases listed in `osm-snapshot.json` → `source.phrases`, bounded to the city
boundary, at no more than one request every 2 seconds. Then rebuild and regenerate the report:

```bash
python3 -I scripts/catalog/build_hama_catalog.py
python3 -I scripts/catalog/report_hama_catalog.py
```

On a database that already has these stores, the seeder adds only the new ones.
