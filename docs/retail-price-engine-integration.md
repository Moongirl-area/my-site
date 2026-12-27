# Retail price engine — A1 integration checkpoint

Status: development branch only. Do not merge or deploy this checkpoint until the live-source pilot and end-to-end gates pass.

## Base and scope

- Main snapshot: `e5daf070d4f7da93b0eb3fa89c413678632119e2` (2026-12-27).
- Prior feature snapshot: `a934931e7e33604b3579dfca7e4b83d1cef4dbb4`.
- Stage 16 draft is applied selectively over the feature PHP modules and tests, then integrated on the main snapshot. The current main loader, pricing settings, user account, dashboard, recipe review, calculator, billing, and blog remain unchanged. The only modified existing main PHP file is `theme/inc/price-fetch.php`; the existing retail test fixture now supplies the required supermarket category marker.
- The legacy fetch job remains the current entry point. Its two defensive changes reject inconsistent explicit package counts and missing/non-supermarket category markers. Live coverage must be verified before release; conservative filters may reject products whose real payload lacks these fields.
- The new adapters, schema, run repository, observation/proposal pipeline, classification and invalidation prototypes are present for review. They are **not loaded by `functions.php` or registered as a new scheduled job**. Snapp Market remains disabled in the default registry. No schema migration, SQL install, or history/approval writer has been enabled. Invalidation transaction and fresh history installation remain test-only/blocked; do not activate them as part of this checkpoint.
- Main's existing proposal/approval and personal-price/recipe-review paths remain intact. No new public brand selector or public source presentation is implemented in A1.

## Validation

Local CLI tests using PHP 8.4.29 with PDO SQLite enabled and Node.js: 37 standalone test files passed (including 32 combined pricing-engine test files, the existing main review/costing, analytics, subscription, and JavaScript checks). The run-repository test passed 38 checks on in-memory SQLite. The standalone schema test passed its offline checks but explicitly skipped live MySQL/MariaDB integration. The WordPress-only sales-menu integration test was not run. No live retailer data, WordPress runtime, real MariaDB/MySQL write path, or production connection is verified here.

## Remaining roadmap

1. A2: verify real retail data with a small, read-only pilot: regular undiscounted price, package count/weight, currency, brand, availability and observed time. Source failures or uncertain data must never be treated as valid or published. Keep source proof for admin audit; a second authorized retail source is optional where available. Do not assume the sample category marker or endpoint is stable or available from the host.
2. B1–B3: connect the validated ingestion to the administrator proposal flow, protect prior suggestions from partial runs, maintain up to three valid brand choices, and preserve explicit user adoption and personal prices. Keep the existing safer approval path; decide separately whether the SQL history architecture is needed for the initial release. No automatic public price change.
3. C1–C2: perform a disposable WordPress/database integration test including failure, retry and concurrent execution; verify data scope, user regression, rollback and production release readiness. Only after the agreed release gate, publish from main.

Do not treat the number of earlier draft stages as evidence of live functionality.
