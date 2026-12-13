# 14 — Demo account (`zaylotix:demo:create`)

A way for the owner (or a salesperson) to try every module on realistic-looking data **without touching any real
business**. Everything it creates is **sample data**: names start with "ডেমো" / "Demo", rates carry the note
"ডেমো রেট, বাজারদর নয়", and the shop app shows a permanent banner "ডেমো অ্যাকাউন্ট — নমুনা তথ্য, বাজারদর নয়"
("Demo account — sample data, not market rates").

## How to run

```
php artisan zaylotix:demo:create --owner-phone=01700000000 --months=6 --force
php artisan zaylotix:demo:create --name="Jorowa House (ডেমো)" --name-en="Jorowa House (demo)" --owner-phone=01700000001 --force
php artisan zaylotix:demo:create --name="New Zarif (ডেমো)" --name-en="New Zarif (demo)" --owner-phone=01700000002 --force
```

Several demo businesses can exist side by side (one per prospective shop). Each is a separate business with its own
data; nothing is shared.

| option | default | meaning |
|---|---|---|
| `--name` | `ডেমো জুয়েলার্স` | shop name in Bangla; "(ডেমো)" is appended when the name does not contain ডেমো |
| `--name-en` | `Demo Jewellers (sample data)`, or the Bangla name when `--name` is given | shop name in English; "(demo)" appended when missing |
| `--owner-phone` | `01700000000` | sign-in phone of the demo owner; must not be used by any shop or user |
| `--months` | `6` | subscription length (start today, expiry today + N months) |
| `--force` | off | skip the confirmation; without it the command asks (and refuses when not interactive) |
| `--scale` | `100` | hidden testing aid: percent (1–100) of the large sample to create. Leave it at 100 for a real demo. |

At the end it prints the sign-in URL (`/login`) and, **once**, the generated passwords of the owner and the three
staff (≥ 16 characters, checked against `PasswordPolicy`). They are stored only as hashes — never in a log, audit row
or setting. Write them down when they are shown.

## Safety

- Runs behind `DatabaseGuard` (refuses an unapproved database, exactly like `zaylotix:install`).
- Refuses when a demo business **with the same name** already exists (`account_type = demo`, `settings.demo.is_demo =
  true`), printing its name (and INCOMPLETE if an earlier run failed part-way), exit code 1. Demos with different names
  are allowed.
- Refuses when the phone is already used.
- **There is no `--replace` / delete.** Invoices, journals, stock movements, old gold, mortgages, karigar and order
  history are append-only (database triggers), so a demo with history cannot be deleted. To retire it, **deactivate**
  the shop from the Admin console (status inactive). To get a fresh one, deactivate the old one and create a new one with
  another `--owner-phone` and another `--name`.
- Works through `Tenancy::set()` on the new business only and the real services; no other business is read or written.
- **Transactions.** The business, people and the base sample run in ONE transaction (a failure there leaves nothing).
  The large sample (≈210 gold pieces, ≈300 ornament products, ornament invoices) then runs in short transactions of 25
  steps each, printing progress, so MariaDB never has to hold one transaction for minutes. The shop carries
  `settings.demo.complete = false` until the very end, then `true`.
- **If a run fails in the large sample**, the command says so (exit code 1): `The demo business … was created, but the
  large sample did not finish`. Everything that finished is consistent (each step posted balanced journals), but the
  sample is partial. What to do: deactivate that shop in the Admin console and run again with another `--owner-phone`
  and `--name`. A second run with the same name is refused and shows the old one as INCOMPLETE.
- Memory stays low: only ids are kept between chunks; no `proc_open` is needed. On SQLite (developer PC) one full demo
  takes about 25 seconds; on shared hosting with MariaDB expect a few minutes.

## What is created

- Business "ডেমো জুয়েলার্স" / "Demo Jewellers (sample data)" + one branch, `account_type = demo`, plan `trial`,
  no fee, staff limit 5; settings `demo.is_demo = true`, VAT 5 % on everything rounded to 10 taka (a demo setting,
  labelled in `demo.vat_note`), old-gold deduction 5 %, stock adjustments need approval.
- Feature catalogue rows `mortgage`, `karigar`, `custom_orders`, `ornaments` (category `modules`) created if missing;
  every active feature granted to the shop and the branch.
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
- **Large sample** (docs/jewellery/15_ORNAMENTS.md for ornaments):
  - ≈210 more gold pieces (rings, haar/necklaces, bangles, chains, earrings, pendants, bracelets, nose pins, bridal sets;
    22K/21K/18K; realistic weights from 0.3 g nose pins to 90 g bridal sets; some with stones; ¼ bought from the two
    suppliers for cash/bank/credit, the rest opening stock) — about 250 pieces in all.
  - 300 ornament products in 15 categories (ব্রাইডাল সেট, চোকার, জড়োয়া হার, কুন্দন সেট, মুক্তার মালা, চুড়ি, বালা, ঝুমকা,
    কানের দুল, টিকলি, নথ, পায়েল, আংটি, ব্রেসলেট, টায়রা ও সিঁথি) with Bangla names, sample sale prices (100 – 12,000
    taka) and cost at 58 % of the sale price, 2–27 pieces each (≈4,500 pieces), low-stock level 5 (so some are low);
    ⅕ bought for cash/bank/bKash/credit, the rest opening stock.
  - 6 ornament products sent to the branch (3 pieces each).
  - 24 more invoices with ornaments: cash/bKash/card/Nagad/bank, walk-in and named customers, some with two products,
    some with a discount, mixed gold + ornament invoices, one on credit, one cancelled, one at the branch.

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
difference 0); ornament stock value equals the `ORNAMENT_INVENTORY` balance; the default volumes (≥ 240 pieces, 300
ornament products, > 3,000 ornament pieces, ≥ 20 ornament invoices including a mixed one); two demos side by side stay
isolated; a failure in the large sample leaves `demo.complete = false` and is reported; the banner prop `shop.is_demo` is true for the demo and false for a normal business; another business is
unchanged; the printed passwords sign in, pass `PasswordPolicy` and appear in no log or audit row; a run without
`--force` and a second run are refused.

## Sample pictures

Demo creation gives every gold piece and ornament a sample picture (`App\Support\Media\DemoPhotos`, files and sources in `resources/demo-photos/`: public-domain photographs, not any shop's products). For demos created earlier run `php artisan zaylotix:demo:photos`; it only touches demo businesses and only products without a picture. Real shops add their own pictures from the item or ornament page.
