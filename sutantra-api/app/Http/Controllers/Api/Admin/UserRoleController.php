<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\RoleResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UserRoleController extends Controller
{
    public function index(User $user): JsonResponse
    {
        $roles = $user->appRoles()->orderBy('code')->get();

        return RoleResource::collection($roles)->response();
    }

    public function sync(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'roles' => ['required', 'array'],
            'roles.*' => [
                'integer',
                Rule::exists('roles', 'id')->where('is_active', true),
            ],
        ]);

        DB::transaction(fn () => $user->syncAppRoles($data['roles'], 'roles'));

        return RoleResource::collection(
            $user->appRoles()->orderBy('code')->get()
        )->response();
    }
}
