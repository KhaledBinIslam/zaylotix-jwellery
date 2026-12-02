<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\App\StorePartyRequest;
use App\Http\Requests\App\UpdatePartyRequest;
use App\Models\Party;
use App\Support\Activity;
use App\Support\Parties\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Customers and suppliers (mahajan): one shared controller, two sets of routes (the `role` route default).
 *
 * Permissions: customers.view (lists, profile) · customers.manage (create, edit, activate/deactivate, delete).
 * A party is deleted only when nothing refers to it (Party::canBeDeleted); otherwise it is deactivated. Every write
 * runs in one transaction together with its audit row. Audit rows carry ids and field NAMES only — never the NID
 * or a phone number. Phone numbers are not unique (families share them): a duplicate is warned about and saved only
 * after the user confirms with confirm_duplicate=1.
 */
class PartyController extends Controller
{
    private const PER_PAGE = 25;

    private const TRACKED = [
        'name', 'name_en', 'phone', 'phone2', 'email', 'address', 'area', 'nid', 'birthday', 'anniversary', 'notes',
        'credit_limit', 'is_customer', 'is_supplier',
    ];

    // ------------------------------------------------------------------ reading

    public function index(Request $request, string $role)
    {
        $canManage = Auth::guard('web')->user()->hasPermission('customers.manage');

        $status = $request->query('status');
        $status = in_array($status, ['active', 'inactive', 'all'], true) ? $status : 'active';
        $q = $request->query('q');
        $q = is_string($q) ? mb_substr(trim($q), 0, 100) : '';

        $page = Party::query()
            ->when($role === 'supplier', fn ($w) => $w->suppliers(), fn ($w) => $w->customers())
            ->when($status === 'active', fn ($w) => $w->active())
            ->when($status === 'inactive', fn ($w) => $w->where('is_active', false))
            ->when($q !== '', fn ($w) => $w->search($q))
            ->orderBy('name')->orderBy('id')
            ->paginate(self::PER_PAGE)->withQueryString();

        $history = $canManage ? Party::idsWithHistory($page->getCollection()->pluck('id')->all()) : [];

        return Inertia::render($role === 'supplier' ? 'App/Suppliers/Index' : 'App/Customers/Index', [
            'parties' => [
                'data' => $page->getCollection()->map(fn (Party $p) => $this->row($p, $canManage, ! in_array($p->id, $history, true)))->values(),
                'links' => $page->linkCollection(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
            'filters' => ['q' => $q, 'status' => $status],
            'can' => ['manage' => $canManage],
            'duplicates' => session('party_duplicates'),
        ]);
    }

    public function show(Party $party, string $role)
    {
        $this->assertRole($party, $role);
        $canManage = Auth::guard('web')->user()->hasPermission('customers.manage');

        return Inertia::render('App/Customers/Show', [
            'party' => [
                'id' => $party->id,
                'name' => $party->name,
                'name_en' => $party->name_en,
                'phone' => $party->phone,
                'phone2' => $party->phone2,
                'email' => $party->email,
                'address' => $party->address,
                'area' => $party->area,
                'birthday' => $party->birthday?->format('Y-m-d'),
                'anniversary' => $party->anniversary?->format('Y-m-d'),
                'notes' => $party->notes,
                'credit_limit' => $party->credit_limit,
                // the full number only for someone who may manage customers; everybody else gets the last four
                'nid' => $canManage ? $party->nid : $party->masked_nid,
                'has_nid' => $party->getRawOriginal('nid') !== null,
                'is_customer' => $party->is_customer,
                'is_supplier' => $party->is_supplier,
                'is_karigar' => $party->is_karigar,
                'is_active' => $party->is_active,
            ],
            'can' => ['manage' => $canManage],
            'duplicates' => session('party_duplicates'),
        ]);
    }

    // ------------------------------------------------------------------ writing

    public function store(StorePartyRequest $request, string $role)
    {
        $user = Auth::guard('web')->user();
        $data = $request->payload();
        unset($data['confirm_duplicate'], $data['clear_nid']);

        $data['is_customer'] = $role === 'customer' || (bool) ($data['is_customer'] ?? false);
        $data['is_supplier'] = $role === 'supplier' || (bool) ($data['is_supplier'] ?? false);

        $duplicates = $this->duplicatesOf([$data['phone'] ?? null, $data['phone2'] ?? null], null);
        if ($duplicates->isNotEmpty() && ! $request->boolean('confirm_duplicate')) {
            return $this->duplicateWarning($duplicates, $user);
        }

        $fields = array_keys(array_filter($data, fn ($v) => $v !== null && $v !== false && $v !== ''));

        $party = DB::transaction(function () use ($data, $user, $role, $fields) {
            $party = new Party($data);
            $party->created_by = $user->id;
            $party->save();

            Activity::log('party.create', "Created {$role}: {$party->name}", $party, ['party_id' => $party->id, 'fields' => $fields], sensitive: $this->touchesSensitive($fields));

            return $party;
        });

        return back()->with('success', __('parties.created'));
    }

    public function update(UpdatePartyRequest $request, Party $party, string $role)
    {
        $this->assertRole($party, $role);
        $data = $request->payload();

        // keep the side the person is working on; the other role may be added or removed
        $data[$role === 'supplier' ? 'is_supplier' : 'is_customer'] = true;
        if ($request->boolean('clear_nid')) {
            $data['nid'] = null;
        } elseif (! isset($data['nid'])) {
            unset($data['nid']); // blank = keep the stored NID
        }
        $submitted = $data;
        unset($data['confirm_duplicate'], $data['clear_nid']);

        $changes = [];
        foreach (self::TRACKED as $field) {
            if (array_key_exists($field, $data) && $this->comparable($field, $data[$field]) !== $this->comparable($field, $party->{$field})) {
                $changes[$field] = $data[$field];
            }
        }
        if ($changes === []) {
            return back()->with('success', __('parties.nothing_changed'));
        }

        $numbers = [];
        foreach (['phone', 'phone2'] as $f) {
            if (array_key_exists($f, $changes)) {
                $numbers[] = $changes[$f];
            }
        }
        $duplicates = $this->duplicatesOf($numbers, $party->id);
        if ($duplicates->isNotEmpty() && ! $request->boolean('confirm_duplicate')) {
            return $this->duplicateWarning($duplicates, Auth::guard('web')->user());
        }

        $fields = array_keys($changes);
        DB::transaction(function () use ($party, $changes, $fields, $role) {
            $party->fill($changes)->save();
            Activity::log('party.update', "Updated {$role}: {$party->name}", $party, ['party_id' => $party->id, 'fields' => $fields], sensitive: $this->touchesSensitive($fields));
        });

        return back()->with('success', __('parties.updated'));
    }

    /** Activate or deactivate. `is_active` sets the state explicitly (safe to repeat); without it the state flips. */
    public function toggle(Request $request, Party $party, string $role)
    {
        $this->assertRole($party, $role);
        $data = $request->validate(['is_active' => ['sometimes', 'boolean']]);
        $target = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : ! $party->is_active;

        if ($target === $party->is_active) {
            return back()->with('success', __('parties.nothing_changed'));
        }

        DB::transaction(function () use ($party, $target, $role) {
            $party->update(['is_active' => $target]);
            Activity::log('party.toggle', ($target ? 'Activated' : 'Deactivated')." {$role}: {$party->name}", $party, ['party_id' => $party->id, 'fields' => ['is_active']]);
        });

        return back()->with('success', $target ? __('parties.activated') : __('parties.deactivated'));
    }

    /** Hard delete, only for a party nothing refers to. The row is locked so no reference can appear mid-delete. */
    public function destroy(Party $party, string $role)
    {
        $this->assertRole($party, $role);

        DB::transaction(function () use ($party, $role) {
            $locked = Party::whereKey($party->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->canBeDeleted(), 422, __('parties.delete_blocked'));

            $locked->delete();
            Activity::log('party.delete', "Deleted {$role}: {$locked->name}", $locked, ['party_id' => $locked->id]);
        });

        return back()->with('success', __('parties.deleted'));
    }

    // ------------------------------------------------------------------ helpers

    private function assertRole(Party $party, string $role): void
    {
        abort_unless($role === 'supplier' ? $party->is_supplier : $party->is_customer, 404);
    }

    /** One list row: only what the list renders, plus the edit fields for someone who can edit. NEVER the NID. */
    private function row(Party $p, bool $canManage, bool $deletable): array
    {
        $row = [
            'id' => $p->id,
            'name' => $p->name,
            'name_en' => $p->name_en,
            'phone' => $p->phone,
            'area' => $p->area,
            'is_customer' => $p->is_customer,
            'is_supplier' => $p->is_supplier,
            'is_karigar' => $p->is_karigar,
            'is_active' => $p->is_active,
        ];

        if ($canManage) {
            $row += [
                'phone2' => $p->phone2,
                'email' => $p->email,
                'address' => $p->address,
                'birthday' => $p->birthday?->format('Y-m-d'),
                'anniversary' => $p->anniversary?->format('Y-m-d'),
                'notes' => $p->notes,
                'credit_limit' => $p->credit_limit,
                'has_nid' => $p->getRawOriginal('nid') !== null,
                'can_delete' => $deletable,
            ];
        }

        return $row;
    }

    /** Value in a form that compares equal exactly when the stored data would not change. */
    private function comparable(string $field, mixed $value): mixed
    {
        return match ($field) {
            'birthday', 'anniversary' => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : ($value === '' ? null : $value),
            'is_customer', 'is_supplier' => (bool) $value,
            default => $value === '' ? null : $value,
        };
    }

    private function touchesSensitive(array $fields): bool
    {
        return (bool) array_intersect($fields, ['nid', 'credit_limit']);
    }

    /** Other parties of this business with one of these numbers (any role, active or not). */
    private function duplicatesOf(array $numbers, ?int $exceptId)
    {
        $digits = collect($numbers)->map(fn ($n) => PhoneNumber::digits($n))->filter()->unique()->values();
        if ($digits->isEmpty()) {
            return collect();
        }

        return Party::query()->whereIn('phone_digits', $digits)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->orderBy('name')->get();
    }

    private function duplicateWarning($matches, $user)
    {
        // names and numbers of other people only for someone who may see the customer list anyway
        $list = $user->hasPermission('customers.view')
            ? $matches->take(5)->map(fn (Party $p) => [
                'id' => $p->id, 'name' => $p->name, 'phone' => $p->phone,
                'is_customer' => $p->is_customer, 'is_supplier' => $p->is_supplier, 'is_active' => $p->is_active,
            ])->values()->all()
            : [];

        return back()
            ->withErrors(['phone' => __('parties.phone_duplicate', ['count' => $matches->count()])])
            ->with('party_duplicates', ['matches' => $list, 'count' => $matches->count()]);
    }
}
