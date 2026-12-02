<?php

/**
 * Role presets: named starting points for a staff member's permission set.
 *
 * A "role" in this product is simply a named list of keys from config/staff_permissions.php. The
 * owner picks a preset when creating a staff account and may then tick/untick individual
 * permissions — that edited set IS a custom role. The owner role is implicit (everything) and is
 * not listed here. The platform Super Admin is a separate guard entirely (Admin model).
 *
 * Deliberate omissions (keep them in mind before widening a preset):
 *  - Only the owner can approve rates, approve stock adjustments, post manual journals, make
 *    financial corrections, manage staff or backups. These are segregation-of-duties controls:
 *    the person who enters a rate or a stock adjustment must not be the person who approves it.
 *  - Salesperson and Cashier cannot discount or cancel a sale.
 */

return [

    'manager' => [
        'label_bn' => 'ম্যানেজার', 'label_en' => 'Manager',
        'permissions' => [
            'dashboard.view', 'rates.view', 'rates.update', 'calculator.use',
            'pos.sell', 'sales.view', 'sales.credit', 'sales.discount', 'sales.cancel',
            'inventory.view', 'inventory.manage', 'inventory.adjust', 'inventory.audit', 'inventory.transfer', 'barcode.print',
            'oldgold.view', 'oldgold.manage',
            'customers.view', 'customers.manage', 'ledger.view', 'ledger.collect', 'messages.send',
            'mortgage.view', 'mortgage.manage', 'mortgage.redeem',
            'karigar.view', 'karigar.manage', 'karigar.gold',
            'orders.view', 'orders.manage',
            'khata.view', 'khata.manage', 'accounts.view',
            'reports.view', 'reports.export',
        ],
    ],

    'accountant' => [
        'label_bn' => 'হিসাবরক্ষক', 'label_en' => 'Accountant',
        'permissions' => [
            'dashboard.view', 'rates.view',
            'sales.view', 'inventory.view', 'oldgold.view',
            'customers.view', 'ledger.view', 'ledger.collect',
            'mortgage.view', 'karigar.view', 'orders.view',
            'khata.view', 'khata.manage', 'accounts.view',
            'reports.view', 'reports.export',
        ],
    ],

    'salesperson' => [
        'label_bn' => 'সেলসপারসন', 'label_en' => 'Salesperson',
        'permissions' => [
            'rates.view', 'calculator.use',
            'pos.sell', 'sales.view',
            'inventory.view', 'barcode.print',
            'oldgold.view',
            'customers.view', 'customers.manage',
            'orders.view', 'orders.manage',
        ],
    ],

    'cashier' => [
        'label_bn' => 'ক্যাশিয়ার', 'label_en' => 'Cashier',
        'permissions' => [
            'rates.view', 'calculator.use',
            'pos.sell', 'sales.view',
            'customers.view', 'ledger.view', 'ledger.collect',
            'khata.view', 'khata.manage',
        ],
    ],

    'karigar' => [
        'label_bn' => 'কারিগর', 'label_en' => 'Karigar',
        // a karigar sees only the work queue; records are further limited to their own at the controller level
        'permissions' => ['karigar.view', 'orders.view'],
    ],
];
