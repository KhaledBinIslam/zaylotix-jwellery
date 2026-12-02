<?php

namespace App\Support\Reports;

use App\Models\Shop;
use App\Models\User;
use App\Support\LedgerScreens\LedgerActions;
use App\Support\Tenancy;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What one report request may see: a period (from/to, inclusive calendar days, Asia/Dhaka) and a branch.
 *
 *  - The OWNER may pick any branch of the business, or none (= the whole business, every branch together).
 *  - Everybody else is fenced to the branch they are acting for (Tenancy::id()). Asking for another branch is a 403,
 *    never a silent switch, so a figure on screen can never belong to a branch the user is not allowed to see.
 *  - A branch id that is not part of this business is a 404 (it does not exist as far as this business is concerned).
 *
 * Every report reads with explicit `business_id = root` AND `shop_id IN shopIds()` filters, never a global scope alone.
 */
final class ReportScope
{
    public const MAX_DAYS = 400;

    /** @param list<int> $shopIds */
    private function __construct(
        public readonly int $rootId,
        public readonly ?int $branchId,
        public readonly array $shopIds,
        public readonly string $from,
        public readonly string $to,
        public readonly bool $owner,
    ) {
    }

    public static function fromRequest(Request $request, User $user): self
    {
        $shop = Tenancy::shop();
        $rootId = $shop->businessRootId();
        $all = array_map('intval', Tenancy::businessShopIds());
        $owner = $user->isOwner();

        $raw = $request->input('branch');
        $asked = ($raw === null || $raw === '' || $raw === 'all') ? null : (ctype_digit((string) $raw) ? (int) $raw : -1);
        if ($asked !== null && ! in_array($asked, $all, true)) {
            abort(404);
        }
        if ($owner) {
            $branch = $asked;
        } else {
            $own = (int) Tenancy::id();
            if ($asked !== null && $asked !== $own) {
                abort(403);
            }
            $branch = $own;
        }

        $today = self::today();
        $to = self::day($request->input('to'), 'to', $today);
        // default start: the 1st of the month of `to` (so `?to=<last month>` alone is a valid period)
        $from = self::day($request->input('from'), 'from', substr($to, 0, 8).'01');
        if ($from > $to) {
            throw ValidationException::withMessages(['from' => __('reports.period_order')]);
        }
        if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > self::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => __('reports.period_too_long', ['days' => self::MAX_DAYS])]);
        }

        return new self($rootId, $branch, $branch === null ? $all : [$branch], $from, $to, $owner);
    }

    /** For callers that already know the scope (dashboard providers, tests). */
    public static function make(int $rootId, ?int $branchId, array $shopIds, string $from, string $to, bool $owner = true): self
    {
        return new self($rootId, $branchId, array_map('intval', $shopIds), $from, $to, $owner);
    }

    public function fromDate(): DateTimeImmutable
    {
        return LedgerActions::day($this->from);
    }

    public function toDate(): DateTimeImmutable
    {
        return LedgerActions::day($this->to);
    }

    /** @return array{from: string, to: string, branch: ?int} */
    public function filters(): array
    {
        return ['from' => $this->from, 'to' => $this->to, 'branch' => $this->branchId];
    }

    /** Branches the user may choose from (owner only; others have nothing to choose). */
    public function branchOptions(): array
    {
        if (! $this->owner) {
            return [];
        }

        return Shop::withoutGlobalScopes()->whereIn('id', Tenancy::businessShopIds())->orderBy('id')->get(['id', 'name'])
            ->map(fn (Shop $s) => ['id' => (int) $s->id, 'name' => $s->name])->values()->all();
    }

    /** Branch names of this business by id (for labelling rows). @return array<int,string> */
    public function branchNames(): array
    {
        return DB::table('shops')->whereIn('id', Tenancy::businessShopIds())->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(int) $id => (string) $n])->all();
    }

    /** Today in the shop's time zone (Carbon, so a test can freeze it). */
    public static function today(): string
    {
        return now('Asia/Dhaka')->format('Y-m-d');
    }

    private static function day(mixed $v, string $field, string $default): string
    {
        if ($v === null || $v === '') {
            return $default;
        }
        $v = (string) $v;
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw ValidationException::withMessages([$field => __('validation.date', ['attribute' => __('validation.attributes.'.$field) ?: $field])]);
        }

        return $v;
    }
}
