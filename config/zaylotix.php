<?php

/*
|--------------------------------------------------------------------------
| Zaylotix Jewellery ERP — product configuration
|--------------------------------------------------------------------------
| Product identity and deployment-level settings. Business rules (rounding,
| tax, interest methods, rate approval…) are NOT here: they are per-tenant
| settings stored in the database so each jewellery shop can configure them.
*/

return [

    'product' => [
        'name' => 'Zaylotix Jewellery ERP',
        'name_bn' => 'জায়লোটিক্স জুয়েলারি ইআরপি',
        'tagline' => 'Where Business Clicks',
        'colors' => [
            'emerald' => '#1FA463',
            'orange' => '#F26A1B',
        ],
    ],

    'database' => [
        // Exact extra database names approved for this deployment (comma-separated),
        // e.g. a hosting provider that forces a prefix: ZAYLOTIX_DB_ALLOWLIST=u123_zjewel
        // The permanent deny-list lives in App\Support\Safety\DatabaseGuard and
        // cannot be overridden from here.
        'allowlist' => env('ZAYLOTIX_DB_ALLOWLIST', ''),
    ],

    // Owner-dashboard tile providers (see App\Support\Dashboard\DashboardWidgets). Each module appends its
    // provider here when it is built; nothing is listed for a module that does not exist yet.
    'dashboard_providers' => [
        \App\Support\Dashboard\RatesWidgets::class,
        \App\Support\Dashboard\LedgerWidgets::class,
        \App\Support\Dashboard\SalesWidgets::class,
        \App\Support\Dashboard\StockWidgets::class,
        \App\Support\Dashboard\MortgageWidgets::class,
    ],

    // Tables whose rows must never be erased together with their business. A business (or any of its
    // branches) with ANY row in one of these can be deactivated but never deleted — completed records
    // are corrected with reversals, not removed (Shop::hasFinancialHistory). Each entry maps a table to
    // the column(s) that hold a shop id. A table that does not exist yet is skipped, so this list can
    // already name modules that are built later; add a module's tables here in the change that creates them.
    'history_tables' => [
        // what the business has paid the platform (platform revenue records)
        'subscription_payments' => ['shop_id'],
        'gateway_payments' => ['shop_id'],
        // the business's own immutable / append-only records
        'audit_logs' => ['shop_id'],
        'gold_rates' => ['shop_id', 'branch_id'],
        // jewellery modules (tables arrive with their phase)
        'journals' => ['shop_id', 'branch_id'],
        'invoices' => ['shop_id'],
        'old_gold_transactions' => ['shop_id'],
        'mortgages' => ['shop_id'],
        'mortgage_items' => ['shop_id'],
        'mortgage_events' => ['shop_id', 'business_id'],
        'old_gold_lines' => ['shop_id'],
        'old_gold_payments' => ['shop_id'],
        'gold_issues' => ['shop_id'],
        'gold_receipts' => ['shop_id'],
        'custom_orders' => ['shop_id', 'business_id'],
        'custom_order_payments' => ['shop_id', 'business_id'],
        'cash_entries' => ['shop_id'],
        // the books (immutable) and the master data / movements the modules create
        'journal_money_lines' => ['shop_id'],
        'journal_gold_lines' => ['shop_id'],
        'parties' => ['shop_id'],
        'items' => ['shop_id'],
        'stock_movements' => ['shop_id'],
        'stock_adjustments' => ['shop_id'],
        'stock_transfers' => ['business_id'],
        'invoice_lines' => ['shop_id'],
        'invoice_payments' => ['shop_id'],
    ],

    // Rows the SYSTEM creates for a business when it is provisioned (purity list, chart of accounts, default item
    // categories). They carry no business record, so they are removed together with a never-used business — see
    // Admin\ShopController::destroy. Map: table => the column holding the business-root shop id. A table that does
    // not exist yet is skipped. Never list a table here whose rows a user or a transaction can create.
    'reference_tables' => [
        'purities' => 'shop_id',
        'accounts' => 'shop_id',
        'item_categories' => 'shop_id',
    ],

    // Weights are stored as DECIMAL(16,5) grams. The bhori/ana/ratti/point unit
    // definitions are physical constants of the traditional system and live in
    // App\Support\Gold\Weight — deliberately NOT here, so there is one source of truth.
];
