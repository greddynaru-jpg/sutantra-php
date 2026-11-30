<?php

namespace App\Http\Requests\Admin;

use App\Models\Customer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $customer = $this->route('customer');

        return [
            'user_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id'),
                Rule::unique('customers', 'user_id')->ignore($customer?->id),
            ],
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:150'],
            'status' => ['sometimes', Rule::in([Customer::STATUS_ACTIVE, Customer::STATUS_INACTIVE])],

            'billing_name' => ['nullable', 'string', 'max:150'],
            'billing_phone' => ['nullable', 'string', 'max:20'],
            'billing_email' => ['nullable', 'email', 'max:150'],
            'billing_address' => ['nullable', 'string', 'max:500'],
            'billing_city' => ['nullable', 'string', 'max:100'],
            'billing_state' => ['nullable', 'string', 'max:100'],
            'billing_pincode' => ['nullable', 'digits:6'],

            'delivery_same_as_billing' => ['sometimes', 'boolean'],
            'delivery_name' => ['nullable', 'string', 'max:150'],
            'delivery_phone' => ['nullable', 'string', 'max:20'],
            'delivery_address' => ['nullable', 'string', 'max:500'],
            'delivery_city' => ['nullable', 'string', 'max:100'],
            'delivery_state' => ['nullable', 'string', 'max:100'],
            'delivery_pincode' => ['nullable', 'digits:6'],

            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
