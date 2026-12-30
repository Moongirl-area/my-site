# A2 — Intended-host connectivity checkpoint (2026-12-30)

**Transport gate: PASS. Data correctness and release gates: OPEN.**

With the product owner's explicit approval, a cPanel Track DNS lookup of `api.digikala.com` returned four IPv4 addresses. The account did not expose Terminal/SSH, so with separate explicit approval we created a temporary one-shot diagnostic using cPanel Cron Jobs and a unique private home-directory mkdir guard. No WordPress, database, public webroot, production app configuration, existing cron, prices, or recipe data were touched.

## Actual result

- Server: intended Soodpaz shared hosting account (not development machine).
- UTC execution time as recorded by the server: 2026-12-30 19:47:01.
- Endpoint: `https://api.digikala.com/fresh/v1/categories/birds-aggs/search/`.
- One bounded normal HTTPS GET, verification defaults intact, 5s connection timeout, 12s total timeout, 1.5 MB maximum response, identifiable Soodpaz user agent; no cookies, credentials, redirect following, bypass, or retries.
- curl exit code: **0**.
- HTTP status: **HTTP/2 200**.
- Content-Type: **application/json**.
- Response bytes: **101,546**.
- The optional inline JSON sanity check was **not executed successfully** because the host's default `php` is PHP-CGI rather than a CLI supporting `-r`. This is a harness issue, not an observed retailer error. No JSON validity, product count, regular price, currency, stock, brand or location claim is made. Raw response was not retained; it was automatically removed by the diagnostic.
- The generated result said DONE. The exact temporary Cron Job was deleted, the Cron Jobs list showed No Cron Jobs, and the private result directory was moved to cPanel Trash; verified absent from home directory. No ongoing work is scheduled.

## Next decision

The prior development-environment timeout is not representative of this host for this endpoint on this date. Do not treat HTTP 200 or the JSON media-type alone as proof of valid or representative market data. The source gate remains off; 0/12 independently verified live ingredients.

If permitted retailer data access can be established, run the isolated 12-ingredient pilot with the host's actual CLI PHP binary (the cPanel command example may identify it) or an equivalent bounded private parser that does not need PHP CLI inline execution. Validate the product structure, regular-price field, explicit unit/currency, stock, brand and geo evidence against the storefront. Do not publish any proposal before independent verification. If access stops, or the response cannot be verified, stop rather than bypass restrictions.

C2 is not authorized or ready. No app code change in this checkpoint.
