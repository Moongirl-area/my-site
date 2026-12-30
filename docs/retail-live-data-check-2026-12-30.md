# A2 — live response check (2026-12-30)

## Result: HOLD — not approved for live publication

One bounded HTTPS request from the hosting environment, without credentials, cookies, or location overrides, to the public Digikala Fresh egg-category response. UTC timestamp: 2026-12-30 19:57:01. This was an isolated diagnostic only, not an import or collection run; no observations or proposals were written to production.

| Check | Observed |
| --- | --- |
| Curl exit / HTTP / content type | 0 / 200 / application/json |
| API status | 200 |
| Returned product rows | 20 |
| Rows with default variant | 7 |
| Rows with positive regular price | 7 |
| Rows with positive selling price | 7 |
| Rows marketable at product and variant level | 7 |
| Rows with explicit brand field detected | 0 |
| Rows with location field detected | 0 |
| Rows with verified city detected | 0 |
| Rows with explicit currency field detected | 0 |
| Rows with category marker detected | 20 |

The check confirms a real JSON response and separate regular and selling prices; one inspected sample had different values. It does not establish currency by independent evidence, geographic scope, brand identity (names may occur inside titles), or retail shelf-price agreement. A successful HTTP response is not evidence of source authorization or pricing suitability. The test was limited to one category, not a complete 12-item acceptance check. Do not infer verified city, currency or brand automatically from a missing field.

## Release decision

Keep the existing fail-closed validation and explicit approval workflow. No live deployment, source activation, or modification to existing public prices was performed. The public UI need not display retailer names; administrator-only provenance must remain intact. Verify applicable permissions independently before recurring collection. Next: obtain an authorized store-specific feed or sample export with verified city, explicit currency, undiscounted prices, availability, product identity, brand, and quantities; validate end-to-end and cross-check against actual retail sample prices before activation.

## Cleanup

One guarded temporary cron was created exclusively for this test. Completion marker DONE observed; temporary cron deleted and cPanel showed No Cron Jobs. Diagnostic directory was moved to Trash and verified absent from the active home directory. Raw response and temporary parser were removed within the diagnostic itself. No permanent job was installed.
