<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employeeCode' => $this->employee_code,
            'userId' => $this->user_id,
            'userName' => $this->whenLoaded('user', fn () => $this->user?->name),
            'userEmail' => $this->whenLoaded('user', fn () => $this->user?->email),
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'designation' => $this->designation,
            'designationId' => $this->designation_id,
            'designationName' => $this->whenLoaded('designationMaster', fn () => $this->designationMaster?->name),
            'designationCode' => $this->whenLoaded('designationMaster', fn () => $this->designationMaster?->code),
            'designationActive' => $this->whenLoaded('designationMaster', fn () => $this->designationMaster?->is_active),
            'joiningDate' => $this->joining_date?->toDateString(),
            'employmentStatus' => $this->employment_status,
            'notes' => $this->notes,
            'history' => $this->whenLoaded(
                'statusHistories',
                fn () => EmployeeStatusHistoryResource::collection($this->statusHistories)
            ),
            'createdAt' => $this->created_at,
            'updatedAt' => $this->updated_at,
        ];
    }
}
