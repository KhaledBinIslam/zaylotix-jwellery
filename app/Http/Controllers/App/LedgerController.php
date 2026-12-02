<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Party;
use App\Models\Purity;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\PartyRef;
use App\Support\Ledger\LedgerService;
use App\Support\Ledger\PartyBalances;
use App\Support\LedgerScreens\LedgerActions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * The customers' money and gold accounts. Money and gold are shown SEPARATELY and never netted: a customer can owe
 * money while the shop owes them gold. Every figure comes from the ledger (exact strings); the writes are the
 * posting actions in App\Support\LedgerScreens\LedgerActions (permissions are checked there).
 */
class LedgerController extends Controller
{
    public function __construct(private LedgerService $ledger, private LedgerActions $actions)
    {
    }

    public function index(Request $request)
    {
        $parties = Party::customers()->active()
            ->when($request->filled('q'), fn ($q) => $q->search((string) $request->string('q')))
            ->orderBy('name')->paginate(25)->withQueryString();

        // one grouped money + one grouped gold query for the whole page (not ~3 per customer)
        $balances = $this->ledger->partyBalancesMany($parties->getCollection()->map(fn (Party $p) => PartyRef::customer($p->id))->values()->all());
        $parties->getCollection()->transform(fn (Party $p) => ['id' => $p->id, 'name' => $p->name, 'phone' => $p->phone] + $this->summaryOf($balances[$p->id]));

        return Inertia::render('App/Ledger/Index', ['parties' => $parties, 'filters' => $request->only('q')]);
    }

    public function show(Request $request, Party $party)
    {
        abort_unless($party->is_customer, 404);
        $ref = PartyRef::customer($party->id);
        $from = $request->filled('from') ? LedgerActions::day((string) $request->string('from')) : null;
        $to = $request->filled('to') ? LedgerActions::day((string) $request->string('to')) : null;

        $money = [];
        foreach ([T::ACCOUNTS_RECEIVABLE, T::CUSTOMER_ADVANCES] as $key) {
            $st = $this->ledger->moneyStatement($ref, LedgerActions::acc($key), $from, $to);
            $money[] = [
                'account' => $key, 'opening' => $st->openingBalance->toScale(2), 'closing' => $st->closingBalance()->toScale(2),
                'rows' => array_map(fn ($r) => [
                    'date' => $r->date->format('Y-m-d'), 'journal_id' => $r->journalId, 'source_type' => $r->sourceType, 'source_id' => $r->sourceId,
                    'memo' => $r->memo, 'debit' => $r->debit->toScale(2), 'credit' => $r->credit->toScale(2), 'balance' => $r->balance->toScale(2),
                ], $st->rows),
            ];
        }

        $gold = [];
        foreach ([T::CUSTOMER_GOLD_DUE, T::CUSTOMER_GOLD_DEPOSITS] as $key) {
            $st = $this->ledger->goldStatement($ref, LedgerActions::acc($key), $from, $to);
            $gold[] = [
                'account' => $key,
                'rows' => array_map(fn ($r) => [
                    'date' => $r->date->format('Y-m-d'), 'journal_id' => $r->journalId, 'source_type' => $r->sourceType, 'source_id' => $r->sourceId,
                    'memo' => $r->memo, 'purity' => $r->purity, 'weight_in' => $r->weightIn->toScale(5), 'weight_out' => $r->weightOut->toScale(5),
                    'fine_in' => $r->fineIn->toScale(5), 'fine_out' => $r->fineOut->toScale(5), 'balance_weight' => $r->balanceWeight->toScale(5), 'balance_fine' => $r->balanceFine->toScale(5),
                ], $st->rows),
            ];
        }

        $user = Auth::guard('web')->user();

        return Inertia::render('App/Ledger/Show', [
            'party' => ['id' => $party->id, 'name' => $party->name, 'phone' => $party->phone],
            'summary' => $this->summary($party),
            'money' => $money,
            'gold' => $gold,
            'filters' => $request->only('from', 'to'),
            'purities' => Purity::where('is_active', true)->orderBy('sort')->get(['id', 'code', 'label_bn', 'label_en', 'fineness'])
                ->filter(fn ($p) => $p->fineness !== null)->values(),
            'can' => ['collect' => $user->hasPermission('ledger.collect'), 'adjust' => $user->hasPermission('ledger.adjust')],
        ]);
    }

    public function collect(Request $request, Party $party)
    {
        abort_unless($party->is_customer, 404);
        $this->actions->collect($party, $this->input($request), Auth::guard('web')->user());

        return back()->with('success', __('ledger.audit.collect', ['name' => $party->name]));
    }

    public function adjust(Request $request, Party $party)
    {
        abort_unless($party->is_customer, 404);
        $this->actions->adjust($party, $this->input($request), Auth::guard('web')->user());

        return back()->with('success', __('ledger.audit.adjust', ['name' => $party->name, 'reason' => $request->input('reason')]));
    }

    public function opening(Request $request, Party $party)
    {
        abort_unless($party->is_customer, 404);
        $this->actions->opening($party, $this->input($request), Auth::guard('web')->user());

        return back()->with('success', __('ledger.audit.opening', ['name' => $party->name]));
    }

    /** @return array<string, mixed> request data with the date defaulted to today (the client cannot post into another business's books) */
    private function input(Request $request): array
    {
        $in = $request->all();
        $in['date'] = ($in['date'] ?? null) ?: LedgerActions::today();
        $in['client_uuid'] = (string) ($in['client_uuid'] ?? '');

        return $in;
    }

    /** @return array{due: string, advance: string, gold_due: list<array>, gold_deposit: list<array>} */
    private function summary(Party $p): array
    {
        return $this->summaryOf($this->ledger->partyBalances(PartyRef::customer($p->id)));
    }

    /** @return array{due: string, advance: string, gold_due: list<array>, gold_deposit: list<array>} */
    private function summaryOf(PartyBalances $b): array
    {
        $goldRows = function (string $key) use ($b) {
            $ref = LedgerActions::acc($key);
            $out = [];
            foreach ($b->gold as $g) {
                if ($g->account->key() === $ref->key() && ! $g->balanceFine()->isZero()) {
                    $out[] = ['purity' => $g->purity, 'weight' => $g->balanceWeight()->toScale(5), 'fine' => $g->balanceFine()->toScale(5)];
                }
            }

            return $out;
        };

        return [
            'due' => $b->moneyBalance(LedgerActions::acc(T::ACCOUNTS_RECEIVABLE))->toScale(2),
            'advance' => $b->moneyBalance(LedgerActions::acc(T::CUSTOMER_ADVANCES))->toScale(2),
            'gold_due' => $goldRows(T::CUSTOMER_GOLD_DUE),
            'gold_deposit' => $goldRows(T::CUSTOMER_GOLD_DEPOSITS),
        ];
    }
}
