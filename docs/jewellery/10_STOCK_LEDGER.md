# 10 — Stock ↔ ledger (finished jewellery gold)

**Invariant.** Per branch, at all times: Σ `fine_weight` of the items whose status is on hand (`in_stock`, `reserved`,
`transferring`, at their `shop_id`) == the ledger balance (fine grams) of `FINISHED_JEWELLERY_GOLD` (1220) for that branch
— and the same per purity code. The Reports stock page shows the difference (`09_REPORTS.md` §2); for data created through
the services it is zero. Proven by `tests/Feature/Inventory/StockLedgerTest.php`.

## Posting map (`App\Support\Inventory\StockService`)

Every journal: idempotency key `item:<id>:<event>[:<n>]`, source `('item', id)`, branch = the branch that holds the piece,
dated today (Asia/Dhaka), posted through `LedgerService::post` inside the SAME DB transaction as the stock change (a
refusal — lock date, inactive account … — rolls the stock change back), audited by `ledger.post` next to the
stock audit row. Gold lines carry the item's purity code, net weight and fine weight; money lines only when a cost is known.

| Event | Key | Gold | Money (if cost_price) |
|---|---|---|---|
| receive `source=opening` | `item:<id>:receive` | In 1220 / Out GOLD_CAPITAL (3050) | Dr INVENTORY_VALUATION / Cr OPENING_BALANCE_EQUITY |
| receive `source=purchase` | `item:<id>:receive` | In 1220 / Out GOLD_PURCHASED (4060) | Dr INVENTORY_VALUATION / Cr CASH/BANK/BKASH/NAGAD, or ACCOUNTS_PAYABLE[supplier] (`paid_with=credit`) |
| receive `source=karigar` (only `StockService::receiveFromKarigar`, called by KarigarService) | — | nothing: the karigar receipt journal already posted In 1220 / Out KARIGAR_GOLD | nothing (wage already Dr INVENTORY_VALUATION) |
| approved adjustment | `item:<id>:adjust:<adjId>` | same purity: fine/net difference In 1220 / Out GOLD_GAIN_LOSS (increase) or the reverse; purity change: old purity Out 1220 / In GOLD_GAIN_LOSS and new purity In 1220 / Out GOLD_GAIN_LOSS | cost difference: Dr INVENTORY_VALUATION / Cr OPENING_BALANCE_EQUITY (increase) or the reverse |
| write-off | `item:<id>:write_off` | Out 1220 / In WASTAGE_GOLD (5030) | Dr WASTAGE_GAIN_LOSS (5020) / Cr INVENTORY_VALUATION |
| sold / returned with reference `invoice` | — | nothing: the invoice journal (and the reversal on cancellation) owns it | nothing |
| sold / returned with any other reference | `item:<id>:sold|returned:<type>:<ref>` | Out/In 1220 against GOLD_SOLD (5040) | Dr/Cr COST_OF_GOODS_SOLD against INVENTORY_VALUATION |
| transfer accepted | `item:<id>:transfer_out:<t>` (origin branch) + `item:<id>:transfer_in:<t>` (destination) | origin: Out 1220 / In GOLD_IN_TRANSIT (1240); destination: Out 1240 / In 1220 | — |
| transfer request / reject / cancel, reserve / release, descriptive edit | — | nothing | — |

`receive` now requires `source` (`opening` | `purchase`); `paid_with` is required for a purchase with a cost and refused
otherwise; `credit` requires `supplier_party_id` (a supplier of this business). The HTTP form offers only opening/purchase;
`karigar` from a form is refused (`source` validation error).

## Decisions taken (please confirm)

1. **Transfers post at ACCEPTANCE, not at request.** A transferring piece still counts on the origin's shelf (`Item::ON_HAND`
   at `from_shop_id`), so moving its gold out at request time would break the per-branch invariant while in transit. Both
   journals (out of origin into 1240, out of 1240 into destination) are posted on acceptance; reject/cancel therefore
   have nothing to restore. 1240 nets to zero for the business after each acceptance.
2. **Adjustment cost difference against OPENING_BALANCE_EQUITY** (a correction of the recorded value, not a trade).
3. **Write-off gold to WASTAGE_GOLD**, cost to WASTAGE_GAIN_LOSS (money expense).
4. Chart: new system account `1240 GOLD_IN_TRANSIT` (asset, gold) — the chart now has 44 accounts. Existing businesses get
   it when `ChartOfAccounts::seedFor` runs again (idempotent).

## Open questions / known gaps

* **Cost in the audit log**: inventory audit rows never carry a cost, but the stock journal's own `ledger.post` audit row
  (sensitive) records the journal's money total, which for a receive / write-off equals the item's cost. Accept, or make
  `LedgerService::audit` omit `money_total` for `source_type = item`.
* Karigar `finished` lines received WITHOUT `to_stock` post gold into 1220 but create no item → a reconciliation
  difference (by design of the karigar module; either always stock them or post them to another account).
* Stock received before this change has no receive journal: a one-off backfill (opening journals per item, or one
  opening journal per branch/purity) is needed on live data; not done here.
* Opening gold with a partner: GOLD_CAPITAL lines are posted without a partner party.
* A purchase from a supplier on gold terms (SUPPLIER_GOLD_PAYABLE) is not offered; purchases are settled in money.
