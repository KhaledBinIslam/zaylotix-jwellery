# 15 — Ornaments (imitation / fashion / jorowa jewellery, sold by the piece)

Many Bangladeshi shops sell gold jewellery **and** ornaments: imitation, fashion and jorowa pieces (bridal sets, chokers,
kundan, pearl mala, churi/bala, jhumka, tikli, nath, payel, rings…) that have **no gold weight** and are counted and sold
**by the piece**. This module adds them next to the gold stock, behind the feature key **`ornaments`**.

A business without the feature sees nothing new: no menu entry (`app.ornaments.index`, feature `ornaments`, perm
`inventory.view`), every `/app/ornaments*` route answers 403, the POS has no ornament section and refuses an
`ornaments` cart, the dashboard tile returns `[]`, and the report sections are `null` for a business that never had an
ornament product. A gold-only invoice posts exactly the journal it posted before (tested line by line).

## Data (migration `2026_12_13_000100_create_ornament_tables`)

| table | what | guards |
|---|---|---|
| `ornament_products` | business-wide catalogue: `code` (unique per business, never changes after creation), `barcode` (unique per business, default = code), `name_bn`, `name_en`, `category` (free text), `cost_price`, `sale_price` DECIMAL(16,2), `low_stock_level`, `is_active` | prices ≥ 0; business must be a main shop (insert/update triggers). Never deleted — deactivate. |
| `ornament_stocks` | one row per (product, branch): `quantity` INT and `value` DECIMAL(16,2) = the cost of exactly those pieces | `quantity >= 0`, `value >= 0`, branch and product inside the business (insert/update triggers on MySQL/MariaDB and SQLite). Written only by `OrnamentService`, always `SELECT … FOR UPDATE`. |
| `ornament_movements` | append-only stock ledger: `received`, `sold`, `returned`, `adjustment`, `transfer_out`, `transfer_in`; signed `qty_delta`, `qty_after`, `unit_cost`, signed `value_delta`, source / paid_with / supplier, reason, reference, journal id, user | no update / no delete triggers (`ornament_movements_no_update`, `…_no_delete`); type list; reason required for an adjustment; unique `(product, shop, type, reference_type, reference_id)` |
| `invoice_ornament_lines` | append-only snapshot of an invoice's ornament part: code, name, category, quantity, unit price, price source (`stored`/`manual`), subtotal, discount, taxable, VAT, line total, unit cost, cost total | no update / no delete triggers; same branch as the invoice; quantity > 0 |

All four are in `config/zaylotix.php` `history_tables`; the two append-only tables are in `immutable_triggers`, so
`zaylotix:integrity:verify` reports a dropped trigger (tested).

## Accounts

Two system accounts are added to `ChartOfAccountsTemplate` (46 accounts now):

| code | key | type | name |
|---|---|---|---|
| 1235 | `ornament_inventory` | asset, money | Ornament Inventory (at cost) / অর্নামেন্টস মজুদের মূল্য |
| 4015 | `sales_ornaments` | income, money | Sales - Ornaments / বিক্রয় - অর্নামেন্টস |

**Existing businesses** get them from the migration `2026_12_13_000101_seed_ornament_accounts_and_feature`, which runs
`ChartOfAccounts::seedFor()` for every business that has a chart (idempotent: adds only missing system accounts and never
touches a shop's own edits; it stops with an explicit error if a shop already used code 1235 or 4015 for its own account).
No migration seeds feature rows (a test guards this). Deploy = `php artisan migrate`; then in the Admin console add
the feature key `ornaments` (category `modules`, label অর্নামেন্টস / Ornaments) and grant it per shop. The demo command
creates the row itself when it is missing.

## Valuation: moving average, kept exact

Each stock row carries `value`, the cost of exactly its pieces. Taking `n` of `q` pieces takes `value × n / q` rounded
half-up to paisa; when the last pieces go they take **whatever value is left**. So Σ `ornament_stocks.value` of a business
always equals the ORNAMENT_INVENTORY balance (the Stock report shows the difference; tested to be 0, also after the demo).
Example: 2 at 10.00 + 1 at 10.01 = 30.01; selling them one by one costs 10.00, 10.01, 10.00.

## Postings (one balanced journal each; money only — ornaments have no gold lines)

| event | journal |
|---|---|
| receive, opening | Dr 1235 qty × unit cost / Cr 3040 Opening Balance Equity |
| receive, purchase | Dr 1235 / Cr cash, bank, bKash or Nagad; `credit` = Cr 2010 Accounts Payable tagged with the supplier (a supplier is then required) |
| adjustment, shortage | Dr 5190 Other Expenses / Cr 1235 at the moving-average cost of the pieces removed |
| adjustment, surplus | Dr 1235 / Cr 4070 Other Income at the product's catalogue cost |
| transfer between branches | **no journal** — 1235 is one business-wide account; the cost moves between the two stock rows |
| sale (inside the invoice journal) | Cr 4015 Sales - Ornaments = Σ line subtotals (before discount); discounts Dr 5200 together with the gold discounts (`invoice.discount_total`); VAT Cr 2040; then Dr 5010 COGS / Cr 1235 = Σ cost totals (a separate COGS line with memo `ornaments`) |
| cancellation | the invoice journal is reversed as before; each ornament line's pieces go back to the invoice's branch at the exact cost they left with (movement `returned`) |

Zero cost → no journal for that receive or adjustment (the movement is still written).

## Selling (POS / `InvoiceService`)

`InvoiceService::quote/issue` accept `ornaments: [{product_id, quantity, discount?, price?}]` next to `items`. One invoice can
carry gold items, ornament lines or both, with one payment flow, one customer ledger and one journal.

- Price = the product's stored `sale_price`. A manual `price` (per piece) needs `sales.discount`, like a manual gold rate;
  so does a discount. The server computes everything; the stale-total check (409 with the fresh quote) is unchanged.
- **VAT (exactly what is applied):** the shop's own VAT setting (`pricing.vat_rate`, exclusive). For an ornament line the
  taxable amount is always `subtotal − discount`, **whatever `pricing.vat_base` says** (`all`, `making_and_wastage` or
  `making_only`): an ornament has no gold value, so its whole price is treated as the taxable part. VAT is rounded to
  paisa with the shop's money rounding mode, per line. The shop's rounding step (e.g. to 10 taka) applies once to the
  whole invoice total, gold and ornaments together.
- Quantity must be in stock **at the acting branch**. The quote checks it; `issue()` re-checks it with the stock row
  locked `FOR UPDATE`, so two tills can never sell the same last piece (the second gets a validation error and nothing
  is posted; tested). The whole issue is one transaction (tested with a failure after the journal).
- A product may appear once per cart (increase its quantity instead); up to 100 lines per invoice in total.

## Screens (all Bangla by default, English available; phone first)

- **অর্নামেন্টস স্টক** (`/app/ornaments`): search by name / code / barcode, category filter, low-stock filter, include
  inactive; totals (products, pieces, value at cost — only for `inventory.manage` — and at sale price, low-stock count);
  server pagination (30 a page, one aggregate query for the totals) so it stays fast with thousands of products. Quantities
  are the acting branch's (switch branch to see another). Add product and receive stock open in sheets.
- **Product page**: this branch's quantity, stock per branch, movement history (paginated), receive / adjust (with reason,
  `inventory.adjust`) / send to branch (`inventory.transfer`) / edit in sheets.
- **Labels** (`barcode.print`): browser print with a Code 128 barcode, name, code and price. Not tested with any particular
  label printer; the page says so.
- **POS**: an "অর্নামেন্টস (পিস হিসেবে)" section (search, add, quantity, discount/price override with permission) only when
  the shop has the feature.
- **Invoice** screen and print (A4, 80 mm, 58 mm) show the ornament lines; the gold table is hidden on an ornaments-only invoice.
- **Reports**: Sales has an "অর্নামেন্টস বিক্রি" section (lines, pieces, discount, VAT, total, by category; CSV includes cost
  and margin); Stock has an "অর্নামেন্টস মজুদ" section (products, pieces, value at cost and at sale price by category,
  low stock) with the reconciliation of Σ stock value to the 1235 ledger balance for the whole business (for one branch no
  reconciliation is shown, because transfers move cost between branches without a journal).
- **Home**: tiles "অর্নামেন্টস মজুদ (পিস)", value at sale price, and (with `inventory.manage`) at cost; nothing when there
  is no feature or no piece.

Permissions are the existing keys: `inventory.view` (see), `inventory.manage` (catalogue, receive, see cost),
`inventory.adjust`, `inventory.transfer`, `barcode.print`, `pos.sell` (POS lookup), `sales.discount`. Every write checks the
permission and the feature again in `OrnamentService`, whatever the route says.

## Tests

`tests/Feature/Ornaments/*` — hand-computed fixtures: receive/adjust/transfer journals and values, idempotent receive,
moving average leaves no paisa behind, ornaments-only invoice journal, mixed invoice with VAT and rounding, gold-only journal
unchanged with the feature on and off, cancel restores pieces and cost, the second till loses the last pieces, the lock
re-checks quantity, atomic issue, stale total / manual price / permission, bad rows refused, three mutation checks, feature
off invisible and refused, permissions, isolation both ways, immutability triggers and CHECKs, integrity verifier, reports
and dashboard. Render tool: `tests/Feature/Tools/DumpOrnamentsPropsTest.php` + `resources/js/__tests__/appOrnamentsFromControllerProps.test.js`.

## Open accounting questions (for the owner's accountant)

1. **VAT on ornaments.** We apply the shop's single VAT rate to the full ornament price after discount. Imitation jewellery
   may carry a different VAT rate (and different SD) from gold jewellery under NBR rules; if the shop needs a separate
   rate, it should be a separate setting — not yet built.
2. **Adjustments**: shortages go to *Other Expenses* (5190) and surpluses to *Other Income* (4070). An accountant may want a
   dedicated "Ornament stock loss/(gain)" account.
3. **Surplus valuation** uses the product's catalogue cost (the latest purchase cost). Weighted average of the branch would
   be an alternative.
4. **Moving average** per (product, branch) — not FIFO. Fine for imitation goods; confirm for the books.
5. **Branch transfers post no journal.** If branch-level balance sheets are needed, transfers would need a pair of journals
   through an inter-branch account.
6. **Returns** are only full-invoice cancellations (as for gold). Partial returns / exchanges of ornaments are not built.
7. **Supplier purchases on credit** are tagged to Accounts Payable per supplier; there is no purchase invoice document
   (same as gold receives).
