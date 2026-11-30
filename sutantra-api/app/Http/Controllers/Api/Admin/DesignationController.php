<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DesignationRequest;
use App\Http\Resources\DesignationResource;
use App\Models\Designation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * DB-driven employee job responsibilities. There is intentionally no delete
 * endpoint: referenced designations are deactivated instead.
 */
class DesignationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'string', Rule::in(['true', 'false', '1', '0'])],
        ]);

        $query = Designation::query()->withCount('employees');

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

        $designations = $query->orderBy('name')->orderBy('id')->get();

        return DesignationResource::collection($designations)->response();
    }

    public function store(DesignationRequest $request): JsonResponse
    {
        $data = $request->validated();

        if (empty($data['code'])) {
            $data['code'] = $this->nextCode(Str::upper(Str::slug((string) $data['name'], '_')));
        }

        $designation = Designation::create($data);

        return (new DesignationResource($designation->loadCount('employees')))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Designation $designation): JsonResponse
    {
        return (new DesignationResource($designation->loadCount('employees')))->response();
    }

    public function update(DesignationRequest $request, Designation $designation): JsonResponse
    {
        if ($request->input('code') !== $designation->code) {
            throw ValidationException::withMessages([
                'code' => ['The designation code cannot be changed after creation.'],
            ]);
        }

        $designation->update($request->validated());

        return (new DesignationResource($designation->refresh()->loadCount('employees')))->response();
    }

    public function setActive(Request $request, Designation $designation): JsonResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);

        $designation->update(['is_active' => $data['is_active']]);

        return (new DesignationResource($designation->refresh()->loadCount('employees')))->response();
    }

    private function nextCode(string $base): string
    {
        if ($base === '') {
            $base = 'DESIGNATION';
        }

        $code = $base;
        $suffix = 2;

        while (Designation::where('code', $code)->exists()) {
            $code = $base.'_'.$suffix;
            $suffix++;
        }

        return $code;
    }
}
