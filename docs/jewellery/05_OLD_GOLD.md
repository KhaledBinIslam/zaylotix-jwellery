# 05 — Old gold (purchase and exchange)

Status: built and tested (see "Verification"). **The posting map has not been reviewed by an accountant — treat it as a proposal.** Open questions at the end.

## What exists

| Part | Where |
|---|---|
| Tables | `old_gold_transactions`, `old_gold_lines`, `old_gold_payments` (migration `2026_11_29_000500`) |
| Models | `App\Models\OldGoldTransaction`, `OldGoldLine`, `OldGoldPayment` (read-only guards) |
| Service | `App\Support\OldGold\OldGoldService` (`quote`, `purchase`, `journalFor`, `cancel`; exchange hooks `exchangeQuote`, `recordExchange`, `addExchangeTo`, `attachInvoiceJournal`, `cancelWithInvoice`) |
| Sales hook | `InvoiceService::quoteWithPayments / issue / journalFor / cancel` accept an optional `old_gold: {lines: [...]}` block |
| HTTP | `routes/modules/oldgold.php` (`app.oldGold.index|create|quote|store|show|print|cancel`), `OldGoldController`; `PosController` passes `old_gold` and an `oldGold` prop |
| Screens | `Pages/App/OldGold/{Index,Create,Show,Print}.vue`, shared `Components/oldgold/OldGoldLines.vue` (also on the POS page), strings `resources/js/lang/oldgold.js`, server messages `lang/{bn,en}/oldgold.php` |
| Tests | `tests/Feature/OldGold/*`, `tests/Feature/Tools/DumpOldGoldPropsTest.php`, `resources/js/__tests__/appOldGoldFromControllerProps.test.js` |

## Rules

- **Customer required.** Every transaction names an active customer of the business (`party_id`). An exchange uses the invoice's customer; a walk-in sale cannot take old gold.
- **Valuation (server only, exact Decimal).** Per piece: net = gross − stone; fine = net × fineness (5 dp, HALF_UP, once — same code as stock). Gross value = **net grams × current APPROVED rate per bhori of the piece's purity ÷ 11.664** (paisa, HALF_UP) — the same rule the sale price uses, because the rate of a purity is already the price of a bhori *of that purity* (multiplying the fine weight by it would count the purity twice). Deduction (khad) = gross value × deduction % (paisa, HALF_UP); value = gross value − deduction. No approved rate → refused, naming the purity. Floats refused.
- **Deduction %.** The shop's setting `oldgold.deduction_percent` (default 0; there is no settings screen for it yet). A typed per-piece % that differs from the shop's is "manual" and needs `oldgold.manage`; it is snapshotted with `deduction_source = manual`. Range [0, 100), at most 4 decimals.
- **Permissions.** `oldgold.view` reads; `oldgold.manage` buys, values (quote), cancels, and is required to take old gold in exchange at the POS (the catalogue labels it "Buy / exchange old gold"). Checked in the service, not only on routes.
- **Purchase payment.** The shop pays the full value at once: methods `cash, bank, cheque, bkash, nagad`; the sum must equal the value exactly (no partial payment / no payable to the customer).
- **Exchange.** Old-gold value counts toward `invoices.paid_total` (so `grand = paid + due` still holds); `invoice_payments` holds only money. Payments + old gold may not exceed the grand total (no change paid out by the invoice). One exchange row per invoice (`invoice_id` unique), numbered from the same OG sequence, `client_uuid = invoice-<id>`.
- **Idempotency.** `client_uuid` unique per business; resubmitting returns the stored row and posts nothing.
- **Numbers.** `OG-{branch id}-{6 digits}` from `document_counters` (type `old_gold`), locked in the same transaction — gapless.
- **Immutability.** Triggers (MySQL/MariaDB + SQLite, also raw SQL): no deletes; lines/payments never updated; a transaction accepts only the journal attach (NULL → id) and the one-time cancel. CHECKs: total = gross − deduction, total > 0, paid ≤ total, purchase ⇔ no invoice, exchange ⇔ invoice of the same branch and customer, line value = gross − deduction, fine > 0.
- **Atomicity.** One DB transaction (purchase: number, rows, journal, audit; exchange: inside the invoice's transaction).
- **Cancellation.** Purchase: `oldgold.manage`, reason, issuing branch, `LedgerService::reverse`. Exchange: only by cancelling the invoice; the invoice reversal already mirrors the old-gold lines and the exchange row gets the same `cancel_journal_id`.
- **Audit.** `oldgold.purchase`, `oldgold.exchange`, `oldgold.cancel` — all sensitive.

## Posting map

Purchase (own journal, key `old_gold:<id>:post`, source `old_gold/<id>`, branch = issuing branch):

| Dr/Cr | Account | Amount |
|---|---|---|
| Dr | `inventory_valuation` | total value |
| Cr | `cash_in_hand` / `bank` (bank+cheque) / `bkash` / `nagad` | each payment |
| Gold In | `old_gold_stock` (purity, net g, fine g) | per piece |
| Gold Out | `gold_purchased` (same) | per piece |

Exchange (added to the invoice journal `invoice:<id>:post`): Dr `inventory_valuation` = old-gold value (alongside the cash/receivable debits), and the same gold In/Out pair per piece. This mirrors the library's worked example (ChartOfAccountsTemplateTest scenario G).

## Open accounting questions — need an accountant

1. **Old gold valued into `inventory_valuation`** (the jewellery inventory account) rather than a separate old-gold money account; the value is the purchase cost, not market.
2. **Deduction** reduces the price paid; no gain is booked to `old_gold_gain_loss`. When the old gold is melted/refined, any difference between paid value and recovered value is not yet posted anywhere (no refining module).
3. **Gold side** debits fine gold into `old_gold_stock` and credits `gold_purchased` (income-type gold account); whether old gold should instead be tagged to the customer (`customer_gold_due`) or valued at fine 24K equivalents needs review.
4. **Valuation basis:** net × rate of the purity (see Rules). The brief said "fine × rate"; that would undervalue 22K by 8.3 % with this rate book. Confirm.
5. **Excess old gold on a sale** (old gold worth more than the invoice) is refused; paying the difference to the customer or crediting an advance is not implemented.
6. **No VAT** on old-gold purchases; no NBR treatment decided.
7. Purchase cash-out does not check the cash-in-hand balance.

## Verification

`php artisan test tests/Feature/OldGold` (20 tests). Three mutation checks were run by hand (gold Out to the wrong account; permission check removed; deduction rounded DOWN) — each made the suite fail, then was reverted.
