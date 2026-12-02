<?php

namespace App\Support\Ledger;

use Illuminate\Support\Facades\DB;

/**
 * Re-checks the stored books FROM THE ROWS, with SQL — independently of the accounting library and of
 * LedgerService — so damage done outside the application (a dropped trigger, a hand-edited row) is found:
 *
 *   - every journal balances: money SUM(D) = SUM(C); gold SUM(fine in) = SUM(fine out)
 *   - every journal has lines, and each kind present has at least two lines
 *   - every value is valid: amount > 0, side D/C, direction in/out, 0 < fine <= weight
 *   - no orphaned line: its journal exists, belongs to the same business, its account exists in that business
 *     and has the line's unit (money line on a money account, gold line on a gold account)
 *   - journal numbers per business are exactly 1..n and journal_counters.last_number = n
 *   - journals are stamped with a business ROOT and a branch of that business (or none)
 *   - every reversal points at a journal of the same business, is dated on/after it, has the same branch and
 *     mirrors its lines exactly (same account, party, amount/weights, memo; opposite side/direction)
 */
final class LedgerVerifier
{
    /**
     * @return array{ok: bool, failures: list<string>, counts: array{businesses: int, journals: int, money_lines: int, gold_lines: int, reversals: int}}
     */
    public static function verify(?int $businessId = null): array
    {
        $failures = [];
        $counts = ['businesses' => 0, 'journals' => 0, 'money_lines' => 0, 'gold_lines' => 0, 'reversals' => 0];

        self::checkImmutabilityTriggers($failures);
        self::checkOrphans($businessId, $failures);
        self::checkValues($businessId, $failures);

        foreach (self::businesses($businessId) as $root) {
            $counts['businesses']++;
            $counts['journals'] += (int) DB::scalar('SELECT COUNT(*) FROM journals WHERE shop_id = ?', [$root]);
            $counts['money_lines'] += (int) DB::scalar('SELECT COUNT(*) FROM journal_money_lines WHERE shop_id = ?', [$root]);
            $counts['gold_lines'] += (int) DB::scalar('SELECT COUNT(*) FROM journal_gold_lines WHERE shop_id = ?', [$root]);
            $counts['reversals'] += (int) DB::scalar('SELECT COUNT(*) FROM journals WHERE shop_id = ? AND reversal_of_id IS NOT NULL', [$root]);

            self::checkTenancy($root, $failures);
            self::checkNumbering($root, $failures);
            self::checkBalance($root, $failures);
            self::checkReversals($root, $failures);
        }

        return ['ok' => $failures === [], 'failures' => $failures, 'counts' => $counts];
    }

    /**
     * The books are only append-only while the database triggers exist. A restore made with a user that cannot see
     * triggers, or a DROP TRIGGER, silently removes that protection — so their presence is part of the check.
     *
     * @param  list<string>  $failures
     */
    private static function checkImmutabilityTriggers(array &$failures): void
    {
        $driver = DB::connection()->getDriverName();
        $found = match ($driver) {
            'sqlite' => array_map(static fn ($r) => $r->name, DB::select("SELECT name FROM sqlite_master WHERE type = 'trigger'")),
            default => array_map(static fn ($r) => $r->TRIGGER_NAME ?? $r->trigger_name, DB::select('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()')),
        };

        foreach (['journals', 'journal_money_lines', 'journal_gold_lines'] as $table) {
            foreach (['no_update', 'no_delete'] as $kind) {
                if (! in_array("{$table}_{$kind}", $found, true)) {
                    $failures[] = "The append-only trigger {$table}_{$kind} is missing: {$table} can be edited or deleted. Restore it (re-run the migration's trigger statements) before trusting these books.";
                }
            }
        }
    }

    /** @return list<int> business roots that have ledger rows (or just the requested one) */
    private static function businesses(?int $businessId): array
    {
        if ($businessId !== null) {
            return [$businessId];
        }

        $ids = DB::select('SELECT shop_id FROM journals UNION SELECT shop_id FROM journal_counters UNION SELECT shop_id FROM journal_money_lines UNION SELECT shop_id FROM journal_gold_lines');
        $ids = array_map(static fn (object $r): int => (int) $r->shop_id, $ids);
        sort($ids);

        return array_values(array_unique($ids));
    }

    /** @param list<string> $failures */
    private static function checkOrphans(?int $businessId, array &$failures): void
    {
        foreach (['journal_money_lines' => 'money', 'journal_gold_lines' => 'gold'] as $table => $unit) {
            $scope = $businessId === null ? '' : ' AND l.shop_id = '.(int) $businessId;

            foreach (DB::select("SELECT l.id, l.journal_id FROM {$table} l LEFT JOIN journals j ON j.id = l.journal_id WHERE j.id IS NULL{$scope}") as $r) {
                $failures[] = "{$table} line {$r->id} is orphaned: journal id {$r->journal_id} does not exist.";
            }
            foreach (DB::select("SELECT l.id, l.shop_id, j.number, j.shop_id AS journal_shop FROM {$table} l JOIN journals j ON j.id = l.journal_id WHERE l.shop_id <> j.shop_id{$scope}") as $r) {
                $failures[] = "{$table} line {$r->id} is stamped with business {$r->shop_id} but its journal #{$r->number} belongs to business {$r->journal_shop}.";
            }
            foreach (DB::select("SELECT l.id, l.account_id, l.shop_id FROM {$table} l LEFT JOIN accounts a ON a.id = l.account_id WHERE (a.id IS NULL OR a.shop_id <> l.shop_id){$scope}") as $r) {
                $failures[] = "{$table} line {$r->id} uses account id {$r->account_id}, which is not an account of business {$r->shop_id}.";
            }
            foreach (DB::select("SELECT l.id, a.code, a.unit FROM {$table} l JOIN accounts a ON a.id = l.account_id WHERE a.unit <> '{$unit}'{$scope}") as $r) {
                $failures[] = "{$table} line {$r->id} is a {$unit} line on account {$r->code}, which is a {$r->unit} account.";
            }
        }
    }

    /** @param list<string> $failures */
    private static function checkValues(?int $businessId, array &$failures): void
    {
        $scope = $businessId === null ? '' : ' AND shop_id = '.(int) $businessId;

        foreach (DB::select("SELECT id FROM journal_money_lines WHERE (side NOT IN ('D','C') OR side IS NULL OR amount IS NULL OR amount <= 0){$scope}") as $r) {
            $failures[] = "journal_money_lines line {$r->id} has an invalid side or a non-positive amount.";
        }
        foreach (DB::select("SELECT id FROM journal_gold_lines WHERE (direction NOT IN ('in','out') OR direction IS NULL OR weight_grams IS NULL OR fine_grams IS NULL OR weight_grams <= 0 OR fine_grams <= 0 OR fine_grams > weight_grams){$scope}") as $r) {
            $failures[] = "journal_gold_lines line {$r->id} has an invalid direction or weights (each must be > 0 and fine <= weight).";
        }
    }

    /** @param list<string> $failures */
    private static function checkTenancy(int $root, array &$failures): void
    {
        $isRoot = DB::scalar('SELECT COUNT(*) FROM shops WHERE id = ? AND parent_shop_id IS NULL', [$root]);
        if ((int) $isRoot !== 1) {
            $failures[] = "business {$root}: ledger rows are stamped with shop {$root}, which is not a business root (main shop).";
        }

        $bad = DB::select(
            'SELECT j.number, j.branch_id FROM journals j LEFT JOIN shops s ON s.id = j.branch_id
             WHERE j.shop_id = ? AND j.branch_id IS NOT NULL AND (s.id IS NULL OR (s.id <> j.shop_id AND (s.parent_shop_id IS NULL OR s.parent_shop_id <> j.shop_id)))',
            [$root],
        );
        foreach ($bad as $r) {
            $failures[] = "business {$root}: journal #{$r->number} names branch {$r->branch_id}, which is not a branch of this business.";
        }
    }

    /** @param list<string> $failures */
    private static function checkNumbering(int $root, array &$failures): void
    {
        $n = DB::selectOne('SELECT COUNT(*) AS c, COUNT(DISTINCT number) AS d, MIN(number) AS lo, MAX(number) AS hi FROM journals WHERE shop_id = ?', [$root]);
        $count = (int) $n->c;
        $max = (int) $n->hi;

        if ($count > 0 && ((int) $n->lo !== 1 || $max !== $count || (int) $n->d !== $count)) {
            $failures[] = "business {$root}: journal numbers are not contiguous: {$count} journals numbered {$n->lo}..{$n->hi} ({$n->d} distinct); expected 1..{$count}.";
        }

        $counter = DB::scalar('SELECT last_number FROM journal_counters WHERE shop_id = ?', [$root]);
        if ($count > 0 || $counter !== null) {
            if ((int) $counter !== $max) {
                $failures[] = "business {$root}: journal_counters.last_number is ".($counter ?? 'missing')." but the highest journal number is {$max}.";
            }
        }
    }

    /** @param list<string> $failures */
    private static function checkBalance(int $root, array &$failures): void
    {
        $journals = DB::select(
            'SELECT j.number FROM journals j WHERE j.shop_id = ?
               AND NOT EXISTS (SELECT 1 FROM journal_money_lines m WHERE m.journal_id = j.id)
               AND NOT EXISTS (SELECT 1 FROM journal_gold_lines g WHERE g.journal_id = j.id)',
            [$root],
        );
        foreach ($journals as $r) {
            $failures[] = "business {$root}: journal #{$r->number} has no lines.";
        }

        $money = DB::select(
            'SELECT j.number, COUNT(*) AS n, '
            .LedgerSql::sum("CASE WHEN l.side = 'D' THEN l.amount ELSE 0 END", LedgerSql::MONEY_SCALE).' AS d, '
            .LedgerSql::sum("CASE WHEN l.side = 'C' THEN l.amount ELSE 0 END", LedgerSql::MONEY_SCALE).' AS c
             FROM journal_money_lines l JOIN journals j ON j.id = l.journal_id
             WHERE j.shop_id = ? GROUP BY j.id, j.number ORDER BY j.number',
            [$root],
        );
        foreach ($money as $r) {
            $d = LedgerSql::decimal($r->d, LedgerSql::MONEY_SCALE);
            $c = LedgerSql::decimal($r->c, LedgerSql::MONEY_SCALE);
            if (! $d->eq($c)) {
                $failures[] = "business {$root}: journal #{$r->number} does not balance: money debits {$d->toScale(2)} vs credits {$c->toScale(2)} (difference {$d->sub($c)->toScale(2)}).";
            }
            if ((int) $r->n < 2) {
                $failures[] = "business {$root}: journal #{$r->number} has only {$r->n} money line (at least 2 are required).";
            }
        }

        $gold = DB::select(
            'SELECT j.number, COUNT(*) AS n, '
            .LedgerSql::sum("CASE WHEN l.direction = 'in' THEN l.fine_grams ELSE 0 END", LedgerSql::GRAMS_SCALE).' AS fin, '
            .LedgerSql::sum("CASE WHEN l.direction = 'out' THEN l.fine_grams ELSE 0 END", LedgerSql::GRAMS_SCALE).' AS fout
             FROM journal_gold_lines l JOIN journals j ON j.id = l.journal_id
             WHERE j.shop_id = ? GROUP BY j.id, j.number ORDER BY j.number',
            [$root],
        );
        foreach ($gold as $r) {
            $in = LedgerSql::decimal($r->fin, LedgerSql::GRAMS_SCALE);
            $out = LedgerSql::decimal($r->fout, LedgerSql::GRAMS_SCALE);
            if (! $in->eq($out)) {
                $failures[] = "business {$root}: journal #{$r->number} does not balance: fine gold in {$in->toScale(5)} g vs out {$out->toScale(5)} g (difference {$in->sub($out)->toScale(5)} g).";
            }
            if ((int) $r->n < 2) {
                $failures[] = "business {$root}: journal #{$r->number} has only {$r->n} gold line (at least 2 are required).";
            }
        }
    }

    /** @param list<string> $failures */
    private static function checkReversals(int $root, array &$failures): void
    {
        $pairs = DB::select(
            'SELECT r.id, r.number, r.accounting_date, r.branch_id, r.reversal_of_id,
                    o.id AS o_id, o.number AS o_number, o.shop_id AS o_shop, o.accounting_date AS o_date, o.branch_id AS o_branch
             FROM journals r LEFT JOIN journals o ON o.id = r.reversal_of_id
             WHERE r.shop_id = ? AND r.reversal_of_id IS NOT NULL ORDER BY r.number',
            [$root],
        );

        foreach ($pairs as $p) {
            if ($p->o_id === null || (int) $p->o_shop !== $root) {
                $failures[] = "business {$root}: journal #{$p->number} reverses journal id {$p->reversal_of_id}, which is not a journal of this business.";

                continue;
            }
            if (substr((string) $p->accounting_date, 0, 10) < substr((string) $p->o_date, 0, 10)) {
                $failures[] = "business {$root}: reversal #{$p->number} is dated before the journal #{$p->o_number} it reverses.";
            }
            if ((string) $p->branch_id !== (string) $p->o_branch) {
                $failures[] = "business {$root}: reversal #{$p->number} is in branch '".($p->branch_id ?? 'none')."' but journal #{$p->o_number} is in branch '".($p->o_branch ?? 'none')."'.";
            }

            if (self::lineSignatures((int) $p->o_id, true) !== self::lineSignatures((int) $p->id, false)) {
                $failures[] = "business {$root}: reversal #{$p->number} does not mirror journal #{$p->o_number} line for line.";
            }
        }
    }

    /** @return list<string> sorted signatures of a journal's lines; $flip = as the mirror image */
    private static function lineSignatures(int $journalId, bool $flip): array
    {
        $out = [];
        $money = DB::select('SELECT account_id, side, party_type, party_id, memo, '.LedgerSql::value('amount', LedgerSql::MONEY_SCALE).' AS amount FROM journal_money_lines WHERE journal_id = ?', [$journalId]);
        foreach ($money as $l) {
            $side = $flip ? ($l->side === 'D' ? 'C' : ($l->side === 'C' ? 'D' : '?')) : $l->side;
            $out[] = json_encode(['m', (int) $l->account_id, $side, LedgerSql::decimal($l->amount, LedgerSql::MONEY_SCALE)->toString(), $l->party_type, $l->party_id === null ? null : (int) $l->party_id, $l->memo], JSON_UNESCAPED_UNICODE);
        }

        $gold = DB::select('SELECT account_id, direction, purity, party_type, party_id, memo, '
            .LedgerSql::value('weight_grams', LedgerSql::GRAMS_SCALE).' AS w, '.LedgerSql::value('fine_grams', LedgerSql::GRAMS_SCALE).' AS f FROM journal_gold_lines WHERE journal_id = ?', [$journalId]);
        foreach ($gold as $l) {
            $dir = $flip ? ($l->direction === 'in' ? 'out' : ($l->direction === 'out' ? 'in' : '?')) : $l->direction;
            $out[] = json_encode(['g', (int) $l->account_id, $dir, $l->purity,
                LedgerSql::decimal($l->w, LedgerSql::GRAMS_SCALE)->toString(), LedgerSql::decimal($l->f, LedgerSql::GRAMS_SCALE)->toString(),
                $l->party_type, $l->party_id === null ? null : (int) $l->party_id, $l->memo], JSON_UNESCAPED_UNICODE);
        }
        sort($out);

        return $out;
    }
}
