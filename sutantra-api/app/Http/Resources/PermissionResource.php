<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PermissionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'module' => $this->module,
            'description' => $this->description,
            'isActive' => (bool) $this->is_active,
            'rolesCount' => $this->whenCounted('roles'),
            'roles' => $this->whenLoaded(
                'roles',
                fn () => RoleResource::collection($this->roles)
            ),
            'createdAt' => $this->created_at,
            'updatedAt' => $this->updated_at,
        ];
    }
}
