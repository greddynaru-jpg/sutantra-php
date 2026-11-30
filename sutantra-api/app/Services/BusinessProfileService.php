<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeStatusHistory;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Business profile writes. Kept separate from authentication: creating or
 * linking a profile never creates a user account or changes users.role.
 */
final class BusinessProfileService
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function createCustomer(array $data, User $actor): Customer
    {
        $data['status'] ??= Customer::STATUS_ACTIVE;
        $data['created_by'] = $actor->id;
        $data['updated_by'] = $actor->id;

        $this->copyBillingToDelivery($data);

        return DB::transaction(fn (): Customer => Customer::create($data));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateCustomer(Customer $customer, array $data, User $actor): Customer
    {
        $data['updated_by'] = $actor->id;

        $this->copyBillingToDelivery($data, $customer);

        $customer->update($data);

        return $customer->refresh();
    }

    public function setCustomerStatus(Customer $customer, string $status, User $actor): Customer
    {
        $customer->update([
            'status' => $status,
            'updated_by' => $actor->id,
        ]);

        return $customer->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createEmployee(array $data, User $actor): Employee
    {
        $this->resolveDesignation($data);
        $data['employment_status'] = Employee::STATUS_ACTIVE;
        $data['created_by'] = $actor->id;
        $data['updated_by'] = $actor->id;

        return DB::transaction(function () use ($data, $actor): Employee {
            $employee = Employee::create($data);

            EmployeeStatusHistory::create([
                'employee_id' => $employee->id,
                'status' => $employee->employment_status,
                'effective_date' => $employee->joining_date?->toDateString() ?? now()->toDateString(),
                'reason' => 'Initial status',
                'created_by' => $actor->id,
            ]);

            return $employee;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateEmployee(Employee $employee, array $data, User $actor): Employee
    {
        $this->resolveDesignation($data, $employee);

        // The Employees edit form exposes a simple Active toggle. It uses the
        // existing lifecycle service so the status change is still audited.
        $status = $data['employment_status'] ?? null;
        unset($data['employment_status']);

        $data['updated_by'] = $actor->id;

        return DB::transaction(function () use ($employee, $data, $status, $actor): Employee {
            if ($status !== null && $status !== $employee->employment_status) {
                $this->changeEmployeeStatus($employee, [
                    'status' => $status,
                    'effective_date' => now()->toDateString(),
                    'reason' => 'Updated from employee edit form',
                ], $actor);
            }

            $employee->update($data);

            return $employee->refresh();
        });
    }

    /**
     * Change only the master-linked designation. The authorization layer is
     * untouched; this is job responsibility data only.
     *
     * @param  array<string, mixed>  $data
     */
    public function changeEmployeeDesignation(Employee $employee, array $data, User $actor): Employee
    {
        $this->resolveDesignation($data);

        $employee->update([
            'designation_id' => $data['designation_id'],
            'designation' => $data['designation'],
            'updated_by' => $actor->id,
        ]);

        return $employee->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function changeEmployeeStatus(Employee $employee, array $data, User $actor): Employee
    {
        $status = (string) $data['status'];

        if ($employee->employment_status === $status) {
            throw ValidationException::withMessages([
                'status' => ['The employee is already in this status.'],
            ]);
        }

        return DB::transaction(function () use ($employee, $data, $status, $actor): Employee {
            $employee->update([
                'employment_status' => $status,
                'updated_by' => $actor->id,
            ]);

            EmployeeStatusHistory::create([
                'employee_id' => $employee->id,
                'status' => $status,
                'effective_date' => $data['effective_date'],
                'reason' => $data['reason'] ?? null,
                'created_by' => $actor->id,
            ]);

            return $employee->refresh();
        });
    }

    /**
     * Resolve the customer profile that belongs to the signed-in user.
     *
     * The profile is created on first checkout if absent. Existing
     * admin-managed values are never overwritten; only blank address fields are
     * filled from the first order's delivery details.
     *
     * @param  array<string, mixed>  $orderData
     */
    public function resolveCustomerForUser(User $user, array $orderData = []): Customer
    {
        $attributes = [
            'name' => $user->name ?: ($orderData['name'] ?? 'Customer'),
            'phone' => $user->phone ?: ($orderData['phone'] ?? null),
            'email' => $user->email,
            'status' => Customer::STATUS_ACTIVE,
            'billing_name' => $orderData['name'] ?? $user->name,
            'billing_phone' => $orderData['phone'] ?? $user->phone,
            'billing_email' => $user->email,
            'billing_address' => $orderData['address'] ?? null,
            'billing_city' => $orderData['city'] ?? null,
            'billing_state' => $orderData['state'] ?? null,
            'billing_pincode' => $orderData['pincode'] ?? null,
            'delivery_same_as_billing' => true,
        ];

        $this->copyBillingToDelivery($attributes);

        try {
            $customer = Customer::query()->firstOrCreate(
                ['user_id' => $user->id],
                $attributes
            );
        } catch (UniqueConstraintViolationException) {
            // A concurrent checkout created the profile first.
            $customer = Customer::query()->where('user_id', $user->id)->firstOrFail();
        }

        $this->fillMissingCustomerAddress($customer, $orderData);

        return $customer;
    }

    /**
     * Keep the legacy string field in sync with the master record so existing
     * APIs and historical rows continue to show a readable designation.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveDesignation(array &$data, ?Employee $employee = null): void
    {
        if (! array_key_exists('designation_id', $data) || $data['designation_id'] === null) {
            return;
        }

        $query = Designation::query()->whereKey($data['designation_id']);

        // An existing inactive assignment is allowed to stay unchanged, but
        // inactive designations can never be newly selected.
        if (! $employee || $employee->designation_id !== (int) $data['designation_id']) {
            $query->active();
        }

        $designation = $query->firstOrFail();
        $data['designation'] = $designation->name;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function copyBillingToDelivery(array &$data, ?Customer $customer = null): void
    {
        $same = array_key_exists('delivery_same_as_billing', $data)
            ? (bool) $data['delivery_same_as_billing']
            : (bool) ($customer?->delivery_same_as_billing ?? true);

        if (! $same) {
            return;
        }

        $pairs = [
            'billing_name' => 'delivery_name',
            'billing_phone' => 'delivery_phone',
            'billing_address' => 'delivery_address',
            'billing_city' => 'delivery_city',
            'billing_state' => 'delivery_state',
            'billing_pincode' => 'delivery_pincode',
        ];

        foreach ($pairs as $billing => $delivery) {
            if (array_key_exists($billing, $data)) {
                $data[$delivery] = $data[$billing];
            } elseif ($customer !== null) {
                $data[$delivery] = $customer->{$billing};
            }
        }
    }

    /**
     * @param  array<string, mixed>  $orderData
     */
    private function fillMissingCustomerAddress(Customer $customer, array $orderData): void
    {
        $billingMap = [
            'billing_name' => $orderData['name'] ?? null,
            'billing_phone' => $orderData['phone'] ?? null,
            'billing_address' => $orderData['address'] ?? null,
            'billing_city' => $orderData['city'] ?? null,
            'billing_state' => $orderData['state'] ?? null,
            'billing_pincode' => $orderData['pincode'] ?? null,
        ];

        $updates = [];

        foreach ($billingMap as $column => $value) {
            if (blank($customer->{$column}) && ! blank($value)) {
                $updates[$column] = $value;
            }
        }

        if ($customer->delivery_same_as_billing) {
            $deliveryPairs = [
                'billing_name' => 'delivery_name',
                'billing_phone' => 'delivery_phone',
                'billing_address' => 'delivery_address',
                'billing_city' => 'delivery_city',
                'billing_state' => 'delivery_state',
                'billing_pincode' => 'delivery_pincode',
            ];

            foreach ($deliveryPairs as $billing => $delivery) {
                $value = $updates[$billing] ?? $customer->{$billing};

                if (! blank($value) && blank($customer->{$delivery})) {
                    $updates[$delivery] = $value;
                }
            }
        }

        if ($updates !== []) {
            $customer->update($updates);
        }
    }
}
