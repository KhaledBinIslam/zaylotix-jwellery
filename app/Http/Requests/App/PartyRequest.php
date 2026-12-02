<?php

namespace App\Http\Requests\App;

use App\Support\Parties\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Shared validation for creating and editing a party (customer / supplier). Authorisation is the route's
 * `perm:customers.manage` gate. Bangla digits are folded to ASCII before validating, so what is checked is what is
 * stored. A failed validation never flashes the submitted input back into the session (it would carry the NID).
 */
abstract class PartyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['phone', 'phone2', 'nid'] as $key) {
            if (is_string($this->input($key))) {
                $merge[$key] = trim(PhoneNumber::ascii($this->input($key)));
            }
        }
        if (is_string($this->input('credit_limit'))) {
            $clean = trim(preg_replace('/[\s,৳]/u', '', PhoneNumber::ascii($this->input('credit_limit'))) ?? '');
            $merge['credit_limit'] = $clean === '' ? null : $clean;
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        $phone = ['nullable', 'string', 'max:32', function (string $attribute, mixed $value, Closure $fail) {
            if (is_string($value) && $value !== '' && ! PhoneNumber::isValid($value)) {
                $fail(__('parties.phone_invalid'));
            }
        }];

        return [
            'name' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'phone' => $phone,
            'phone2' => [...$phone, function (string $attribute, mixed $value, Closure $fail) {
                if (is_string($value) && $value !== '' && PhoneNumber::digits($value) === PhoneNumber::digits((string) $this->input('phone'))) {
                    $fail(__('parties.phone_same'));
                }
            }],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'area' => ['nullable', 'string', 'max:255'],
            // a legal identifier: never checked against a hard-coded format, only length
            'nid' => ['nullable', 'string', 'min:5', 'max:30'],
            'clear_nid' => ['sometimes', 'boolean'],
            'birthday' => ['nullable', 'date_format:Y-m-d', 'after:1900-01-01', 'before_or_equal:today'],
            'anniversary' => ['nullable', 'date_format:Y-m-d', 'after:1900-01-01', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'credit_limit' => ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail) {
                if ($value !== null && self::money($value) === null) {
                    $fail(__('parties.credit_limit_invalid'));
                }
            }],
            'is_customer' => ['sometimes', 'boolean'],
            'is_supplier' => ['sometimes', 'boolean'],
            'confirm_duplicate' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['notes' => __('parties.attr_notes'), 'is_customer' => __('parties.attr_role'), 'is_supplier' => __('parties.attr_role')];
    }

    /** "5" → "5.00", ".5" → "0.50", "5." → "5.00"; null when not a non-negative amount of at most 14 digits and 2 decimals. */
    public static function money(string $value): ?string
    {
        if (preg_match('/^(\d*)(?:\.(\d*))?$/', $value, $m) !== 1 || ($m[1] === '' && ($m[2] ?? '') === '')) {
            return null;
        }
        $int = ltrim($m[1], '0') ?: '0';
        $frac = $m[2] ?? '';
        if (strlen($int) > 14 || strlen($frac) > 2) {
            return null;
        }

        return $int.'.'.str_pad($frac, 2, '0');
    }

    /** Validated input with the credit limit as an exact two-decimal string. */
    public function payload(): array
    {
        $data = $this->validated();
        if (array_key_exists('credit_limit', $data) && $data['credit_limit'] !== null) {
            $data['credit_limit'] = self::money($data['credit_limit']);
        }

        return $data;
    }

    protected function failedValidation(Validator $validator): void
    {
        if ($this->expectsJson()) {
            parent::failedValidation($validator);
        }

        throw new HttpResponseException(redirect($this->getRedirectUrl())->withErrors($validator->errors(), $this->errorBag));
    }
}
