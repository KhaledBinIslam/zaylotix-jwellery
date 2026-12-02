<?php

/**
 * The fixed catalogue of actions a shop owner can grant to staff — Zaylotix Jewellery ERP.
 *
 * Granular on purpose (Module 15): the sensitive operations the business must be able to
 * restrict — rate changes, stock/weight adjustments, mortgage edits, discounts, sales
 * cancellation, ledger adjustments, financial corrections — each have their OWN key, so a
 * salesperson can sell without being able to discount or cancel, and an accountant can read
 * the books without being able to change a gold rate.
 *
 * The owner always holds every permission implicitly. A key here maps to a `perm:<key>`
 * route gate and to a menu entry; every use of a *sensitive* key also writes an audit-log row.
 *
 * Roles (Manager, Accountant, Salesperson, Cashier, Karigar and any custom role) are just named
 * permission sets — see config/staff_roles.php. This file is the catalogue; it never changes at
 * runtime and is not admin-editable.
 */

return [

    // ---- ড্যাশবোর্ড
    'dashboard.view' => ['label_bn' => 'ড্যাশবোর্ড দেখা', 'label_en' => 'View dashboard', 'category' => 'dashboard'],

    // ---- রেট
    'rates.view' => ['label_bn' => 'স্বর্ণ/রুপার রেট দেখা', 'label_en' => 'View gold & silver rates', 'category' => 'rates'],
    'rates.update' => ['label_bn' => 'রেট এন্ট্রি/পরিবর্তন', 'label_en' => 'Enter / change rates', 'category' => 'rates', 'sensitive' => true],
    'rates.approve' => ['label_bn' => 'রেট অনুমোদন', 'label_en' => 'Approve rates', 'category' => 'rates', 'sensitive' => true],
    'rates.override_branch' => ['label_bn' => 'শাখার জন্য আলাদা রেট', 'label_en' => 'Override rate for a branch', 'category' => 'rates', 'sensitive' => true],
    'calculator.use' => ['label_bn' => 'স্বর্ণ ক্যালকুলেটর', 'label_en' => 'Gold calculator', 'category' => 'rates'],

    // ---- বিক্রি
    'pos.sell' => ['label_bn' => 'বিক্রি (জুয়েলারি POS)', 'label_en' => 'Sell (jewellery POS)', 'category' => 'sales'],
    'sales.view' => ['label_bn' => 'বিক্রির ইতিহাস', 'label_en' => 'Sales history', 'category' => 'sales'],
    'sales.credit' => ['label_bn' => 'বাকি / কিস্তিতে বিক্রি', 'label_en' => 'Credit & installment sales', 'category' => 'sales'],
    'sales.discount' => ['label_bn' => 'ডিসকাউন্ট দেওয়া', 'label_en' => 'Give discounts', 'category' => 'sales', 'sensitive' => true],
    'sales.cancel' => ['label_bn' => 'বিক্রি বাতিল (রিভার্সাল)', 'label_en' => 'Cancel a sale (reversal)', 'category' => 'sales', 'sensitive' => true],

    // ---- স্টক
    'inventory.view' => ['label_bn' => 'স্টক দেখা', 'label_en' => 'View stock', 'category' => 'stock'],
    'inventory.manage' => ['label_bn' => 'গহনা যোগ/সম্পাদনা', 'label_en' => 'Add / edit jewellery items', 'category' => 'stock'],
    'inventory.adjust' => ['label_bn' => 'স্টক/ওজন সংশোধন', 'label_en' => 'Adjust stock / weight', 'category' => 'stock', 'sensitive' => true],
    'inventory.approve_adjust' => ['label_bn' => 'স্টক সংশোধন অনুমোদন', 'label_en' => 'Approve stock adjustments', 'category' => 'stock', 'sensitive' => true],
    'inventory.audit' => ['label_bn' => 'স্টক অডিট (গণনা)', 'label_en' => 'Physical stock audit', 'category' => 'stock'],
    'inventory.transfer' => ['label_bn' => 'শাখায় স্টক স্থানান্তর', 'label_en' => 'Transfer stock between branches', 'category' => 'stock'],
    'barcode.print' => ['label_bn' => 'বারকোড লেবেল প্রিন্ট', 'label_en' => 'Print barcode labels', 'category' => 'stock'],

    // ---- পুরাতন স্বর্ণ
    'oldgold.view' => ['label_bn' => 'পুরাতন স্বর্ণ দেখা', 'label_en' => 'View old-gold transactions', 'category' => 'oldgold'],
    'oldgold.manage' => ['label_bn' => 'পুরাতন স্বর্ণ ক্রয়/বদল', 'label_en' => 'Buy / exchange old gold', 'category' => 'oldgold'],

    // ---- কাস্টমার ও লেজার
    'customers.view' => ['label_bn' => 'কাস্টমার তালিকা', 'label_en' => 'View customers', 'category' => 'customers'],
    'customers.manage' => ['label_bn' => 'কাস্টমার যোগ/সম্পাদনা', 'label_en' => 'Add / edit customers', 'category' => 'customers'],
    'ledger.view' => ['label_bn' => 'টাকা ও স্বর্ণের লেজার দেখা', 'label_en' => 'View money & gold ledgers', 'category' => 'customers'],
    'ledger.collect' => ['label_bn' => 'বকেয়া আদায় (হালখাতা)', 'label_en' => 'Collect dues (halkhata)', 'category' => 'customers'],
    'ledger.adjust' => ['label_bn' => 'লেজার সমন্বয়', 'label_en' => 'Ledger adjustments', 'category' => 'customers', 'sensitive' => true],
    'messages.send' => ['label_bn' => 'SMS / WhatsApp পাঠানো', 'label_en' => 'Send SMS / WhatsApp', 'category' => 'customers'],

    // ---- বন্ধক
    'mortgage.view' => ['label_bn' => 'বন্ধক দেখা', 'label_en' => 'View mortgages', 'category' => 'mortgage'],
    'mortgage.manage' => ['label_bn' => 'নতুন বন্ধক / সুদ আদায় / আংশিক ফেরত', 'label_en' => 'New mortgage, interest, partial repayment', 'category' => 'mortgage'],
    'mortgage.edit' => ['label_bn' => 'বন্ধকের তথ্য সংশোধন', 'label_en' => 'Edit mortgage records', 'category' => 'mortgage', 'sensitive' => true],
    'mortgage.redeem' => ['label_bn' => 'বন্ধক ছাড়ানো / নবায়ন / মেয়াদ বৃদ্ধি', 'label_en' => 'Redeem / renew / extend mortgage', 'category' => 'mortgage'],

    // ---- কারিগর
    'karigar.view' => ['label_bn' => 'কারিগর ও কাজের অবস্থা দেখা', 'label_en' => 'View karigars & work status', 'category' => 'karigar'],
    'karigar.manage' => ['label_bn' => 'কারিগর/ওয়ার্ক অর্ডার পরিচালনা', 'label_en' => 'Manage karigars & work orders', 'category' => 'karigar'],
    'karigar.gold' => ['label_bn' => 'কারিগরকে স্বর্ণ দেওয়া/ফেরত নেওয়া', 'label_en' => 'Issue / receive gold to karigars', 'category' => 'karigar', 'sensitive' => true],

    // ---- কাস্টম অর্ডার
    'orders.view' => ['label_bn' => 'কাস্টম অর্ডার দেখা', 'label_en' => 'View custom orders', 'category' => 'orders'],
    'orders.manage' => ['label_bn' => 'কাস্টম অর্ডার পরিচালনা', 'label_en' => 'Manage custom orders', 'category' => 'orders'],

    // ---- হিসাব
    'khata.view' => ['label_bn' => 'আয়-ব্যয়ের খাতা দেখা', 'label_en' => 'View income & expense khata', 'category' => 'accounts'],
    'khata.manage' => ['label_bn' => 'আয়-ব্যয় / ক্যাশ এন্ট্রি', 'label_en' => 'Record income, expense & cash', 'category' => 'accounts'],
    'accounts.view' => ['label_bn' => 'হিসাব বিবরণী (লেজার, ট্রায়াল ব্যালান্স, লাভ-ক্ষতি)', 'label_en' => 'View accounting statements', 'category' => 'accounts'],
    'accounts.journal' => ['label_bn' => 'ম্যানুয়াল জার্নাল এন্ট্রি', 'label_en' => 'Post manual journal entries', 'category' => 'accounts', 'sensitive' => true],
    'accounts.correct' => ['label_bn' => 'আর্থিক সংশোধন (রিভার্সাল)', 'label_en' => 'Financial corrections (reversals)', 'category' => 'accounts', 'sensitive' => true],

    // ---- রিপোর্ট
    'reports.view' => ['label_bn' => 'রিপোর্ট দেখা', 'label_en' => 'View reports', 'category' => 'reports'],
    'reports.export' => ['label_bn' => 'রিপোর্ট এক্সপোর্ট', 'label_en' => 'Export reports', 'category' => 'reports'],
    'audit.view' => ['label_bn' => 'অডিট লগ দেখা', 'label_en' => 'View audit log', 'category' => 'reports', 'sensitive' => true],

    // ---- সেটিংস
    // Staff & permission management, subscription/billing and backups are OWNER-ONLY (route-level `owner`
    // middleware), never delegable — so they have no key here.
    'settings.manage' => ['label_bn' => 'দোকানের সেটিংস', 'label_en' => 'Shop settings', 'category' => 'settings', 'sensitive' => true],
];
