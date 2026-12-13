<?php

/*
 * Bengali validation messages (stability audit 2026-11-28). Until now there was no lang/ folder at all, so a Bengali-
 * speaking shop owner got "The amount field is required." in the middle of a Bengali screen. Every rule not listed here
 * falls back to the English text, exactly as before — this file only ever improves a message, never removes one.
 * The locale is chosen per request from the user's own language (App\Http\Middleware\SetLocaleFromUser).
 */
return [
    'accepted' => ':attribute গ্রহণ করতে হবে।',
    'after' => ':attribute অবশ্যই :date-এর পরের তারিখ হতে হবে।',
    'after_or_equal' => ':attribute অবশ্যই :date বা তার পরের তারিখ হতে হবে।',
    'alpha_num' => ':attribute-এ শুধু অক্ষর ও সংখ্যা থাকতে পারবে।',
    'array' => ':attribute একটি তালিকা হতে হবে।',
    'before' => ':attribute অবশ্যই :date-এর আগের তারিখ হতে হবে।',
    'before_or_equal' => ':attribute অবশ্যই :date বা তার আগের তারিখ হতে হবে।',
    'between' => [
        'array' => ':attribute-এ :min থেকে :max টির মধ্যে আইটেম থাকতে হবে।',
        'file' => ':attribute অবশ্যই :min থেকে :max কিলোবাইটের মধ্যে হতে হবে।',
        'numeric' => ':attribute অবশ্যই :min থেকে :max-এর মধ্যে হতে হবে।',
        'string' => ':attribute অবশ্যই :min থেকে :max অক্ষরের মধ্যে হতে হবে।',
    ],
    'boolean' => ':attribute হ্যাঁ অথবা না হতে হবে।',
    'confirmed' => ':attribute-এর নিশ্চিতকরণ মিলছে না।',
    'date' => ':attribute সঠিক তারিখ নয়।',
    'date_format' => ':attribute অবশ্যই :format ছকে হতে হবে।',
    'decimal' => ':attribute-এ দশমিকের পর :decimal ঘর থাকতে হবে।',
    'digits' => ':attribute অবশ্যই :digits অঙ্কের হতে হবে।',
    'digits_between' => ':attribute অবশ্যই :min থেকে :max অঙ্কের মধ্যে হতে হবে।',
    'distinct' => ':attribute-এ একই মান দুইবার আছে।',
    'email' => ':attribute সঠিক ইমেইল ঠিকানা নয়।',
    'exists' => 'বাছাই করা :attribute সঠিক নয় (মুছে ফেলা বা অন্য দোকানের হতে পারে)।',
    'file' => ':attribute একটি ফাইল হতে হবে।',
    'filled' => ':attribute ফাঁকা রাখা যাবে না।',
    'gt' => [
        'numeric' => ':attribute অবশ্যই :value-এর চেয়ে বড় হতে হবে।',
        'string' => ':attribute অবশ্যই :value অক্ষরের চেয়ে বেশি হতে হবে।',
    ],
    'gte' => [
        'numeric' => ':attribute অবশ্যই :value বা তার চেয়ে বড় হতে হবে।',
        'string' => ':attribute অবশ্যই :value অক্ষর বা তার চেয়ে বেশি হতে হবে।',
    ],
    'image' => ':attribute একটি ছবি হতে হবে।',
    'in' => 'বাছাই করা :attribute সঠিক নয়।',
    'integer' => ':attribute অবশ্যই পূর্ণ সংখ্যা হতে হবে।',
    'json' => ':attribute সঠিক JSON হতে হবে।',
    'lt' => [
        'numeric' => ':attribute অবশ্যই :value-এর চেয়ে ছোট হতে হবে।',
        'string' => ':attribute অবশ্যই :value অক্ষরের চেয়ে কম হতে হবে।',
    ],
    'lte' => [
        'numeric' => ':attribute অবশ্যই :value বা তার চেয়ে ছোট হতে হবে।',
        'string' => ':attribute অবশ্যই :value অক্ষর বা তার চেয়ে কম হতে হবে।',
    ],
    'max' => [
        'array' => ':attribute-এ :max টির বেশি আইটেম থাকতে পারবে না।',
        'file' => ':attribute :max কিলোবাইটের বেশি হতে পারবে না।',
        'numeric' => ':attribute :max-এর বেশি হতে পারবে না।',
        'string' => ':attribute :max অক্ষরের বেশি হতে পারবে না।',
    ],
    'mimes' => ':attribute অবশ্যই এই ধরনের ফাইল হতে হবে: :values।',
    'mimetypes' => ':attribute অবশ্যই এই ধরনের ফাইল হতে হবে: :values।',
    'min' => [
        'array' => ':attribute-এ কমপক্ষে :min টি আইটেম থাকতে হবে।',
        'file' => ':attribute কমপক্ষে :min কিলোবাইট হতে হবে।',
        'numeric' => ':attribute কমপক্ষে :min হতে হবে।',
        'string' => ':attribute কমপক্ষে :min অক্ষরের হতে হবে।',
    ],
    'min_digits' => ':attribute-এ কমপক্ষে :min অঙ্ক থাকতে হবে।',
    'max_digits' => ':attribute-এ :max অঙ্কের বেশি থাকতে পারবে না।',
    'not_in' => 'বাছাই করা :attribute সঠিক নয়।',
    'numeric' => ':attribute অবশ্যই একটি সংখ্যা হতে হবে।',
    'present' => ':attribute থাকতে হবে।',
    'regex' => ':attribute-এর ধরন সঠিক নয়।',
    'required' => ':attribute দিতে হবে।',
    'required_if' => ':other হলে :attribute দিতে হবে।',
    'required_with' => ':values থাকলে :attribute দিতে হবে।',
    'required_with_all' => ':values থাকলে :attribute দিতে হবে।',
    'required_without' => ':values না থাকলে :attribute দিতে হবে।',
    'required_without_all' => ':values কোনোটিই না থাকলে :attribute দিতে হবে।',
    'same' => ':attribute ও :other মিলতে হবে।',
    'size' => [
        'array' => ':attribute-এ ঠিক :size টি আইটেম থাকতে হবে।',
        'file' => ':attribute অবশ্যই :size কিলোবাইট হতে হবে।',
        'numeric' => ':attribute অবশ্যই :size হতে হবে।',
        'string' => ':attribute অবশ্যই :size অক্ষরের হতে হবে।',
    ],
    'string' => ':attribute অবশ্যই লেখা (টেক্সট) হতে হবে।',
    'unique' => 'এই :attribute আগেই ব্যবহার করা হয়েছে।',
    'uploaded' => ':attribute আপলোড করা যায়নি।',
    'url' => ':attribute সঠিক লিংক নয়।',

    // the field names a jeweller actually sees. A field with no entry here is shown by its raw key, so every module that
    // adds a form field adds its name here in the same change (tests/Unit/Hygiene checks the entries are well-formed).
    'attributes' => [
        // people & contact
        'name' => 'নাম', 'name_en' => 'ইংরেজি নাম', 'phone' => 'মোবাইল নম্বর', 'phone2' => 'দ্বিতীয় মোবাইল নম্বর', 'email' => 'ইমেইল',
        'password' => 'পাসওয়ার্ড', 'address' => 'ঠিকানা', 'area' => 'এলাকা', 'website' => 'ওয়েবসাইট', 'nid' => 'জাতীয় পরিচয়পত্র নম্বর',
        'birthday' => 'জন্মদিন', 'anniversary' => 'বিবাহবার্ষিকী', 'login' => 'ফোন নম্বর/ইমেইল', 'position' => 'পদবি', 'permissions' => 'অনুমতি',
        'customer_id' => 'গ্রাহক', 'supplier_id' => 'সরবরাহকারী', 'party_id' => 'পক্ষ', 'karigar_id' => 'কারিগর', 'credit_limit' => 'বাকির সীমা',
        // business registration
        'trade_license_no' => 'ট্রেড লাইসেন্স নম্বর', 'tin_no' => 'টিআইএন', 'bin_no' => 'বিআইএন',
        // gold rate & purity
        'purity_id' => 'ক্যারেট/খাদ', 'rate_per_bhori' => 'ভরিপ্রতি রেট', 'rates' => 'রেট', 'effective_at' => 'কার্যকর সময়',
        'source' => 'সূত্র', 'source_url' => 'সূত্রের লিংক', 'fineness' => 'বিশুদ্ধতা', 'karat' => 'ক্যারেট', 'branch' => 'শাখা', 'branch_id' => 'শাখা',
        // weight, making, wastage, price
        'gross' => 'মোট ওজন', 'stone' => 'পাথরের ওজন', 'gross_weight' => 'মোট ওজন', 'stone_weight' => 'পাথরের ওজন', 'net_weight' => 'নিট ওজন',
        'bhori' => 'ভরি', 'ana' => 'আনা', 'ratti' => 'রতি', 'point' => 'পয়েন্ট', 'gram' => 'গ্রাম', 'weight' => 'ওজন',
        'making' => 'মজুরি', 'making_type' => 'মজুরির ধরন', 'making_value' => 'মজুরি', 'wastage' => 'ওয়েস্টেজ', 'wastage_type' => 'ওয়েস্টেজের ধরন',
        'wastage_value' => 'ওয়েস্টেজ', 'stone_charge' => 'পাথরের দাম', 'discount' => 'ছাড়', 'tax' => 'ভ্যাট/কর', 'rounding' => 'রাউন্ডিং',
        'gross.gram' => 'মোট ওজন (গ্রাম)', 'stone.gram' => 'পাথরের ওজন (গ্রাম)', 'making.value' => 'মজুরি', 'wastage.value' => 'ওয়েস্টেজ', 'discount.value' => 'ছাড়',
        // stock
        'category_id' => 'ধরন', 'tag_no' => 'ট্যাগ নম্বর', 'barcode' => 'বারকোড', 'design_no' => 'ডিজাইন নম্বর', 'cost_price' => 'ক্রয়মূল্য',
        'status' => 'অবস্থা', 'to_shop_id' => 'গন্তব্য শাখা', 'item_id' => 'গহনা',
        // money & documents
        'amount' => 'টাকার পরিমাণ', 'method' => 'পেমেন্ট মাধ্যম', 'payments' => 'পেমেন্ট', 'lines' => 'লাইন', 'items' => 'গহনার তালিকা',
        'reason' => 'কারণ', 'memo' => 'বিবরণ', 'note' => 'নোট', 'description' => 'বিবরণ', 'date' => 'তারিখ', 'from' => 'শুরুর তারিখ', 'to' => 'শেষের তারিখ',
        'client_uuid' => 'অনুরোধের আইডি', 'q' => 'অনুসন্ধান',
        // POS / invoices
        'expected_total' => 'দেখানো মোট', 'customer' => 'গ্রাহক', 'paper' => 'কাগজের মাপ', 'rate' => 'রেট', 'reference' => 'রেফারেন্স',
        // old gold
        'old_gold' => 'পুরাতন স্বর্ণ', 'deduction_percent' => 'খাদ বাদ (%)', 'fine_weight' => 'বিশুদ্ধ স্বর্ণের ওজন', 'transaction' => 'লেনদেন', 'type' => 'ধরন',
        // mortgage (bondhok)
        'principal' => 'আসল', 'start_date' => 'শুরুর তারিখ', 'maturity_date' => 'মেয়াদ শেষের তারিখ', 'new_maturity' => 'নতুন মেয়াদ',
        'interest_method' => 'সুদের পদ্ধতি', 'monthly_rate_percent' => 'মাসিক সুদের হার', 'fixed_monthly_amount' => 'মাসিক নির্দিষ্ট সুদ',
        'day_count' => 'দিন গণনা', 'allocation' => 'জমার বণ্টন', 'minimum_charge_days' => 'ন্যূনতম সুদের দিন', 'grace_days' => 'ছাড়ের দিন',
        'capitalization' => 'সুদ আসলে যোগ', 'disbursed_via' => 'ঋণ প্রদানের মাধ্যম', 'appraised_value' => 'আনুমানিক মূল্য', 'photo' => 'ছবি',
        'kind' => 'ধরন', 'interest_settled' => 'সুদ পরিশোধ', 'as_of' => 'তারিখ পর্যন্ত', 'mortgage' => 'বন্ধক', 'notes' => 'নোট',
        // settings (new module sections)
        'inventory.tag_prefix' => 'ট্যাগ নম্বরের শুরু', 'inventory.require_adjust_approval' => 'সংশোধনে অনুমোদন',
        'invoicing.number_prefix' => 'চালান নম্বরের শুরু', 'oldgold.deduction_percent' => 'পুরাতন স্বর্ণে খাদ বাদ (%)',
        'mortgage.default_policy.method' => 'সুদের পদ্ধতি', 'mortgage.default_policy.monthly_rate_percent' => 'মাসিক সুদের হার',
        'mortgage.default_policy.fixed_monthly_amount' => 'মাসিক নির্দিষ্ট সুদ', 'mortgage.default_policy.day_count' => 'দিন গণনা',
        'mortgage.default_policy.allocation' => 'জমার বণ্টন', 'mortgage.default_policy.grace_days' => 'ছাড়ের দিন',
        'mortgage.default_policy.minimum_charge_days' => 'ন্যূনতম সুদের দিন', 'mortgage.default_policy.rounding_scale' => 'দশমিকের ঘর',
        'mortgage.default_policy.rounding_mode' => 'গোল করার নিয়ম', 'mortgage.agreement_text' => 'বন্ধকের চুক্তির লেখা',
        'mortgage.receipt_text' => 'বন্ধকের রসিদের লেখা', 'mortgage.due_soon_days' => 'মেয়াদ শেষের আগাম সতর্কতা (দিন)',
        'mortgage.number_prefix' => 'বন্ধক নম্বরের শুরু', 'karigar.default_wastage_percent' => 'কারিগরের ডিফল্ট ওয়েস্টেজ (%)',
        // karigar / work orders
        'design' => 'ডিজাইন', 'order_date' => 'অর্ডারের তারিখ', 'expected_return_date' => 'ফেরতের সম্ভাব্য তারিখ', 'wage_type' => 'মজুরির ধরন',
        'wage_value' => 'মজুরির হার', 'allowed_wastage_percent' => 'অনুমোদিত ওয়েস্টেজ (%)', 'accept_over_limit' => 'সীমার বেশি ওয়েস্টেজ গ্রহণ',
        'work_order' => 'ওয়ার্ক অর্ডার',
        // stock receive → ledger
        'paid_with' => 'মূল্য পরিশোধের মাধ্যম', 'supplier_party_id' => 'সরবরাহকারী',
        // halkhata / WhatsApp Business
        'min_due' => 'ন্যূনতম বকেয়া', 'sort' => 'সাজানো', 'template_key' => 'টেমপ্লেট', 'template' => 'বার্তার লেখা', 'party_ids' => 'গ্রাহক',
        'purpose' => 'বার্তার উদ্দেশ্য', 'channel' => 'মাধ্যম', 'lang' => 'ভাষা', 'confirm' => 'নিশ্চিতকরণ',
        'phone_number_id' => 'Phone Number ID', 'access_token' => 'Access token', 'waba_id' => 'WABA ID', 'send_type' => 'টেমপ্লেটের ধরন',
        'template_name' => 'Meta টেমপ্লেটের নাম', 'language_code' => 'ভাষার কোড', 'message' => 'বার্তা', 'label' => 'নাম', 'is_active' => 'চালু',
        // custom orders
        'design_notes' => 'ডিজাইনের বিবরণ', 'promised_date' => 'ডেলিভারির প্রতিশ্রুত তারিখ', 'weight_min' => 'আনুমানিক ন্যূনতম ওজন',
        'weight_max' => 'আনুমানিক সর্বোচ্চ ওজন', 'work_order_id' => 'ওয়ার্ক অর্ডার', 'photos' => 'ছবি', 'photos.*' => 'ছবি',
        'refund_method' => 'অগ্রিম ফেরতের মাধ্যম', 'order' => 'কাস্টম অর্ডার',
        // ornaments
        'sale_price' => 'বিক্রয় মূল্য', 'low_stock_level' => 'কম মজুদের সীমা', 'quantity' => 'পরিমাণ',
        'quantity_delta' => 'পরিমাণের পরিবর্তন', 'unit_cost' => 'প্রতি পিসের ক্রয় মূল্য', 'to_shop_id' => 'যে শাখায় যাবে', 'ornaments' => 'অর্নামেন্টস',
    ],
];
