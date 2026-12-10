<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class BulkOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Authorization is enforced by the route's auth:sanctum + role middleware.
        return true;
    }

    /**
     * @return array<string,mixed>
     */
    public function rules(): array
    {
        $updating = $this->isMethod('PUT') || $this->isMethod('PATCH');
        $required = $updating ? 'sometimes' : 'required';

        return [
            'date' => [$required, 'date_format:Y-m-d'],
            'company' => ['nullable', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:2000'],
            'item_description' => [$required, 'string', 'max:255'],
            'qty' => [$required, 'numeric', 'gt:0'],
            'price' => [$required, 'numeric', 'min:0'],
            'delivery_charges' => ['nullable', 'numeric', 'min:0'],

            // Editable seller details, saved with each order.
            'seller_name' => ['nullable', 'string', 'max:200'],
            'seller_address' => ['nullable', 'string', 'max:2000'],
            'seller_phone' => ['nullable', 'string', 'max:30'],
            'fssai_registration' => ['nullable', 'string', 'max:100'],
            'udyam_registration' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<string,string>
     */
    public function messages(): array
    {
        return [
            'date.required' => 'The order date is required.',
            'date.date_format' => 'The order date must be in YYYY-MM-DD format.',
            'item_description.required' => 'The item description is required.',
            'qty.required' => 'The quantity is required.',
            'qty.gt' => 'The quantity must be greater than zero.',
            'price.required' => 'The unit price is required.',
            'price.min' => 'The unit price cannot be negative.',
            'delivery_charges.min' => 'Delivery charges cannot be negative.',
        ];
    }
}
