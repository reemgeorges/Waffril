# WAFFRLI: packages of all restaurants, mobile handoff (2026-12-29)

For the Flutter customer app. It answers `2026-12-29-restaurant-offers.md`.

- **State:** implemented and tested in the backend. Turn `RESTAURANT_OFFERS` on only after the owner confirms that it is deployed.
- **Compatibility:** only additions. The cart, checkout, offers and PLUS did not change.
- **Older backend:** 404 on the new address; keep the section hidden.

## 1. `GET /api/v1/customer/packages`

Same authentication, headers and envelope as the rest of the catalog.

| Query | Rule |
|---|---|
| `page` | from 1, default 1. A page after the last one is empty |
| `per_page` | default 20. A value outside 1–50 is brought into that range |
| `store_id` | optional integer. Not a number: 422. A store that is not in the list: an empty page |

All your rules are applied as you wrote them:

1. Only the delivery city, active stores and active branches. No default address: 409 with `error_code: delivery_address_required`.
2. Only packages that can be ordered now, decided before pagination. Fixed options are checked too, which your trial query did not do, so `is_available` is always `true` here.
3. Each package appears once, at an open branch if it has one. Use `branch.id` for the package page and the cart.
4. Order: open first, then `sort_order`, then `id`.
5. `price` is the package's price without PLUS.
6. `stock_left` is always `null`.
7. `stores` depends on neither `page` nor `store_id`.

A restaurant can open or close between two pages, and a package then changes its place. Ignore an `id` you already show, and load page 1 again on refresh.

`branch.is_open_now: true` with `is_accepting_orders: false` means that the branch paused orders. Show it as on the restaurant page.

### Restaurants only

The owner chose restaurants, with sweets, bakeries and cafés. The server decides by store category: restaurants, grills, pizza and fast food, sweets and bakeries, and cafés and juices. Pharmacies, supermarkets and shops are not listed, unless the store is also in one of those categories. The app filters nothing itself.

## 2. New fields

In the new list, `GET branches/{branch}/packages` and `GET branches/{branch}/packages/{package}`:

| Field | Type | Meaning |
|---|---|---|
| `original_price` | price object or `null` | What the same contents cost at this branch when bought one by one |
| `savings_amount` | price object or `null` | `original_price` minus `price` |
| `savings_percent` | text such as `"26"`, or `null` | Rounded down, without a % sign |
| `contents[].image_url`, `contents[].image_thumb_url` | text or `null` | Picture of the product |

- The options and quantities are included. An item that is free in the package counts at its normal price.
- All three price fields are `null` when the total is not higher than the package price, when an item has no price, or when one of the products has a running public offer (buying it alone is then cheaper than its normal price).
- A saving below 1% has an `original_price` and `savings_amount`, but `savings_percent: null`.
- Never work these values out in the app. They are for display only: checkout uses `price`.
- "Bought one by one" is the exact meaning. A text such as "Instead of 845" is right; "Old price" is not, because the package was never sold at that price.
- `contents[]` in the cart and in orders has no pictures.

## 3. Real example

From an isolated test with synthetic data (`http://localhost:8080` stands for the server):

```json
{
  "data": {
    "packages": [
      {
        "id": 1,
        "kind": "package",
        "name": "Family box",
        "image_url": "http://localhost:8080/storage/packages/family.webp",
        "image_thumb_url": "http://localhost:8080/storage/packages/family_thumb.webp",
        "price": {
          "amount": "620.00",
          "currency": "SYP",
          "display": null
        },
        "original_price": {
          "amount": "845.00",
          "currency": "SYP",
          "display": null
        },
        "savings_amount": {
          "amount": "225.00",
          "currency": "SYP",
          "display": null
        },
        "savings_percent": "26",
        "is_available": true,
        "unavailable_reason": null,
        "stock_left": null,
        "contents": [
          {
            "product_id": 1,
            "name": "Chicken shawarma wrap",
            "quantity": 2,
            "is_free": false,
            "options": [
              {
                "id": 1,
                "name": "Saj bread",
                "quantity": 1
              }
            ],
            "image_url": "http://localhost:8080/storage/demo/products/shawarma-wrap.webp",
            "image_thumb_url": "http://localhost:8080/storage/demo/products/shawarma-wrap_thumb.webp"
          },
          {
            "product_id": 4,
            "name": "Hummus",
            "quantity": 1,
            "is_free": true,
            "options": [],
            "image_url": "http://localhost:8080/storage/demo/products/hummus.webp",
            "image_thumb_url": "http://localhost:8080/storage/demo/products/hummus_thumb.webp"
          }
        ],
        "branch": {
          "id": 1,
          "name": "Mazzeh branch",
          "is_open_now": true,
          "is_accepting_orders": true,
          "store": {
            "id": 1,
            "name": "Shami Grill",
            "logo_url": null,
            "logo_thumb_url": null
          }
        }
      },
      {
        "id": 2,
        "kind": "package",
        "name": "Snack box",
        "image_url": null,
        "image_thumb_url": null,
        "price": {
          "amount": "400.00",
          "currency": "SYP",
          "display": null
        },
        "original_price": null,
        "savings_amount": null,
        "savings_percent": null,
        "is_available": true,
        "unavailable_reason": null,
        "stock_left": null,
        "contents": [
          {
            "product_id": 9,
            "name": "Cola",
            "quantity": 1,
            "is_free": false,
            "options": [],
            "image_url": "http://localhost:8080/storage/demo/products/demo-pizza-roma-cola.svg",
            "image_thumb_url": "http://localhost:8080/storage/demo/products/demo-pizza-roma-cola.svg"
          },
          {
            "product_id": 8,
            "name": "Garlic bread",
            "quantity": 1,
            "is_free": false,
            "options": [],
            "image_url": "http://localhost:8080/storage/demo/products/demo-pizza-roma-garlic-bread.svg",
            "image_thumb_url": "http://localhost:8080/storage/demo/products/demo-pizza-roma-garlic-bread.svg"
          }
        ],
        "branch": {
          "id": 4,
          "name": "West Mazzeh branch",
          "is_open_now": true,
          "is_accepting_orders": true,
          "store": {
            "id": 2,
            "name": "Pizza Roma",
            "logo_url": null,
            "logo_thumb_url": null
          }
        }
      }
    ],
    "pagination": {
      "current_page": 1,
      "per_page": 20,
      "total": 2,
      "last_page": 1
    },
    "stores": [
      {
        "id": 1,
        "name": "Shami Grill",
        "logo_url": null,
        "logo_thumb_url": null
      },
      {
        "id": 2,
        "name": "Pizza Roma",
        "logo_url": null,
        "logo_thumb_url": null
      }
    ]
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

## 4. To do in the app

1. Read the fields above; they have the names and types you asked for.
2. Check the wording beside the struck-through price (section 2).
3. After the owner confirms the deployment, set `"RESTAURANT_OFFERS": "true"`, build, and check Home, "View all", the filter, the package page and adding to the cart against the server.

## 5. Checked in the backend

- `RestaurantPackagesTest` (SQLite and MySQL 8): city, categories, every reason a package cannot be ordered, several branches, order and pages, filter, prices and savings, pictures, adding to the cart, and the number of queries.
- MySQL, 300 packages at 2 branches each, all with options: 36 queries for a page, the same as for a few packages, and about 0.2 seconds on the test machine.
- Not checked: the app itself against this version, and the production server.
