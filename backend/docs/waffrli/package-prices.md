# Package prices (2026-12-29)

- A package price is stored as entered: `price_currency` (USD or SYP) and `price_amount`. SYP is stored in old
  pounds and typed and shown in new pounds (÷ 100, `App\Support\Money\Denomination`). Customers pay the SYP amount, or
  the USD amount × the store's own rate.
- The dashboard tables show a price in the currency it was entered in; hover a USD price for the customer price.
- Changing the currency on the form empties the amount: the same number in another currency is another price.
- "Free item" is shown only for a product whose switch is on (`store_package_items.is_free`). A package is never free
  because one of its products is.

## Checking stored prices (read-only)

```bash
php artisan waffrli:package-price-check
```

Lists packages to review (`--all` lists every package). It never writes.

| Check | Meaning | What to do |
|---|---|---|
| `too_high` | more than 10 × its products bought separately, typically typed in old pounds (100 ×) | open the package, type the price in new pounds, save |
| `too_low` | less than a tenth of its products, typically a USD number saved as SYP | open the package, choose the right currency, type the price, save |
| `zero_price` | the price is 0 | type the real price, or keep it if the package really is free |
| `usd_without_store_rate` | priced in USD but the store has no rate: customers cannot order it | set the store's rate |
| `all_items_free` | every product is marked free | turn off the switch of the products that are not gifts |

The flags are hints; staff who know the intended price decide. Correct a price only on the package page: it is audited
(`catalog.package_updated`) and applies to new orders. Placed orders keep the price they were charged and are not edited.
