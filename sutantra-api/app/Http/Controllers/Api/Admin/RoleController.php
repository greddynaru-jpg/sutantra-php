<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RoleRequest;
use App\Http\Resources\RoleResource;
use App\Http\Resources\UserResource;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RoleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'string', Rule::in(['true', 'false', '1', '0'])],
        ]);

        $query = Role::query()->withCount(['permissions', 'users']);

        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->query('search')).'%';
            $query->where(function ($search) use ($term): void {
                $search->where('name', 'like', $term)
                    ->orWhere('code', 'like', $term);
            });
        }

        if ($request->has('is_active')) {
            $query->where('is_active', (bool) $request->boolean('is_active'));
        }

        return RoleResource::collection($query->orderBy('name')->orderBy('id')->get())->response();
    }

    public function store(RoleRequest $request): JsonResponse
    {
        $role = Role::create($request->validated());

        return (new RoleResource($role->loadCount(['permissions', 'users'])))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Role $role): JsonResponse
    {
        $role->load(['permissions' => fn ($query) => $query->orderBy('code')]);
        $role->loadCount(['permissions', 'users']);

        return (new RoleResource($role))->response();
    }

    public function update(RoleRequest $request, Role $role): JsonResponse
    {
        if ($request->input('code') !== $role->code) {
            throw ValidationException::withMessages([
                'code' => ['The role code cannot be changed after creation.'],
            ]);
        }

        $role->update($request->validated());

        return (new RoleResource($role->refresh()->loadCount(['permissions', 'users'])))->response();
    }

    public function setActive(Request $request, Role $role): JsonResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);

        if (! $data['is_active'] && $role->is_protected) {
            throw ValidationException::withMessages([
                'is_active' => ['This role is protected and cannot be deactivated.'],
            ]);
        }

        $role->update(['is_active' => $data['is_active']]);

        return (new RoleResource($role->refresh()->loadCount(['permissions', 'users'])))->response();
    }

    public function users(Role $role): JsonResponse
    {
        $users = $role->users()
            ->with('customer:id,user_id,customer_code')
            ->with('employee:id,user_id,employee_code')
            ->with('partner:id,user_id,partner_code')
            ->orderBy('users.name')
            ->get();

        return UserResource::collection($users)->response();
    }
}
