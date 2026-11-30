<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\EmployeeRequest;
use App\Http\Requests\Admin\EmployeeStatusRequest;
use App\Http\Resources\EmployeeResource;
use App\Http\Resources\EmployeeStatusHistoryResource;
use App\Models\Employee;
use App\Services\BusinessProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Employee business profiles. Designation and lifecycle live here; application
 * authorization stays on users.role and is not changed by this module.
 */
class EmployeeController extends Controller
{
    public function __construct(private readonly BusinessProfileService $profiles)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'employment_status' => ['nullable', Rule::in(Employee::STATUSES)],
            'designation' => ['nullable', 'string', 'max:100'],
            'designation_id' => ['nullable', 'integer', Rule::exists('designations', 'id')],
        ]);

        $query = Employee::query()->with([
            'user:id,name,email,phone',
            'designationMaster:id,name,code,is_active',
        ]);

        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->query('search')).'%';

            $query->where(function ($search) use ($term): void {
                $search->where('name', 'like', $term)
                    ->orWhere('phone', 'like', $term)
                    ->orWhere('email', 'like', $term)
                    ->orWhere('employee_code', 'like', $term)
                    ->orWhere('designation', 'like', $term)
                    ->orWhereHas('designationMaster', fn ($designation) => $designation->where('name', 'like', $term));
            });
        }

        if ($request->filled('employment_status')) {
            $query->where('employment_status', (string) $request->query('employment_status'));
        }

        if ($request->filled('designation')) {
            $query->where('designation', (string) $request->query('designation'));
        }

        if ($request->filled('designation_id')) {
            $query->where('designation_id', (int) $request->query('designation_id'));
        }

        $employees = $query->orderBy('name')->orderBy('id')->get();

        return EmployeeResource::collection($employees)->response();
    }

    public function store(EmployeeRequest $request): JsonResponse
    {
        $employee = $this->profiles->createEmployee($request->validated(), $request->user());

        return (new EmployeeResource($this->loadEmployee($employee)))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Employee $employee): JsonResponse
    {
        return (new EmployeeResource($this->loadEmployee($employee)))->response();
    }

    public function update(EmployeeRequest $request, Employee $employee): JsonResponse
    {
        $updated = $this->profiles->updateEmployee($employee, $request->validated(), $request->user());

        return (new EmployeeResource($this->loadEmployee($updated)))->response();
    }

    public function changeDesignation(Request $request, Employee $employee): JsonResponse
    {
        $data = $request->validate([
            'designation_id' => [
                'required',
                'integer',
                Rule::exists('designations', 'id')->where('is_active', true),
            ],
        ]);

        $updated = $this->profiles->changeEmployeeDesignation($employee, $data, $request->user());

        return (new EmployeeResource($this->loadEmployee($updated)))->response();
    }

    public function changeStatus(EmployeeStatusRequest $request, Employee $employee): JsonResponse
    {
        $updated = $this->profiles->changeEmployeeStatus($employee, $request->validated(), $request->user());

        return (new EmployeeResource($this->loadEmployee($updated)))->response();
    }

    public function history(Employee $employee): JsonResponse
    {
        $history = $employee->statusHistories()
            ->with('creator:id,name')
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->get();

        return EmployeeStatusHistoryResource::collection($history)->response();
    }

    private function loadEmployee(Employee $employee): Employee
    {
        return $employee->load([
            'user:id,name,email,phone',
            'designationMaster:id,name,code,is_active',
            'statusHistories' => fn ($query) => $query->with('creator:id,name')
                ->orderByDesc('effective_date')
                ->orderByDesc('id'),
        ]);
    }
}
