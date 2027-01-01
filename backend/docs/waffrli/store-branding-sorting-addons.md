# Store pictures, store order, add-on library, order numbers (2027-01-05)

For administrators and developers. Answers of the customer API: `customer-api.md`, last section.

## 1. Order numbers

- New orders: `WF000001`, `WF000002`, … At least six digits; `WF999999` is followed by `WF1000000`.
- The number is the auto-increment id of a row in `order_numbers` (`App\Services\Order\OrderNumbers`). The database never hands out one twice and no checkout waits for another. A checkout that fails leaves a gap.
- Old references stay in the orders and stay searchable. If a new number equals an old reference, `uq_orders_number` refuses it and the checkout takes the next one.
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

## 5. Add-on library («إضافات المنتجات»)

Catalog → Product add-ons (`catalog.view` to see, `catalog.manage` to change).

- An add-on belongs to one store: name (ar/en), starting price (USD or new SYP), highest quantity, active.
- In a product: «إضافات المنتجات» selects any number of the store's add-ons, or creates one on the spot, which is then in the library for the other products.
- Each product gets its own option linked to the add-on (`product_options.addon_id`). Carts, packages, orders and the API work with option ids as before.

| Change | Effect |
|---|---|
| Name in the library | all products that use it; never past orders |
| Starting price or quantity in the library | products that begin to use it later; not the existing ones |
| Price in a product's branch | that product in that branch only |
| Remove from a product | that product only; adding it again brings back the same option and its prices |
| Deactivate | not offered to further products; optionally switched off in the products that use it |
| Delete | only when no product uses it |

Refused: an add-on of another store, an inactive one, and removing one that is fixed inside an active package. Options made before keep working without the library; «حفظ في مكتبة الإضافات» in the product's options adds one to it. Dollar prices need the store's USD rate.

Code: `App\Services\Catalog\ProductAddonService`, `App\Filament\Resources\ProductAddons`.

## 6. Sheet with the store's sign-in details

`App\Services\StoreApp\StoreCredentialsPdf`; rules in `store-application.md`, section 8.

- One A4 page: brand and application mark, store (own logo when readable, branches, holder, phone), sign-in, steps, download codes when configured, support contacts.
- User name, password, phone and e-mail are text in left-to-right cells of their own. Nothing is reversed and no invisible direction mark is added, so a copied value is the exact value. Some command-line extractors add marks of their own to Arabic pages (`pdftotext -layout`); they are not in the file.
- The phone is the store's contact number, or that of the account's only branch, shown as `+963 9XX XXX XXX`.
- Icons are vector drawings (Heroicons, MIT: `resources/pdf/icons`). The application mark is the official WAFFRLI mark; the repository has no separate mark for the Store Application.

## 7. Migrations

`2027_01_05_100000_create_order_numbers_table`, `2027_01_05_110000_add_store_image_and_optional_sort_order`, `2027_01_05_120000_create_product_addons_table`. New tables and nullable columns; the only data change is `stores.sort_order` 0 → NULL.
