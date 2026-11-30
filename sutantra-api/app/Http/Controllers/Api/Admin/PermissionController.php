<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PermissionRequest;
use App\Http\Resources\PermissionResource;
use App\Models\Permission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PermissionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'module' => ['nullable', 'string', 'max:50'],
            'is_active' => ['nullable', 'string', Rule::in(['true', 'false', '1', '0'])],
        ]);

        $query = Permission::query()->withCount('roles');

        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->query('search')).'%';
            $query->where(function ($search) use ($term): void {
                $search->where('name', 'like', $term)
                    ->orWhere('code', 'like', $term);
            });
        }

        if ($request->filled('module')) {
            $query->where('module', (string) $request->query('module'));
        }

        if ($request->has('is_active')) {
            $query->where('is_active', (bool) $request->boolean('is_active'));
        }

        return PermissionResource::collection($query->orderBy('module')->orderBy('code')->get())->response();
    }

    public function store(PermissionRequest $request): JsonResponse
    {
        $permission = Permission::create($request->validated());

        return (new PermissionResource($permission->loadCount('roles')))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Permission $permission): JsonResponse
    {
        $permission->load(['roles' => fn ($query) => $query->orderBy('code')]);
        $permission->loadCount('roles');

        return (new PermissionResource($permission))->response();
    }

    public function update(PermissionRequest $request, Permission $permission): JsonResponse
    {
        if ($request->input('code') !== $permission->code) {
            throw ValidationException::withMessages([
                'code' => ['The permission code cannot be changed after creation.'],
            ]);
        }

        $permission->update($request->validated());

        return (new PermissionResource($permission->refresh()->loadCount('roles')))->response();
    }

    public function setActive(Request $request, Permission $permission): JsonResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);

        $permission->update(['is_active' => $data['is_active']]);

        return (new PermissionResource($permission->refresh()->loadCount('roles')))->response();
    }
}
