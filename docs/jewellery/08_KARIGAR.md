# 08 — Karigar / manufacturing (work orders)

Status: built. Code: `app/Support/Karigar/KarigarService.php` (the only writer), `app/Http/Controllers/App/{KarigarController,WorkOrderController}.php`,
`routes/modules/karigar.php`, migration `2026_11_29_000700_create_karigar_tables.php`, pages `Pages/App/Karigars/*`, `Pages/App/WorkOrders/*`,
tests `tests/Feature/Karigar/*`.

## Data

| table | what | mutability |
|---|---|---|
| `work_orders` | one job for one karigar (a party with `is_karigar`). Branch = `shop_id`, business = `business_id`, gapless number `WO-<branch>-000001` from `document_counters` (type `work_order`, prefix setting `karigar.number_prefix`). Snapshot: wage type `per_gram` / `per_piece` / `fixed` + value, allowed wastage %. | immutable except ONE close (open → completed / cancelled) that also stores the computed wastage, the over-limit flag and the closing journal (trigger) |
| `gold_issues` | gold handed over, one purity per row: purity code + fineness snapshot, weight, fine (DECIMAL 16,5), journal | append-only (trigger) |
| `gold_receipts` | what came back, per line: `finished` (optionally the stock item created for it), `scrap`, `returned_gold`; gross/stone/net/fine at the line's own purity; the issued purity it was made from (`source_purity_code`, `source_fineness`) and that purity's weight consumed (`source_weight`; NULL on rows before 2026-12-02 = same purity, same weight), journal | append-only |
| `karigar_wage_entries` | wages earned (`accrual`) and paid (`payment`) per order, journal | append-only |

Children are inserted only while the order is open (a wage payment also on a completed order). `client_uuid` makes every
write idempotent (order, issue, receive batch, payment). No balance is stored: gold with a karigar and wages owed come from the ledger.

## Postings

| operation | gold journal | money journal |
|---|---|---|
| issue | In `karigar_gold`[karigar] / Out `gold_stock` (weight + fine exactly as issued) | — |
| receive | per line In `finished_jewellery_gold` (finished) / `old_gold_stock` (scrap) / `gold_stock` (returned gold) at the line's purity (its net weight + fine), Out `karigar_gold`[karigar] at the SOURCE purity: the same FINE, and the source weight holding that fine (same purity: the line's own weight) | wage earned on the finished pieces: Dr `inventory_valuation` / Cr `karigar_payable`[karigar]. per_gram = rate × finished NET weight, per_piece = rate × pieces, half-up to paisa |
| complete | remaining fine per purity (issued − received) = wastage: In `wastage_gold` / Out `karigar_gold`[karigar] | fixed wage earned here: Dr `inventory_valuation` / Cr `karigar_payable` |
| pay wage | — | Dr `karigar_payable`[karigar] / Cr cash / bank / bKash / Nagad; never more than owed on the order |
| cancel | every issue journal reversed (gold back in stock) | — |

Hand check (tests): issue 50 g 24K; receive 49.5 g finished; complete → wastage 0.5 g = 1.0000 % (limit 2 %); wage 100 × 49.5 = 4,950.00.
Matches scenario F of `tests/Unit/Accounting/ChartOfAccountsTemplateTest.php` (there booked in one journal; here in receive + complete).

## Rules

- **Conservation is on FINE grams across purities.** Each received line consumes one issued purity (its source): given explicitly
  (`source_purity_id`), else the line's own purity if issued, else the only purity issued; with several issued purities and none
  of them the line's own, the source must be chosen. The line's fine may never exceed the fine still with the karigar in that
  source purity. A line may be of a LOWER purity than its source (karigar adds alloy: 24K → 22K); a higher one is refused (that
  would be refining). Alloy is not gold and is not booked anywhere; only fine gold moves. Source weight consumed = line fine ÷
  source fineness, half-up to 0.00001 g; the last consumption of a purity takes exactly what is left; otherwise the source weight
  is kept strictly below what is left so a fine remainder never sits on a zero weight.
- Hand fixtures (`tests/Feature/Karigar/KarigarKaratChangeTest.php`): (A) 24K 11.000 g issued → 22K piece 12.000 g, fine
  12 × 22/24 = 11.00000: In finished 22K 12.00000/11.00000, Out karigar 24K 11.00000/11.00000, alloy 1 g, wastage 0.
  (B) 24K 10.000 g → 22K piece 10.909 g, fine 9.99991666… → 9.99992: Out karigar 24K 9.99992; the 0.00008 g left becomes
  wastage at completion (0.0008 %).
- Wastage is computed at completion as the fine gold of the order still with the karigar; % = wastage ÷ issued fine (4 decimals, display).
  Over-limit test is exact without division: `wastage × 100 > allowed % × issued`. Exactly at the limit is NOT over.
- Over the limit is flagged (`wastage_over_limit`), never silently blocked: completion needs a `karigar.gold` user AND an explicit
  `accept_over_limit`; the completion audit row is sensitive and carries issued / wastage / % / limit.
- Allowed wastage %: the order's own value, else the shop setting `karigar.default_wastage_percent`; with neither the order is refused (no built-in default).
- Cancel only before anything was received or any wage booked; with gold issued it needs `karigar.gold`.
- Permissions (existing only): `karigar.view` read; `karigar.manage` karigars, create, pay, complete, cancel; `karigar.gold` issue / receive.
  Feature key `karigar`. Owner reads all branches; others their branch; another business → 404.
- Finished pieces "put into stock" go through `StockService::receive` in the same transaction with the received gross/stone; the
  stock item's net/fine must equal the receipt's (else the whole operation rolls back).

## Open accounting questions (need the accountant / owner)

1. **Wastage treatment.** Wastage is booked as gold expense (`wastage_gold`) at completion. Many shops instead charge the customer
   wastage on sale, or deduct over-limit wastage from the karigar's wage or hold the karigar liable for it in gold. Should over-limit
   wastage become a karigar receivable (gold or money) instead of an expense? Currently only flagged.
2. **Refining / scrap.** Scrap (filings, "khad") is put into `old_gold_stock` at the purity the karigar declares. Should it go to a
   separate "scrap awaiting refining" account, and how is the refiner's loss / charge booked when it is refined?
3. **Purity change.** Now modelled on fine grams (see Rules): the alloy the karigar adds is neither gold nor money in the books.
   Still open: is alloy supplied/charged by the karigar (a money cost to book, e.g. into the wage), and should a 24K→22K job's
   wage `per_gram` be on the finished 22K net weight (current) or on the gold issued?
4. **Wage accounting.** Wages are capitalised into `inventory_valuation` (cost of the finished jewellery) when earned. Should they be
   expensed instead (e.g. salary-and-wages), and should the wage also be written to the stock item's `cost_price`? Advances paid
   before work is received are not allowed yet — should they be (karigar advance account)?
5. **Valuation of finished stock.** `finished_jewellery_gold` holds the gold content; the gold's money cost stays where the stock
   gold was valued. Confirm that no money transfer between `gold_stock` value and `inventory_valuation` is wanted on issue/receive.
6. **Karigar staff login.** The `karigar` staff role (config/staff_roles.php) says "records limited to their own"; this module does not
   yet link a staff user to a karigar party, so such a user sees the branch's orders. Needs a user↔party link decision.
