<?php

namespace App\Support\Gold;

use App\Models\GoldRate;
use App\Models\Purity as PurityModel;
use App\Models\Shop;
use App\Models\User;
use App\Support\Activity;
use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use App\Support\Tenancy;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The gold & silver rate book: which price applies now, how a new rate enters, and who may approve it.
 *
 * RULES
 *  - A rate is the price of one BHORI of a purity. Rates are append-only (see GoldRate); correcting one means
 *    entering a newer one.
 *  - CURRENT rate for a purity at a branch = the approved rate (business-wide, or an override for exactly that
 *    branch) with the latest effective time at or before "now". A branch override therefore wins only while it is
 *    the newest applicable rate; a newer business-wide rate takes over again. Ties go to the later entry.
 *  - Effective times only move FORWARD: a new rate may not be dated before the latest rate already approved for the
 *    same purity and scope, so history can never be rewritten by back-dating.
 *  - APPROVAL (maker–checker): if the shop requires approval (default ON), a rate entered by staff waits as
 *    "pending" until someone holding rates.approve — who is NOT its author — approves it. A rate entered by the
 *    OWNER is approved on entry (the owner is the authority). With approval switched off, every entry is approved
 *    on entry. The decision is one-way (a database trigger forbids re-deciding).
 *  - Every submission/decision is written to the audit log as a sensitive action; a move of more than the shop's
 *    configured alert percentage is flagged in the record and in the API result.
 *  - The rate is stored per bhori. Per-gram figures are for display only (rate ÷ 11.664).
 */
class RateBook
{
    /** Largest rate we accept (taka per bhori) — a typo guard, not a market assumption. */
    public const MAX_RATE = '99999999.99';

    // ------------------------------------------------------------------ reading

    /** The rate in force for a purity at a branch (null branch = business-wide only). */
    public static function current(PurityModel $purity, ?int $branchId = null, ?CarbonInterface $at = null): ?GoldRate
    {
        return self::scope($purity->id, $branchId)
            ->where('status', 'approved')
            ->where('effective_at', '<=', ($at ?? now()))
            ->orderByDesc('effective_at')->orderByDesc('id')
            ->first();
    }

    /** Current rate for every active purity, keyed by purity id (a missing key = no approved rate yet). */
    public static function currentMap(?int $branchId = null): Collection
    {
        return PurityModel::where('is_active', true)->orderBy('sort')->get()
            ->mapWithKeys(fn (PurityModel $p) => [$p->id => self::current($p, $branchId)]);
    }

    /** The approved rate immediately before $rate in the same purity and scope. */
    public static function previous(GoldRate $rate): ?GoldRate
    {
        return GoldRate::query()
            ->where('purity_id', $rate->purity_id)
            ->where('branch_id', $rate->branch_id)
            ->where('status', 'approved')
            ->where(fn ($q) => $q->where('effective_at', '<', $rate->effective_at)
                ->orWhere(fn ($q) => $q->where('effective_at', $rate->effective_at)->where('id', '<', $rate->id)))
            ->orderByDesc('effective_at')->orderByDesc('id')
            ->first();
    }

    /**
     * Change versus the previous approved rate in the same scope.
     *
     * @return array{amount: string, percent: string, direction: 'up'|'down'|'flat'}|null
     */
    public static function change(GoldRate $rate): ?array
    {
        $prev = self::previous($rate);
        if (! $prev) {
            return null;
        }

        $new = Decimal::of($rate->rate_per_bhori);
        $old = Decimal::of($prev->rate_per_bhori);
        $amount = $new->sub($old);
        $percent = $old->isZero() ? Decimal::zero() : $amount->div($old, 4)->mul(100);

        return [
            'amount' => $amount->toScale(2),
            'percent' => $percent->round(2, RoundingMode::HalfUp)->toString(),
            'direction' => $amount->sign() > 0 ? 'up' : ($amount->sign() < 0 ? 'down' : 'flat'),
        ];
    }

    /** Taka per gram, for display only. */
    public static function perGram(string|Decimal $ratePerBhori): string
    {
        return Decimal::of($ratePerBhori)->div(Weight::GRAMS_PER_BHORI, 2)->toScale(2);
    }

    // ------------------------------------------------------------------ writing

    /**
     * Enter rates for one or more purities at once.
     *
     * @param  array<int,string>  $ratesByPurityId  purity id => taka per bhori
     * @return Collection<int,GoldRate>
     */
    public static function submit(User $by, array $ratesByPurityId, CarbonInterface $effectiveAt, string $source = 'manual', ?string $sourceUrl = null, ?string $note = null, ?int $branchId = null): Collection
    {
        $shop = Tenancy::shop();
        $root = $shop->businessRootId();

        if ($branchId !== null) {
            $branch = Shop::withoutGlobalScopes()->find($branchId);
            if (! $branch || $branch->businessRootId() !== $root) {
                throw ValidationException::withMessages(['branch_id' => 'এই শাখাটি আপনার ব্যবসার নয়।']);
            }
        }

        $approveOnEntry = $by->isOwner() || ! (bool) $shop->setting('rates.require_approval', true);
        // settings arrive from JSON as int/float; Decimal refuses floats on purpose, so normalise to a string
        $alertAt = $shop->setting('rates.alert_change_percent');
        $alertAt = ($alertAt === null || $alertAt === '') ? null : (string) $alertAt;

        return DB::transaction(function () use ($by, $ratesByPurityId, $effectiveAt, $source, $sourceUrl, $note, $branchId, $root, $approveOnEntry, $alertAt) {
            $created = collect();

            foreach ($ratesByPurityId as $purityId => $raw) {
                $purity = PurityModel::where('is_active', true)->find($purityId);
                if (! $purity) {
                    throw ValidationException::withMessages(["rates.{$purityId}" => 'এই পিউরিটি পাওয়া যায়নি বা নিষ্ক্রিয়।']);
                }

                $rate = self::parseRate($raw, "rates.{$purityId}");

                // effective times only move forward within a purity + scope
                $latest = self::scope($purity->id, $branchId, exact: true)->where('status', 'approved')->max('effective_at');
                if ($latest && $effectiveAt->lt(Carbon::parse($latest))) {
                    throw ValidationException::withMessages(["rates.{$purityId}" => 'এর চেয়ে নতুন সময়ের একটি অনুমোদিত রেট আগেই আছে — পুরনো সময়ে রেট দেওয়া যায় না।']);
                }

                $row = GoldRate::create([
                    'shop_id' => $root,
                    'purity_id' => $purity->id,
                    'branch_id' => $branchId,
                    'rate_per_bhori' => $rate->toScale(2),
                    'effective_at' => $effectiveAt,
                    'source' => $source,
                    'source_url' => $sourceUrl,
                    'note' => $note,
                    'status' => $approveOnEntry ? 'approved' : 'pending',
                    'created_by' => $by->id,
                    'decided_by' => $approveOnEntry ? $by->id : null,
                    'decided_at' => $approveOnEntry ? now() : null,
                ]);

                $change = $approveOnEntry ? self::change($row) : self::pendingChange($row);
                $alert = $change && $alertAt !== null && Decimal::of($change['percent'])->abs()->gt($alertAt);

                Activity::log('rate.submit', "রেট দেওয়া হয়েছে: {$purity->code} = {$rate->toScale(2)} /ভরি".($approveOnEntry ? '' : ' (অনুমোদনের অপেক্ষায়)'), $row, [
                    'purity' => $purity->code, 'rate_per_bhori' => $rate->toScale(2), 'branch_id' => $branchId, 'status' => $row->status,
                    'effective_at' => $effectiveAt->toDateTimeString(), 'source' => $source, 'change_percent' => $change['percent'] ?? null, 'alert' => $alert,
                ], sensitive: true);

                $created->push($row->setAttribute('alert', $alert));
            }

            return $created;
        });
    }

    public static function approve(GoldRate $rate, User $by): GoldRate
    {
        return self::decide($rate, $by, approve: true);
    }

    public static function reject(GoldRate $rate, User $by, ?string $reason = null): GoldRate
    {
        return self::decide($rate, $by, approve: false, reason: $reason);
    }

    // ------------------------------------------------------------------ internals

    private static function decide(GoldRate $rate, User $by, bool $approve, ?string $reason = null): GoldRate
    {
        return DB::transaction(function () use ($rate, $by, $approve, $reason) {
            $locked = GoldRate::whereKey($rate->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPending()) {
                throw ValidationException::withMessages(['rate' => 'এই রেটের সিদ্ধান্ত আগেই হয়ে গেছে।']);
            }

            // maker–checker: whoever entered a rate can never decide it
            if ((int) $locked->created_by === (int) $by->id) {
                throw ValidationException::withMessages(['rate' => 'যিনি রেট দিয়েছেন তিনি নিজে সেটি অনুমোদন বা বাতিল করতে পারবেন না।']);
            }

            // approving must not slip a rate in BEHIND one that is already in force
            if ($approve) {
                $latest = self::scope($locked->purity_id, $locked->branch_id, exact: true)->where('status', 'approved')->max('effective_at');
                if ($latest && $locked->effective_at->lt(Carbon::parse($latest))) {
                    throw ValidationException::withMessages(['rate' => 'এর চেয়ে নতুন সময়ের একটি রেট ইতিমধ্যে অনুমোদিত — এটি আর অনুমোদন করা যাবে না।']);
                }
            }

            $locked->update([
                'status' => $approve ? 'approved' : 'rejected',
                'decided_by' => $by->id,
                'decided_at' => now(),
                'reject_reason' => $approve ? null : $reason,
            ]);

            $change = $approve ? self::change($locked) : null;
            Activity::log($approve ? 'rate.approve' : 'rate.reject', ($approve ? 'রেট অনুমোদিত' : 'রেট বাতিল').": {$locked->purity->code} = {$locked->rate_per_bhori}", $locked, [
                'purity' => $locked->purity->code, 'rate_per_bhori' => $locked->rate_per_bhori, 'created_by' => $locked->created_by,
                'change_percent' => $change['percent'] ?? null, 'reason' => $reason,
            ], sensitive: true);

            return $locked->fresh();
        });
    }

    /** How a still-pending rate would move the price if it were approved now. */
    private static function pendingChange(GoldRate $rate): ?array
    {
        $current = self::scope($rate->purity_id, $rate->branch_id, exact: true)->where('status', 'approved')
            ->orderByDesc('effective_at')->orderByDesc('id')->first();
        if (! $current) {
            return null;
        }

        $old = Decimal::of($current->rate_per_bhori);
        $amount = Decimal::of($rate->rate_per_bhori)->sub($old);

        return [
            'amount' => $amount->toScale(2),
            'percent' => $old->isZero() ? '0' : $amount->div($old, 4)->mul(100)->round(2)->toString(),
            'direction' => $amount->sign() > 0 ? 'up' : ($amount->sign() < 0 ? 'down' : 'flat'),
        ];
    }

    /** Public so the controller can show a pending rate's would-be change. */
    public static function wouldChange(GoldRate $rate): ?array
    {
        return $rate->isPending() ? self::pendingChange($rate) : self::change($rate);
    }

    /**
     * Rates visible to a branch: business-wide ones plus that branch's overrides. With $exact the scope is exactly
     * one level (used for the forward-only rule and for change-vs-previous, which compare like with like).
     */
    private static function scope(int $purityId, ?int $branchId, bool $exact = false)
    {
        $q = GoldRate::query()->where('purity_id', $purityId);

        if ($exact) {
            return $branchId === null ? $q->whereNull('branch_id') : $q->where('branch_id', $branchId);
        }

        return $q->where(fn ($w) => $w->whereNull('branch_id')->when($branchId, fn ($x) => $x->orWhere('branch_id', $branchId)));
    }

    private static function parseRate(mixed $raw, string $field): Decimal
    {
        try {
            $rate = Decimal::of(is_string($raw) ? trim($raw) : $raw);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages([$field => 'রেট একটি সঠিক সংখ্যা হতে হবে।']);
        }

        if (! $rate->isPositive() || $rate->gt(self::MAX_RATE) || $rate->scale() > 2) {
            throw ValidationException::withMessages([$field => 'রেট শূন্যের বেশি হতে হবে এবং পয়সা পর্যন্ত (দুই দশমিক) লেখা যাবে।']);
        }

        return $rate;
    }
}
