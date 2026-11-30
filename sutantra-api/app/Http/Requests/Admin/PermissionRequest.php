<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PermissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('code')) {
            $code = strtolower($this->string('code')->toString());

            $this->merge([
                'code' => $code,
                'module' => $this->filled('module') ? $this->string('module')->toString() : Str::before($code, '.'),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $permission = $this->route('permission');

        return [
            'code' => [
                'required',
                'string',
                'max:100',
                'regex:/^[a-z0-9]+(\.[a-z0-9_]+)+$/',
                Rule::unique('permissions', 'code')->ignore($permission?->id),
            ],
            'name' => ['required', 'string', 'max:150'],
            'module' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9_]+$/'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
