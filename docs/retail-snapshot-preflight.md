# A2 — retailer snapshot intake (offline preflight)

This is a **fallback intake and screening tool**, not the active WordPress importer, not an automatic feed, and not authorization to use a retailer's data. It exists because the live source returned price numbers without independently verified geography/currency. It performs no network requests, updates no options/tables, and cannot publish or approve anything. The production gate remains unchanged.

## One real input needed

Ask a representative **ordinary consumer supermarket in Tehran** for a permitted, contemporaneous export covering the 12 pilot ingredients. A directly provided spreadsheet/CSV with documented permission is suitable; retailer-specific branded products are preferred. Do not use municipal rates, wholesale lists, price comparison websites, or promotional-only price lists. Do not invent missing metadata or use an address from a consumer account. Confirm regular shelf price and available stock with the originating seller. Fill the empty `retail-snapshot-template.csv` (duplicate a row for another real SKU). The row keys match the existing pilot, including `cream` meaning whipping cream, not breakfast cream. Keep the original export/evidence privately; the template in git contains no real price entries.

- `vendor_id`, `vendor_name`, `city`: one actual store/branch for the whole file; Tehran only.
- `product_id`: stable SKU or barcode, kept as text; one row per SKU. No duplicates, even if a duplicate says unavailable.
- `title`, `brand`: exact actual product/brand, not a guess. Capture pack quantity printed on the package; use `count`, `g`, `kg`, `ml`, or `l`; do not infer weight from volume.
- `currency`: explicit IRR or IRT. Write regular pack price without separators or discount. Selling price is optional and never substitutes for regular price.
- `stock_qty`: explicit nonnegative integral inventory; unknown stock is not in stock.
- `observed_at`: timestamp including timezone, e.g. YYYY-MM-DDTHH:MM:SS+03:30. Seven-day maximum age; future time rejected.
- `retail_price_confirmed`: true only when an actual ordinary consumer price (not discount/wholesale/minimum listing) has been verified. `evidence_ref`: private reference to the actual price/stock/title/quantity/store evidence. `permission_ref`: private reference to actual permission to use the retailer's data. A string in either field does not prove anything on its own.

## Run locally

```sh
python3 tests/retail-snapshot-preflight-test.py
python3 tools/retail-snapshot-preflight.py private-seller-export.csv > private-seller-check.json
```

Exit 2: missing, invalid or incomplete input. Exit 0: structurally complete for manual cross-check, **not approval**. Every output has `publication_allowed=false` and `independently_verified_ingredients=0`. The JSON includes private evidence references; keep it private. No real observations are fabricated. The empty template deliberately fails.

The next actual acceptance requires comparing the original seller evidence and permission, then running the existing PHP adapter and variant classification on matching real data (including ordinary vs specialty eggs, dairy type and product consistency) and verifying at least 12 ingredients. Unknown or conflicting products remain held. A generic authorized retailer feed must not be labeled as Digikala or Snapp Market; the active Digikala-specific proposal/approval contracts require explicit adaptation if that source is selected. Do not feed this preflight JSON straight into WordPress. The integration choice depends on the actual supplied file/source, not invented fields.

## Executed checks, 2026-12-30

12 local Python unit tests passed: regular rather than selling price, item count, Rial/Toman, gram/kilogram, millilitre/litre, Persian digits, missing evidence/currency/brand, malformed and missing regular price, stock/freshness/city, duplicate including out-of-stock, mixed vendor, incompatible quantity and units, complete synthetic coverage still not publishable, and bad header/oversize file. Empty template exits 2 with 12 rejected rows. No PHP runtime was available in this session; no PHP application changes were made or PHP/production tests claimed.

Independent search located a third-party historic listing for product 17729013 whose displayed Toman value is consistent with the live raw regular price divided by ten. This is corroboration only, not proof of seller geography, currency semantics or actual current stock. It is not an eligible price input: do not use it for Soodpaz proposals. No same-city, same-seller first-party evidence was obtained.
