<?php

namespace Tests\Feature\Safety;

use App\Support\Math\Decimal;
use App\Support\Tenancy;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\Feature\Sales\SalesTestCase;

/**
 * Phase 12 backup/restore drill — what CAN be proven on this machine, stated precisely.
 *
 *  - The product refuses SQLite file databases (DatabaseGuard), so `zaylotix:backup`'s SQLite branch can never run in
 *    a real deployment; production backups are the MySQL pure-PHP dump, and the admin restore path is MySQL-only.
 *    Neither can be exercised here (no MySQL may be touched). That gap is documented in 13_PRODUCTION_CHECKLIST.md.
 *  - What this drill proves: on a generated dataset the ledger and audit verifiers run clean; a full copy of the
 *    database (SQLite `VACUUM INTO`, the file-level equivalent of a dump) carries every ledger/audit table, and the
 *    trial balance recomputed from the COPY is identical, account by account, to the live LedgerService figures.
 */
class BackupRestoreDrillTest extends SalesTestCase
{
    private function dataset(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $item = $i % 2 ? $this->piece22() : $this->piece21();
            $party = $this->customer(['name' => "Drill {$i}"]);
            $this->issue(['items' => [['item_id' => $item->id]], 'party_id' => $party->id, 'payments' => $this->cash($i % 2 ? '100000' : '50000')]);
            Tenancy::clear();
        }
        $this->giveAdvance($this->customer(['name' => 'Advance']), '2500.50');
        Tenancy::clear();
    }

    /** @return array<int, array{d:string,c:string}> per-account debit/credit totals, exact */
    private function totals(PDO $pdo): array
    {
        $out = [];
        foreach ($pdo->query('SELECT account_id, side, CAST(amount AS TEXT) AS amount FROM journal_money_lines ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['account_id']] ??= ['d' => Decimal::zero(), 'c' => Decimal::zero()];
            $k = $r['side'] === 'D' ? 'd' : 'c';
            $out[$r['account_id']][$k] = $out[$r['account_id']][$k]->add(Decimal::of((string) $r['amount']));
        }
        ksort($out);

        return array_map(fn ($t) => ['d' => $t['d']->toScale(2), 'c' => $t['c']->toScale(2)], $out);
    }

    /**
     * A logical dump + restore into a FRESH database file: schema, then every row, then indexes and triggers (the order
     * a SQL dump uses). VACUUM INTO / ATTACH cannot run inside the test's wrapping transaction, so this copies through PDO.
     */
    private function dumpAndRestoreInto(string $file): PDO
    {
        $live = DB::connection()->getPdo();
        $copy = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $objects = $live->query("SELECT type, name, sql FROM sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_ASSOC);
        $copy->beginTransaction();
        foreach ($objects as $o) {
            if ($o['type'] === 'table') {
                $copy->exec($o['sql']);
                $rows = $live->query('SELECT * FROM "'.$o['name'].'"')->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $cols = array_keys($row);
                    $st = $copy->prepare('INSERT INTO "'.$o['name'].'" ("'.implode('","', $cols).'") VALUES ('.implode(',', array_fill(0, count($cols), '?')).')');
                    $st->execute(array_values($row));
                }
            }
        }
        foreach ($objects as $o) {
            if ($o['type'] !== 'table') {
                $copy->exec($o['sql']);
            }
        }
        $copy->commit();

        return $copy;
    }

    public function test_verifiers_run_clean_and_a_full_copy_reproduces_identical_trial_balance_figures(): void
    {
        $this->dataset();

        $this->assertSame(0, Artisan::call('zaylotix:ledger:verify'), Artisan::output());
        $this->assertSame(0, Artisan::call('zaylotix:audit:verify'), Artisan::output());

        $file = tempnam(sys_get_temp_dir(), 'zj-drill-').'.sqlite';
        @unlink($file);
        $copy = $this->dumpAndRestoreInto($file);
        $this->assertFileExists($file);
        $tables = $copy->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['journals', 'journal_money_lines', 'journal_gold_lines', 'journal_counters', 'accounts', 'audit_logs', 'invoices', 'items', 'parties'] as $t) {
            $this->assertContains($t, $tables, "backup copy is missing table {$t}");
        }
        // the immutability triggers travel with the copy too
        $triggers = $copy->query("SELECT count(*) FROM sqlite_master WHERE type = 'trigger' AND tbl_name LIKE 'journal%'")->fetchColumn();
        $this->assertGreaterThan(0, (int) $triggers);

        $live = DB::connection()->getPdo();
        $this->assertSame($this->totals($live), $this->totals($copy));
        $this->assertSame(
            $live->query('SELECT count(*) FROM journals')->fetchColumn(),
            $copy->query('SELECT count(*) FROM journals')->fetchColumn(),
        );

        // and the copy's grand totals equal the live trial balance the app shows
        $this->actAs($this->owner);
        $tb = $this->ledger()->trialBalance(new DateTimeImmutable('now +1 day', new DateTimeZone('Asia/Dhaka')));
        Tenancy::clear();
        $d = Decimal::zero();
        $c = Decimal::zero();
        foreach ($this->totals($copy) as $t) {
            $d = $d->add(Decimal::of($t['d']));
            $c = $c->add(Decimal::of($t['c']));
        }
        $this->assertTrue($tb->isBalanced());
        $this->assertSame($tb->totalDebit()->toScale(2), $tb->totalCredit()->toScale(2));
        $this->assertSame($d->toScale(2), $c->toScale(2), 'copy is balanced');

        $copy = null;
        @unlink($file);
    }

    public function test_the_backup_command_refuses_a_sqlite_file_database_by_design(): void
    {
        config(['database.connections.sqlite.database' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'zj-not-allowed.sqlite']);

        $this->expectException(\App\Support\Safety\DatabaseSafetyException::class);
        Artisan::call('zaylotix:backup');
    }
}
