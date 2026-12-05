#!/usr/bin/env python3
"""Writes one price-collection sheet per store category from catalog.json.

Each sheet lists every store of the category (slug, names, address, phone,
OpenStreetMap link) followed by the empty product columns that
`php artisan waffrli:catalog-products` reads. Collectors copy a store line
once per product and fill name, price, source and date; untouched store
lines are skipped by the import.

    python3 -I scripts/catalog/collection_sheets.py
"""
import csv
import json
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
CATALOG = ROOT / "database/seeders/Real/data/hama/catalog.json"
OUT = ROOT / "docs/catalog/collection"
INFO = ["store_name_ar", "store_name_en", "neighbourhood_ar", "address_ar", "phone", "osm_url"]
PRODUCT = ["store", "name_ar", "name_en", "price", "description_ar", "description_en",
           "category_slug", "category_ar", "category_en", "branches", "available",
           "source_type", "source_url", "source_reference", "collected_at"]


def main() -> None:
    data = json.loads(CATALOG.read_text(encoding="utf-8"))
    OUT.mkdir(parents=True, exist_ok=True)
    for category in data["store_categories"]:
        stores = [s for s in data["stores"] if category["slug"] in s["categories"]]
        path = OUT / f"{category['slug']}.csv"
        with path.open("w", encoding="utf-8-sig", newline="") as fh:
            writer = csv.writer(fh)
            writer.writerow(["store"] + INFO + PRODUCT[1:])
            for s in stores:
                osm = f"https://www.openstreetmap.org/{s['osm']}" if s.get("osm") else ""
                writer.writerow([s["slug"], s["name_ar"], s["name_en"], s.get("neighbourhood_ar") or "",
                                 s.get("address_ar") or "", s.get("phone") or "", osm] + [""] * (len(PRODUCT) - 1))
        print(f"{path.relative_to(ROOT)}: {len(stores)} stores")


if __name__ == "__main__":
    main()
