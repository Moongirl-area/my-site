# A2 — Source verification recheck (2026-12-30)

**Status: BLOCKED; 0/12 ingredients independently verified for production.**

Preceding C1 commit: `b1526ac3981e133e493530226ced50e0d3d3287a`. This is an evidence/decision checkpoint only. No changes to application code, source gates, production, WP-Cron, price options, brands or personal recipes. No purchase, login, address/location permission, authenticated endpoint access, or paid service used.

## Checks actually performed

| Source | Result | Release decision |
|---|---|---|
| Digikala Fresh | The direct public product URL https://www.digikala.com/product/dkp-17729012/ was inaccessible to web retrieval. A normal browser navigation redirected to the supermarket SSO route, with no visible product quote. The older 2026-12-27 bounded endpoint probe timed out; no new API request was issued today. | Remains the preferred candidate if authorized host access and actual same-location data can be established. |
| Okala | https://www.okala.com/ web retrieval returned the storefront shell without prices; connected-browser attempt timed out. | No verified quote or automated data channel. |
| Snapp Market | https://snapp.market/ public web retrieval returned only the landing background. | Remains disabled; no authorized feed established. |
| Kando | https://021021.ir/index?c=14&p=1 listed implausibly low milk values (2,400/3,500 toman per litre); its other catalog contains similarly inconsistent values. | Reject: freshness/data quality not established. |
| Fazinoo | https://fazinoo.ir/ is a local storefront; a catalog page listed a 20-count egg pack as unavailable at an obsolete-looking value of 22,800 toman. | Reject that row; not a verified current benchmark. |
| Hekmat retail specialist | https://www.hekmatmeat.com/order/hekmatmeat provided indexed storefront product listings with quantities, displayed toman prices and availability indicators. | Illustrative arithmetic only. Not a representative supermarket; ordinary-price status, current inventory, exact city and permission for scheduled data not established. |
| Price comparison/history, municipal rates, discount campaigns | Various third-party pages surfaced in search. | Not an eligible source; never substitute these for ordinary supermarket retail prices. |

## Illustrative first-party listing audit, not approved data

The Hekmat page was retrieved today by the web service, not by a successful live retailer API request from the target host. Listing values have no independently confirmed observation time/regular price or exact seller geography. The word "add" is a storefront availability indicator, not independently verified stock. Examples:

| Ingredient | Brand / package | Displayed total (IRT) | Arithmetic (IRT) | Result |
|---|---|---:|---:|---|
| Egg | Telavang 20 count | 586,000 | 29,300/count | unverified |
| Egg | Telavang 15 count | 439,500 | 29,300/count | unverified |
| Egg | Telavang 10 count | 297,000 | 29,700/count | reject: unavailable |
| Egg | Parcheen farm/local 15 count | 735,000 | 49,000/count | reject from conventional-egg variant; not a comparable second brand |
| Butter | Calin animal butter 100 g | 139,000 | 1,390,000/kg | unverified |
| Cream | Kalleh plain cream 200 g | 149,000 | 745,000/kg | unverified |
| Yogurt | Seven full-fat 1.5 kg | 489,000 | 326,000/kg | unverified |

The total and unit arithmetic do not establish the ordinary undiscounted price. No row was sent to Soodpaz, no brand count/coverage credited. In particular, specialty and conventional eggs must not be pooled.

## Concrete next action — one authorized host verification

1. Obtain permission for the retailer's machine-readable data access and use a **separate non-public checkout** of the feature branch on a disposable/authorized test host with the same network region as Soodpaz, not a web-root script and not a change to production WordPress.
2. Ask the hosting provider if outbound HTTPS to the documented existing Fresh endpoint is reachable/permitted from the intended host. If yes, use the existing isolated probe:

   ```sh
   php tools/retail-price-pilot.php --live > retail-pilot.json
   ```

   Prerequisites and precise stopping rules in [retail-price-pilot.md](retail-price-pilot.md). No database connection, cron, credential or location submission by the script. A partial result or unverified geography is not a pass; first non-200/timeout/unrecognized response stops the probe.
3. Review a same-seller, same-city, same-time first-party sample for each of the 12 named pilot ingredients, verifying regular-price field, sales-price field, raw currency, actual stock, package size and brand. Confirm two or three brands only when legitimate comparable samples exist; no forced brand count.
4. If Fresh cannot be authorized or reached, seek a no-extra-fee authorized grocery POS export/feed instead (e.g. a representative chain/store in Tehran). An offline import/adapter is a separate implementation decision once a legitimate actual sample and recurring delivery are confirmed, not a new claim of live source availability.
5. Keep A2 open and source flags off if these conditions fail. C2 release signoff remains dependent on A2; do not bypass the gate or merge/deploy an unverified automated pricing source. Prior C1 browser/DB tests used synthetic data and cannot establish live coverage.

## Decision for the product owner

Authorize the read-only connectivity/pilot on a separate intended-host test checkout (permitted retailer access only), or provide an authorized retailer export/feed. No extra paid service assumed. If neither is possible, the only honest production choice is to retain the existing approved/manual reference mechanism and defer live supermarket automation. Do not advertise live supermarket prices until actually verified.
