# Hama catalogue, phase 2: what was collected

Collected 2026-12-05. Nothing here was invented: every image is a licensed photo (Wikimedia Commons,
or Flickr found through Openverse) with its author and licence recorded, and no product or price was
added without a source.

## Counts

| | Collected | Notes |
|---|---:|---|
| Photos of the actual stores (logos, storefronts, galleries) | **0** | None of the 411 stores has a photo with known rights (below) |
| Photos of a store's own products | **0** | There are no products yet |
| Illustrative store-category photos | **7** of 7 | One for every category |
| Illustrative product photos (library, attached to nothing) | **38** | Sweets ×8, shawarma ×2, tawook ×2, kebab/grills ×3, pizza ×2, manakish ×2, fatayer, kibbeh ×2, falafel ×2, hummus, fattoush, fries, juices ×2, coffee ×2, tea, groceries and produce ×4, spices, olives |
| **Licensed photos in total** | **45** | 1 Wikimedia Commons + 44 Flickr; `database/seeders/Real/data/hama/media/sources.json` |
| Products | **0** | No reliable published menu for any of these stores |
| Prices | **0** | Same |

Licences: CC BY 2.0 (27), CC BY-SA 2.0 (17), CC BY-SA 4.0 (1). Attribution (title,
author, licence, source page) is stored with each file in `hama/manifest.json` on import and shown to
users on the "Photo credits" page (`/credits`, API `GET /api/v1/customer/content/media-credits`).

## The 45 photos

All are `"depiction": "illustrative"`: they show the kind of food or shop, not a store in the
catalogue. Most of the Flickr photos were not taken in Syria; they were chosen because they show the
dish or the kind of shop clearly. "Looked at" means the image itself was viewed here before it was
listed. Every Flickr file has a fixed SHA-1, checked again on download.

**Replaced after the production import (2026-12-05).** The production import downloaded 32 photos;
Wikimedia refused the other 13 (all Commons files except حلاوة الجبن الحموية) with HTTP 429. Those 13
were replaced by licensed Flickr photos with the same targets, so the file paths do not change; each
entry keeps the old Commons page in `replaces`. The three `halawet-el-jibn-plated` and
`halawet-el-jibn-preparation-hama-*` targets keep their names, but no licensed Flickr photo of halawet
el jibn was found: they now show knafeh and a sweets seller in an Arab market (see their titles), not
halawet el jibn and not Hama. Rename or drop them if that matters before they are used.

| Kind | Target | Photo | Author | Licence | Source | Looked at |
|---|---|---|---|---|---|---|
| `store_category` | `hama-sweets-bakeries` | [Baklava, Istanbul](https://www.flickr.com/photos/21013862@N08/2251578144) | twiga_swala | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `store_category` | `hama-supermarkets` | [Junk food, grocery store, Houston, TX, USA](https://www.flickr.com/photos/37996580417@N01/8495570358) | gruntzooki | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `store_category` | `hama-restaurants` | [Lebanese Restaurant](https://www.flickr.com/photos/11121785@N00/3751000527) | Tracy Hunter | CC BY 2.0 | Flickr via Openverse | yes |
| `store_category` | `hama-pizza-fast-food` | [Pizza!](https://www.flickr.com/photos/51797879@N00/6559894035) | simsimt | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `halawet-el-jibn` | [حلاوة الجبن الحموية](https://commons.wikimedia.org/wiki/File:%D8%AD%D9%84%D8%A7%D9%88%D8%A9_%D8%A7%D9%84%D8%AC%D8%A8%D9%86_%D8%A7%D9%84%D8%AD%D9%85%D9%88%D9%8A%D8%A9.jpg) | Mahmood ALsalama | CC BY-SA 4.0 | Wikimedia Commons | yes |
| `illustrative_product` | `halawet-el-jibn-plated` | [Knafah, Knafeh](https://www.flickr.com/photos/11316976@N00/4472848853) | watashiwani | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `halawet-el-jibn-preparation-hama-1` | [Arabic sweet](https://www.flickr.com/photos/13808203@N02/8596486219) | Marco Zanferrari | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `halawet-el-jibn-preparation-hama-2` | [Arab sweet](https://www.flickr.com/photos/16105436@N00/2361263900) | Kai Hendry | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `baklava-tray` | [Baklava](https://www.flickr.com/photos/22251370@N02/7631793876) | marc kjerland | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `baklava-assorted` | [baklava shop](https://www.flickr.com/photos/54357435@N00/8418808248) | valkyrieh116 | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `syrian-sweets-assorted` | [Syrian sweets and buiscuits at the Hamidia market](https://www.flickr.com/photos/25335072@N08/4886093478) | leilita78 | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `syrian-sweets-display` | [Tripoly Souk: Arabic Sweets](https://www.flickr.com/photos/67257673@N00/285828855) | S.O.H | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `hummus` | [Small hummus plate](https://www.flickr.com/photos/12505664@N00/27816796763) | illustir | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `falafel-hummus-plate` | [tripoli appetizer plate](https://www.flickr.com/photos/49215102@N00/3520035693) | goodiesfirst | CC BY 2.0 | Flickr via Openverse | yes |
| `store_category` | `hama-grills` | [Ground beef kebab](https://www.flickr.com/photos/94540264@N06/15006443834) | AAB_BAA | CC BY 2.0 | Flickr via Openverse | yes |
| `store_category` | `hama-cafes-juices` | [Juice Stand](https://www.flickr.com/photos/11121785@N00/101864935) | Tracy Hunter | CC BY 2.0 | Flickr via Openverse | yes |
| `store_category` | `hama-pharmacies` | [Looking back at the pharmacy](https://www.flickr.com/photos/143641059@N08/40057761592) | Northwest Retail | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `shawarma` | [Beef and Lamb mixed Shawarma - insides - Oasis Bakery AUD8](https://www.flickr.com/photos/10559879@N00/4631402241) | avlxyz | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `shawarma-sandwich` | [Shawarma](https://www.flickr.com/photos/23178876@N03/2223426004) | cyclonebill | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `shish-tawook` | [shish tawook](https://www.flickr.com/photos/35034346243@N01/185979969) | stu_spivack | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `shish-tawook-wrap` | [shish tawook](https://www.flickr.com/photos/35034346243@N01/14102696353) | stu_spivack | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `kebab-on-the-grill` | [Ground beef kebab](https://www.flickr.com/photos/94540264@N06/15440562729) | AAB_BAA | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `mixed-grill` | [•Mixed (King) Grill• 1kg of mixed grilled meat: chicken sheesh tawok, chicken kufta, lamb kufta, sheesh kebab and lamb chops. ⭐⭐⭐⭐⭐ osm stars for this plate! Meat is always tender and juicy. This serving is good for 4 people. Th](https://www.flickr.com/photos/32031278@N03/19790018438) | debbietingzon | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `kofta-skewers` | [Lamb and Bulgar Wheat Koftas](https://www.flickr.com/photos/35468144810@N01/8178472222) | Girl Interrupted Eating | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `pizza` | [Pizza! (serving suggestion)](https://www.flickr.com/photos/7927684@N03/4342076816) | jeffreyw | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `vegetable-pizza` | [Pizza](https://www.flickr.com/photos/15495998@N00/52498996) | willismonroe | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `zaatar-manakish` | [Zaatar pizza and Cheese pie - A-1 Bakery AUD2.50, AUD3](https://www.flickr.com/photos/10559879@N00/4105719658) | avlxyz | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `meat-manakish` | [Meat pizza - A-1 Bakery AUD4](https://www.flickr.com/photos/10559879@N00/4105720202) | avlxyz | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `fatayer` | [Fatayer (Lebanese Meat Pie)](https://www.flickr.com/photos/98178986@N00/4692332410) | @joefoodie | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `fried-kibbeh` | [Fried Kibbeh: Seasoned lamb mince enclosed in burghul, shaped into an oval, and fried to a crisp.](https://www.flickr.com/photos/48041244@N05/16430297796) | insatiablemunch | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `baked-kibbeh` | [Kibbeh](https://www.flickr.com/photos/8286199@N08/3567306140) | bobjudge | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `fattoush` | [Fattoush salad](https://www.flickr.com/photos/13612227@N02/49527985681) | Dana L. Brown | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `falafel-sandwich` | [Falafel Sandwich](https://www.flickr.com/photos/65023740@N00/4975695615) | Rain Rannu | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `french-fries` | [Charcoal Burger Fries](https://www.flickr.com/photos/29350288@N06/10215201066) | Infrogmation | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `orange-juice` | [fresh orange juice](https://www.flickr.com/photos/33878790@N07/8394247611) | Daniel Wehner | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `fresh-oranges-juice` | [Fresh Orange Juice](https://www.flickr.com/photos/82323317@N00/27066345183) | subherwal | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `arabic-coffee` | [local bites cafe arabic coffee](https://www.flickr.com/photos/49215102@N00/11389700526) | goodiesfirst | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `turkish-coffee` | [Turkish Coffee](https://www.flickr.com/photos/33899330@N00/6813477570) | the opoponax | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `tea` | [Black tea- so typically Turkish!](https://www.flickr.com/photos/77742560@N06/15767435179) | shankar s. | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `grocery-shelves` | [Chinese-American grocery store shelves](https://www.flickr.com/photos/181920661@N03/50172962711) | Joe K Gage | CC BY-SA 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `vegetables` | [Farmers Market](https://www.flickr.com/photos/86805724@N00/3828791073) | ianmalcm | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `carrots` | [Carrots](https://www.flickr.com/photos/24742305@N00/2256197976) | John-Morgan | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `fruit-and-vegetables` | [Fruits and prices on Madeira](https://www.flickr.com/photos/89941121@N04/8889157300) | Eardex.com | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `spices` | [Spice Market (Mısır Çarşısı) Istanbul](https://www.flickr.com/photos/32659528@N00/376948846) | exfordy | CC BY 2.0 | Flickr via Openverse | yes |
| `illustrative_product` | `olives` | [Market olives](https://www.flickr.com/photos/62327186@N00/2570902814) | crabchick | CC BY 2.0 | Flickr via Openverse | yes |

The repository holds only this metadata. The images are downloaded on import, re-encoded to WebP
and written to the `backend-storage` volume (`/srv/hama/illustrative/…` in FileBrowser).

## Rejected candidates

- *Humus statt Hamas.jpg* (CC0): a banner at a political demonstration, not food.
- *Shawarma in central Aleppo, Syria.jpg*, *Syrian food at Aleppo Supper Club in Friedrichshain.jpg*:
  the licence on the file page is not a standard CC template this check accepts; left out rather than
  guessed.
- *Syrian food.jpg*: description does not say what is shown.
- Commons search results that were PDFs, books, or photos from other countries (Japan, Philippines, …).

## Where store photos and menus were looked for

| Source | Result |
|---|---|
| Wikimedia Commons, geotagged files within the Hama city area (277 files) | Landmarks only (norias, citadel, mosques, streets). No storefront of a catalogue store |
| Wikimedia Commons categories: Hama, Food markets in Syria, Halawet el jibn, Baklava, Falafel, Hummus, Shawarma, Kibbeh | Illustrative photos only (above) |
| Openverse (openverse.org) search of CC-licensed Flickr photos, one query per category or dish | Illustrative photos only (above); no photo of a catalogue store |
| OpenStreetMap tags of the 411 stores | 2 `website` tags, both Facebook pages; no menu, price or image tags |
| Facebook / Instagram / Google Maps photos and menus | Not used: no licence for reuse, and not reachable from this environment |

Store photos and menus therefore have to come from the stores: a photo taken with the owner's
permission (recorded as `permission` in `sources.json`), a photographed menu or price board, or a
price list from the owner. The collection sheets in `docs/catalog/collection/` list every store, by
category, with its address, phone and map link:

| Sheet | Stores |
|---|---:|
| hama-supermarkets.csv | 229 |
| hama-pharmacies.csv | 90 |
| hama-pizza-fast-food.csv | 33 |
| hama-restaurants.csv | 32 |
| hama-sweets-bakeries.csv | 11 |
| hama-cafes-juices.csv | 11 |
| hama-grills.csv | 5 |

A filled sheet imports with `waffrli:catalog-products` (see `hama-real-catalog.md`).

### Second search for menus and prices (2026-12-05)

| Source | Result |
|---|---|
| Web search (Arabic and English) for Hama restaurant menus with prices | Menu sites found cover Egypt and Saudi Arabia, plus a Riyadh restaurant named after Hama; no current menu of a store in Hama |
| restaurant.sy (checked after the host was allowed) | A menu-builder service sold to restaurants (marketing site only); no public directory of restaurants, menus or prices, so nothing to import |
| Scaanme / Menusahl (QR-menu platforms in Syria, prices in SYP) | Menu hosting for restaurants that subscribe; no public index of Hama menus found |
| SarieApp (delivery app) | Operates in Aleppo; Hama listed as "coming soon" |
| Hama Directorate of Internal Trade price bulletins (via news reports) | Retail prices of produce, meat and eggs for the city, not prices of a given store: not importable as store prices |

None of these gives a dated price of a product at one of the 411 stores, so nothing was imported.
Real menus and prices can therefore only come from the stores themselves: the QR menu or printed
menu of each store, photographed with the date, or a price list from the owner, matched to the store
by name and phone number and entered in the collection sheets.

## Exchange rate

The product import converts menu prices with the rate **stored in the database** (Currencies in the
admin panel), prints it, and refuses to write until that rate is the approved one
(`WAFFRLI_APPROVED_OPERATIONAL_RATE`) or the operator confirms it with `--rate=<the printed
value>`. The production rate was not read here: no production access was used. The tests use their
own rates (130 and 140 new SYP per USD) only inside the test database.

## Replacement import, verified locally (2026-12-05)

The local volume was put in the same state as production (the same 32 files; the Commons
supermarket photo removed), then the command was run for real, without `--replace`:
`Imported 13, kept 32 already on the disk, refused 0`. All 13 Flickr files matched their SHA-1; the
MD5 of each of the 32 existing files was the same before and after (0 changed); 45 WebP files and 45
manifest records with author and licence. Expected on the server: the same line.

## Verified locally (not on production)

On a throwaway SQLite database seeded with `HamaRealCatalogSeeder` (411 stores), with an empty
`storage/app/public/hama`, `waffrli:catalog-media database/seeders/Real/data/hama/media --download`
was run for real (no fake):

- first run: `Imported 32, kept 0 already on the disk, refused 13`. All 31 Flickr files downloaded and
  matched their SHA-1; one Commons file (حلاوة الجبن الحموية) downloaded; 13 Commons files were refused
  with `HTTP 429` (Wikimedia rate-limits this build environment);
- second run, 7 minutes later: `Imported 1, kept 32 already on the disk, refused 12`. The 32 files
  already there were neither downloaded again nor rewritten (same files, no copies); the Commons
  photo of the Hama fruit market was added. The other 12 Commons files still got `HTTP 429`;
- the 33 WebP files are under `storage/app/public/hama/illustrative/{categories,products}/`, with
  `hama/manifest.json`;
- API: `GET /api/v1/customer/store-categories` returns `image_url`
  `…/storage/hama/illustrative/categories/<slug>.webp` for the 4 categories whose photo was
  downloaded here (Grills, Cafés & juices, Supermarkets, Pharmacies); each URL answers
  `200 image/webp`. The other 3 (Sweets & bakeries, Restaurants, Pizza & fast food) use Commons
  photos that got `HTTP 429`, so they have no image in this local copy;
  `GET /api/v1/customer/content/media-credits` lists the 33 files with title, author and licence;
- Filament (Stores → Store categories) and the customer website (home "Shop by category" and the
  Categories page) load those same 4 photos; the "Photo credits" page (`/credits`) shows the 33
  photos with author, licence and source links.

The 12 Commons files missing here are refused only because of the rate limit. On the VPS the same
command downloads them; if Wikimedia answers 429 there too, running it again later adds only the
missing files. Of the 14 Commons photos, 4 were looked at here; the other 10 were checked from their
Commons page (licence, author, description, categories). Look at them in FileBrowser after the import.
