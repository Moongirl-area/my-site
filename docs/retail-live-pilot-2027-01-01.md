# Retail A2 live-payload pilot and reference-type policy — 2027-01-01

## Stage 1: real source and currency inspection

The existing Fresh public-facing JSON routes were inspected read-only for the
12 configured pilot ingredients. All 12 returned status 200, 226 product
records in total, 116 marked marketable with a positive regular price.
That count is **before** ingredient, quantity, category, brand and variant
screening. A batch-capture timestamp was recorded at 2027-01-01 23:03:09
Asia/Tehran; individual requests occurred shortly before that timestamp.
No customer address or account data is recorded.

The first-party supermarket display uses a Toman icon. The following exact
SKU/title and price comparisons established the source's IRR convention in
this sample, including a real promotion:

| Product ID | Package | JSON regular IRR | JSON selling IRR | UI regular IRT | UI selling IRT |
| --- | --- | ---: | ---: | ---: | ---: |
| 1717277 | Chin Chin tomato paste 700 g | 3289000 | 3289000 | 328900 | 328900 |
| 16081147 | Ben Mano 2-in-1 coffee mix 24 x 16 g | 12644000 | 9694300 | 1264400 | 969430 |

The second SKU establishes the discount conversion convention only; it is
not an eligible price input for sugar or coffee. A brown sugar listing and
frying oil listing also matched the 10:1 conversion (2808000/280800 and
6045100/604510). The raw payload did not explicitly declare currency; the
independent UI comparisons do not make each row explicit IRR. The production
flag has **not** been changed.

Two notable raw marketable listings (IDs 17729013 and 13082569) displayed
unavailable on their consumer product pages during the investigation.
Because product availability depends on the actual store context, both IDs
were held in the pilot without fabricating an unavailable raw record or
copying the current user's delivery location. General reference is not a
guarantee of availability in every location. Long-term access, seller-stock
coverage and permission for recurring data use remain unverified.

## Stage 2: actual engine replay

The reduced public product snapshot was replayed in an isolated directory on
the existing host under PHP 8.2.37 CLI. Only fields relevant to the engine were
retained; no real WordPress database, user options or network calls were
used. Input SHA-256:
`4f3f9ebb80127e45f2530d4de1b22630182bcbcd563ba77325939d6ea73b36ae`.

The first pass validated **4/12** candidates (egg, flour, chicken,
tomato paste). Six ingredients had multiple incompatible variants and two had
no eligible price. The operator approved an administrator-configurable
reference-type policy for those six ingredients, with exact compatibility
matching and no substitution when the selected type is unavailable.

The updated engine rejects severe cross-brand outliers symmetrically
(above 3x or below one-third of the median for 3+ brands). With only
two brands more than 3x apart, both are held. For an extreme removal,
two or more other agreeing brands must remain, and the aggregate is
recomputed. In the live case, a raw 200 ml milk listing implied
2,600,000 IRT/L, which was held; the remaining three brands produced an
ordinary full-fat milk reference of 224,500 IRT/L. The raw price is not
asserted to be incorrect, only incompatible with a trustworthy reference.

The administrator may change exact types for milk, animal butter, liquid
oil, Iranian rice, white cheese and yogurt in a separate protected form.
New jobs record the policy, and mismatching policy blocks old proposals
and public fresh options while preserving approved/manual prices. Existing
single-type ingredients retain the old procedure. The chosen defaults are
full-fat milk, animal butter (salt unspecified), cooking oil, ordinary
Iranian rice, white cheese, and plain full-fat yogurt.

### Results after the correction (same input replay)

| Ingredient | Structural candidate | IRT per catalog unit | Recommended brands |
| --- | --- | ---: | ---: |
| Egg | Valid | 29,300 per each | 1 |
| Milk | Valid | 224,500 per L | 3 |
| Butter | Valid | 1,500,000 per kg | 3 |
| Whipping cream | Held — no marketable product | — | — |
| Flour | Valid | 208,567 per kg | 2 |
| White sugar | Held — only brown sugar / sweetener marketable | — | — |
| Cooking oil | Held — configured type not found | — | — |
| Iranian rice | Valid | 480,000 per kg | 1 |
| White cheese | Valid | 629,419 per kg | 2 |
| Plain full-fat yogurt | Held — configured type not found | — | — |
| Whole chicken | Valid | 589,167 per kg (frozen; no recognized brand) | 0 |
| Tomato paste | Valid | 440,491 per kg | 3 |

**8/12** passed the isolated candidate validator. No price was published.
These numbers are dated test observations, not price recommendations for
production. The remaining four cannot be filled by unrelated products or
guesses; try the strictly matching query or an eligible additional retailer
with permission. Oil and yogurt alternatives may be selected deliberately
in admin, but never silently substituted for the default.

## Executed verification

The seven PHP regression scripts on the existing host all returned exit
code 0 after the reference policy correction: approval 52 checks, engine
132 checks, general scope and policy 289 checks, recipe routes and costing
41 checks, category, count, and retail price checks passed. The actual
payload replay exited 0 (completed audit; not a release verdict).
23 JS tests and 12 Python offline preflight tests passed.
One-time cron jobs removed; private temporary directories moved to trash,
verified absent from active paths. No additional paid infrastructure.

The new CLI tool `tools/retail-pilot-audit.php` takes an actual private
capture with exact query metadata, operator UI reconciliation and explicit
known availability conflicts. It reports structural candidates only; its
publication flag is always false. The capture itself is not committed.
The production deployment gate remains OFF. A new actual run, retailer
collection permission/access validation and administrator review are required
before public activation.
