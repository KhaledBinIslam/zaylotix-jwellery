# Module 11 — Custom orders (কাস্টম অর্ডার)

A customer orders a piece to be made (design, desired purity, approximate weight, promised delivery date, photos), pays
advances (অগ্রিম) while it is made, and takes delivery (ডেলিভারি) through an ordinary POS invoice that spends the advance.

Feature key `custom_orders`; permissions `orders.view` (list, show, print, photos, customer lookup) and `orders.manage`
(take, advance, ready, deliver, cancel). Delivery also needs `pos.sell` (and `sales.credit` if a balance is left due),
checked by `InvoiceService` itself.

## Files

| Part | File |
|---|---|
| Migration | `database/migrations/2026_11_29_000800_create_custom_order_tables.php` |
| Models | `app/Models/CustomOrder.php`, `app/Models/CustomOrderPayment.php` |
| Service (only writer) | `app/Support/Orders/OrderService.php` |
| Controller / routes | `app/Http/Controllers/App/CustomOrderController.php`, `routes/modules/orders.php` |
| Pages | `resources/js/Pages/App/Orders/{Index,Create,Show,Print}.vue`, i18n `resources/js/lang/orders.js` |
| Server messages | `lang/bn/orders.php`, `lang/en/orders.php`, attributes in `lang/bn/validation.php` |
| Tests | `tests/Feature/Orders/*`, `tests/Feature/Tools/DumpOrdersPropsTest.php`, `resources/js/__tests__/appOrdersFromControllerProps.test.js` |

## Tables

* `custom_orders` — `shop_id` = branch, `business_id` = business root, `number` gapless per branch via `document_counters`
  (type `custom_order`, prefix setting `orders.number_prefix`, default `CO`: `CO-<branch>-000001`), `client_uuid` unique per
  business, customer `party_id` (required, an active customer), description, design notes, order date, promised date,
  desired purity, `weight_min`/`weight_max` (grams, DECIMAL(16,5)), the estimate snapshot (`rate_id`, `rate_per_bhori`,
  `estimate_min`, `estimate_max`), `photos` (JSON list of private `local`-disk paths under `custom-orders/<business>`),
  optional `work_order_id` (a karigar work order of the same business, not cancelled), then the transition columns:
  `ready_on/by`, `invoice_id` (unique), `advance_applied`, `delivered_on/by`, `cancel_journal_id`, `closed_on/by`, `close_reason`.
* `custom_order_payments` — `kind` advance | refund, `method` cash | bank | bkash | nagad, `amount > 0`, `journal_id`,
  `shop_id` = the branch that took / paid the money. Unique (`business_id`, `client_uuid`, `kind`).

Triggers (SQLite and MySQL): inserts must be `open`, weights positive and min <= max, branch inside the business, linked
work order in the same business; payments only on an order of the same business/customer, advances only while `open` or
`ready`, refunds only while `open`. No delete on either table; payments never update; an order update must keep every
creation column and be exactly one of **open -> ready**, **ready -> delivered** (invoice, advance_applied, delivered_on/by
set) or **open -> cancelled** (closed_on/by and reason set). The Eloquent models refuse the same.

## Posting map

| Operation | Journal |
|---|---|
| create | none (the estimate is information only) |
| receiveAdvance | Dr cash_in_hand / bank / bkash / nagad — Cr customer_advances [customer]; `withBranch` = the **acting** branch (an advance may be taken at any branch of the business) |
| markReady | none |
| deliver | the ordinary invoice journal of `InvoiceService::issue` for the order's customer, with a payment line `advance` = min(advance held for the order, invoice grand total) — i.e. Dr customer_advances [customer]; other payments as given; any rest Dr accounts_receivable (needs `sales.credit`) |
| cancel | if an advance is held: Dr customer_advances [customer] — Cr the chosen refund method, posted today |

All journals carry `source_type = custom_order`, `source_id` = order id, an idempotency key, and are posted in the same DB
transaction as the row they belong to (atomicity proven with the `OrderService::$afterJournal` hook).

### Decisions

* **Delivery reuses `InvoiceService` unchanged.** The existing `advance` payment method already debits the customer's
  advance account and checks the balance under a party row lock. No `order_id` pass-through was needed: the order stores
  `invoice_id` (unique) and the advance applied. `OrderService::deliver` refuses a user-supplied `advance` payment (it is
  added automatically) and refuses to link an invoice that was not created by this call (a reused uuid).
* **Cancellation = refund payment, not reversal.** The advance journals stay as history; a new refund journal pays the
  money back today through the method the cashier chooses. Reasons: the money really leaves the till today (a reversal
  would post the opposite of the original method, which may not be how it is paid back), and the advance may have been
  taken at another branch. The refund is refused if the customer's advance balance no longer covers it (the advance was
  spent at the POS on another sale). Only an **open** order can be cancelled; a ready order is the shop's finished stock.
* **Advance larger than the sale**: only up to the invoice total is applied; the rest stays on the customer's advance
  account (shown as "left with customer"), usable at the POS later. It is not refunded automatically.
* **Estimate** = weight x approved rate per bhori / 11.664, 2 decimals half-up, for `weight_min` and `weight_max`, at the
  acting branch's current approved rate for the chosen purity. Gold value only — making charge, wastage and VAT are not
  known for a design that does not exist yet. No rate or no purity -> no estimate (nothing invented). The final price is
  always the POS quote on the delivery day.

## Hand-computed test scenario (tests/Feature/Orders)

22K at 118,000 / bhori; order 10–12 g -> estimate 101,165.98 – 121,399.18. Advances 50,000 cash + 20,000 bKash -> customer
advances 70,000 credit. Ready; deliver piece22 (119,500.00): advance 70,000 applied, 49,500 cash -> due 0, customer advance
balance 0, cash in hand 99,500. Advance 150,000 on a 119,500 sale -> 119,500 applied, 30,500 left with customer. Cancel
with 55,000 held -> Dr customer advances 55,000 / Cr bank 55,000.

## Open accounting questions (for the accountant / owner)

1. Should an advance be **gold-rate protected** (customer pays at today's rate, i.e. a gold booking in fine grams) rather
   than a plain money deposit? Today it is money only (`customer_advances`).
2. Should a **cancellation fee / forfeit** be allowed (part of the advance kept as income, e.g. design work already done)?
   Today the full held advance is refunded.
3. Should **ready** orders be cancellable (piece goes into ordinary stock, advance refunded)? Today only open orders.
4. Should the advance left over after delivery be **refunded automatically** instead of staying on the customer's
   advance account?
5. Customer advances are one account per customer, not per order: an advance taken for this order can be spent at the
   POS on another sale. Should advances be ring-fenced per order (sub-ledger), or is the current refund-time check enough?
6. Should VAT be due on advances when received (some VAT regimes tax advance payments) rather than at the invoice?
