<?php

namespace App\Support\Ledger;

use App\Support\Accounting\AccountRef;
use App\Support\Accounting\GoldBalance;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\TrialBalanceRow;
use App\Support\Math\Decimal;
use DateTimeImmutable;

/**
 * Everything one party (customer, supplier, karigar …) stands at, from the database. MONEY and GOLD are two
 * separate results and are never added together: a customer can owe the shop money while the shop owes the
 * same customer gold.
 *
 *  money  one TrialBalanceRow per money account the party has lines on: debit/credit totals and balance() on
 *         the account's NORMAL side (receivable asset: positive = the party owes the shop; payable / advance
 *         liability: positive = the shop owes the party). Same figure as PartyLedger::moneyStatement()'s
 *         closing balance.
 *  gold   one GoldBalance per (gold account, purity): in/out weight and fine grams; balanceWeight()/
 *         balanceFine() are on the account's normal side, as GoldBalances::byPurity() with that account and
 *         party. Example: 2 bhori (23.328 g 22K) lent and 1 bhori returned on "Customer gold due"
 *         => balanceWeight 11.664 g, balanceFine 10.692 g still due from the customer.
 */
final readonly class PartyBalances
{
    /**
     * @param  list<TrialBalanceRow>  $money  ordered by account code
     * @param  list<GoldBalance>  $gold  ordered by account code, then purity
     */
    public function __construct(
        public PartyRef $party,
        public ?DateTimeImmutable $asOf,
        public array $money,
        public array $gold,
    ) {
    }

    /** Money balance on one account, on its normal side; zero when the party has no lines there. */
    public function moneyBalance(AccountRef|int|string $account): Decimal
    {
        $key = $account instanceof AccountRef ? $account->key() : (string) $account;
        foreach ($this->money as $row) {
            if ($row->account->key() === $key) {
                return $row->balance();
            }
        }

        return Decimal::zero();
    }

    /** Fine grams on one gold account (normal side), for one purity or summed over all purities. */
    public function goldFine(AccountRef|int|string $account, ?string $purity = null): Decimal
    {
        return $this->goldSum($account, $purity, static fn (GoldBalance $b): Decimal => $b->balanceFine());
    }

    /** Net weight in grams on one gold account (normal side). Only meaningful for ONE purity, so it is required. */
    public function goldWeight(AccountRef|int|string $account, string $purity): Decimal
    {
        return $this->goldSum($account, $purity, static fn (GoldBalance $b): Decimal => $b->balanceWeight());
    }

    /** @param callable(GoldBalance): Decimal $pick */
    private function goldSum(AccountRef|int|string $account, ?string $purity, callable $pick): Decimal
    {
        $key = $account instanceof AccountRef ? $account->key() : (string) $account;
        $purity = $purity === null ? null : strtoupper(trim($purity));
        $total = Decimal::zero();

        foreach ($this->gold as $row) {
            if ($row->account?->key() === $key && ($purity === null || $row->purity === $purity)) {
                $total = $total->add($pick($row));
            }
        }

        return $total;
    }
}
