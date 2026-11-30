<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DesignationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('code')) {
            $this->merge(['code' => strtoupper($this->string('code')->toString())]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $designation = $this->route('designation');

        return [
            'code' => [
                'nullable',
                'string',
                'max:50',
                'regex:/^[A-Z0-9_]+$/',
                Rule::unique('designations', 'code')->ignore($designation?->id),
            ],
            'name' => [
                'required',
                'string',
                'max:150',
                Rule::unique('designations', 'name')->ignore($designation?->id),
            ],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
