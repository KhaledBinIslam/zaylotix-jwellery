# 07 — Gold mortgage (বন্ধক) module

Status: built and tested (feature tests + rendered pages). **Not legal advice; open questions at the end must be answered
by a Bangladesh lawyer and accountant before real use.**

## What it is

A customer pledges jewellery; the shop lends money (আসল) and charges interest (সুদ) until the customer redeems
(ছাড়ানো) by paying principal + interest. Terms can be renewed (নবায়ন) or extended (মেয়াদ বৃদ্ধি), principal can be
increased, and an unredeemed loan can be recorded as forfeited (বাজেয়াপ্ত).

## Design

* **The pure library decides every number.** `app/Support/Mortgage/*` (MortgageAccount, InterestPolicy, Statement,
  schedule) is unchanged. `App\Support\Mortgage\MortgageService` persists events and feeds them back into
  `MortgageAccount`; it never computes interest, allocation or payoff itself. A test proves that the statement rebuilt
  from stored events equals a live library account built from the same events (`test_stored_events_replay_equals_live_computation`).
* **Tables** (`database/migrations/2026_11_29_000600_create_mortgage_tables.php`)
  * `mortgages` — opening branch (`shop_id`), `business_id`, gapless `number` (document_counters type `mortgage`,
    prefix setting `mortgage.number_prefix`, default `BND`), customer, start, opening maturity, opening principal,
    **policy snapshot** (method, monthly rate % or fixed monthly amount, day count, allocation, capitalisation,
    minimum-charge days, grace days, rounding), payout method, snapshotted agreement/receipt wording, status
    `active|redeemed|forfeited|cancelled`, `client_uuid`, opening journal. Triggers: immutable except attaching the
    opening journal once and closing once; never deleted; capitalisation must be `none`.
  * `mortgage_items` — description, purity code + fineness snapshot, gross/stone/net/fine g (5 dp), appraised value,
    optional photo on the private `local` disk (`mortgages/<business>/…`, served only through `app.mortgages.photo`).
    Immutable.
  * `mortgage_events` — append-only (no update, no delete, insert only while the mortgage is active): `payment`,
    `interest_accrual`, `renewal`, `extension`, `principal_increase`, `redemption`, `forfeiture`, `cancellation`, with
    amount, principal part, interest part, date, reference, journal id. `accrual_key` UNIQUE makes accrual idempotent per
    mortgage + date; `client_uuid` UNIQUE per business makes every form submit idempotent.
* **No built-in legal defaults.** The create form is pre-filled only from the shop setting `mortgage.default_policy`
  (`method`, `monthly_rate_percent`, `fixed_monthly_amount`, `day_count`, `allocation`, `minimum_charge_days`,
  `grace_days`). If the shop has not set them the fields are empty and the server refuses a mortgage whose method, day
  count, allocation or rate is missing. Other settings: `mortgage.due_soon_days` (display only, default 7),
  `mortgage.agreement_text`, `mortgage.receipt_text` (printed verbatim; the app adds no clause). **There is no settings
  screen for these yet** (shared Settings module).
* **Dates.** Every operation carries a date: not in the future, not before the start or the latest stored event.
* **Branch.** Only the opening branch can change a mortgage (the pledge is physically there); the owner can read all
  branches, staff only the acting branch; another business gets 404.

## Posting map (money + fine gold, one journal per operation)

| Operation | Money | Gold (fine g, per item, party = customer) |
|---|---|---|
| open | Dr Mortgage loans receivable [customer] / Cr cash·bank·bKash·Nagad | In Pledged items held / Out Pledged items obligation (memo) |
| accrue through D | Dr Mortgage interest receivable [customer] / Cr Mortgage interest income — amount = library `interestAccrued(D)` − interest already booked | — |
| pay | (accrues to D first) Dr cash… / Cr interest receivable (library interest part) / Cr loans receivable (library principal part) | — |
| increase principal | (accrues first) Dr loans receivable / Cr cash… | — |
| renew / extend | (accrues first) no journal | — |
| redeem | amount must equal library `totalPayableToRedeem(D)` to the paisa; as pay | Out held / In obligation (memo released) |
| forfeit | (accrues first; only on/after current maturity; reason required) Dr Jewellery inventory valuation (principal + interest due) / Cr loans receivable / Cr interest receivable | memo released; In Old gold stock / Out Fine gold acquired |
| cancel (perm `mortgage.edit`) | only while no event other than accruals exists: every accrual journal and the opening journal are reversed | reversed |

A payment that would settle everything is refused (use redeem, so the gold is released); an overpayment is refused
(library `OverpaymentException`). Capitalisation (interest on interest) is refused at open and by trigger, so it never
happens implicitly.

### Forfeiture — what is and is NOT implemented
Only the bookkeeping above. **Not implemented:** notice to the borrower, waiting periods, public auction, valuation at
market, refund of any surplus over the debt to the customer, recovery of a shortfall, VAT on disposal. The pledge is
carried at the amount of the debt (principal + booked interest), not at market value.

## Permissions and feature
Routes `routes/modules/mortgage.php`, all behind feature `mortgage`:
`mortgage.view` index/show/statement/print/photo · `mortgage.manage` create/store/pay/accrue/increase/forfeit ·
`mortgage.redeem` renew/redeem · `mortgage.edit` cancel. **The super admin must create/grant the feature key
`mortgage` to a business** (the nav entry `app.mortgages.index` is gated on it).

## Tests
`tests/Feature/Mortgage/MortgageServiceTest.php`, `MortgageHttpTest.php`; render tool
`tests/Feature/Tools/DumpMortgagePropsTest.php` + `resources/js/__tests__/appMortgageFromControllerProps.test.js`.

## Open legal / accounting questions (for a Bangladesh lawyer and accountant)
1. Is a jeweller allowed to lend against pledged gold at all, and under what licence (Money Lenders Act 1940 /
   Bengal Money-Lenders Act, Microcredit Regulatory Authority, Bangladesh Bank rules)? Is registration required?
2. Interest ceilings: is there a maximum rate (per month / per year) for this kind of lending? Must the annual rate be
   disclosed on the receipt? Is a minimum-interest period lawful?
3. Is interest on unpaid interest (capitalisation) permitted? (Currently refused.)
4. Forfeiture / auction: required notice period and form, whether a public auction is mandatory, who may value the
   gold, whether surplus must be returned to the borrower and how a shortfall is recovered.
5. Stamp duty on the pledge agreement; what the agreement must contain (wording is the shop's own text).
6. Tax: is mortgage interest income subject to VAT / turnover tax; withholding; VAT on sale of forfeited gold.
7. Accounting: should forfeited gold be recognised at debt amount (current), at market value with gain/loss, or held
   for sale separately? Should interest be accrued daily/monthly or only when received (cash basis)? Provisioning for
   doubtful loans when the gold value falls below the debt.
8. Record retention period for pledge records and customer identity (NID) requirements.
