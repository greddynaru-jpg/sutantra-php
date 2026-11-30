<?php

namespace App\Http\Requests\Admin;

use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EmployeeRequest extends FormRequest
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
        $employee = $this->route('employee');

        return [
            'user_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id'),
                Rule::unique('employees', 'user_id')->ignore($employee?->id),
            ],
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:150'],
            'designation_id' => [
                'required',
                'integer',
                Rule::exists('designations', 'id')->where(function ($query) use ($employee): void {
                    $query->where('is_active', true);

                    // A currently assigned designation may be inactive after a
                    // historical deactivation; keep that relationship intact.
                    if ($employee?->designation_id !== null) {
                        $query->orWhere('id', $employee->designation_id);
                    }
                }),
            ],
            'joining_date' => ['required', 'date'],
            'employment_status' => ['sometimes', Rule::in(Employee::STATUSES)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
