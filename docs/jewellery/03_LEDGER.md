# 03 — Ledger persistence (money + fine-gold double entry)

Status: **DONE as a backend service** (no UI). Code: `app/Support/Ledger/*`, models `Account`, `Journal`, `JournalMoneyLine`, `JournalGoldLine`, migrations `2026_11_29_000100` / `000101`, command `zaylotix:ledger:verify`. Tests: `tests/Feature/Ledger/*`, `tests/Unit/Ledger/*`.

The pure library `app/Support/Accounting/*` defines what a valid journal is; this layer stores it and makes the **database** guarantee immutability and uniqueness.

## 1. Tables

| Table | Purpose | Key rules |
|---|---|---|
| `accounts` | chart of accounts per business (`shop_id` = business root) | UNIQUE(shop_id, code), UNIQUE(shop_id, system_key); type/unit CHECK (MySQL) or trigger (SQLite); **no self FK** (hierarchy = code prefix) so a never-used business's chart can be bulk-deleted |
| `journal_counters` | `last_number` per business, locked `FOR UPDATE` while posting | the only mutable ledger table; a rolled-back post releases its number → gapless |
| `journals` | header: number, accounting_date, posted_at(6), memo, source, idempotency_key, branch_id, reversal_of_id, created_by, impersonator_admin_id | UNIQUE(shop_id, number), UNIQUE(shop_id, idempotency_key), UNIQUE(reversal_of_id) |
| `journal_money_lines` | BDT, DECIMAL(16,2), side `D`/`C` | amount > 0 |
| `journal_gold_lines` | grams DECIMAL(16,5), direction `in`/`out`, purity **code** | weight > 0, fine > 0, fine <= weight (mirrors `GoldLine`) |

`party_type`/`party_id` on lines have no FK (parties live in another module). Party ids must be positive integers.

Immutability: BEFORE UPDATE/DELETE triggers on `journals` and both line tables (MySQL and SQLite). Value rules are CHECK constraints on MySQL and BEFORE INSERT triggers on SQLite (SQLite cannot add CHECK after CREATE; rows are never updated, so insert-time is equivalent). The Eloquent models refuse create/update/delete; only `LedgerService` writes (query builder).

## 2. How a module posts

```php
use App\Models\Account;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;

$acc = fn ($k) => Account::bySystemKey($k)->toRef();
$posted = app(\App\Support\Ledger\LedgerService::class)->post(
    JournalDraft::on($date, "Invoice #{$invoice->no}")
        ->withSource('invoice', $invoice->id)
        ->withIdempotencyKey("invoice:{$invoice->id}:post")
        ->withBranch(\App\Support\Tenancy::id())
        ->debit(...)->credit(...),
    auth()->id(),
);
```

Always pass `withBranch(Tenancy::id())` for branch-held events; `null` means "not branch specific".

### Worked examples (bhori = 11.664 g; 22K fine = weight × 22/24)

1. **Cash sale of an ornament with VAT** (price 100 000, VAT 5 000):
   Dr Cash 105 000 / Cr Sales 100 000 / Cr VAT payable 5 000; gold: Out of Finished jewellery 11.664 g 22K (fine 10.692) / In … the stock side that the inventory module chooses (e.g. Cost of goods via its own money journal). Money and gold each balance on their own.
2. **Customer gives old gold as part-payment** (tested in `PartyBalancesTest`): Dr Cash 65 000 + Dr Inventory valuation 40 000 / Cr Sales 100 000 + Cr VAT 5 000; gold: In Old gold stock 10.000 g 21K (fine 8.750), In Gold gain/loss 24K 1.942, Out Finished jewellery 11.664 g 22K (fine 10.692). Fine in = fine out = 10.692.
3. **Customer deposits gold**: In Old gold stock (or Gold stock) / Out Customer gold deposits **tagged with the customer** → the shop owes the customer that fine gold (liability, positive balance).
4. **Karigar receives gold for making**: In Gold with karigar **tagged with the karigar** / Out Gold stock. On return: Out Gold with karigar / In Finished jewellery + In Wastage gold for the shortfall.

Tag the party only on the party's own account line (receivable/payable/deposit/karigar), never on both sides.

### Idempotency key convention

`<module>:<id>:<event>` — e.g. `invoice:123:post`, `invoice:123:cancel`, `mortgage:9:interest:2026-03`. Re-posting the same key returns the stored journal if the content (date, memo, source, branch, reversal link, lines) is identical, otherwise `IdempotencyConflictException`. Two racing posts: the business's counter lock serialises them, and UNIQUE(shop_id, idempotency_key) is the final arbiter (the loser re-reads and returns/conflicts).

## 3. Reversal and lock date

- `reverse($journalOrId, $date, $reason)` posts the exact mirror (library `PostedJournal::reverse()`), re-checked against the **stored** original. Date >= original, same branch, a reason is required. A journal is reversed **once** (`AlreadyReversedException`, backed by UNIQUE(reversal_of_id)); reversing a reversal is allowed. A reversal may hit an account deactivated since.
- Lock date: shop setting `ledger.locked_through` = `'Y-m-d'` on the **main shop** (branches inherit). Any post or reversal dated on/before it is refused (`LedgerLockedException`); an invalid value refuses all posting until fixed. There is no bypass in code. Setting/moving the lock date needs a UI + permission + audit (not built).

## 4. Reading

`find`, `journals(asOf, from, branchId, chunkSize)` (generator, keyset by number), `trialBalance`, `periodTrialBalance`, `incomeStatement`, `balanceSheet`, `goldBalances` / `ByParty` / `ByPurity`, `partyBalances` (money per account and gold per account+purity, separate), `moneyStatement`, `goldStatement`. All return library value objects and are computed with SQL `SUM … GROUP BY`. `ReportsMatchLibraryTest` proves equality with the library over 230 generated journals (seeded), exact strings.

SQLite note: DECIMAL has REAL affinity there and PDO returns floats, so `LedgerSql` reads and sums integer minor units (`ROUND(x·10^scale)` per stored value, then bcmath). Exact for values < 9·10^13 BDT / 9·10^10 g per row. MySQL uses native exact DECIMAL.

## 5. Verification

`php artisan zaylotix:ledger:verify [--business=ID]` recomputes with raw SQL: per-journal balance (money and fine gold), >= 2 lines per kind, valid values, orphaned/mis-tenanted lines, unit mismatch, contiguous numbers + counter, branch belongs to the business, reversals (same business, date, branch, exact mirror). Exit 1 with precise messages.

## 6. Honest limits

- A DB user with DROP/TRUNCATE/ALTER can drop triggers or tables (TRUNCATE fires no trigger). Production must run with a restricted runtime user; migrations on a separate account. `ledger:verify` detects damage only after the fact; there is no hash chain on journals (the audit log has one and records every post).
- The instant of the draft is not stored: `accounting_date` (day) and `posted_at` (server time) are. Rehydrated journals carry the day at 00:00 Asia/Dhaka. `source_id` reads back as a string.
- `TrialBalance::fromTotals()` (library) does not carry the branch id, so reports filtered by branch return `branchId = null` on the object; the figures are filtered correctly.
- `journals()` takes the JournalFilter arguments (asOf, from, branch) rather than a JournalFilter object, because the library's JournalFilter is a static helper with no state.
- No fiscal-year closing entries, no lock-date UI/permission, no per-user posting permission inside the service (callers must check permissions).

## Stock events

Every stock-changing event of `StockService` posts its own journal to `FINISHED_JEWELLERY_GOLD` (receive, approved adjustment, write-off, transfer acceptance via `GOLD_IN_TRANSIT` 1240, non-invoice sale/return). Posting map, decisions and open questions: `10_STOCK_LEDGER.md`.

