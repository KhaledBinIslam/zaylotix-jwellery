# 14 — Demo account (`zaylotix:demo:create`)

A way for the owner (or a salesperson) to try every module on realistic-looking data **without touching any real
business**. Everything it creates is **sample data**: names start with "ডেমো" / "Demo", rates carry the note
"ডেমো রেট, বাজারদর নয়", and the shop app shows a permanent banner "ডেমো অ্যাকাউন্ট — নমুনা তথ্য, বাজারদর নয়"
("Demo account — sample data, not market rates").

## How to run

```
php artisan zaylotix:demo:create --owner-phone=01700000000 --months=6 --force
```

| option | default | meaning |
|---|---|---|
| `--owner-phone` | `01700000000` | sign-in phone of the demo owner; must not be used by any shop or user |
| `--months` | `6` | subscription length (start today, expiry today + N months) |
| `--force` | off | skip the confirmation; without it the command asks (and refuses when not interactive) |

At the end it prints the sign-in URL (`/login`) and, **once**, the generated passwords of the owner and the three
staff (≥ 16 characters, checked against `PasswordPolicy`). They are stored only as hashes — never in a log, audit row
or setting. Write them down when they are shown.

## Safety

- Runs behind `DatabaseGuard` (refuses an unapproved database, exactly like `zaylotix:install`).
- Refuses when a demo business already exists (`account_type = demo` and `settings.demo.is_demo = true`), printing
  its name, exit code 1.
- Refuses when the phone is already used.
- **There is no `--replace` / delete.** Invoices, journals, stock movements, old gold, mortgages, karigar and order
  history are append-only (database triggers), so a demo with history cannot be deleted. To retire it, **deactivate**
  the shop from the Admin console (status inactive). To get a fresh one, create it with another `--owner-phone`
  after deactivating — the second run still refuses while the first is marked demo, so an administrator must change
  the old shop's `account_type` from `demo` first (that does not touch its history).
- Works through `Tenancy::set()` on the new business only and the real services; no other business is read or written.
  Everything runs in one database transaction: any failure leaves nothing behind.

## What is created

- Business "ডেমো জুয়েলার্স" / "Demo Jewellers (sample data)" + one branch, `account_type = demo`, plan `trial`,
  no fee, staff limit 5; settings `demo.is_demo = true`, VAT 5 % on everything rounded to 10 taka (a demo setting,
  labelled in `demo.vat_note`), old-gold deduction 5 %, stock adjustments need approval.
- Feature catalogue rows `mortgage`, `karigar`, `custom_orders` (category `modules`) created if missing; every active
  feature granted to the shop and the branch.
- Owner "ডেমো মালিক" and staff from the presets salesperson, cashier, accountant (`config/staff_roles.php`).
- Rates for 24K/22K/21K/18K entered by the owner 42, 28, 14 and 1 day(s) ago (22K 116,000 → 118,000 per bhori; sample).
- 8 customers (two with a birthday and two with an anniversary in the next 30 days, one also a supplier),
  2 suppliers, 2 karigars.
- 40 stock pieces over 8 categories and 4 purities (24 opening, 16 purchased for cash/bank/credit; two with stones);
  4 transferred to the branch and accepted; one more transfer left pending; one weight adjustment left pending.
- Opening cash/bank/bKash and a raw-gold purchase (manual journals), two brought-forward customer dues, collections,
  one gold deposit; khata entries (rent, salary, utilities, other, income) and a day close (counted = book).
- Karigar: one order issued 20 g 22K, received 19.8 g into stock, completed (wastage 1 % within 2 %), part-paid wage;
  one open order with gold issued.
- Mortgages: one active with interest accrued, one redeemed at the exact payoff.
- 16 invoices: cash, bKash, card, Nagad, bank, split cash + bKash, discounts, one on credit (part collected later),
  one with an old-gold exchange, one cancelled, one at the branch; two issued by the salesperson.
- 3 old-gold purchases; 2 custom orders (one open with an advance, one delivered against its advance).
- 3 halkhata reminders logged with channel `copied` — **nothing is ever sent**.

### Dates

Steps whose service accepts an accounting date are spread over the last ~6 weeks (rates, openings, collections,
manual journals, khata, karigar steps, mortgages, custom-order advances). Stock receipts, invoices and old-gold
purchases have no date input in their services, so they are dated **today**. The clock is never faked
(`Carbon::setTestNow` is not used), so no immutability rule or date check is bypassed.

## Excluded from stats

Admin revenue / subscription statistics use `Shop::paidAccounts()` (`account_type = paid`), so the demo never counts.

## Guarantees (tested in `tests/Feature/Demo/DemoCreateCommandTest.php`)

`zaylotix:ledger:verify` and `zaylotix:integrity:verify` exit 0; trial balance and balance sheet balance; stock fine
grams equal the `FINISHED_JEWELLERY_GOLD` ledger balance for the business and for each branch (Reports reconciliation
difference 0); the banner prop `shop.is_demo` is true for the demo and false for a normal business; another business is
unchanged; the printed passwords sign in, pass `PasswordPolicy` and appear in no log or audit row; a run without
`--force` and a second run are refused.
