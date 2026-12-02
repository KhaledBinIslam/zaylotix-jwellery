<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateShopRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $shopId = $this->route('shop')->id;

        return [
            'name' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20', Rule::unique('shops', 'phone')->ignore($shopId)],
            'area' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'owner_name' => ['nullable', 'string', 'max:255'],
            'plan' => ['required', 'in:trial,monthly,yearly'],
            'account_type' => ['nullable', 'in:demo,trial,paid,internal'],
            'monthly_fee' => ['nullable', 'numeric', 'min:0'],
            // null = fall back to StaffController::DEFAULT_STAFF_CAP — set explicitly to raise/lower this shop's staff cap
            'staff_limit' => ['nullable', 'integer', 'min:0'],
            'status' => ['required', 'in:active,inactive'],
            'subscription_start' => ['required', 'date'],
            'subscription_expiry' => ['required', 'date', 'after_or_equal:subscription_start'],
            // only meaningful for a branch (parent_shop_id set) — see Shop::subscriptionShop(); ignored on a main shop
            'billing_follows_parent' => ['nullable', 'boolean'],
            'lang' => ['required', 'in:bn,en'],

            'features' => ['nullable', 'array'],
            'features.*' => ['string', 'exists:features,key'],
        ];
    }
}
