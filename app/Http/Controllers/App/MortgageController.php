<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Mortgage;
use App\Models\MortgageEvent;
use App\Models\MortgageItem;
use App\Models\Party;
use App\Models\Purity;
use App\Models\Shop;
use App\Models\User;
use App\Support\Inventory\WeightView;
use App\Support\Math\Decimal;
use App\Support\Mortgage\MortgageService;
use App\Support\Mortgage\ScheduleRow;
use App\Support\Mortgage\Statement;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Gold mortgages: list, open, one loan (statement, schedule, actions), print, photos. Balances, due/overdue flags,
 * schedule and payoff come from the pure library via MortgageService (never computed here or in the browser).
 * The owner reads every branch of the business; anyone else only the acting branch. Another business's mortgage is a 404.
 */
class MortgageController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([Mortgage::ACTIVE, Mortgage::REDEEMED, Mortgage::FORFEITED, Mortgage::CANCELLED])],
            'q' => ['nullable', 'string', 'max:80'],
        ]);
        $query = $this->visible()->with(['party:id,name,phone', 'branch:id,name']);
        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        if ($q = trim((string) ($data['q'] ?? ''))) {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn (Builder $w) => $w->where('number', 'like', $like)->orWhereIn('party_id', Party::search($q)->select('id')));
        }
        $today = MortgageService::today();
        $soon = MortgageService::dueSoonDays(Tenancy::shop());

        $list = $query->orderByDesc('id')->paginate(25)->withQueryString();
        $list->getCollection()->transform(function (Mortgage $m) use ($today, $soon) {
            $st = $m->isActive() ? MortgageService::statement($m, $today, $soon) : null;

            return [
                'id' => $m->id, 'number' => $m->number, 'start_date' => $m->start_date->format('Y-m-d'), 'status' => $m->status,
                'party' => $m->party ? ['id' => $m->party->id, 'name' => $m->party->name, 'phone' => $m->party->phone] : null,
                'branch' => $m->branch?->name, 'principal' => $m->principal,
                'principal_outstanding' => $st?->principalOutstanding->toScale(2),
                'interest_due' => $st?->interestDue->toScale(2),
                'payable' => $st?->totalPayableToRedeem->toScale(2),
                'maturity_date' => $st ? $st->maturityDate->format('Y-m-d') : $m->maturity_date->format('Y-m-d'),
                'flag' => $st?->status->value,   // active | due_soon | matured | overdue (server-side, as of today)
            ];
        });

        return Inertia::render('App/Mortgages/Index', [
            'mortgages' => $list,
            'filters' => array_merge(['status' => '', 'q' => ''], array_filter($data, fn ($v) => $v !== null)),
            'today' => $today,
            'can' => ['create' => $this->user()->hasPermission('mortgage.manage')],
        ]);
    }

    public function create(Request $request)
    {
        $q = trim((string) $request->query('customer', ''));
        $customers = $q === '' ? [] : Party::customers()->where('is_active', true)->whereIn('id', Party::search($q)->select('id'))
            ->limit(10)->get(['id', 'name', 'phone'])->map(fn (Party $p) => ['id' => $p->id, 'name' => $p->name, 'phone' => $p->phone])->values();

        return Inertia::render('App/Mortgages/Create', [
            'defaults' => MortgageService::defaults(Tenancy::shop()),
            'today' => MortgageService::today(),
            'purities' => Purity::where('is_active', true)->whereNotNull('fineness')->orderBy('sort')->get()
                ->map(fn (Purity $p) => ['id' => $p->id, 'code' => $p->code, 'label_bn' => $p->label_bn, 'label_en' => $p->label_en])->values(),
            'customers' => $customers,
            'methods' => array_keys(MortgageService::METHODS),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'client_uuid' => ['required', 'string', 'max:64'], 'party_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'max:50'], 'items.*.photo' => ['nullable', 'image', 'max:4096'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $input = $request->except('items');
        $input['items'] = [];
        foreach ((array) $request->input('items', []) as $i => $row) {
            $input['items'][] = (array) $row + ['photo' => $request->file("items.{$i}.photo")];
        }
        $m = MortgageService::open($input, $this->user());

        return redirect()->route('app.mortgages.show', $m->id)->with('success', __('mortgage.opened'));
    }

    public function show(int $mortgage)
    {
        $m = $this->find($mortgage);
        $user = $this->user();
        $here = (int) $m->shop_id === (int) Tenancy::id() && $m->isActive();

        return Inertia::render('App/Mortgages/Show', [
            'mortgage' => $this->snapshot($m),
            'statement' => $this->statementProps($m, MortgageService::today()),
            'schedule' => $m->isActive() ? $this->schedule($m, MortgageService::today()) : [],
            'today' => MortgageService::today(),
            'methods' => array_keys(MortgageService::METHODS),
            'can' => [
                'manage' => $here && $user->hasPermission('mortgage.manage'),
                'redeem' => $here && $user->hasPermission('mortgage.redeem'),
                'cancel' => $here && $user->hasPermission('mortgage.edit') && ! $m->events()->where('type', '<>', MortgageEvent::ACCRUAL)->exists(),
                'otherBranch' => (int) $m->shop_id !== (int) Tenancy::id(),
            ],
        ]);
    }

    public function statement(Request $request, int $mortgage)
    {
        $m = $this->find($mortgage);
        $data = $request->validate(['as_of' => ['nullable', 'date_format:Y-m-d']]);
        $asOf = $data['as_of'] ?? ($m->isActive() ? MortgageService::today() : $m->closed_on->format('Y-m-d'));

        return Inertia::render('App/Mortgages/Show', [
            'mortgage' => $this->snapshot($m),
            'statement' => $this->statementProps($m, $asOf),
            'schedule' => $m->isActive() ? $this->schedule($m, $asOf) : [],
            'today' => MortgageService::today(),
            'methods' => array_keys(MortgageService::METHODS),
            'can' => ['manage' => false, 'redeem' => false, 'cancel' => false, 'otherBranch' => (int) $m->shop_id !== (int) Tenancy::id()],
            'statementOnly' => true,
        ]);
    }

    public function print(Request $request, int $mortgage)
    {
        $m = $this->find($mortgage);
        $doc = in_array($request->query('doc'), ['receipt', 'agreement'], true) ? $request->query('doc') : 'receipt';
        $branch = Shop::withoutGlobalScopes()->find($m->shop_id);
        $root = $branch->parent_shop_id ? Shop::withoutGlobalScopes()->find($branch->parent_shop_id) : null;
        $field = fn (string $k) => ($branch->{$k} ?? '') !== '' && $branch->{$k} !== null ? $branch->{$k} : ($root?->{$k} ?: null);

        return Inertia::render('App/Mortgages/Print', [
            'mortgage' => $this->snapshot($m),
            'doc' => $doc,
            'printLang' => $branch->lang === 'en' ? 'en' : 'bn',
            'shopInfo' => ['name' => $field('name'), 'name_en' => $field('name_en'), 'address' => $field('address'), 'phone' => $field('phone'), 'trade_license_no' => $field('trade_license_no')],
        ]);
    }

    public function photo(int $mortgage, int $item)
    {
        $m = $this->find($mortgage);
        $it = MortgageItem::where('mortgage_id', $m->id)->whereKey($item)->firstOrFail();
        abort_unless($it->photo_path && Storage::disk('local')->exists($it->photo_path), 404);

        return Storage::disk('local')->response($it->photo_path, null, ['Cache-Control' => 'private, max-age=3600']);
    }

    public function pay(Request $request, int $mortgage)
    {
        MortgageService::pay($this->find($mortgage), $request->only(['client_uuid', 'date', 'amount', 'method', 'reference', 'allocation']), $this->user());

        return $this->back($mortgage, 'mortgage.paid');
    }

    public function accrue(Request $request, int $mortgage)
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        MortgageService::accrue($this->find($mortgage), $data['date'], $this->user());

        return $this->back($mortgage, 'mortgage.accrued');
    }

    public function increase(Request $request, int $mortgage)
    {
        MortgageService::increasePrincipal($this->find($mortgage), $request->only(['client_uuid', 'date', 'amount', 'method', 'reference']), $this->user());

        return $this->back($mortgage, 'mortgage.increased');
    }

    public function renew(Request $request, int $mortgage)
    {
        MortgageService::renew($this->find($mortgage), $request->only(['client_uuid', 'date', 'kind', 'new_maturity', 'interest_settled', 'note']), $this->user());

        return $this->back($mortgage, 'mortgage.renewed');
    }

    public function redeem(Request $request, int $mortgage)
    {
        MortgageService::redeem($this->find($mortgage), $request->only(['client_uuid', 'date', 'amount', 'method', 'reference']), $this->user());

        return $this->back($mortgage, 'mortgage.redeemed');
    }

    public function forfeit(Request $request, int $mortgage)
    {
        MortgageService::forfeit($this->find($mortgage), $request->only(['client_uuid', 'date', 'reason']), $this->user());

        return $this->back($mortgage, 'mortgage.forfeited');
    }

    public function cancel(Request $request, int $mortgage)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        MortgageService::cancel($this->find($mortgage), $data['reason'], $this->user());

        return $this->back($mortgage, 'mortgage.cancelled');
    }

    // ------------------------------------------------------------------ helpers

    private function back(int $id, string $msg)
    {
        return redirect()->route('app.mortgages.show', $id)->with('success', __($msg));
    }

    private function visible(): Builder
    {
        $q = Mortgage::query();

        return $this->user()->isOwner() ? $q : $q->where('shop_id', Tenancy::id());
    }

    private function find(int $id): Mortgage
    {
        return $this->visible()->with(['items', 'events.creator:id,name', 'party', 'branch:id,name', 'creator:id,name', 'closer:id,name'])->findOrFail($id);
    }

    private function statementProps(Mortgage $m, string $asOf): array
    {
        $st = MortgageService::statement($m, $asOf, MortgageService::dueSoonDays(Tenancy::shop()));
        $a = $st->toArray();
        unset($a['segments']);
        $a['entries'] = array_values($a['entries']);

        return $a;
    }

    private function schedule(Mortgage $m, string $asOf): array
    {
        $scale = (int) $m->rounding_scale;

        return array_map(fn (ScheduleRow $r) => $r->toArray($scale), MortgageService::account($m)->schedule(max($asOf, $m->start_date->format('Y-m-d'))));
    }

    private function snapshot(Mortgage $m): array
    {
        $journalNo = fn (?int $id) => $id ? DB::table('journals')->where('id', $id)->value('number') : null;
        $fine = Decimal::zero();
        foreach ($m->items as $it) {
            $fine = $fine->add((string) $it->fine_weight);
        }

        return [
            'id' => $m->id, 'number' => $m->number, 'status' => $m->status, 'branch' => $m->branch?->name,
            'start_date' => $m->start_date->format('Y-m-d'), 'maturity_date' => $m->maturity_date->format('Y-m-d'),
            'principal' => $m->principal, 'disbursed_via' => $m->disbursed_via, 'notes' => $m->notes,
            'party' => $m->party ? ['id' => $m->party->id, 'name' => $m->party->name, 'phone' => $m->party->phone, 'address' => $m->party->address] : null,
            'policy' => [
                'method' => $m->interest_method, 'monthly_rate_percent' => $m->monthly_rate_percent === null ? null : Decimal::of((string) $m->monthly_rate_percent)->toString(),
                'fixed_monthly_amount' => $m->fixed_monthly_amount, 'day_count' => $m->day_count, 'allocation' => $m->allocation,
                'minimum_charge_days' => (int) $m->minimum_charge_days, 'grace_days' => (int) $m->grace_days,
            ],
            'agreement_text' => $m->agreement_text, 'receipt_text' => $m->receipt_text,
            'journal_number' => $journalNo($m->journal_id),
            'created_by' => $m->creator?->name, 'created_at' => $m->created_at?->format('Y-m-d H:i'),
            'closed_on' => $m->closed_on?->format('Y-m-d'), 'closed_by' => $m->closer?->name, 'close_reason' => $m->close_reason,
            'total_fine' => WeightView::of($fine->toScale(5)),
            'items' => $m->items->map(fn (MortgageItem $it) => [
                'id' => $it->id, 'description' => $it->description, 'purity_code' => $it->purity_code,
                'gross' => WeightView::of($it->gross_weight), 'stone' => WeightView::of($it->stone_weight),
                'net' => WeightView::of($it->net_weight), 'fine' => WeightView::of($it->fine_weight),
                'appraised_value' => $it->appraised_value,
                'photo_url' => $it->photo_path ? route('app.mortgages.photo', ['mortgage' => $m->id, 'item' => $it->id]) : null,
            ])->values(),
            'events' => $m->events->map(fn (MortgageEvent $e) => [
                'id' => $e->id, 'seq' => $e->seq, 'type' => $e->type, 'date' => $e->event_date->format('Y-m-d'),
                'amount' => $e->amount, 'principal_part' => $e->principal_part, 'interest_part' => $e->interest_part,
                'new_maturity' => $e->new_maturity?->format('Y-m-d'), 'method' => $e->method, 'reference' => $e->reference,
                'note' => $e->note, 'by' => $e->creator?->name, 'journal_number' => $journalNo($e->journal_id),
            ])->values(),
        ];
    }

    private function user(): User
    {
        return Auth::guard('web')->user();
    }
}
