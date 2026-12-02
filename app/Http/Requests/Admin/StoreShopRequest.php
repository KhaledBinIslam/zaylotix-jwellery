<?php

namespace App\Http\Requests\Admin;

use App\Support\Security\PasswordPolicy;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreShopRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // gated by the `admin` middleware on the route
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20', 'unique:shops,phone'],
            'area' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'owner_name' => ['nullable', 'string', 'max:255'],
            'plan' => ['required', 'in:trial,monthly,yearly'],
            'account_type' => ['nullable', 'in:demo,trial,paid,internal'],
            'monthly_fee' => ['nullable', 'numeric', 'min:0'],
            // null = fall back to StaffController::DEFAULT_STAFF_CAP
            'staff_limit' => ['nullable', 'integer', 'min:0'],
            'subscription_start' => ['required', 'date'],
            'subscription_expiry' => ['required', 'date', 'after_or_equal:subscription_start'],
            'lang' => ['required', 'in:bn,en'],

            // A jewellery business holds gold and money records: the owner's initial password is held to
            // the same policy as the platform administrator's (length, mixed classes, no common words,
            // no name/phone) instead of the old POS's 4-character minimum.
            'owner_password' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail) {
                $personal = array_filter([(string) $this->input('owner_name'), (string) $this->input('name'), (string) $this->input('phone')]);
                foreach (PasswordPolicy::violations((string) $value, $personal) as $violation) {
                    $fail("The owner password {$violation}.");
                }
            }],

            'features' => ['nullable', 'array'],
            'features.*' => ['string', 'exists:features,key'],
        ];
    }
}
