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
| **Licensed photos in total** | **45** | 14 Wikimedia Commons + 31 Flickr; `database/seeders/Real/data/hama/media/sources.json` |
| Products | **0** | No reliable published menu for any of these stores |
| Prices | **0** | Same |

Licences: CC BY 2.0 (24), CC BY-SA 2.0 (11), CC BY-SA 3.0 (1), CC BY-SA 4.0 (9). Attribution (title,
author, licence, source page) is stored with each file in `hama/manifest.json` on import and shown to
users on the "Photo credits" page (`/credits`, API `GET /api/v1/customer/content/media-credits`).

## The 45 photos

All are `"depiction": "illustrative"`: they show the kind of food or shop, not a store in the
catalogue. Most of the Flickr photos were not taken in Syria; they were chosen because they show the
dish or the kind of shop clearly. "Looked at" means the image itself was viewed here before it was
listed. Every Flickr file has a fixed SHA-1, checked again on download.

| Kind | Target | Photo | Author | Licence | Source | Looked at |
|---|---|---|---|---|---|---|
| `store_category` | `hama-sweets-bakeries` | [Baklava shop, Damascus, Syria](https://commons.wikimedia.org/wiki/File:Baklava_shop,_Damascus,_Syria.jpg) | James Gordon from Los Angeles, California, USA | CC BY 2.0 | Wikimedia Commons | yes |
| `store_category` | `hama-supermarkets` | [Fruit market in Hama](https://commons.wikimedia.org/wiki/File:Fruit_market_in_Hama.jpg) | Bernard Gagnon | CC BY-SA 3.0 | Wikimedia Commons | yes |
| `store_category` | `hama-restaurants` | [Hummus with MInced Meat & Pine Nuts, Damascus (2254591633)](https://commons.wikimedia.org/wiki/File:Hummus_with_MInced_Meat_%26_Pine_Nuts,_Damascus_(2254591633).jpg) | Dan from Brussels, Europe | CC BY-SA 2.0 | Wikimedia Commons | no |
| `store_category` | `hama-pizza-fast-food` | [Falafel frying in Aleppo](https://commons.wikimedia.org/wiki/File:Falafel_frying_in_Aleppo.jpg) | Preacher lad | CC BY-SA 4.0 | Wikimedia Commons | no |
| `illustrative_product` | `halawet-el-jibn` | [حلاوة الجبن الحموية](https://commons.wikimedia.org/wiki/File:%D8%AD%D9%84%D8%A7%D9%88%D8%A9_%D8%A7%D9%84%D8%AC%D8%A8%D9%86_%D8%A7%D9%84%D8%AD%D9%85%D9%88%D9%8A%D8%A9.jpg) | Mahmood ALsalama | CC BY-SA 4.0 | Wikimedia Commons | yes |
| `illustrative_product` | `halawet-el-jibn-plated` | [7alawet el-jeben](https://commons.wikimedia.org/wiki/File:7alawet_el-jeben.jpg) | Mervat Salman | CC BY-SA 4.0 | Wikimedia Commons | yes |
| `illustrative_product` | `halawet-el-jibn-preparation-hama-1` | [Hama حلاوة الجبن Halawat al-jibn 8620](https://commons.wikimedia.org/wiki/File:Hama_%D8%AD%D9%84%D8%A7%D9%88%D8%A9_%D8%A7%D9%84%D8%AC%D8%A8%D9%86_Halawat_al-jibn_8620.jpg) | Dosseman | CC BY-SA 4.0 | Wikimedia Commons | no |
| `illustrative_product` | `halawet-el-jibn-preparation-hama-2` | [Hama حلاوة الجبن Halawat al-jibn 8613](https://commons.wikimedia.org/wiki/File:Hama_%D8%AD%D9%84%D8%A7%D9%88%D8%A9_%D8%A7%D9%84%D8%AC%D8%A8%D9%86_Halawat_al-jibn_8613.jpg) | Dosseman | CC BY-SA 4.0 | Wikimedia Commons | no |
| `illustrative_product` | `baklava-tray` | [Baklava shop, Damascus, Syria - 1](https://commons.wikimedia.org/wiki/File:Baklava_shop,_Damascus,_Syria_-_1.jpg) | James Gordon from Los Angeles, California, USA | CC BY 2.0 | Wikimedia Commons | no |
| `illustrative_product` | `baklava-assorted` | [Baklava shop, Damascus, Syria - 2](https://commons.wikimedia.org/wiki/File:Baklava_shop,_Damascus,_Syria_-_2.jpg) | James Gordon from Los Angeles, California, USA | CC BY 2.0 | Wikimedia Commons | no |
| `illustrative_product` | `syrian-sweets-assorted` | [حلواني مع أصناف من الحلويات](https://commons.wikimedia.org/wiki/File:%D8%AD%D9%84%D9%88%D8%A7%D9%86%D9%8A_%D9%85%D8%B9_%D8%A3%D8%B5%D9%86%D8%A7%D9%81_%D9%85%D9%86_%D8%A7%D9%84%D8%AD%D9%84%D9%88%D9%8A%D8%A7%D8%AA.jpg) | Zingo ringo | CC BY-SA 4.0 | Wikimedia Commons | no |
| `illustrative_product` | `syrian-sweets-display` | [Siria, tiendas (2001) 01](https://commons.wikimedia.org/wiki/File:Siria,_tiendas_(2001)_01.jpg) | LBM1948 | CC BY-SA 4.0 | Wikimedia Commons | no |
| `illustrative_product` | `hummus` | [Hummus in Syrian restaurant](https://commons.wikimedia.org/wiki/File:Hummus_in_Syrian_restaurant.jpg) | Carole Marxer | CC BY-SA 4.0 | Wikimedia Commons | no |
| `illustrative_product` | `falafel-hummus-plate` | [Syrianstylebreakfast](https://commons.wikimedia.org/wiki/File:Syrianstylebreakfast.jpg) | Peteravivangel | CC BY-SA 4.0 | Wikimedia Commons | no |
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
