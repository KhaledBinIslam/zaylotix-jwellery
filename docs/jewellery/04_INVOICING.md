# 04 — Jewellery POS and invoicing

Status: built and tested (see "Verification"). **The posting map below has not been reviewed by an accountant. Treat it as a proposal until one has signed it off.** The open questions are listed at the end.

## What exists

| Part | Where |
|---|---|
| Tables | `document_counters`, `invoices`, `invoice_lines`, `invoice_payments` (migrations `2026_11_29_000400`, `000401`) |
| Models | `App\Models\Invoice`, `InvoiceLine`, `InvoicePayment` (read-only guards) |
| Service | `App\Support\Sales\InvoiceService` (`quote`, `quoteWithPayments`, `issue`, `cancel`, `journalFor`), `StaleQuoteException` |
| HTTP | `routes/modules/pos.php`, `PosController`, `InvoiceController` |
| Screens | `Pages/App/Pos/Index.vue`, `Pages/App/Invoices/{Index,Show,Print}.vue`, strings in `resources/js/lang/pos.js`, server messages in `lang/{bn,en}/sales.php` |
| Tests | `tests/Feature/Sales/*`, `tests/Feature/Tools/DumpSalesPropsTest.php`, `resources/js/__tests__/appSalesFromControllerProps.test.js` |

## Rules

- **Tenancy.** An invoice belongs to the issuing branch (`shop_id` = acting branch, `business_id` = root). It can only sell items held IN STOCK by the acting branch (`in_stock`; reserved items are not sold by the POS). Customers are business-wide. The owner reads every branch's invoices; other users only their acting branch's. Another business's invoice is a 404.
- **Pricing.** Only the server prices. Each line uses the current APPROVED rate of its purity for the branch (`RateBook::current`), or a manual rate per bhori. No rate → refusal naming the purity, never a guess. The item's making / wastage / stone charge, an optional fixed line discount, and the shop's VAT policy (`ShopPricing::taxPolicy`) go through `GoldPriceCalculator`. Lines are priced to the paisa with the shop's rounding mode and **no** step; the shop's rounding step (`pricing.round_step`) is applied once to the invoice total, and the difference is `round_off`.
- **Stale quotes.** `issue()` re-prices inside its transaction; if `expected_total` differs from the new grand total it throws `StaleQuoteException` (HTTP 409 with the fresh quote). Nothing is written.
- **Permissions.** `pos.sell` to sell; `sales.discount` for any line discount OR manual rate; `sales.credit` for any due; `sales.view` to read; `sales.cancel` to cancel. They are checked in the service, not only on the route.
- **Payments.** Methods `cash, bank, card, cheque, bkash, nagad, advance`. Sum ≤ grand total. Due = grand − paid, so due ≥ 0. A due needs a customer AND `sales.credit` — a walk-in must pay in full. `advance` needs a customer and at most their current CUSTOMER_ADVANCES balance (the party row is locked FOR UPDATE so two sales cannot spend the same advance).
- **Idempotency.** `client_uuid` is unique per business; the same uuid returns the stored invoice and posts nothing. The POS screen keeps the same uuid after a network error (unknown outcome) and takes a new one after a 422 (nothing was posted).
- **Numbers.** `{prefix}-{branch id}-{6-digit sequence}`, e.g. `INV-7-000042`; prefix from setting `invoicing.number_prefix` (A–Z/0–9 only, default `INV`). Sequence per branch from `document_counters`, locked FOR UPDATE in the same transaction — a rolled-back invoice gives its number back (gapless).
- **Immutability.** Invoices, lines and payments cannot be deleted; lines and payments cannot be updated. An invoice row accepts exactly two updates (DB trigger, also for raw SQL): attaching its journal once (NULL → id, inside the issuing transaction) and the one-time cancellation (posted → cancelled with all cancel columns set, nothing else changed).
- **Atomicity.** One `DB::transaction`: re-price, checks, number, invoice, lines (`StockService::markSold(item, 'invoice', id)`), payments, journal, audit. A failure anywhere leaves no invoice, no journal, no stock movement and the items in stock (tested by forcing a failure after the journal).
- **Cancellation.** Full only, with a reason, from the issuing branch: `LedgerService::reverse` of the invoice journal (lock date rules are the ledger's), every item back via `StockService::markReturned`, cancel columns set once, one sensitive audit row.
- **Print.** From the stored snapshot only. Shop name, address, phone, TIN, BIN, trade licence and footer are printed exactly as stored on the shop (branch value, else the main shop's) — no format validation. A4, 80 mm and 58 mm layouts are CSS only and use the browser's print dialog; **no printer has been tested**. A keyboard-wedge barcode scanner just types into the search box; **no scanner has been tested**.

## Posting map (ONE journal per invoice, idempotency key `invoice:<id>:post`, source `invoice/<id>`, branch = issuing branch)

Money:

| Dr / Cr | Account (system key) | Amount |
|---|---|---|
| Dr | `cash_in_hand` | cash payments |
| Dr | `bank` | bank + card + cheque payments |
| Dr | `bkash` / `nagad` | those payments |
| Dr | `customer_advances` [customer] | advance used |
| Dr | `accounts_receivable` [customer] | due |
| Dr | `discounts_given` | Σ line discounts |
| Dr / Cr | `rounding` | round-off (Dr when negative, Cr when positive) |
| Cr | `sales_gold_jewellery` | Σ (gold value + wastage value + stone charge) |
| Cr | `making_charge_income` | Σ making charge |
| Cr | `vat_payable` | Σ line VAT |
| Dr | `cost_of_goods_sold` | Σ cost price of lines whose item HAS a cost price |
| Cr | `inventory_valuation` | same amount |

Balance: payments + due = grand = subtotal − discount + tax + round_off, so Dr = Cr exactly (tested with hand-computed figures).

Fine gold (per line, purity code of the line, net grams and the item's stored fine grams): **Out** of `finished_jewellery_gold`, **In** to `gold_sold`. The fine grams equal the stock snapshot that leaves stock (tested).

Cancellation posts the exact mirror (`LedgerService::reverse`); the pair nets every account to zero in money and gold (tested).

## Open accounting questions — need an accountant's review

1. **Inventory valuation only for items with a cost.** COGS / `inventory_valuation` is posted only for lines whose item carries a `cost_price`. Receiving stock does not yet post anything to `inventory_valuation` (there is no purchase module), so that account will run negative until purchases are posted. Items without a cost produce no COGS at all, so gross margin is overstated for them.
2. **VAT base.** VAT is computed per line by the shop's chosen base (`pricing.vat_base`: all / making+wastage / making only) on the discounted amount, exclusive. Whether this matches the shop's NBR obligations (and whether VAT should be inclusive, on the gold value, or at a reduced rate for gold) is not decided here.
3. **Discount shown gross.** Sales and making income are credited at their full (pre-discount) amounts and the discount is a separate debit to `discounts_given`. The alternative (crediting income net of discount, split proportionally between gold and making) is not implemented.
4. **Stone charge** is credited to `sales_gold_jewellery`, not a separate stone-sales account.
5. **Round-off** goes to the `rounding` expense account in both directions.
6. **Card payments** are debited to `bank` at the gross amount; card fees/settlement are not modelled.
7. **Credit limit.** `parties.credit_limit` is not enforced by the POS.
