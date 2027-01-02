# Retail engine — general reference scope

## Intended behavior

- A general (non-city-certified) scope is now the default when
  `SP_RETAIL_REFERENCE_CITY` is not configured. General records explicitly
  record `scope=general` and `city=null`; they do not claim nationwide prices
  are identical or invent a verified city. Existing explicitly configured city
  scopes keep their strict matching.
- No change to the regular-price, eligible grocery category, availability,
  quantity/count and brand/variant requirements. Unit prices remain derived
  from the undiscounted pack price, never from a promotion.
- Raw evidence, source and retailer/brand information remain available for
  internal review, not in the public price-choice response. General references
  have a distinct, truthful public scope label. Prices already approved by an
  administrator are not overwritten by a partial or unsuccessful run.
- The current Fresh adapter converts IRR to IRT. Explicit conflicting or
  unsupported currency is rejected. Missing currency records a provisional
  source convention, not direct evidence. Approval of such observations is
  held unless the source's IRR convention has been independently verified and
  `SP_RETAIL_FRESH_IRR_CONFIRMED` is explicitly true. Do not set this flag based
  only on plausible numerical magnitude.

## Verified tests — 2026-12-31

An isolated synthetic bundle was copied to a private temporary directory
outside the site's web root on the existing hosting account. SHA-256 was
checked before extraction and the tests executed once using PHP 8.2.37 (CLI).
No network/data collection, live WordPress/database mutation or deployment was
performed by those tests. All seven test scripts finished with exit status 0:

| Test | Result |
| --- | --- |
| retail-approval-integration-test.php | 52 checks passed |
| retail-category-consistency-test.php | Passed |
| retail-count-consistency-test.php | Passed |
| retail-engine-integration-test.php | 132 checks passed |
| retail-general-scope-test.php | 196 checks passed |
| retail-prices-test.php | Passed |
| retail-recipe-store-test.php | 41 checks passed |

Additionally, local Node calculator tests passed 23 checks; all 12 Python
snapshot preflight tests passed. The modified WordPress C1 test fixture has
explicit IRR but was not run against a live WordPress/database environment in
this stage. The one-time hosting cron was removed and the temporary directory
moved to the host's trash; neither remained in the active location afterward.

## Operational release boundary

The production engine remains opt-in and off by default pending A2 source
validation. A previous read-only public payload sample lacked explicit
currency and independently verified geography. The new design removes
geography as a prerequisite for a general reference; it does not establish
currency semantics, data-use permission, stable access, coverage, or the
accuracy of actual prices. Do not activate recurring collection or publish
unverified prices. Verify the source, regular price, currency, quantity and
stock against actual retailer evidence first, then run an actual pilot and
review proposals before public activation. There is no paid service required
by this code. The earlier offline CSV preflight is a separate, stricter
Tehran-specific fallback and was not altered.
