# Store pictures, store order, add-ons, order numbers, sign-in sheet (2027-01-05, corrected 2027-01-06)

For administrators and developers. Answers of the customer API: `customer-api.md`, last section.

## 1. Order numbers

- New orders: `WF` and **random digits**, for example `WF583921`, `WF274806`, `WF916350`. Six digits, never starting with 0, no letters after `WF`.
- `App\Services\Order\OrderNumbers::candidate()` draws one and skips it when an order already has it. The database decides in the end: `uq_orders_number` refuses a number that another checkout took in the same moment, and the checkout draws again (up to 20 times, inside its own transaction). After every four failed tries one more digit is used, so it goes on working when six digits run short.
- References given before (`WF000125`, `WF7K3QXM`, `WF261110-8RSIEC`) stay in the orders and stay searchable. Nothing is renumbered. Internal ids and relations do not use the number.
- The table `order_numbers` (the counter of 2027-01-05) is no longer written. It stays, so that the previous release can be started again.
- Searches of the Store Application accept Arabic digits.

## 2. Notification texts

Bodies for customers, drivers and stores do not contain the order number. Driver texts name the store. Titles, identifiers, tags and deduplication are as before. The alerts of the dashboard (bell, operations) are for staff and keep the number.

## 3. Logo and cover picture

Stores → Edit → «الشعار والصورة».

| | Logo (`logo`) | Cover (`image`) |
|---|---|---|
| Used for | small cards, search, cart, orders, apps of the store and the driver | large cards and the header of the store page |
| File | up to 2 MB, `stores/` | up to 4 MB, `stores/covers/`, wide (16:9) |
| Stored as | WebP, transparency kept, 400 px thumbnail | WebP, 400 px thumbnail |

Each is uploaded, replaced and removed alone. Without a cover the apps and the website show the logo. Existing logos are not converted or copied. Replacing a picture removes its old thumbnail; the old original stays on the disk, as it always did for stores.

## 4. Order of the stores

«ترتيب ظهور المتجر» in the store form, or directly in the stores table.

1. Open stores, then closed ones.
2. In each group: stores with a number, 1 first. Equal numbers: the older store first.
3. Then the stores without a number in the rotating fair order.

Applies to Home, all stores, categories and the stores filter of packages; in a search the best match comes first. Empty = no fixed place. There is no list of "featured stores"; featured **products** have their own order.

**When upgrading:** the column existed and had no effect since 2026-12-20. Zeros become empty. A number typed in the past takes effect again: look at the column once after the release.

## 5. Add-ons and options of a product

Everything is inside the product form (Stores → Products, or the product's page), section «الإضافات والخيارات». `ProductOptionService` writes it together with the product: both are saved or neither.

| Kind of group | Customer | In the form |
|---|---|---|
| Optional add-ons (`addon`) | none, some or all, each **once** per piece | select from the store's library, search, or `+` to create one on the spot (kept in the library and chosen here) |
| Sizes (`size`) | exactly one | the product's own names |
| Choices (`choice`) | the group's minimum and maximum | the product's own names, minimum, maximum |

- There is no quantity, minimum or maximum for add-ons. Values saved in the past (`min_select`, `max_select`, `max_quantity`) are not applied to them any more.
- «اختيار مجموعة موجودة» copies a group of another product of the same store. Add-ons stay the same library entries; sizes and choices get their own options without prices.
- `$` on a saved group: price (USD or new SYP) and availability of each option in each branch. The tabs with branch prices remain for work on many products.
- Removing a group or an add-on affects this product only. Choosing the add-on again brings back the same option with its prices.
- Two people in the same product: a group added elsewhere meanwhile is not removed; a group that is gone is reported, not created again.

Price: `(product + its add-ons) × quantity`. Shawarma 20,000, garlic cream 1,000, pomegranate molasses 2,000, pickles 0 → 20,000 without add-ons, 23,000 with all, 46,000 for two.

### The library (Catalog → Product add-ons; `catalog.view` / `catalog.manage`)

An add-on belongs to one store: name (ar/en), starting price (USD or new SYP), active. Each product gets its own option linked to it (`product_options.addon_id`).

| Change | Effect |
|---|---|
| Name in the library | all products that use it; never past orders |
| Starting price in the library | products that begin to use it later; not the existing ones |
| Price in a product's branch | that product in that branch only |
| Deactivate | not offered to further products; optionally switched off in the products that use it |
| Delete | only when no product uses it |

Refused: an add-on of another store, an inactive one, the same one in two groups of a product, and removing one that is fixed inside an active package. Add-ons typed for one product before there was a library keep working («إضافات هذا المنتج فقط») and can be saved to it. Dollar prices need the store's USD rate.

### Rules of the server

- `POST cart/items`: an add-on counts once, whatever `quantity` an older app sends; the same id twice is one. Up to 200 options on a line.
- Cart lines, packages and orders **saved before** keep the quantity and the price they show. Nothing is rewritten.
- Product details answer `min_select: 0`, `max_select` = number of add-ons and `max_quantity: 1` for add-on groups, so apps that follow these fields behave correctly. A group without an add-on offered in the branch is left out.

Code: `App\Services\Catalog\ProductOptionService`, `App\Services\Catalog\ProductAddonService`, `App\Filament\Resources\Products\OptionGroupsSection`.

## 6. Sheet with the store's sign-in details

`App\Services\StoreApp\StoreCredentialsPdf`; rules of the accounts in `store-application.md`, section 8.

- Only: the store's own logo (large, on the **left** in both languages), a small WAFFRLI mark, store name, branch, user name, password, phone. No steps, links, notes or footer. Creating an account or a new password downloads the file directly.
- Without a readable logo the text takes the whole width. The cover picture is never used.
- User name, password and phone are text in left-to-right cells of their own. Nothing is reversed and no invisible mark is added, so a copied value is the exact value. Some command-line extractors add marks of their own to Arabic pages (`pdftotext -layout`); they are not in the file.
- The phone is the store's contact number, or that of the account's only branch, in one piece with the country code: `+9639XXXXXXXX`.
- Icons are vector drawings (Heroicons, MIT: `resources/pdf/icons`).

## 7. Migrations

`2027_01_05_100000_create_order_numbers_table`, `2027_01_05_110000_add_store_image_and_optional_sort_order`, `2027_01_05_120000_create_product_addons_table`. New tables and nullable columns; the only data change is `stores.sort_order` 0 → NULL. The corrections of 2027-01-06 need no migration.
