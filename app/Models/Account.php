<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use App\Support\Accounting\AccountRef;
use App\Support\Accounting\AccountType;
use App\Support\Accounting\Unit;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One account of a business's chart of accounts (table `accounts`, stamped with the business ROOT id).
 *
 * Guards (model level; journal lines additionally reference accounts with RESTRICT in the database):
 *  - `code`, `type` and `unit` cannot change once any journal line uses the account (the sign of every past
 *    balance depends on them). Names, sort and is_active may always change.
 *  - the `system_key` / `is_system` flag of a system account cannot change (code finds "the cash account" by it).
 *  - a system account cannot be deleted; an account with lines cannot be deleted.
 */
class Account extends Model
{
    use BelongsToBusiness;

    protected static bool $stampsBusinessRoot = true;

    protected $fillable = ['shop_id', 'code', 'system_key', 'name_bn', 'name_en', 'type', 'unit', 'party_type', 'is_memo', 'is_system', 'is_active', 'sort'];

    /** @var array<string, self> per-request cache of bySystemKey(), keyed by "<business root>|<key>" */
    private static array $systemKeyCache = [];

    /** The acting shop the cache was filled for; any other tenant empties it. */
    private static ?int $cacheTenant = null;

    protected function casts(): array
    {
        return [
            'is_memo' => 'boolean',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $account) {
            if (AccountType::tryFrom((string) $account->type) === null) {
                throw new LogicException("Account type '{$account->type}' is invalid: use asset, liability, equity, income or expense.");
            }
            if (Unit::tryFrom((string) $account->unit) === null) {
                throw new LogicException("Account unit '{$account->unit}' is invalid: use money or gold.");
            }
        });

        static::updating(function (self $account) {
            foreach (['code', 'type', 'unit'] as $column) {
                if ($account->isDirty($column) && $account->hasLines()) {
                    throw new LogicException(sprintf(
                        "Account %s already has journal lines: its %s cannot change from '%s' to '%s'. Create a new account and stop using this one instead.",
                        $account->getOriginal('code'),
                        $column,
                        $account->getOriginal($column),
                        $account->{$column},
                    ));
                }
            }

            if ($account->getOriginal('is_system') && ($account->isDirty('system_key') || $account->isDirty('is_system'))) {
                throw new LogicException("Account {$account->getOriginal('code')} is a system account: its system key and system flag cannot change.");
            }

            self::flushCache();
        });

        static::deleting(function (self $account) {
            if ($account->is_system) {
                throw new LogicException("Account {$account->code} is a system account and cannot be deleted (deactivate it instead).");
            }
            if ($account->hasLines()) {
                throw new LogicException("Account {$account->code} has journal lines and cannot be deleted (deactivate it instead).");
            }

            self::flushCache();
        });
    }

    /** Has any journal line (money or gold) been posted to this account? */
    public function hasLines(): bool
    {
        return DB::table('journal_money_lines')->where('account_id', $this->getKey())->exists()
            || DB::table('journal_gold_lines')->where('account_id', $this->getKey())->exists();
    }

    /** The accounting library's reference to this account. */
    public function toRef(): AccountRef
    {
        return new AccountRef(
            (int) $this->getKey(),
            (string) $this->code,
            (string) $this->name_en,
            AccountType::from((string) $this->type),
            Unit::from((string) $this->unit),
        );
    }

    public function name(string $lang = 'bn'): string
    {
        return $lang === 'en' ? $this->name_en : $this->name_bn;
    }

    /**
     * The current business's account with this system key (see the ChartOfAccountsTemplate constants).
     * Cached per request; the cache is emptied whenever the tenant changes and whenever an account is saved.
     *
     * @throws LogicException without a tenant, or when the business has no such account (chart not seeded)
     */
    public static function bySystemKey(string $key): self
    {
        $shop = Tenancy::shop();
        if (! $shop) {
            throw new LogicException("Account '{$key}' cannot be resolved without a tenant (no shop resolved).");
        }

        if (self::$cacheTenant !== (int) $shop->id) {
            self::$systemKeyCache = [];
            self::$cacheTenant = (int) $shop->id;
        }

        $root = $shop->businessRootId();
        $cacheKey = $root.'|'.$key;

        if (! isset(self::$systemKeyCache[$cacheKey])) {
            $account = static::query()->where('shop_id', $root)->where('system_key', $key)->first();
            if (! $account) {
                throw new LogicException("This business has no account with system key '{$key}'; seed its chart of accounts first (ChartOfAccounts::seedFor).");
            }
            self::$systemKeyCache[$cacheKey] = $account;
        }

        return self::$systemKeyCache[$cacheKey];
    }

    public static function flushCache(): void
    {
        self::$systemKeyCache = [];
        self::$cacheTenant = null;
    }
}
