<?php

namespace App\Http\Resources;

use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'role' => $this->role,
            'is_active' => (bool) $this->is_active,
            'roles' => $this->when(
                $this->relationLoaded('appRoles'),
                fn (): array => $this->appRoles->map(fn (Role $role): array => [
                    'id' => $role->id,
                    'code' => $role->code,
                    'name' => $role->name,
                ])->values()->all()
            ),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),

            // Additive and only present for admin listings that explicitly load
            // the relationships. /api/auth/me never loads them, so a user's own
            // session payload stays unchanged and no financial data leaks here.
            'profiles' => $this->when(
                $this->relationLoaded('customer')
                    || $this->relationLoaded('employee')
                    || $this->relationLoaded('partner'),
                fn (): array => [
                    'customer' => $this->relationLoaded('customer') && $this->customer !== null ? [
                        'id' => $this->customer->id,
                        'code' => $this->customer->customer_code,
                        'status' => $this->customer->status,
                    ] : null,
                    'employee' => $this->relationLoaded('employee') && $this->employee !== null ? [
                        'id' => $this->employee->id,
                        'code' => $this->employee->employee_code,
                        'designation' => $this->employee->designation,
                        'status' => $this->employee->employment_status,
                    ] : null,
                    'partner' => $this->relationLoaded('partner') && $this->partner !== null ? [
                        'id' => $this->partner->id,
                        'code' => $this->partner->partner_code,
                        'status' => $this->partner->status,
                    ] : null,
                ]
            ),
        ];
    }
}