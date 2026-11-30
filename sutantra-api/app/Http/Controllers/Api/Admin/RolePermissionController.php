<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\PermissionResource;
use App\Models\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RolePermissionController extends Controller
{
    public function index(Role $role): JsonResponse
    {
        $permissions = $role->permissions()->orderBy('code')->get();

        return PermissionResource::collection($permissions)->response();
    }

    public function sync(Request $request, Role $role): JsonResponse
    {
        $data = $request->validate([
            'permissions' => ['required', 'array'],
            'permissions.*' => [
                'integer',
                Rule::exists('permissions', 'id')->where('is_active', true),
            ],
        ]);

        if ($role->code === \App\Models\User::ROLE_SUPER_ADMIN) {
            throw ValidationException::withMessages([
                'permissions' => ['The Super Admin role always has every permission and cannot be edited.'],
            ]);
        }

        $ids = array_values(array_unique(array_map('intval', $data['permissions'])));

        DB::transaction(fn () => $role->permissions()->sync($ids));

        return PermissionResource::collection(
            $role->permissions()->orderBy('code')->get()
        )->response();
    }
}
