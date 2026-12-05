# Hama catalogue, phase 2: what was collected

Collected 2026-12-05. Nothing here was invented: every image is a licensed Wikimedia Commons file
with its author and licence recorded, and no product or price was added without a source.

## Counts

| | Collected | Notes |
|---|---:|---|
| Photos of the actual stores (logos, storefronts, galleries) | **0** | None of the 411 stores has a photo with known rights (below) |
| Photos of a store's own products | **0** | There are no products yet |
| Illustrative store-category photos | **4** of 7 | Sweets & bakeries, Supermarkets, Restaurants, Pizza & fast food |
| Illustrative product photos (library, attached to nothing) | **10** | Halawet el jibn ×4, baklava ×2, assorted sweets ×2, hummus, falafel and hummus |
| **Licensed photos in total** | **14** | `database/seeders/Real/data/hama/media/sources.json` |
| Products | **0** | No reliable published menu for any of these stores |
| Prices | **0** | Same |

Licences: CC BY 2.0 (3), CC BY-SA 2.0 (1), CC BY-SA 3.0 (1), CC BY-SA 4.0 (9). Attribution (author,
licence, source page) is stored with each file in `hama/manifest.json` on import.

Still without a category photo: Grills, Cafés & juices, Pharmacies. No licensed photo of them taken
in Syria was found before Wikimedia rate-limited this environment (below).

## The 14 photos

All are `"depiction": "illustrative"`: they show the kind of food or shop, not a store in the
catalogue. "Previewed" means the image itself was looked at here. The others were checked from their
Commons page (licence, author, description, categories) but not viewed, because Wikimedia refused
image requests from this environment. Check them in FileBrowser after the import.

| Kind | Target | Commons file | Author | Licence | Taken | Previewed |
|---|---|---|---|---|---|---|
| `store_category` | `hama-sweets-bakeries` | [Baklava shop, Damascus, Syria.jpg](https://commons.wikimedia.org/wiki/File:Baklava_shop,_Damascus,_Syria.jpg) | James Gordon from Los Angeles, California, USA | CC BY 2.0 | 2008-04-08 | yes |
| `store_category` | `hama-supermarkets` | [Fruit market in Hama.jpg](https://commons.wikimedia.org/wiki/File:Fruit_market_in_Hama.jpg) | Bernard Gagnon | CC BY-SA 3.0 | 2010-04-02 | no |
| `store_category` | `hama-restaurants` | [Hummus with MInced Meat & Pine Nuts, Damascus (2254591633).jpg](https://commons.wikimedia.org/wiki/File:Hummus_with_MInced_Meat_%26_Pine_Nuts,_Damascus_(2254591633).jpg) | Dan from Brussels, Europe | CC BY-SA 2.0 | 2007-12-27 | no |
| `store_category` | `hama-pizza-fast-food` | [Falafel frying in Aleppo.jpg](https://commons.wikimedia.org/wiki/File:Falafel_frying_in_Aleppo.jpg) | Preacher lad | CC BY-SA 4.0 | 2010-08-09 | no |
| `illustrative_product` | `halawet-el-jibn` | [حلاوة الجبن الحموية.jpg](https://commons.wikimedia.org/wiki/File:%D8%AD%D9%84%D8%A7%D9%88%D8%A9_%D8%A7%D9%84%D8%AC%D8%A8%D9%86_%D8%A7%D9%84%D8%AD%D9%85%D9%88%D9%8A%D8%A9.jpg) | Mahmood ALsalama | CC BY-SA 4.0 | 2014-12-26 | yes |
| `illustrative_product` | `halawet-el-jibn-plated` | [7alawet el-jeben.jpg](https://commons.wikimedia.org/wiki/File:7alawet_el-jeben.jpg) | Mervat Salman | CC BY-SA 4.0 | 2017-05-07 | yes |
| `illustrative_product` | `halawet-el-jibn-preparation-hama-1` | [Hama حلاوة الجبن Halawat al-jibn 8620.jpg](https://commons.wikimedia.org/wiki/File:Hama_%D8%AD%D9%84%D8%A7%D9%88%D8%A9_%D8%A7%D9%84%D8%AC%D8%A8%D9%86_Halawat_al-jibn_8620.jpg) | Dosseman | CC BY-SA 4.0 | 2009-04-06 | no |
| `illustrative_product` | `halawet-el-jibn-preparation-hama-2` | [Hama حلاوة الجبن Halawat al-jibn 8613.jpg](https://commons.wikimedia.org/wiki/File:Hama_%D8%AD%D9%84%D8%A7%D9%88%D8%A9_%D8%A7%D9%84%D8%AC%D8%A8%D9%86_Halawat_al-jibn_8613.jpg) | Dosseman | CC BY-SA 4.0 | 2009-04-06 | no |
| `illustrative_product` | `baklava-tray` | [Baklava shop, Damascus, Syria - 1.jpg](https://commons.wikimedia.org/wiki/File:Baklava_shop,_Damascus,_Syria_-_1.jpg) | James Gordon from Los Angeles, California, USA | CC BY 2.0 | 2007-03-09 | no |
| `illustrative_product` | `baklava-assorted` | [Baklava shop, Damascus, Syria - 2.jpg](https://commons.wikimedia.org/wiki/File:Baklava_shop,_Damascus,_Syria_-_2.jpg) | James Gordon from Los Angeles, California, USA | CC BY 2.0 | 2008-04-08 | no |
| `illustrative_product` | `syrian-sweets-assorted` | [حلواني مع أصناف من الحلويات.jpg](https://commons.wikimedia.org/wiki/File:%D8%AD%D9%84%D9%88%D8%A7%D9%86%D9%8A_%D9%85%D8%B9_%D8%A3%D8%B5%D9%86%D8%A7%D9%81_%D9%85%D9%86_%D8%A7%D9%84%D8%AD%D9%84%D9%88%D9%8A%D8%A7%D8%AA.jpg) | Zingo ringo | CC BY-SA 4.0 | 2025-03-25 | no |
| `illustrative_product` | `syrian-sweets-display` | [Siria, tiendas (2001) 01.jpg](https://commons.wikimedia.org/wiki/File:Siria,_tiendas_(2001)_01.jpg) | LBM1948 | CC BY-SA 4.0 | 2001-04 | no |
| `illustrative_product` | `hummus` | [Hummus in Syrian restaurant.jpg](https://commons.wikimedia.org/wiki/File:Hummus_in_Syrian_restaurant.jpg) | Carole Marxer | CC BY-SA 4.0 | 2017-03-25 | no |
| `illustrative_product` | `falafel-hummus-plate` | [Syrianstylebreakfast.jpg](https://commons.wikimedia.org/wiki/File:Syrianstylebreakfast.jpg) | Peteravivangel | CC BY-SA 4.0 | 2008-01-21 | no |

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
| restaurant.sy (Syrian restaurant/menu platform) | Possibly relevant; not reachable from this environment (host not allowed), so not checked |
| Scaanme / Menusahl (QR-menu platforms in Syria, prices in SYP) | Menu hosting for restaurants that subscribe; no public index of Hama menus found |
| SarieApp (delivery app) | Operates in Aleppo; Hama listed as "coming soon" |
| Hama Directorate of Internal Trade price bulletins (via news reports) | Retail prices of produce, meat and eggs for the city, not prices of a given store: not importable as store prices |

None of these gives a dated price of a product at one of the 411 stores, so nothing was imported.
The next sources worth checking (they need network access or a person) are restaurant.sy's Hama
listings and each store's own QR menu, matched to the store by name and phone number.

## Exchange rate

The product import converts menu prices with the rate **stored in the database** (Currencies in the
admin panel), prints it, and refuses to write until that rate is the approved one
(`WAFFRLI_APPROVED_OPERATIONAL_RATE`) or the operator confirms it with `--rate=<the printed
value>`. The production rate was not read here: no production access was used. The tests use their
own rates (130 and 140 new SYP per USD) only inside the test database.

## Verified locally (not on production)

On a throwaway SQLite database seeded with `HamaRealCatalogSeeder` (411 stores), the import was run
with the three photos that could be previewed:

- `waffrli:catalog-media`: `Imported 3, refused 0`; WebP files under `storage/app/public/hama/illustrative/`;
- API: `GET /api/v1/customer/store-categories` returns `image_url` `…/storage/hama/illustrative/categories/hama-sweets-bakeries.webp`,
  and that URL answers `200 image/webp`;
- Filament: Stores → Store categories shows the photo on "Sweets & bakeries";
- Customer website (`frontend/`, Vite + BFF): the home page "Shop by category" and the Categories page
  show the photo.

The full set of 14 could not be downloaded here (Wikimedia answered 429 to this environment). On the
VPS the import downloads them itself; see "Photos (phase 2)" in `hama-real-catalog.md`.
