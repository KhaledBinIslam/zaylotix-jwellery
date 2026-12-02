<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\OldGoldLine;
use App\Models\OldGoldPayment;
use App\Models\OldGoldTransaction;
use App\Models\Purity as PurityModel;
use App\Models\Shop;
use App\Models\User;
use App\Support\Gold\RateBook;
use App\Support\Inventory\WeightView;
use App\Support\Math\Decimal;
use App\Support\OldGold\OldGoldService;
use App\Support\Sales\StaleQuoteException;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Old gold: list, buy (create/quote/store), one transaction, print, cancel. Everything shown comes from the stored
 * snapshot. The owner reads every branch; anyone else the acting branch only; another business's row is a 404.
 */
class OldGoldController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'type' => ['nullable', Rule::in([OldGoldTransaction::PURCHASE, OldGoldTransaction::EXCHANGE])],
            'status' => ['nullable', Rule::in([OldGoldTransaction::POSTED, OldGoldTransaction::CANCELLED])],
            'q' => ['nullable', 'string', 'max:80'],
        ]);
        $query = $this->visible()->with(['party:id,name,phone', 'branch:id,name', 'invoice:id,number']);
        foreach (['type', 'status'] as $k) {
            if (! empty($data[$k])) {
                $query->where($k, $data[$k]);
            }
        }
        if ($q = trim((string) ($data['q'] ?? ''))) {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn (Builder $w) => $w->where('number', 'like', $like)
                ->orWhereIn('party_id', \App\Models\Party::search($q)->select('id')));
        }

        $rows = $query->orderByDesc('id')->paginate(25)->withQueryString();
        $rows->getCollection()->transform(fn (OldGoldTransaction $t) => [
            'id' => $t->id, 'number' => $t->number, 'type' => $t->type, 'status' => $t->status, 'date' => $t->txn_date->format('Y-m-d'),
            'party' => $t->party ? ['id' => $t->party->id, 'name' => $t->party->name, 'phone' => $t->party->phone] : null,
            'branch' => $t->branch?->name, 'total_value' => $t->total_value, 'invoice_number' => $t->invoice?->number,
        ]);

        return Inertia::render('App/OldGold/Index', [
            'transactions' => $rows,
            'filters' => array_merge(['type' => '', 'status' => '', 'q' => ''], array_filter($data, fn ($v) => $v !== null)),
            'can' => ['manage' => $this->user()->hasPermission('oldgold.manage')],
        ]);
    }

    public function create()
    {
        return Inertia::render('App/OldGold/Create', self::formProps());
    }

    /** Purities with today's rate and the shop's deduction %: shared with the POS "old gold" section. */
    public static function formProps(): array
    {
        $shop = Tenancy::shop();
        $branchId = $shop->isBranch() ? $shop->id : null;
        $purities = [];
        foreach (PurityModel::where('is_active', true)->orderBy('sort')->orderBy('id')->get() as $p) {
            if (! $p->isConfigured()) {
                continue;
            }
            $rate = RateBook::current($p, $branchId);
            $purities[] = ['id' => $p->id, 'code' => $p->code, 'label_bn' => $p->label_bn, 'label_en' => $p->label_en, 'per_bhori' => $rate?->rate_per_bhori];
        }

        return [
            'purities' => $purities,
            'methods' => OldGoldPayment::METHODS,
            'deductionPercent' => OldGoldService::shopDeduction($shop)->toString(),
        ];
    }

    public function quote(Request $request): JsonResponse
    {
        return response()->json(OldGoldService::quote($request->only(['lines'])));
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $tx = OldGoldService::purchase($request->only(['client_uuid', 'party_id', 'lines', 'payments', 'expected_total', 'note']), $this->user());
        } catch (StaleQuoteException $e) {
            return response()->json(['message' => $e->getMessage(), 'stale' => true, 'quote' => $e->quote], 409);
        }

        return response()->json(['id' => $tx->id, 'number' => $tx->number, 'url' => route('app.oldGold.show', $tx->id)]);
    }

    public function show(int $transaction)
    {
        $t = $this->find($transaction);
        $user = $this->user();

        return Inertia::render('App/OldGold/Show', [
            'transaction' => $this->snapshot($t),
            'can' => [
                'cancel' => $user->hasPermission('oldgold.manage') && ! $t->isCancelled() && $t->type === OldGoldTransaction::PURCHASE
                    && (int) $t->shop_id === (int) Tenancy::id(),
                'otherBranch' => (int) $t->shop_id !== (int) Tenancy::id(),
            ],
        ]);
    }

    public function print(Request $request, int $transaction)
    {
        $t = $this->find($transaction);
        $paper = in_array($request->query('paper'), ['a4', '80', '58'], true) ? $request->query('paper') : 'a4';
        $branch = Shop::withoutGlobalScopes()->find($t->shop_id);
        $root = $branch->parent_shop_id ? Shop::withoutGlobalScopes()->find($branch->parent_shop_id) : null;
        $field = fn (string $k) => ($branch->{$k} ?? '') !== '' && $branch->{$k} !== null ? $branch->{$k} : ($root?->{$k} ?: null);

        return Inertia::render('App/OldGold/Print', [
            'transaction' => $this->snapshot($t),
            'paper' => $paper,
            'printLang' => $branch->lang === 'en' ? 'en' : 'bn',
            'shopInfo' => ['name' => $field('name'), 'name_en' => $field('name_en'), 'address' => $field('address'), 'phone' => $field('phone')],
        ]);
    }

    public function cancel(Request $request, int $transaction)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        OldGoldService::cancel($this->find($transaction), $data['reason'], $this->user());

        return redirect()->route('app.oldGold.show', $transaction)->with('success', __('oldgold.cancelled'));
    }

    private function visible(): Builder
    {
        $q = OldGoldTransaction::query();

        return $this->user()->isOwner() ? $q : $q->where('shop_id', Tenancy::id());
    }

    private function find(int $id): OldGoldTransaction
    {
        return $this->visible()->with(['lines', 'payments', 'party', 'invoice:id,number', 'branch:id,name', 'creator:id,name', 'canceller:id,name'])->findOrFail($id);
    }

    private function snapshot(OldGoldTransaction $t): array
    {
        $journalNo = fn (?int $id) => $id ? DB::table('journals')->where('id', $id)->value('number') : null;

        return [
            'id' => $t->id, 'number' => $t->number, 'type' => $t->type, 'status' => $t->status, 'date' => $t->txn_date->format('Y-m-d'),
            'created_at' => $t->created_at?->format('Y-m-d H:i'), 'branch' => $t->branch?->name, 'note' => $t->note,
            'party' => $t->party ? ['id' => $t->party->id, 'name' => $t->party->name, 'phone' => $t->party->phone, 'address' => $t->party->address] : null,
            'invoice' => $t->invoice ? ['id' => $t->invoice->id, 'number' => $t->invoice->number] : null,
            'gross_value' => $t->gross_value, 'deduction_total' => $t->deduction_total, 'total_value' => $t->total_value, 'paid_total' => $t->paid_total,
            'journal_number' => $journalNo($t->journal_id), 'cancel_journal_number' => $journalNo($t->cancel_journal_id),
            'created_by' => $t->creator?->name, 'cancelled_by' => $t->canceller?->name,
            'cancelled_at' => $t->cancelled_at?->format('Y-m-d H:i'), 'cancel_reason' => $t->cancel_reason,
            'lines' => $t->lines->map(fn (OldGoldLine $l) => [
                'id' => $l->id, 'purity_code' => $l->purity_code, 'description' => $l->description,
                'gross' => WeightView::of($l->gross_weight), 'stone' => WeightView::of($l->stone_weight),
                'net' => WeightView::of($l->net_weight), 'fine' => WeightView::of($l->fine_weight),
                'rate_per_bhori' => $l->rate_per_bhori, 'deduction_percent' => Decimal::of((string) $l->deduction_percent)->toString(),
                'deduction_source' => $l->deduction_source, 'gross_value' => $l->gross_value, 'deduction_amount' => $l->deduction_amount, 'value' => $l->value,
            ])->values(),
            'payments' => $t->payments->map(fn (OldGoldPayment $p) => ['id' => $p->id, 'method' => $p->method, 'amount' => $p->amount, 'reference' => $p->reference])->values(),
        ];
    }

    private function user(): User
    {
        return Auth::guard('web')->user();
    }
}
