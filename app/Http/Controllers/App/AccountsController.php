<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Support\Accounting\TrialBalance;
use App\Support\Activity;
use App\Support\Ledger\LedgerService;
use App\Support\LedgerScreens\LedgerActions;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The books: chart of accounts, journals, trial balance, income statement, balance sheet. Read-mostly; the writes
 * (manual journal, reversal, lock date, renaming an account) are explicit, permissioned and audited. All figures are
 * exact strings produced by the ledger — nothing is computed in the browser.
 */
class AccountsController extends Controller
{
    public function __construct(private LedgerService $ledger, private LedgerActions $actions)
    {
    }

    public function index(Request $request)
    {
        $user = Auth::guard('web')->user();
        $asOf = $this->day($request->input('as_of'));
        $from = $this->day($request->input('from'), now()->startOfMonth()->toDateString());
        $to = $this->day($request->input('to'));
        $branch = $request->integer('branch') ?: null;
        if ($branch && ! in_array($branch, Tenancy::businessShopIds(), true)) {
            abort(404);
        }

        $tb = $this->ledger->trialBalance(LedgerActions::day($asOf), $branch);
        $is = $this->ledger->incomeStatement(LedgerActions::day($from), LedgerActions::day($to), $branch);
        $bs = $this->ledger->balanceSheet(LedgerActions::day($asOf), $branch);
        $line = fn ($l) => ['code' => $l->account->code, 'name' => $l->account->name, 'amount' => $l->amount->toScale(2)];

        $journals = DB::table('journals')->where('shop_id', Tenancy::shop()->businessRootId())
            ->when($branch, fn ($q) => $q->where('branch_id', $branch))
            ->orderByDesc('number')->paginate(25, ['id', 'number', 'accounting_date', 'memo', 'source_type', 'source_id', 'reversal_of_id', 'branch_id'])->withQueryString();

        return Inertia::render('App/Accounts/Index', [
            'accounts' => Account::orderBy('code')->get(['id', 'code', 'system_key', 'name_bn', 'name_en', 'type', 'unit', 'is_active', 'is_system', 'is_memo']),
            'journals' => $journals,
            'trialBalance' => [
                'as_of' => $asOf, 'balanced' => $tb->isBalanced(), 'debit' => $tb->totalDebit()->toScale(2), 'credit' => $tb->totalCredit()->toScale(2),
                'rows' => array_map(fn ($r) => ['code' => $r->account->code, 'name' => $r->account->name, 'debit' => $r->debit->toScale(2), 'credit' => $r->credit->toScale(2)], $tb->rows),
            ],
            'incomeStatement' => [
                'from' => $from, 'to' => $to, 'income' => array_map($line, $is->incomeLines), 'expense' => array_map($line, $is->expenseLines),
                'total_income' => $is->totalIncome->toScale(2), 'total_expense' => $is->totalExpense->toScale(2), 'net_profit' => $is->netProfit()->toScale(2),
            ],
            'balanceSheet' => [
                'as_of' => $asOf, 'balanced' => $bs->isBalanced(),
                'assets' => array_map($line, $bs->assets), 'liabilities' => array_map($line, $bs->liabilities), 'equity' => array_map($line, $bs->equity),
                'total_assets' => $bs->totalAssets->toScale(2), 'total_liabilities' => $bs->totalLiabilities->toScale(2), 'total_equity' => $bs->totalEquity->toScale(2),
                'period_profit' => $bs->currentPeriodNetProfit->toScale(2),
            ],
            'filters' => ['as_of' => $asOf, 'from' => $from, 'to' => $to, 'branch' => $branch],
            'branches' => $user->role === 'owner' ? \App\Models\Shop::withoutGlobalScopes()->whereIn('id', Tenancy::businessShopIds())->orderBy('id')->get(['id', 'name']) : [],
            'lockedThrough' => $this->ledger->lockedThrough(),
            'can' => [
                'journal' => $user->hasPermission('accounts.journal'),
                'correct' => $user->hasPermission('accounts.correct'),
                'owner' => $user->role === 'owner',
            ],
        ]);
    }

    public function show(int $journal)
    {
        $posted = $this->ledger->find($journal);
        abort_if($posted === null, 404);

        return Inertia::render('App/Accounts/Show', [
            'journal' => $posted->toArray(),
            'can' => ['correct' => Auth::guard('web')->user()->hasPermission('accounts.correct')],
        ]);
    }

    public function manual(Request $request)
    {
        $in = $request->all();
        $in['date'] = ($in['date'] ?? null) ?: LedgerActions::today();
        $in['client_uuid'] = (string) ($in['client_uuid'] ?? '');
        $this->actions->manual($in, Auth::guard('web')->user());

        return back()->with('success', __('ledger.audit.manual', ['reason' => $request->input('reason')]));
    }

    public function reverse(Request $request, int $journal)
    {
        $this->actions->reverse($journal, LedgerActions::today(), (string) $request->input('reason'), Auth::guard('web')->user());

        return back()->with('success', __('ledger.audit.reverse', ['id' => $journal, 'reason' => $request->input('reason')]));
    }

    /** Owner only: no journal dated on or before this day can be posted any more. */
    public function lock(Request $request)
    {
        $date = (string) $request->input('locked_through');
        if ($date !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw ValidationException::withMessages(['locked_through' => __('validation.date', ['attribute' => 'locked_through'])]);
        }

        $shop = Tenancy::shop()->parentShop ?? Tenancy::shop();
        $settings = $shop->settings ?? [];
        data_set($settings, 'ledger.locked_through', $date === '' ? null : $date);
        $shop->update(['settings' => $settings]);
        Activity::log('ledger.lock', 'Ledger lock date set to '.($date === '' ? 'none' : $date), null, ['locked_through' => $date === '' ? null : $date], true);

        return back()->with('success', 'OK');
    }

    public function renameAccount(Request $request, Account $account)
    {
        $data = $request->validate(['name_bn' => ['required', 'string', 'max:255'], 'name_en' => ['required', 'string', 'max:255'], 'is_active' => ['required', 'boolean']]);
        $account->update($data);
        Activity::log('accounts.rename', 'Account '.$account->code.' updated', $account, ['is_active' => $data['is_active']], false);

        return back()->with('success', 'OK');
    }

    private function day(mixed $v, ?string $default = null): string
    {
        $v = (string) $v;

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : ($default ?? LedgerActions::today());
    }
}
