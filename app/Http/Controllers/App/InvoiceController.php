<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\OldGoldLine;
use App\Models\OldGoldTransaction;
use App\Models\Shop;
use App\Models\User;
use App\Support\Inventory\WeightView;
use App\Support\Math\Decimal;
use App\Support\Sales\InvoiceService;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Invoices: list, one invoice, print, cancel. Everything shown comes from the stored SNAPSHOT (lines, payments, totals),
 * never from the live item, rate or settings — except the shop header on the print, read from the shop's own fields as stored.
 * The owner reads every branch of the business; anyone else reads only the acting branch. Another business's invoice is a 404.
 */
class InvoiceController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::in([Invoice::POSTED, Invoice::CANCELLED])], 'q' => ['nullable', 'string', 'max:80'],
        ]);
        $query = $this->visible()->with(['party:id,name,phone', 'branch:id,name']);
        if (! empty($data['from'])) {
            $query->whereDate('issue_date', '>=', $data['from']);
        }
        if (! empty($data['to'])) {
            $query->whereDate('issue_date', '<=', $data['to']);
        }
        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        if ($q = trim((string) ($data['q'] ?? ''))) {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn (Builder $w) => $w->where('number', 'like', $like)
                ->orWhereIn('party_id', \App\Models\Party::search($q)->select('id')));
        }

        // totals of POSTED invoices in the filter, summed in whole paisa (exact on every database)
        $int = DB::connection()->getDriverName() === 'sqlite' ? 'INTEGER' : 'SIGNED';
        $paisaSum = fn (string $col, string $as) => "COALESCE(SUM(CAST(ROUND({$col} * 100) AS {$int})), 0) AS {$as}";
        $sum = (clone $query)->where('status', Invoice::POSTED)->toBase()
            ->selectRaw('COUNT(*) AS n, '.$paisaSum('grand_total', 'g').', '.$paisaSum('paid_total', 'p').', '.$paisaSum('due_total', 'd'))
            ->first();
        $paisa = fn ($v) => Decimal::of((string) (int) $v)->div(100, 2)->toScale(2);

        $invoices = $query->orderByDesc('id')->paginate(25)->withQueryString();
        $invoices->getCollection()->transform(fn (Invoice $i) => [
            'id' => $i->id, 'number' => $i->number, 'issue_date' => $i->issue_date->format('Y-m-d'), 'status' => $i->status,
            'party' => $i->party ? ['id' => $i->party->id, 'name' => $i->party->name, 'phone' => $i->party->phone] : null,
            'branch' => $i->branch?->name, 'grand_total' => $i->grand_total, 'paid_total' => $i->paid_total, 'due_total' => $i->due_total,
        ]);

        return Inertia::render('App/Invoices/Index', [
            'invoices' => $invoices,
            'filters' => array_merge(['from' => '', 'to' => '', 'status' => '', 'q' => ''], array_filter($data, fn ($v) => $v !== null)),
            'totals' => ['count' => (int) $sum->n, 'grand_total' => $paisa($sum->g), 'paid_total' => $paisa($sum->p), 'due_total' => $paisa($sum->d)],
            'can' => ['sell' => $this->user()->hasPermission('pos.sell')],
        ]);
    }

    public function show(int $invoice)
    {
        $inv = $this->find($invoice);
        $user = $this->user();

        return Inertia::render('App/Invoices/Show', [
            'invoice' => $this->snapshot($inv),
            'can' => [
                'cancel' => $user->hasPermission('sales.cancel') && ! $inv->isCancelled() && (int) $inv->shop_id === (int) Tenancy::id(),
                'otherBranch' => (int) $inv->shop_id !== (int) Tenancy::id(),
            ],
        ]);
    }

    public function print(Request $request, int $invoice)
    {
        $inv = $this->find($invoice);
        $paper = in_array($request->query('paper'), ['a4', '80', '58'], true) ? $request->query('paper') : 'a4';
        $branch = Shop::withoutGlobalScopes()->find($inv->shop_id);
        $root = $branch->parent_shop_id ? Shop::withoutGlobalScopes()->find($branch->parent_shop_id) : null;
        $field = fn (string $k) => ($branch->{$k} ?? '') !== '' && $branch->{$k} !== null ? $branch->{$k} : ($root?->{$k} ?: null);

        return Inertia::render('App/Invoices/Print', [
            'invoice' => $this->snapshot($inv),
            'paper' => $paper,
            'printLang' => $branch->lang === 'en' ? 'en' : 'bn',
            // shown exactly as the shop stored them: no format validation is implied
            'shopInfo' => [
                'name' => $field('name'), 'name_en' => $field('name_en'), 'address' => $field('address'), 'phone' => $field('phone'),
                'tin_no' => $field('tin_no'), 'bin_no' => $field('bin_no'), 'trade_license_no' => $field('trade_license_no'),
                'receipt_footer' => $field('receipt_footer'),
            ],
        ]);
    }

    public function cancel(Request $request, int $invoice)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        InvoiceService::cancel($this->find($invoice), $data['reason'], $this->user());

        return redirect()->route('app.invoices.show', $invoice)->with('success', __('sales.cancelled'));
    }

    // ------------------------------------------------------------------ helpers

    private function visible(): Builder
    {
        $q = Invoice::query();

        return $this->user()->isOwner() ? $q : $q->where('shop_id', Tenancy::id());
    }

    private function find(int $id): Invoice
    {
        return $this->visible()->with(['lines', 'ornamentLines', 'payments', 'party', 'branch:id,name', 'creator:id,name', 'canceller:id,name'])->findOrFail($id);
    }

    private function snapshot(Invoice $i): array
    {
        $journalNo = fn (?int $id) => $id ? DB::table('journals')->where('id', $id)->value('number') : null;

        return [
            'id' => $i->id, 'number' => $i->number, 'issue_date' => $i->issue_date->format('Y-m-d'), 'status' => $i->status,
            'created_at' => $i->created_at?->format('Y-m-d H:i'),
            'branch' => $i->branch?->name, 'shop_id' => $i->shop_id,
            'party' => $i->party ? ['id' => $i->party->id, 'name' => $i->party->name, 'phone' => $i->party->phone, 'address' => $i->party->address] : null,
            'subtotal' => $i->subtotal, 'discount_total' => $i->discount_total, 'tax_total' => $i->tax_total, 'round_off' => $i->round_off,
            'grand_total' => $i->grand_total, 'paid_total' => $i->paid_total, 'due_total' => $i->due_total,
            'journal_number' => $journalNo($i->journal_id), 'cancel_journal_number' => $journalNo($i->cancel_journal_id),
            'created_by' => $i->creator?->name, 'cancelled_by' => $i->canceller?->name,
            'cancelled_at' => $i->cancelled_at?->format('Y-m-d H:i'), 'cancel_reason' => $i->cancel_reason,
            'lines' => $i->lines->map(fn (InvoiceLine $l) => [
                'id' => $l->id, 'tag_no' => $l->tag_no, 'name' => $l->name, 'category' => $l->category, 'purity_code' => $l->purity_code,
                'gross' => WeightView::of($l->gross_weight), 'stone' => WeightView::of($l->stone_weight),
                'net' => WeightView::of($l->net_weight), 'fine' => WeightView::of($l->fine_weight),
                'rate_per_bhori' => $l->rate_per_bhori, 'rate_source' => $l->rate_source,
                'making_type' => $l->making_type, 'making_value' => $l->making_value === null ? null : Decimal::of($l->making_value)->toString(),
                'wastage_type' => $l->wastage_type, 'wastage_value' => $l->wastage_value === null ? null : Decimal::of($l->wastage_value)->toString(),
                'gold_value' => $l->gold_value, 'wastage_amount' => $l->wastage_value_amount, 'making_charge' => $l->making_charge,
                'stone_charge' => $l->stone_charge, 'line_discount' => $l->line_discount, 'taxable' => $l->taxable, 'tax' => $l->tax,
                'line_total' => $l->line_total,
            ])->values(),
            'ornament_lines' => $i->ornamentLines->map(fn (\App\Models\InvoiceOrnamentLine $o) => [
                'id' => $o->id, 'code' => $o->code, 'name' => $o->name, 'category' => $o->category, 'quantity' => $o->quantity,
                'unit_price' => $o->unit_price, 'price_source' => $o->price_source, 'subtotal' => $o->subtotal, 'line_discount' => $o->line_discount,
                'tax' => $o->tax, 'line_total' => $o->line_total,
            ])->values(),
            'payments' => $i->payments->map(fn (InvoicePayment $p) => ['id' => $p->id, 'method' => $p->method, 'amount' => $p->amount, 'reference' => $p->reference])->values(),
            // paid_total = money (the payments above) + old gold taken in exchange; both from stored rows only
            'money_paid_total' => $i->payments->reduce(fn (Decimal $c, InvoicePayment $p) => $c->add((string) $p->amount), Decimal::zero())->toScale(2),
            'old_gold' => $this->oldGold($i),
        ];
    }

    /** The exchange old gold attached to this invoice, from its stored snapshot (never re-valued). */
    private function oldGold(Invoice $i): ?array
    {
        $t = OldGoldTransaction::withoutGlobalScopes()->where('invoice_id', $i->id)->with('lines')->first();
        if ($t === null) {
            return null;
        }

        return [
            'id' => $t->id, 'number' => $t->number, 'status' => $t->status,
            'gross_value' => $t->gross_value, 'deduction_total' => $t->deduction_total, 'total_value' => $t->total_value,
            'lines' => $t->lines->map(fn (OldGoldLine $l) => [
                'id' => $l->id, 'purity_code' => $l->purity_code, 'description' => $l->description,
                'fineness' => Decimal::of((string) $l->fineness)->toString(),
                'gross' => WeightView::of($l->gross_weight), 'stone' => WeightView::of($l->stone_weight),
                'net' => WeightView::of($l->net_weight), 'fine' => WeightView::of($l->fine_weight),
                'rate_per_bhori' => $l->rate_per_bhori, 'deduction_percent' => Decimal::of((string) $l->deduction_percent)->toString(),
                'gross_value' => $l->gross_value, 'deduction_amount' => $l->deduction_amount, 'value' => $l->value,
            ])->values(),
        ];
    }

    private function user(): User
    {
        return Auth::guard('web')->user();
    }
}
