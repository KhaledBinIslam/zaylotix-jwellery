<?php

namespace App\Support\Ledger;

use App\Models\Account;
use App\Models\Shop;
use App\Support\Accounting\ChartOfAccountsTemplate;
use LogicException;

/**
 * The chart of accounts every new jewellery business starts with (ChartOfAccountsTemplate, persisted).
 *
 * Idempotent, same contract as PurityCatalog::seedFor(): running it again adds only the system accounts that are
 * missing and NEVER overwrites the shop's own edits (renamed, re-sorted or deactivated accounts stay as they are).
 * An account is matched by its `system_key`. If a missing system account's CODE is already taken by an account the
 * shop created itself, seeding stops with an explicit error instead of guessing which one is meant.
 *
 * No journals, balances or demo rows are created: a new business starts with an empty ledger.
 */
class ChartOfAccounts
{
    public static function seedFor(Shop $business): void
    {
        $root = $business->businessRootId();

        foreach (ChartOfAccountsTemplate::accounts() as $index => $entry) {
            $existing = Account::withoutGlobalScopes()->where('shop_id', $root)->where('system_key', $entry['system_key'])->exists();
            if ($existing) {
                continue;
            }

            $clash = Account::withoutGlobalScopes()->where('shop_id', $root)->where('code', $entry['code'])->first();
            if ($clash) {
                throw new LogicException(sprintf(
                    "Cannot add system account '%s' (%s) to business %d: code %s is already used by the shop's own account '%s'. Change that account's code first.",
                    $entry['system_key'],
                    $entry['name_en'],
                    $root,
                    $entry['code'],
                    $clash->name_en,
                ));
            }

            Account::withoutGlobalScopes()->create([
                'shop_id' => $root,
                'code' => $entry['code'],
                'system_key' => $entry['system_key'],
                'name_bn' => $entry['name_bn'],
                'name_en' => $entry['name_en'],
                'type' => $entry['type'],
                'unit' => $entry['unit'],
                'party_type' => $entry['party_type'],
                'is_memo' => $entry['memo'],
                'is_system' => true,
                'is_active' => true,
                'sort' => ($index + 1) * 10,
            ]);
        }

        Account::flushCache();
    }
}
