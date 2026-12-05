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
- **Photos of the stores themselves.** None of these OSM objects has an `image` or
  `wikimedia_commons` tag, and no licensed photo of a named Hama store was found. Photos from
  Google Maps or social media were not copied, because their rights are unknown. Licensed
  illustrative photos (not of these stores) are imported separately, see below.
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

Photos come from the stores themselves (with their permission) or carry a free licence. Every photo
says whether it shows **this very store** (`"depiction": "actual"`) or only the kind of thing
(`"depiction": "illustrative"`). The two are kept apart by folder and in the manifest, and an
illustrative photo is never set as a store's logo or a product's image.

| Kind | Depiction | Written to | Sets |
|---|---|---|---|
| `store_cover` | actual | `hama/stores/<store>/cover.webp` | the store's logo |
| `store_gallery` | actual | `hama/stores/<store>/gallery/<name>.webp` | nothing |
| `product` | actual | `hama/products/<store>/<product>.webp` | the product's image (the product must exist) |
| `store_category` | illustrative | `hama/illustrative/categories/<category>.webp` | the category's image |
| `illustrative_product` | illustrative | `hama/illustrative/products/<key>.webp` | nothing (a library) |
| `area` | illustrative | `hama/illustrative/areas/<area>.webp` | nothing |

Nothing already there is overwritten without `--replace`:
- a file already at its path is kept as it is: not downloaded, re-encoded or rewritten (an image
  replaced by hand in FileBrowser stays);
- a database column already set is kept; an empty one is filled from the kept file;
- paths are fixed per entry, so a re-import never adds a second copy or a second manifest entry;
  two entries for the same path in one file are refused.

`--replace` overwrites both the file and the database column.

Put the photos in a folder with a `sources.json`:

```json
{"images": [
  {"file": "front.jpg", "kind": "store_cover", "depiction": "actual", "store": "hama-orontes-w371239336",
   "source_url": "https://…", "author": "…", "permission": "Written permission from the owner, 2026-12-10",
   "collected_at": "2026-12-10"},
  {"file": "Fruit_market_in_Hama.jpg", "kind": "store_category", "depiction": "illustrative",
   "category": "hama-supermarkets", "author": "Bernard Gagnon", "license": "CC BY-SA 3.0",
   "license_url": "https://creativecommons.org/licenses/by-sa/3.0/",
   "source_url": "https://commons.wikimedia.org/wiki/File:Fruit_market_in_Hama.jpg",
   "download_url": "https://upload.wikimedia.org/wikipedia/commons/6/6c/Fruit_market_in_Hama.jpg",
   "download_width": 1280, "collected_at": "2026-12-05"}
]}
```

```bash
php artisan waffrli:catalog-media /path/to/folder --dry-run              # check only
php artisan waffrli:catalog-media /path/to/folder --download             # import
```

**What the command checks:**
- A photo with neither a licence nor a recorded permission is refused.
- A `source_url` is required unless a permission is recorded.
- `collected_at` is required.
- The kind and the depiction must match (table above).

**`--download`.** An entry whose file is not in the folder is fetched from its `download_url`:
- only two hosts are allowed, over https with no query, user or port: `upload.wikimedia.org`
  (Wikimedia Commons) and `live.staticflickr.com` (Flickr photo files, path checked as
  `/<server>/<id>_<secret>[_<size>].jpg`); any other host is refused;
- without `download_width`, the original is fetched and must match its `sha1` (from the Commons API,
  or computed from the Flickr file when the photo was reviewed). Every Flickr entry has a `sha1`;
- with `download_width` (330, 500, 960, 1280 or 1920), the rendering of that same original at that
  width is fetched. Its path is derived from `download_url`, never given freely. Commons renders
  these on demand, so they have no fixed SHA-1; the command checks that it is an image and records
  the SHA-1 of what it fetched. Use it where Commons limits downloads of originals;
- the temporary download is deleted after the import. Nothing is ever hot-linked: the page serves
  the WebP copy from the volume.

**What it writes:**
- Each photo is re-encoded to WebP, keeping its aspect ratio, with the longest side at most
  1600 px and quality 82.
- Each photo gets an entry in `hama/manifest.json`: path, kind, depiction, original file, source URL,
  author, licence or permission, download URL and widths, SHA-1/SHA-256, collection and import dates.
  This is the attribution record the CC BY and CC BY-SA licences require.

**Shown to users.** `GET /api/v1/customer/content/media-credits` (public, read-only, throttled like
the terms) lists every imported photo still on the disk with its title, author, licence and links,
and whether it is actual or illustrative. The customer website shows it at `/credits` ("Photo
credits" / «حقوق الصور», linked in the footer). Download URLs and checksums are not exposed.

**Existing files are kept.** A target file already on the disk is never overwritten and the
download is skipped (`kept N already on the disk`); only its database field is (re)applied if empty.
`--replace` overwrites the file and an image already set in the database. Two entries with the
same target path are refused before anything is written, so a re-import never adds copies.

**The photo set in this repository.** `database/seeders/Real/data/hama/media/sources.json` lists
45 licensed photos (metadata only; no image files in Git): 1 from Wikimedia Commons and 44 from
Flickr, found through Openverse (openverse.org) and each checked by eye. The 13 Commons photos that
Wikimedia refused to the server (HTTP 429) were replaced by Flickr photos with the same targets
(same file paths); each replaced entry records the old source in `replaces`. All are illustrative:
one picture for each of the 7 store categories and a library of 38 product pictures (shawarma,
tawook, kebab and grills, pizza, manakish, fatayer, kibbeh, falafel, fattoush, fries, juices,
coffee and tea, groceries, vegetables, spices, olives, sweets…). See
`docs/catalog/hama-phase2-report.md` for the list, and the server steps below to import them.

## Adding real products and prices

No public source lists the menus and prices of these stores (see `docs/catalog/hama-phase2-report.md`
for what was searched). They have to be collected: from the
printed menu or price board (photographed, with the date), from a price list the owner sends, or
from the store's own website. Each price records where it came from. Nothing is estimated or copied
from another store.

The import takes the same JSON or CSV, writes nothing until every row is valid, and never creates
or changes stores or branches.

```bash
php artisan waffrli:catalog-products /path/to/menu.csv --currency=SYP --denomination=new --dry-run
php artisan waffrli:catalog-products /path/to/menu.csv --currency=SYP --denomination=new
```

**Collection sheets.** `docs/catalog/collection/<category>.csv` has one sheet per store category,
with every store's slug, Arabic and English name, neighbourhood, address, phone and OpenStreetMap link,
and empty product columns. Whoever visits or calls a store fills in its lines; the filled sheet
imports as it is (lines without a product are skipped). Regenerate them with
`python3 -I scripts/catalog/collection_sheets.py`.

**CSV columns** (header row, UTF-8; template: `docs/catalog/products-template.csv`):

| Column | Required | Meaning |
|---|---|---|
| `store` | yes | Store slug from `catalog.json` or the admin panel, e.g. `hama-al-samodi-grills-kibbeh-n10076378123` |
| `name_ar`, `name_en` | yes | Product name as on the menu, and in English |
| `price` | yes | The menu price, in the pound given by `--denomination` |
| `description_ar`, `description_en` | no | |
| `category_slug`, `category_ar`, `category_en` | no | Menu section. A new slug needs its two names once in the file |
| `branches` | no | Branch ids separated by `\|`. Empty means all the store's branches |
| `available` | no | `1` or `0`, default `1` |
| `source_type` | no | `menu_photo`, `price_board`, `owner`, `website`, … |
| `source_url`, `source_reference` | one of them | Where the price was read, e.g. "Menu photographed at the counter, photo IMG_2041" |
| `collected_at` | yes | Date the price was read, `YYYY-MM-DD` |

The same data can be given as JSON; the format is described at the top of
`app/Console/Commands/Waffrli/CatalogProductsCommand.php`.

**Currency.**
- Customers pay in SYP; prices are stored in the accounting base currency.
- The import converts a menu price exactly like the admin panel converts a typed price
  (`OperationalMoney::toBase`):
  - it accepts the price only when the stored amount converts back to exactly the menu price;
  - it uses the exchange rate stored in the database (the one the admin panel shows) and prints it:
    `Exchange rate stored in the database: 1 USD = X SYP (new)`;
  - when `WAFFRLI_APPROVED_OPERATIONAL_RATE` is set and matches, nothing more is needed;
  - otherwise the file is refused until the operator confirms that rate with `--rate=X` (the number
    printed above). A `--rate` that is not the database's rate is refused. The command never
    takes a rate from anywhere else, and never uses a test value.
- `--denomination=new`: prices in new pounds (25.00). `--denomination=old`: prices still written in
  old pounds (2500). 1 new SYP = 100 old SYP.

**Existing data.**
- A product already in the store, matched by its English or Arabic name, is kept as it is: names,
  photo, categories and status may have been edited by an admin.
- A missing branch price is added.
- An existing price changes only with `--update-prices`. The previous price is kept in the log.
- A product deleted in the admin panel is not brought back.
- Branches stay closed to orders (`is_accepting_orders = false`). An admin opens them after
  checking the menu.

**Log.** Every run that writes is logged with the file's SHA-256, every source and every change, in
`storage/app/private/catalog/products-imports/` (on the same `backend-storage` volume, not public).

**Product photos.** Import them after the products, with `waffrli:catalog-media` and kind `product`.
The `product` key is the slug of the English name, e.g. `chicken-shawarma`.

## Storage on the VPS

The admin panel (Filament) and the API both read images from the Laravel `public` disk:
`storage/app/public`, served at `https://API_DOMAIN/storage/...`. In `compose.prod.yaml` that
folder is on the `backend-storage` volume:
- `app`, `queue`, `scheduler` and `reverb` mount it read-write.
- `backend-web` mounts it read-only and serves it through `public/storage`.

The volume survives image rebuilds and container re-creation.

The `waffrli-files` file manager (started outside `compose.prod.yaml`) mounts the same volume.
Checked on the VPS on 2026-12-05 with `docker inspect … --format '{{json .Mounts}}'`:

| Container | Mount point of `waffrli-prod_backend-storage` | Write |
|---|---|---|
| `waffrli-files` | `/srv` | yes |
| `waffrli-prod-app-1` | `/var/www/html/storage/app` | yes |
| `waffrli-prod-backend-web-1` | `/var/www/html/storage/app` | no (read-only) |

One file has three names. The file-manager path was checked on the VPS (same inode and same
folders as `storage/app/public/hama` in the `app` container):

| Where | Path of the Hama store cover |
|---|---|
| File manager (`waffrli-files`) | `/srv/hama/stores/<store-slug>/cover.webp` |
| Laravel `public` disk, Filament, `logo` column | `hama/stores/<store-slug>/cover.webp` |
| API and frontend | `https://API_DOMAIN/storage/hama/stores/<store-slug>/cover.webp` |

**Permissions.**
- `backend-web` runs nginx under its own user and reads the volume read-only. Files must be
  world-readable (0644) and folders world-traversable (0755).
- The `public` disk is configured with `visibility = public`, so files written by Laravel get
  exactly these modes. The test suite checks them.
- A file uploaded through the file manager belongs to that container's user. If it is not owned by
  `www-data` (uid 33), Laravel can read it but cannot replace or delete it, for example from
  Filament. The check and the fix are in "Server steps" below.

## Server steps (not run; need approval)

Run these only after PR #20 is merged into `main`. The release has **no migrations** and changes
only the backend (`app` image). All commands run on the VPS, in the checkout.

### 0. Shell

```bash
cd /srv/waffrli/app
alias dcp='docker compose -f compose.prod.yaml --env-file .env.production'
```

### 1. Backup

```bash
mkdir -p ~/backups
dcp exec -T mysql sh -c 'exec mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --routines --triggers "$MYSQL_DATABASE"' | gzip > ~/backups/waffrli-before-hama-$(date +%F-%H%M).sql.gz
docker run --rm -v waffrli-prod_backend-storage:/data:ro -v ~/backups:/backup alpine tar czf /backup/storage-before-hama-$(date +%F-%H%M).tar.gz -C /data .
ls -lh ~/backups | tail -3        # both files must be larger than a few KB
gunzip -t ~/backups/waffrli-before-hama-*.sql.gz && echo "dump OK"
```

### 2. Deploy

```bash
git fetch origin && git log --oneline HEAD..origin/main       # must list the Hama catalogue merge
PREV=$(git rev-parse HEAD) && echo "$PREV" >> ~/waffrli-deploys.log
git merge --ff-only origin/main
dcp build app
dcp run --rm app php artisan migrate:status --pending          # expected: no pending migrations
dcp up -d app queue scheduler reverb
dcp exec queue php artisan queue:restart
dcp ps                                                         # all services healthy
```

### 3. Before seeding

```bash
dcp exec app php artisan list waffrli | grep catalog-media
dcp exec app test -f database/seeders/Real/data/hama/catalog.json && echo "catalog data present"
dcp exec app php artisan tinker --execute='echo App\Models\Order::count(),PHP_EOL;'   # note this number
```

### 4. Run only this seeder

`--class` runs only `HamaRealCatalogSeeder`, never `DatabaseSeeder` or the demo seeders. It runs in
one transaction: on any error nothing is written.

```bash
dcp exec app php artisan db:seed --class="Database\\Seeders\\HamaRealCatalogSeeder" --force
```

Expected on a first run: `stores_created=411, branches_created=411, store_categories_created=7`.
`areas_created` is 33, or fewer when the Hama demo areas already exist (they are reused).

### 5. Verify

```bash
dcp exec app php artisan tinker --execute='$s=App\Models\Store::whereHas("categories", fn($q)=>$q->where("slug","like","hama-%"))->pluck("id"); echo json_encode(["categories"=>App\Models\StoreCategory::where("slug","like","hama-%")->count(),"stores"=>$s->count(),"branches"=>App\Models\Branch::whereIn("store_id",$s)->count(),"accepting_orders"=>App\Models\Branch::whereIn("store_id",$s)->where("is_accepting_orders",true)->count(),"products"=>App\Models\Product::whereIn("store_id",$s)->count(),"areas_hama"=>App\Models\DeliveryArea::whereHas("city", fn($q)=>$q->where("name->en","Hama"))->count(),"opening_hours"=>App\Models\BranchOpeningHour::whereIn("branch_id",App\Models\Branch::whereIn("store_id",$s)->pluck("id"))->count(),"orders_total"=>App\Models\Order::count()]),PHP_EOL;'
```

Expected:
- `categories` is 7;
- `stores` is 411, `branches` is 411;
- `accepting_orders` is 0, `products` is 0;
- `opening_hours` is 33;
- `orders_total` is unchanged from before the seeder.

Idempotence: run the seeder a second time. It must print `stores_created=0` and `areas_created=0`.

```bash
dcp exec app php artisan db:seed --class="Database\\Seeders\\HamaRealCatalogSeeder" --force
```

Storage (read-only checks):

```bash
dcp exec backend-web sh -c 'readlink /var/www/html/public/storage; ls -ld /var/www/html/storage/app/public'
dcp exec app find storage/app/public ! -user www-data -print | head       # files Laravel cannot replace
dcp exec app find storage/app/public -type f ! -perm -o=r -print | head   # files nginx cannot read
```

- `readlink` must print `../storage/app/public`.
- Both `find` commands should print nothing.
- A file uploaded through `waffrli-files` may show up in either list. If it does, fixing its owner
  or mode is a change on the server. It needs separate approval.

In the admin panel: Stores, filtered by one of the new categories (Grills, Pharmacies, …). The stores
are listed. They have no products. On their branches, "Accepting orders" is off.

### Rollback

The seeder only adds rows. To remove them, restore the database dump from step 1 (see
`docs/deployment/vps.md` §7). The restore also removes anything written after the backup. To roll
back the code, see §6 there.

### Photos (phase 2)

Not run; needs approval. It writes only files under `storage/app/public/hama/` on the existing
`waffrli-prod_backend-storage` volume (shown by FileBrowser under `/srv/hama/`) and sets the images of
the 7 Hama store categories (only those that have none: an image already set is kept without `--replace`). It creates no container, volume or database, and changes no
store, branch, product or price.

```bash
# 1. Backup of the volume (as in step 1)
docker run --rm -v waffrli-prod_backend-storage:/data:ro -v ~/backups:/backup alpine tar czf /backup/storage-before-hama-media-$(date +%F-%H%M).tar.gz -C /data .

# 2. Check, then import (downloads from upload.wikimedia.org and live.staticflickr.com only)
dcp exec app php artisan waffrli:catalog-media database/seeders/Real/data/hama/media --download --dry-run
dcp exec app php artisan waffrli:catalog-media database/seeders/Real/data/hama/media --download
```

Expected on a fresh volume: `Imported 45, kept 0 already on the disk, refused 0`. On production,
where the first import (2026-12-05) wrote 32 files, a second run without `--replace` prints
`Imported 13, kept 32 already on the disk, refused 0`: the 32 files are not downloaded again or
rewritten, and only the 13 replaced photos are added. If a download fails, run the same command again
later: files already imported are kept and only the missing ones are downloaded.

```bash
# 3. Verify
dcp exec app sh -c 'find storage/app/public/hama -name "*.webp" | sort; ls -l storage/app/public/hama/manifest.json'
dcp exec app php artisan tinker --execute='echo json_encode(App\Models\StoreCategory::where("slug","like","hama-%")->pluck("image","slug")),PHP_EOL;'
curl -sI https://<your-domain>/storage/hama/illustrative/categories/hama-sweets-bakeries.webp | head -3   # 200, image/webp
```

In FileBrowser: `/srv/hama/illustrative/categories/` (7 files) and `/srv/hama/illustrative/products/`
(38 files), with `/srv/hama/manifest.json`. Running the command a second time prints
`Imported 0, kept 45 already on the disk, refused 0` and changes no file.

Rollback: delete the 45 files and `manifest.json` under `hama/illustrative/`, and clear the 7
category images in the admin panel (or restore the volume backup).

## Refreshing the data

The snapshot is a fixed file, so builds are reproducible. To refresh it, re-query Nominatim with
the special phrases listed in `osm-snapshot.json` → `source.phrases`, bounded to the city
boundary, at no more than one request every 2 seconds. Then rebuild and regenerate the report:

```bash
python3 -I scripts/catalog/build_hama_catalog.py
python3 -I scripts/catalog/report_hama_catalog.py
```

On a database that already has these stores, the seeder adds only the new ones.
