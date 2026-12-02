# Module 9 — Reports and the owner dashboard

Read-only. Every figure is an exact decimal string computed on the server from stored rows; nothing is a float, nothing
is rounded, nothing is computed in the browser. Money is shown to 2 decimals (paisa), grams to 5 decimals.
SQL sums go through `App\Support\Ledger\LedgerSql` (`App\Support\Reports\Exact` wraps it): exact DECIMAL on MySQL,
integer minor units on SQLite. Every row in every report carries the id of the document (invoice, old-gold
transaction, item, mortgage, customer) and/or the journal it came from, and the page links to it.

Code: `app/Support/Reports/*` (one class per report + `ReportScope` + `CsvExport`), `app/Http/Controllers/App/ReportController.php`,
`routes/modules/reports.php`, pages `resources/js/Pages/App/Reports/*.vue` (frame `Components/reports/ReportShell.vue`),
strings `resources/js/lang/reports.js`, `lang/{bn,en}/reports.php`. Tests `tests/Feature/Reports/*`.

## Access and scope

| Route | Name | Gate |
|---|---|---|
| `GET /app/reports` | `app.reports.index` | `reports.view` |
| `GET /app/reports/{sales,stock,dues,old-gold,daily}` | `app.reports.{sales,stock,dues,oldGold,daily}` | `reports.view` |
| `GET /app/reports/mortgage` | `app.reports.mortgage` | `reports.view` + business feature `mortgage` |
| `GET /app/reports/…/export` | `app.reports.<key>.export` | `reports.view` + `reports.export` (+ `mortgage` feature for the mortgage export), throttled 30/min, audited |

`ReportScope` resolves the request:

* **Period** `from`, `to` — inclusive calendar days (`Y-m-d`, Asia/Dhaka). Default: `to` = today, `from` = the 1st of the month of `to`.
  `from > to` or an invalid date is a validation error; at most 400 days per request.
  The daily summary takes `date` (= from = to).
* **Branch** — the owner may pass `branch=<id>` of any branch of the business, or nothing (= the whole business). Anyone
  else always gets the branch they act for; asking for another branch is **403**. A branch id that is not part of this
  business is **404** (also for the owner — another business's branch does not exist for us).
* Every query filters `business_id = <root>` and `shop_id IN (<branches in scope>)` explicitly. Ledger figures use the
  ledger's own branch filter (`journals.branch_id`); with no branch chosen they include every journal of the business
  (including journals with no branch, e.g. party opening balances).

## 1. Sales report (`SalesReport`)

Set: invoices with `issue_date` in [from, to] issued by a branch in scope.

* **POSTED invoices** make every figure. **CANCELLED** invoices (status as of now — an invoice issued in the period and
  cancelled later counts as cancelled) are excluded and listed apart with their reversal journal and reason, with their
  own totals.
* `totals`: count; sums of the stored invoice columns `subtotal`, `discount_total` (discounts given), `tax_total`
  (**VAT collected**), `round_off` (signed), `grand_total`, `paid_total`, `due_total`.
  Identity per invoice (DB-enforced at issue): grand = subtotal − discount + VAT + round-off = paid + due.
* `by_day` (issue_date), `by_salesperson` (`invoices.created_by`, the user who issued it), `by_branch`: the same sums.
* `by_category` (snapshot `invoice_lines.category`) and `by_purity` (snapshot `purity_code`): number of lines, net and fine
  grams, line discount, line VAT and `line_total` of the lines of posted invoices. Line totals add up to the invoices'
  totals **before** the invoice-level round-off (e.g. 190,854.30 lines vs 190,850.00 grand total with −4.30 round-off).
* Drill-down: each invoice row links to the invoice and its journal; each cancelled row to its reversal journal.

## 2. Stock report (`StockReport`)

* **In stock** = items whose status is on hand (`in_stock`, `reserved`, `transferring`) **now**, held by a branch in scope.
  Item status is current state, so this section is always "as of today" (`as_of`) whatever the period.
  `totals`, `by_branch`, `by_category`, `by_purity`: piece count, Σ `net_weight`, Σ `fine_weight` (the fine weight
  snapshotted on the item).
* **Ageing**: days in stock = calendar days from the date the item row was created (received) to today; buckets
  0–30, 31–90, 91–180, 181–365, over 365 days. `oldest`: the 25 oldest pieces, each linked to the item.
* **Sold in the period**: lines of POSTED invoices issued in [from, to] by a branch in scope — count, net and fine grams,
  in total and per purity.
* **Reconciliation to the ledger**: stock fine grams (item rows) vs the balance of `FINISHED_JEWELLERY_GOLD` (1220) in
  fine grams (`LedgerService::goldBalancesByPurity`, through today, same branch filter), per purity code and in total.
  `difference = stock − ledger`. It is **shown, never hidden or forced to zero**, and the page marks it.
  Since every stock-changing event posts its own journal (receive, approved adjustment, write-off, transfer acceptance,
  non-invoice sale/return; the invoice and its cancellation reversal post sales) — see `10_STOCK_LEDGER.md` — data created
  through the services reconciles to a zero difference per branch and per purity. A non-zero difference now means a
  manual journal on 1220, a karigar "finished" receipt NOT taken into stock, or data that predates the stock journals.

## 3. Customer dues (`DuesReport`)

As of `to` (only `to` matters; the page sends from = to).

* **Money**: ledger lines on `ACCOUNTS_RECEIVABLE` with party type customer, journals dated ≤ `to` (branch filter when a
  branch is chosen). **Gold**: lines on `CUSTOMER_GOLD_DUE`, fine grams (`in` raises the due, `out` lowers it).
* **FIFO ageing**: per customer, lines in date/journal order; every credit (payment, settlement) clears the oldest open
  debit first; a credit larger than everything open is carried and absorbs the next debits. What remains open is aged by
  the days from its journal date to `to`, in the same five buckets as stock.
* A customer is listed only when something is still open (balance > 0). `balance` = Σ open amounts = the customer's
  ledger balance on that account. `oldest_date` / `oldest_journal_id` = the oldest open debit (linked).

## 4. Mortgage (`MortgageReport`) — only with the `mortgage` feature

* Loans with status `active`, opened (start_date) on or before `as_of`, by a branch in scope; `as_of = min(to, today)`.
* For each, `MortgageService::statement(loan, as_of, dueSoonDays)` from the mortgage library: `principal_outstanding`,
  `interest_due`, `payable` (= total payable to redeem), current maturity, days to maturity and status
  `active | due_soon | matured | overdue` (due-soon window = the shop's `mortgage.due_soon_days`, default 7).
* Totals = exact sums of the rows; `attention` = rows that are due soon, matured or overdue. Rows link to the loan.

## 5. Old gold (`OldGoldReport`)

Set: `old_gold_transactions` with `txn_date` in [from, to] by a branch in scope. POSTED make the figures; CANCELLED are
listed apart.

* `totals` and `by_type` (`purchase` = bought for money, `exchange` = taken as part-payment on an invoice): count,
  Σ `gross_value`, Σ `deduction_total` (khad), Σ `total_value`, Σ `paid_total` (money paid to the customer; purchases).
* `by_purity`: lines of posted transactions — count, net and fine grams, Σ line `value`.
* Rows link to the transaction, its invoice (exchange) and its journal.

## 6. Daily summary (`DailyReport`)

One day `date` for the branches in scope.

* **Sales**: posted invoices issued that day — count, grand total, VAT, discount, paid, due; and the count of cancelled
  invoices of that day.
* **Sales receipts by method**: `invoice_payments` of those posted invoices grouped by method (cash, bank, card, cheque,
  bKash, Nagad, advance).
* **Cash and bank** (cash in hand, bank, bKash, Nagad): from the ledger — opening = balance through the previous day,
  receipts = debits on the day, payments = credits on the day, closing = opening + receipts − payments.
  **Closing cash** = closing of cash in hand. Every cash/bank line of the day is listed with its journal (linked).
* **Expenses**: movement (debit − credit) on the day of the khata expense accounts (rent, salary, utilities, other).
* **Old gold**: posted old-gold transactions of the day — count, total value, paid, fine grams.

## CSV export (`CsvExport`)

* Needs `reports.export`; audited as `reports.export` (sensitive) with the report, period and branch.
* UTF-8 with a byte-order mark (Excel opens Bangla correctly), RFC-4180 quoting, CRLF line ends. First lines: report,
  period, branch; then one `[section]` per table with its header row.
* Values are the same exact strings as on screen (no thousands separators, no rounding, no floats — a float cell throws).
* **Formula-injection safe**: a cell beginning with `=`, `+`, `-`, `@`, tab or CR gets a leading `'`. This includes
  negative numbers (`-4.30` → `'-4.30`); the digits are unchanged.

## Owner dashboard tiles

Providers registered in `config('zaylotix.dashboard_providers')`; each returns `[]` when there is nothing real to show.
The owner sees the whole business, anyone else their acting branch.

| Provider | Permission | Tiles |
|---|---|---|
| `SalesWidgets` | `sales.view` | `sales.month`: Σ `grand_total` of POSTED invoices issued from the 1st of this month to today, with the count |
| `StockWidgets` | `inventory.view` | `stock.fine` (Σ fine grams on hand, net grams in the sub-line), `stock.count` (pieces on hand); `stock.slow` = pieces on hand received more than 180 days ago — only when there are any |
| `MortgageWidgets` | `mortgage.view` + feature | `mortgage.outstanding` (Σ principal outstanding of active loans as of today, with the count), `mortgage.interest` (Σ interest due); `mortgage.late` = loans matured or overdue — only when there are any |
