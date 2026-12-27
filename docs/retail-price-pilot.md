# A2 — Retail source pilot (2026-12-27)

Status: **BLOCKED — independent live price verification remains outstanding.**
A1 base: `3ca8e8701d715c4aa3ed8e8a5f984ebdcb8a8081`.
No production changes, no new paid service, no price updates.

## Actual checks, separate from synthetic tests

- A direct HTTPS GET from the development environment to the existing Digikala Fresh
  egg category endpoint timed out (curl exit 28, HTTP 000, 0 response bytes).
  This does not establish that the endpoint is down on an Iranian host.
- The public Digikala Fresh storefront displayed a sign-in screen in the connected
  browser. No sign-in, address, or location permission was submitted.
- Therefore 0/12 ingredients have verified live, same-store regular prices;
  the remaining eleven HTTP pilot requests were not sent after the first network failure.
  No fallback aggregator prices were accepted.
- Snapp Market stays disabled pending a permitted, reliable supply of data. A
  shop-provided CSV/JSON can be evaluated as an alternative, with explicit
  freshness, shop, city, stock, currency and undiscounted price.
- A public page of Bamo Market in Arak (Kalleh whole milk, 1 L) displayed
  IRR 1,799,000 regular and IRR 1,763,020 discounted:
  [product page](https://bamomarket.com/7/productPage).
  This would be 179,900 toman per litre if confirmed, but is **not** an approved
  live observation: availability, observation timestamp and machine-readable
  access were not established. Do not treat this local store as national coverage.
  Third-party price histories and floor-price lists are not approved data sources.

## Running the isolated probe from an authorized test host

Use this branch in a separate checkout, not inside the public webroot.
PHP CLI 8.1+ and ext-curl, TLS trust store, and permitted access to the
retailer are required. No WordPress installation, database credentials,
or user data are needed. Do not run if the source does not permit the access.
From the checkout:

```sh
php tests/retail-pilot-test.php
php tools/retail-price-pilot.php --live > retail-pilot.json
```

The probe uses the existing 12 ingredient mappings and the exact A1 adapter.
It emits JSON for internal review: endpoint, HTTP status, receipt time,
response length/hash, accepted and rejected rows, raw price evidence,
product/variant IDs, normalized quantity/unit, brand candidate, supply status,
and unverified/unknown geographic evidence. It does not write to WordPress,
run cron, generate proposals, or insert prices. The bounded HTTPS request
does not follow redirects or perform the legacy fetcher's 307 cookie retry;
it stops on the first failure, including 403, 429, redirect, or malformed
response. This is intentionally a stricter independent diagnostic, not a
claim that the two transports are identical. No anti-bot circumvention.

The report distinguishes returned candidate ingredients from independently
verified ingredients, initialized to zero. A zero exit code only means all
12 queries returned readable responses with at least one candidate each;
exit 2 means incomplete probe; exit 1 means invalid invocation or missing
ext-curl. None replaces human review or constitutes release approval.

## Manual verification required before closing A2

Compare representative product/variant IDs from each successful ingredient
with the same seller, city/region, and time in the actual retailer storefront.
Never submit a personal delivery address to the probe.

Record, per sample: ingredient, product ID, variant ID, shop, city,
receipt time, verification time, title, brand, quantity and unit printed
on package, regular and selling prices, explicit raw currency, visible stock,
evidence reference, match/mismatch and reasoning. Confirm currency conversion
once and compare with the adapter's quantity and unit price. Mark missing
price/stock/city or mismatched offers as unverified, not available or
approved. Count unique verified brands (up to 2–3 only if evidence supports
them), ingredient coverage out of 12, and reasons for gaps. Do not publish
source-only evidence or price data with unconfirmed provenance.

## Offline verification

`tests/retail-pilot-test.php` has 27 passed checks on PHP 8.4 in the
development environment, using **synthetic** fixtures and an injected
transport. They exercise the 12-query mapping, full-precision package/count
conversion, regular vs sale price, brand evidence, unknown geography,
missing RRP and out-of-stock, empty results and failure stopping.
They do not prove retailer access or validate current API currency/schema.
The PHP ext-curl live transport itself has not been exercised in this
environment; the direct command-line curl request timed out.

## Remaining gate

Run the probe and manually cross-check in an authorized environment
with a verified retailer location and permission. Obtain a reliable
authorized alternative if Fresh cannot be verified. No auto-publication
until this gate is satisfied. With no source confirmed, B1 may be developed
in isolation against fixtures but cannot be certified end-to-end.
